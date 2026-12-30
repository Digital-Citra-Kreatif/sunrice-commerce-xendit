<?php

declare(strict_types=1);

namespace Sunrice\CommerceXendit;

use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use RuntimeException;
use Sunrice\Commerce\Orders\Models\Order;
use Sunrice\Commerce\Payments\Contracts\SupportsCancel;
use Sunrice\Commerce\Payments\Contracts\SupportsRefunds;
use Sunrice\Commerce\Payments\InvalidWebhook;
use Sunrice\Commerce\Payments\Methods\GatewayMethod;
use Sunrice\Commerce\Payments\Models\Payment;
use Sunrice\Commerce\Payments\PaymentContext;
use Sunrice\Commerce\Payments\PaymentResult;
use Sunrice\Commerce\Payments\RefundResult;
use Sunrice\Commerce\Payments\WebhookEvent;
use Sunrice\CommerceXendit\Gateways\XenditClient;
use Throwable;

/**
 * Xendit Invoice (redirect): virtual accounts, e-wallets, QRIS, cards and
 * retail outlets on Xendit's invoice page. Invoice callbacks carry the
 * account's callback verification token in x-callback-token, checked
 * against the token of the mode the payment was made in. Keys come from
 * XENDIT_SECRET_KEY and XENDIT_CALLBACK_TOKEN (or their XENDIT_SANDBOX_
 * versions in sandbox mode).
 *
 * On top of Commerce's safety nets: another mode, currency or amount is
 * never recorded as paid; an invoice Commerce closes is expired at Xendit
 * (ExpireInvoice); repeated failures take the method off checkout for a
 * while (Outage).
 */
class Xendit extends GatewayMethod implements SupportsCancel, SupportsRefunds
{
    /** Invoice payment methods Xendit's Refund API can refund. */
    public const REFUNDABLE = ['EWALLET', 'CREDIT_CARD', 'QR_CODE', 'DIRECT_DEBIT'];

    public function __construct(protected XenditClient $client) {}

    public static function key(): string
    {
        return 'xendit';
    }

    public static function feature(): ?string
    {
        return 'xendit';
    }

    public function label(): string
    {
        return 'Xendit';
    }

    public function settingsSchema(): array
    {
        $fields = $this->gatewayFields(['sandbox' => [], 'live' => []]);
        // For staff: the names of the keys and the webhook address are in docs/setup.md.
        $fields[0]['instructions'] = $this->statusLine().' '.__('On: payments are only tests and no money is charged. Off: customers pay real money.');
        // The method runs in sandbox until it is switched off: the form must show that, not an "off" switch.
        $fields[0]['config'] = [...(array) ($fields[0]['config'] ?? []), 'default' => true];

        return $fields;
    }

    /** What the settings form says about the connection, in words for staff: connected or not, for tests or real payments, failing or not. */
    public function statusLine(): string
    {
        if (! $this->configured()) {
            return $this->sandbox()
                ? __('Xendit isn\'t connected in test mode yet, so checkout doesn\'t offer it. Ask your developer to add the Xendit test keys.')
                : __('Xendit isn\'t connected for real payments yet, so checkout doesn\'t offer it. Ask your developer to add the live Xendit keys.');
        }
        if (($until = app(Outage::class)->until()) !== null) {
            return __('Xendit failed several times, so checkout offers the other payment methods until :time.', ['time' => commerce_date($until, 'j F Y H:i')]);
        }
        if (! $this->sandbox()) {
            return __('Xendit is connected for real payments.');
        }

        return __('Xendit is connected in test mode.').($this->configured(false) ? '' : ' '.__('Real payments aren\'t connected yet: ask your developer to add the live Xendit keys before you switch this off.'));
    }

    /** The keys of a mode (null: the current one) are set. */
    public function configured(?bool $sandbox = null): bool
    {
        return $this->secretKey($sandbox) !== '' && $this->callbackToken($sandbox) !== '' && $this->client->installed();
    }

    public function isAvailable(PaymentContext $ctx): bool
    {
        return parent::isAvailable($ctx) && ! app(Outage::class)->down();
    }

    protected function currencies(): array
    {
        return ['IDR', 'PHP', 'THB', 'VND', 'MYR'];
    }

    protected function secretKey(?bool $sandbox = null): string
    {
        return trim((string) config(($sandbox ?? $this->sandbox()) ? 'commerce-xendit.sandbox_secret_key' : 'commerce-xendit.secret_key'));
    }

