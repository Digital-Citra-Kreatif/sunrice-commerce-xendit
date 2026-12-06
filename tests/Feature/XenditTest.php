<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Testing\TestResponse;
use Sunrice\Commerce\Catalog\Models\Variant;
use Sunrice\Commerce\Commerce;
use Sunrice\Commerce\Features\Actions\ToggleFeature;
use Sunrice\Commerce\Orders\Models\Order;
use Sunrice\Commerce\Payments\Models\WebhookCall;
use Sunrice\Commerce\Payments\PaymentContext;
use Sunrice\Commerce\Payments\PaymentManager;
use Sunrice\Commerce\Pricing\CalculationState;
use Sunrice\Commerce\Settings\StoreSettings;
use Sunrice\CommerceXendit\Gateways\XenditClient;
use Workbench\App\Commerce\TestDeposit;

/*
 * Xendit invoices with a fake client (no network): the redirect, its
 * reuse, invoice callbacks verified by x-callback-token, and the status
 * check.
 */

beforeEach(function () {
    $this->withoutMiddleware(ValidateCsrfToken::class);
    config(['honeypot.enabled' => false, 'commerce-xendit.secret_key' => 'xnd_production_test', 'commerce-xendit.callback_token' => 'cb-live']);
    $this->mug = checkoutStore();
    app(ToggleFeature::class)->handle('xendit', true);
    $stored = (array) app(StoreSettings::class)->get('payments.methods');
    app(StoreSettings::class)->saveSection('payments', ['methods' => [...$stored, 'xendit' => ['active' => true, 'sandbox' => false, 'title' => ['id' => 'Xendit']]]]);
    $this->xendit = new class implements XenditClient
    {
        public array $created = [];

        public array $invoices = [];

        public function installed(): bool
        {
            return true;
        }

        public function createInvoice(array $params, string $secretKey): array
        {
            $this->created[] = [$params, $secretKey];
            $id = 'inv-'.count($this->created);

            return $this->invoices[$id] = ['id' => $id, 'external_id' => $params['external_id'], 'status' => 'PENDING', 'amount' => $params['amount'],
                'invoice_url' => 'https://checkout.xendit.co/web/'.$id];
        }

        public function getInvoice(string $id, string $secretKey): array
        {
            return $this->invoices[$id];
        }

        public array $expired = [];

        public function expireInvoice(string $id, string $secretKey): array
        {
            $this->expired[] = $id;

            return [...$this->invoices[$id], 'status' => 'EXPIRED'];
        }

        public array $refunds = [];

        public function refund(array $params, string $idempotencyKey, string $secretKey): array
        {
            $this->refunds[] = [$params, $idempotencyKey];

            return ['id' => 'rfd-1', 'status' => 'PENDING', 'amount' => $params['amount'], 'currency' => $params['currency']];
        }
    };
    app()->instance(XenditClient::class, $this->xendit);
    app()->forgetScopedInstances();
});

function placeWithXendit(Variant $mug): Order
{
    $cart = cartWith([[$mug, 1]]);
    $input = checkoutInput(['payment_method' => 'xendit']);
    test()->post('/checkout', [...$input, 'action' => 'place', 'totals_hash' => seenHash($cart, $input)])
        ->assertRedirect('https://checkout.xendit.co/web/inv-1');

    return Order::query()->sole();
}

function xenditCallback(Order $order, array $data, string $token = 'cb-live'): TestResponse
{
    $data['external_id'] ??= $order->payments()->oldest('id')->firstOrFail()->reference;
    $data = ['id' => 'inv-1', 'amount' => 60000, ...$data];

    return test()->postJson('/commerce/webhooks/xendit', $data, ['x-callback-token' => $token]);
}

it('needs the secret key and the callback token of the current mode', function () {
    $offered = fn () => array_keys(app(PaymentManager::class)->available(new PaymentContext(60000)));
    expect($offered())->toContain('xendit');

    config(['commerce-xendit.callback_token' => null]);
    app()->forgetScopedInstances();
    expect($offered())->not->toContain('xendit');

    // Sandbox mode reads the sandbox keys.
    config(['commerce-xendit.callback_token' => 'cb-live']);
    $stored = (array) app(StoreSettings::class)->get('payments.methods');
    app(StoreSettings::class)->saveSection('payments', ['methods' => [...$stored, 'xendit' => [...$stored['xendit'], 'sandbox' => true]]]);
    app()->forgetScopedInstances();
    expect($offered())->not->toContain('xendit');
});

it('creates an invoice once per payment and sends the customer to it', function () {
    $order = placeWithXendit($this->mug);
    $payment = $order->payments()->sole();
    [$params, $key] = $this->xendit->created[0];

    expect($key)->toBe('xnd_production_test')
        ->and($params)->toMatchArray(['external_id' => $payment->reference, 'amount' => 60000, 'currency' => 'IDR', 'payer_email' => 'rina@example.com'])
        ->and($params['success_redirect_url'])->toEndWith("/order/{$order->order_key}/payment/return")
        ->and($params['invoice_duration'])->toBeGreaterThan(86000)
        ->and($payment->meta)->toMatchArray(['invoice_id' => 'inv-1', 'sandbox' => false]);

    $this->post("/order/{$order->order_key}/pay", ['payment_method' => 'xendit'])->assertRedirect('https://checkout.xendit.co/web/inv-1');
    expect($this->xendit->created)->toHaveCount(1);
});