    protected function callbackToken(?bool $sandbox = null): string
    {
        return trim((string) config(($sandbox ?? $this->sandbox()) ? 'commerce-xendit.sandbox_callback_token' : 'commerce-xendit.callback_token'));
    }

    protected function createPayment(Order $order, Payment $payment, string $reference): array
    {
        $return = commerce_url('commerce.order.payment-return', ['key' => $order->order_key]);
        $params = array_filter([
            'external_id' => $reference,
            'amount' => $this->toGateway($payment->amount),
            'currency' => $this->currency(),
            'description' => __('commerce::payments.pay_title', ['number' => $order->displayNumber()], $order->locale),
            'payer_email' => $order->email,
            'success_redirect_url' => $return,
            'failure_redirect_url' => $return,
            'invoice_duration' => $payment->expires_at !== null && $payment->expires_at->isFuture() ? max(60, (int) now()->diffInSeconds($payment->expires_at)) : null,
        ], fn ($v) => $v !== null && $v !== '');
        try {
            $invoice = $this->client->createInvoice($params, $this->secretKey());
        } catch (Throwable $e) {
            app(Outage::class)->failed();
            logger()->warning('Xendit invoice failed', ['reference' => $reference, 'code' => $e->getCode(), 'error' => $e->getMessage()]);

            throw $e;
        }
        if (! str_starts_with((string) ($invoice['invoice_url'] ?? ''), 'https://') || (string) ($invoice['id'] ?? '') === '') {
            app(Outage::class)->failed();

            throw new XenditException('Xendit returned no invoice page.', 502);
        }
        app(Outage::class)->recovered();

        return ['url' => (string) $invoice['invoice_url'], 'meta' => ['invoice_id' => (string) $invoice['id']]];
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        $token = $this->callbackToken();
        if ($token === '' || ! hash_equals($token, (string) $request->header('x-callback-token'))) {
            throw new InvalidWebhook('Invalid Xendit callback token.');
        }
        $data = (array) $request->json()->all();
        if (! isset($data['id'], $data['external_id'], $data['status'])) {
            throw new InvalidWebhook('Not an invoice callback.');
        }
        $payment = $this->paymentFor((string) $data['external_id']);
        if ($payment !== null && isset($payment->meta['sandbox']) && (bool) $payment->meta['sandbox'] !== $this->sandbox()) {
            throw new InvalidWebhook('The payment was made in Xendit\'s '.($payment->meta['sandbox'] ? 'test' : 'live').' mode.');
        }
        // Another invoice than the one this payment opened (a replay from elsewhere on the account).
        if ($payment !== null && isset($payment->meta['invoice_id']) && $payment->meta['invoice_id'] !== (string) $data['id']) {
            throw new InvalidWebhook('The callback is for another invoice than the payment\'s.');
        }
        $result = $this->result($data, $payment);
        if ($result === null) {
            // Noted on the order's timeline; answered 200 so Xendit stops resending it. Staff decide.
            return new WebhookEvent($data['id'].':mismatch:'.hash('crc32b', (string) ($data['paid_amount'] ?? $data['amount'] ?? '').($data['currency'] ?? '')), (string) $data['external_id'], PaymentResult::pending((string) $data['external_id']));
        }

        // PAID and SETTLED are separate events; the second changes nothing.
        return new WebhookEvent($data['id'].':'.$data['status'], (string) $data['external_id'], $result);
    }

    public function check(Payment $payment): PaymentResult
    {
        $id = $payment->meta['invoice_id'] ?? null;
        if (! is_string($id) || $id === '') {
            return PaymentResult::pending($payment->reference);
        }

        return $this->result($this->client->getInvoice($id, $this->credentials($payment)), $payment) ?? PaymentResult::pending($payment->reference);
    }

    /** Expires the payment's invoice at Xendit: nothing to do once it's paid or gone. */
    public function cancel(Payment $payment): void
    {
        $id = $payment->meta['invoice_id'] ?? null;
        if (! is_string($id) || $id === '') {
            return;
        }
        try {
            $this->client->expireInvoice($id, $this->credentials($payment));
        } catch (XenditException $e) {
            if ($e->unavailable()) {
                throw $e;   // the job tries again
            }
            logger()->info('Xendit did not expire an invoice', ['invoice' => $id, 'code' => $e->errorCode ?? $e->getCode()]);
        }
    }

    /**
     * Refunds through Xendit's Refund API for e-wallet, card, QRIS and direct
     * debit payments. Virtual accounts and retail outlets can't be refunded by
     * Xendit: the refund is refused with a clear message, and staff transfer
     * the money back and record a manual refund. Xendit finishes refunds
     * asynchronously; a refund it later fails shows in its dashboard.
     */
    public function refund(Payment $payment, int $amount, string $reason): RefundResult
    {
        $invoice = $payment->meta['invoice_id'] ?? null;
        if (! is_string($invoice) || $invoice === '') {
            return new RefundResult(false, null, 'This payment has no Xendit invoice.');
        }
        $channel = strtoupper((string) ($payment->meta['last_result']['payment_method'] ?? ''));
        if ($channel !== '' && ! in_array($channel, self::REFUNDABLE, true)) {
            return new RefundResult(false, null, __('Xendit can\'t refund :channel payments. Transfer the money back yourself and record it as a manual refund.', ['channel' => strtolower(str_replace('_', ' ', $channel))]));
        }
        try {
            $refund = $this->client->refund([
                'invoice_id' => $invoice, 'amount' => $this->toGateway($amount), 'currency' => strtoupper((string) ($payment->currency ?: $this->currency())),
                'reason' => 'REQUESTED_BY_CUSTOMER',
            ], 'sr'.substr(hash('sha256', $payment->id.':'.$payment->refunded_amount.':'.$amount), 0, 30), $this->credentials($payment));
        } catch (XenditException $e) {
            logger()->warning('Xendit refund refused', ['invoice' => $invoice, 'code' => $e->errorCode ?? $e->getCode(), 'error' => $e->getMessage()]);

            return new RefundResult(false, null, $e->unavailable() ? 'Xendit could not be reached. Try the refund again in a few minutes.' : $e->getMessage());
        }
        if (strtoupper((string) ($refund['status'] ?? '')) === 'FAILED') {
            return new RefundResult(false, (string) ($refund['id'] ?? ''), 'Xendit refused the refund ('.((string) ($refund['failure_code'] ?? 'no reason given')).').');
        }

        return new RefundResult(true, (string) ($refund['id'] ?? ''), null, Arr::only($refund, ['id', 'status', 'amount', 'currency', 'channel_code', 'reason']));
    }

    /** The secret key of the mode the payment was made in. */
    protected function credentials(Payment $payment): string
    {
        $sandbox = (bool) ($payment->meta['sandbox'] ?? $this->sandbox());

        return $this->secretKey($sandbox) ?: throw new RuntimeException('Xendit has no secret key for this payment\'s mode ('.($sandbox ? 'XENDIT_SANDBOX_SECRET_KEY' : 'XENDIT_SECRET_KEY').').');
    }

    /**
     * Maps an invoice callback or invoice (null: paid, but not the payment's amount or currency).
     *
     * @param  array<string, mixed>  $data
     */
    protected function result(array $data, ?Payment $payment): ?PaymentResult
    {
        $reference = (string) ($data['external_id'] ?? $payment?->reference);
        $at = $this->time($data['paid_at'] ?? $data['updated'] ?? null);
        $raw = Arr::only($data, ['id', 'status', 'amount', 'paid_amount', 'currency', 'paid_at', 'payment_method', 'payment_channel', 'bank_code',
            'payment_destination', 'ewallet_type', 'retail_outlet_name', 'adjusted_received_amount', 'fees_paid_amount']);

        return match (strtoupper((string) ($data['status'] ?? ''))) {
            'PAID', 'SETTLED' => $this->paid($data, $payment, $reference, $at, $raw),
            'EXPIRED' => new PaymentResult('expired', null, $reference, $at, $raw),
            default => PaymentResult::pending($reference),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $raw
     */
    protected function paid(array $data, ?Payment $payment, string $reference, ?CarbonInterface $at, array $raw): ?PaymentResult
    {
        $currency = strtoupper((string) ($data['currency'] ?? $this->currency()));
        $amount = (float) ($data['paid_amount'] ?? $data['amount'] ?? 0);
        if ($payment !== null && $currency !== strtoupper((string) ($payment->currency ?: $this->currency()))) {
            $this->noteMismatch($payment, $this->fromGateway($amount), $reference.' '.$currency);

            return null;
        }

        return $this->paidResult($payment, $amount, $reference, $at, $raw);
    }
}