it('marks the payment paid on PAID, ignoring the repeat and SETTLED', function () {
    $order = placeWithXendit($this->mug);

    xenditCallback($order, ['status' => 'PAID', 'paid_amount' => 60000, 'paid_at' => '2026-10-18T03:15:00.000Z'])->assertOk();
    $order->refresh();
    expect([$order->status, $order->payment_status, $order->paid_total])->toBe(['processing', 'paid', 60000])
        ->and($order->payments()->sole()->paid_at->toIso8601String())->toBe('2026-10-18T03:15:00+00:00');

    xenditCallback($order, ['status' => 'PAID', 'paid_amount' => 60000])->assertOk()->assertJson(['duplicate' => true]);
    xenditCallback($order, ['status' => 'SETTLED', 'paid_amount' => 60000])->assertOk();
    expect($order->fresh()->paid_total)->toBe(60000)
        ->and(WebhookCall::query()->orderBy('id')->pluck('status')->all())->toBe(['processed', 'ignored', 'ignored']);
});

it('refuses a wrong or missing token and a different amount', function () {
    $order = placeWithXendit($this->mug);

    xenditCallback($order, ['status' => 'PAID'], 'nope')->assertStatus(400);
    test()->postJson('/commerce/webhooks/xendit', ['id' => 'inv-1', 'status' => 'PAID'])->assertStatus(400);
    // A different amount comes with the right token: answered (Xendit stops resending), never recorded as paid.
    xenditCallback($order, ['status' => 'PAID', 'paid_amount' => 10000])->assertOk();

    expect($order->fresh()->payment_status)->toBe('unpaid')
        ->and(WebhookCall::query()->orderBy('id')->pluck('status')->all())->toBe(['failed', 'failed', 'ignored']);
});

it('keeps PENDING pending and maps EXPIRED to a cancelled order', function () {
    $order = placeWithXendit($this->mug);

    xenditCallback($order, ['status' => 'PENDING'])->assertOk();
    expect([$order->fresh()->status, $order->fresh()->payment_status])->toBe(['pending', 'unpaid']);

    xenditCallback($order, ['status' => 'EXPIRED'])->assertOk();
    expect([$order->fresh()->status, $order->payments()->sole()->status])->toBe(['cancelled', 'expired']);
});

it('asks Xendit for the invoice when the customer returns', function () {
    $order = placeWithXendit($this->mug);

    $this->get("/order/{$order->order_key}/payment/return")->assertRedirect($order->url());
    expect($order->fresh()->payment_status)->toBe('unpaid');

    $this->xendit->invoices['inv-1']['status'] = 'PAID';
    $this->get("/order/{$order->order_key}/payment/return")->assertRedirect($order->url());
    expect($order->fresh()->payment_status)->toBe('paid');
});

it('charges a deposit at checkout and the balance on its own invoice', function () {
    app(Commerce::class)->registerCalculationStage(TestDeposit::class, 95);
    $order = placeWithXendit($this->mug);
    $deposit = $order->payments()->sole();
    expect([$order->total, $order->deposit_total, $deposit->amount])->toBe([60000, 18000, 18000])
        ->and($this->xendit->created[0][0])->toMatchArray(['external_id' => $deposit->reference, 'amount' => 18000]);

    xenditCallback($order, ['status' => 'PAID', 'amount' => 18000, 'paid_amount' => 18000])->assertOk();
    $order->refresh();
    expect([$order->status, $order->payment_status, $order->paid_total, $order->balanceDue()])->toBe(['processing', 'partially_paid', 18000, 42000]);

    // The balance: a new payment, external_id and invoice.
    $this->post("/order/{$order->order_key}/pay", ['payment_method' => 'xendit'])->assertRedirect('https://checkout.xendit.co/web/inv-2');
    $balance = $order->payments()->reorder('id', 'desc')->first();
    expect($balance->amount)->toBe(42000)->and($balance->meta)->toMatchArray(['part' => 'balance', 'invoice_id' => 'inv-2'])
        ->and($balance->reference)->not->toBe($deposit->reference)
        ->and($this->xendit->created[1][0])->toMatchArray(['external_id' => $balance->reference, 'amount' => 42000]);

    // The deposit's amount on the balance's invoice isn't the balance.
    xenditCallback($order, ['id' => 'inv-2', 'external_id' => $balance->reference, 'status' => 'PAID', 'amount' => 42000, 'paid_amount' => 18000])->assertOk();
    expect($balance->fresh()->status)->toBe('pending');
    xenditCallback($order, ['id' => 'inv-2', 'external_id' => $balance->reference, 'status' => 'PAID', 'amount' => 42000, 'paid_amount' => 42000])->assertOk();
    $order->refresh();
    expect([$order->status, $order->payment_status, $order->paid_total])->toBe(['processing', 'paid', 60000]);
})->skip(! property_exists(CalculationState::class, 'deposit'), 'Deposits need Sunrice Commerce 0.3.');

it('keeps a deposit order open when the balance invoice expires', function () {
    app(Commerce::class)->registerCalculationStage(TestDeposit::class, 95);
    $order = placeWithXendit($this->mug);
    xenditCallback($order, ['status' => 'PAID', 'amount' => 18000, 'paid_amount' => 18000])->assertOk();
    $this->post("/order/{$order->order_key}/pay", ['payment_method' => 'xendit']);
    $balance = $order->payments()->reorder('id', 'desc')->first();

    xenditCallback($order, ['id' => 'inv-2', 'external_id' => $balance->reference, 'status' => 'EXPIRED', 'amount' => 42000])->assertOk();
    $order->refresh();
    expect([$order->status, $order->payment_status, $balance->fresh()->status])->toBe(['processing', 'partially_paid', 'expired']);
})->skip(! property_exists(CalculationState::class, 'deposit'), 'Deposits need Sunrice Commerce 0.3.');
