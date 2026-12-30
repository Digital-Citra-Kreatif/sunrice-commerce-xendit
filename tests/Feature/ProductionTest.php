<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Sunrice\Commerce\Features\Actions\ToggleFeature;
use Sunrice\Commerce\Orders\Actions\CancelOrderByCustomer;
use Sunrice\Commerce\Orders\Actions\RecordRefund;
use Sunrice\Commerce\Orders\Actor;
use Sunrice\Commerce\Orders\Models\Order;
use Sunrice\Commerce\Payments\Events\PaymentAfterCancellation;
use Sunrice\Commerce\Payments\Models\WebhookCall;
use Sunrice\Commerce\Payments\PaymentContext;
use Sunrice\Commerce\Payments\PaymentManager;
use Sunrice\Commerce\Settings\StoreSettings;
use Sunrice\CommerceXendit\Gateways\XenditClient;
use Sunrice\CommerceXendit\Gateways\XenditHttpClient;
use Sunrice\CommerceXendit\XenditException;
use Sunrice\CommerceXendit\XenditHealthCheck;

/*
 * Xendit against Http::fake with the payloads Xendit documents
 * (developers.xendit.co: create invoice, invoice callback for a virtual
 * account and an e-wallet, expired invoice, refund): the real HTTP client,
 * the callback token, replays, out-of-order statuses, mismatches,
 * refunds, expiring invoices, failover and the health check.
 */

const XND_KEY = 'xnd_development_secret';
const XND_TOKEN = 'cb-test-token';

beforeEach(function () {
    $this->withoutMiddleware(ValidateCsrfToken::class);
    config(['honeypot.enabled' => false, 'commerce-xendit.sandbox_secret_key' => XND_KEY, 'commerce-xendit.sandbox_callback_token' => XND_TOKEN,
        'commerce-xendit.http.retries' => 0, 'app.timezone' => 'UTC', 'commerce.timezone' => 'Asia/Jakarta']);
    $this->mug = checkoutStore();
    app(ToggleFeature::class)->handle('xendit', true);
    app(StoreSettings::class)->saveSection('payments', ['order' => ['xendit', 'bank_transfer'], 'methods' => [
        'xendit' => ['active' => true, 'title' => ['id' => 'Xendit', 'en' => 'Xendit'], 'deadline_hours' => 24],
        'bank_transfer' => ['active' => true, 'title' => ['id' => 'Transfer bank'], 'unique_code' => 'add', 'unique_min' => 1, 'unique_max' => 999,
            'accounts' => [['bank' => 'bca', 'number' => '1234567890', 'holder' => 'Toko Mug']]],
    ]]);
    app()->forgetInstance(XenditClient::class);
    app()->forgetScopedInstances();
    Http::preventStrayRequests();
    Http::fake([
        'https://api.xendit.co/v2/invoices' => fn (HttpRequest $r) => isset($this->create) ? ($this->create)($r)
            : Http::response([...xndFixture('invoice-created'), 'id' => xndInvoiceId($r['external_id']), 'external_id' => $r['external_id'], 'amount' => $r['amount']]),
        'https://api.xendit.co/v2/invoices?*' => fn () => Http::response($this->found ?? []),
        'https://api.xendit.co/v2/invoices/*' => fn () => Http::response($this->invoice ?? xndFixture('invoice-created')),
        'https://api.xendit.co/invoices/*/expire!' => Http::response([...xndFixture('invoice-created'), 'status' => 'EXPIRED']),
        'https://api.xendit.co/refunds' => fn (HttpRequest $r) => Http::response([...xndFixture('refund-created'), 'amount' => $r['amount']]),
    ]);
});

/** @return array<string, mixed> a documented Xendit payload */
function xndFixture(string $name): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/xendit/'.$name.'.json'), true);
}

/** Invoice ids are Xendit's, one per invoice: the fake derives one from the external id. */
function xndInvoiceId(string $externalId): string
{
    return substr(md5($externalId), 0, 24);
}

function xndCallback(string $fixture, string $reference, array $overrides = [], string $token = XND_TOKEN): TestResponse
{
    return test()->postJson('/commerce/webhooks/xendit', [...xndFixture($fixture), 'id' => xndInvoiceId($reference), 'external_id' => $reference, ...$overrides], ['x-callback-token' => $token]);
}

function xndPlace(): Order
{
    $cart = cartWith([[test()->mug, 1]]);
    $input = checkoutInput(['payment_method' => 'xendit']);
    test()->post('/checkout', [...$input, 'action' => 'place', 'totals_hash' => seenHash($cart, $input)])
        ->assertRedirect(xndFixture('invoice-created')['invoice_url']);

    return Order::query()->sole();
}

it('creates an invoice with basic auth for the payment\'s amount and deadline, and no transfer code', function () {
    $order = xndPlace();
    $payment = $order->payments()->sole();

    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.xendit.co/v2/invoices' && $r->method() === 'POST'
        && $r->hasHeader('Authorization', 'Basic '.base64_encode(XND_KEY.':'))
        && $r['external_id'] === $payment->reference && $r['amount'] === 60000 && $r['currency'] === 'IDR'
        && $r['invoice_duration'] > 86000 && str_ends_with((string) $r['success_redirect_url'], "/order/{$order->order_key}/payment/return")
        && ! str_contains($r->body(), XND_KEY));
    expect($payment->meta['invoice_id'])->toBe(xndInvoiceId($payment->reference))
        ->and($order->total)->toBe(60000)
        ->and($order->adjustments()->where('source_type', 'unique_code')->exists())->toBeFalse();
});

it('records a documented virtual account callback once and ignores replays, SETTLED and a late EXPIRED', function () {
    $order = xndPlace();
    $reference = $order->payments()->sole()->reference;

    xndCallback('callback-va-paid', $reference)->assertOk();
    xndCallback('callback-va-paid', $reference)->assertOk()->assertJson(['duplicate' => true]);
    xndCallback('callback-va-paid', $reference, ['status' => 'SETTLED'])->assertOk();
    xndCallback('callback-expired', $reference)->assertOk();

    $order->refresh();
    $payment = $order->payments()->sole();
    expect([$order->status, $order->payment_status, $order->paid_total, $payment->status])->toBe(['processing', 'paid', 60000, 'paid'])
        ->and($payment->paid_at->toIso8601String())->toBe('2026-12-06T03:15:00+00:00')
        ->and($payment->meta['last_result'])->toMatchArray(['payment_method' => 'BANK_TRANSFER', 'bank_code' => 'BCA'])
        ->and(WebhookCall::query()->orderBy('id')->pluck('status')->all())->toBe(['processed', 'ignored', 'ignored', 'ignored']);
});

it('records a payment after the invoice expired without reopening the order', function () {
    Event::fake([PaymentAfterCancellation::class]);
    $order = xndPlace();
    $reference = $order->payments()->sole()->reference;

    xndCallback('callback-expired', $reference)->assertOk();
    xndCallback('callback-va-paid', $reference)->assertOk();

    expect([$order->fresh()->status, $order->payments()->sole()->status])->toBe(['cancelled', 'paid']);
    Event::assertDispatched(PaymentAfterCancellation::class);
});

it('refuses a wrong token, the other mode\'s token, another invoice and a payment made in the other mode', function () {
    $order = xndPlace();
    $reference = $order->payments()->sole()->reference;

    xndCallback('callback-va-paid', $reference, [], 'guess')->assertStatus(400);
    xndCallback('callback-va-paid', $reference, ['id' => 'someone-elses-invoice'])->assertStatus(400);

    config(['commerce-xendit.secret_key' => 'xnd_production_x', 'commerce-xendit.callback_token' => 'cb-live']);
    app(StoreSettings::class)->saveSection('payments', ['methods' => [...(array) app(StoreSettings::class)->get('payments.methods'), 'xendit' => ['active' => true, 'sandbox' => false, 'title' => ['id' => 'Xendit']]]]);
    app()->forgetScopedInstances();
    xndCallback('callback-va-paid', $reference)->assertStatus(400);              // the test token, now live
    xndCallback('callback-va-paid', $reference, [], 'cb-live')->assertStatus(400); // live token, test payment

    expect($order->fresh()->payment_status)->toBe('unpaid')
        ->and(WebhookCall::query()->where('status', 'failed')->count())->toBe(4);
});

it('never records a partial, over or foreign-currency payment as paid, and notes it', function () {
    $order = xndPlace();
    $reference = $order->payments()->sole()->reference;

    xndCallback('callback-va-paid', $reference, ['paid_amount' => 30000])->assertOk();
    xndCallback('callback-va-paid', $reference, ['paid_amount' => 90000])->assertOk();
    xndCallback('callback-va-paid', $reference, ['currency' => 'PHP'])->assertOk();

    expect($order->fresh()->payment_status)->toBe('unpaid')
        ->and($order->events()->where('type', 'note')->pluck('message')->implode(' '))->toContain('30.000')->toContain('90.000');
});

it('expires the invoice at Xendit when the shopper cancels, or picks another method on the pay page', function () {
    $order = xndPlace();
    app(CancelOrderByCustomer::class)->handle($order->fresh(), 'Changed my mind');
    $invoice = xndInvoiceId($order->payments()->sole()->reference);
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === "https://api.xendit.co/invoices/{$invoice}/expire!");

    // Another order: switching to bank transfer on the pay page closes the Xendit invoice too.
    $second = xndPlace2();
    $this->post("/order/{$second->order_key}/pay", ['payment_method' => 'bank_transfer'])->assertRedirect($second->url());
    expect($second->payments()->oldest('id')->first()->status)->toBe('cancelled')
        ->and(collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/expire!'))->count())->toBe(2)
        ->and($second->fresh()->adjustments()->where('source_type', 'unique_code')->exists())->toBeTrue();   // the transfer gets its code then
});

function xndPlace2(): Order
{
    $cart = cartWith([[test()->mug, 1]]);
    $input = checkoutInput(['payment_method' => 'xendit']);
    test()->post('/checkout', [...$input, 'action' => 'place', 'totals_hash' => seenHash($cart, $input)])->assertRedirect();

    return Order::query()->latest('id')->firstOrFail();
}

it('refunds an e-wallet payment through Xendit with an idempotency key, and refuses virtual accounts', function () {
    $order = xndPlace();
    xndCallback('callback-ewallet-paid', $order->payments()->sole()->reference)->assertOk();

    app(RecordRefund::class)->handle($order->fresh(), 20000, [], 'Returned', false, Actor::system(), viaGateway: true);
    $invoice = xndInvoiceId($order->payments()->sole()->reference);
    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.xendit.co/refunds' && $r['invoice_id'] === $invoice
        && $r['amount'] === 20000 && str_starts_with((string) $r->header('Idempotency-key')[0], 'sr'));
    expect($order->fresh()->refunded_total)->toBe(20000);

    $va = xndPlace2();
    xndCallback('callback-va-paid', $va->payments()->sole()->reference)->assertOk();
    expect(fn () => app(RecordRefund::class)->handle($va->fresh(), 10000, [], 'Returned', false, Actor::system(), viaGateway: true))
        ->toThrow(ValidationException::class, 'Xendit tidak bisa mengembalikan dana pembayaran bank transfer');
});

it('takes over an invoice Xendit made when its answer was lost, instead of opening a second one', function () {
    $this->create = Http::sequence()->pushFailedConnection()->push(['error_code' => 'SERVER_ERROR'], 500);
    $this->found = [[...xndFixture('invoice-created'), 'external_id' => 'ORD-1-1-abcd', 'id' => 'inv-made-anyway']];

    $invoice = app(XenditHttpClient::class)->createInvoice(['external_id' => 'ORD-1-1-abcd', 'amount' => 60000], XND_KEY);

    expect($invoice['id'])->toBe('inv-made-anyway');
    Http::assertSentCount(2);   // one create, one lookup by external_id
});

it('turns Xendit errors into exceptions with its error code and without the key', function () {
    $this->create = fn () => Http::response(xndFixture('error-invalid-key'), 401);

    expect(fn () => app(XenditHttpClient::class)->createInvoice(['external_id' => 'A', 'amount' => 1], XND_KEY))
        ->toThrow(fn (XenditException $e) => expect([$e->getCode(), $e->errorCode, str_contains($e->getMessage(), XND_KEY)])->toBe([401, 'INVALID_API_KEY', false]));
});

it('fails over: while invoices keep failing checkout offers the next method, then Xendit comes back', function () {
    $this->create = fn () => Http::response(['error_code' => 'SERVER_ERROR', 'message' => 'Internal error'], 503);
    Log::spy();
    $offered = function (): array {
        app()->forgetScopedInstances();

        return array_keys(app(PaymentManager::class)->available(new PaymentContext(60000)));
    };

    foreach (range(1, 3) as $try) {
        $cart = cartWith([[$this->mug, 1]]);
        $input = checkoutInput(['payment_method' => 'xendit']);
        $this->post('/checkout', [...$input, 'action' => 'place', 'totals_hash' => seenHash($cart, $input)]);
        if (trans()->has('commerce::checkout.errors.payment_unavailable')) {   // Commerce ≥ 0.6.58
            expect(session('commerce.error'))->toContain('Xendit');
        }
    }
    // Each order stays open and unpaid with no invoice: nothing can be paid twice.
    expect(Order::query()->get()->map(fn (Order $o) => [$o->payment_status, $o->payments()->sole()->reference])->unique()->values()->all())->toBe([['unpaid', null]])
        ->and($offered())->toBe(['bank_transfer'])
        ->and(app(XenditHealthCheck::class)->run()->status)->toBe('warning')
        ->and(app(PaymentManager::class)->get('xendit')->statusLine())->toStartWith('Xendit beberapa kali gagal, jadi checkout menawarkan metode pembayaran lain sampai ');
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => ! str_contains($message.json_encode($context), XND_KEY));

    $this->travel(6)->minutes();
    expect($offered())->toBe(['xendit', 'bank_transfer']);
});

it('reports "Not configured" until both keys are set', function () {
    config(['commerce-xendit.sandbox_callback_token' => null]);
    app(StoreSettings::class)->saveSection('payments', ['methods' => ['xendit' => ['active' => false, 'title' => ['id' => 'Xendit']]]]);
    app()->forgetScopedInstances();
    expect(app(XenditHealthCheck::class)->run())->toMatchObject(['status' => 'ok', 'message' => 'Not configured.']);

    app(StoreSettings::class)->saveSection('payments', ['methods' => ['xendit' => ['active' => true, 'title' => ['id' => 'Xendit']]]]);
    app()->forgetScopedInstances();
    expect(app(XenditHealthCheck::class)->run()->status)->toBe('warning')
        ->and(array_keys(app(PaymentManager::class)->available(new PaymentContext(60000))))->not->toContain('xendit');
});

it('says on the form whether Xendit is connected, in the panel\'s language and without server variables, keys or the webhook address', function (string $locale, bool $sandbox, ?string $test, ?string $live, string $says) {
    config(['commerce-xendit.sandbox_secret_key' => XND_KEY, 'commerce-xendit.sandbox_callback_token' => $test, 'commerce-xendit.secret_key' => 'live-secret', 'commerce-xendit.callback_token' => $live, 'sunrice-admin.locale' => $locale]);
    app(StoreSettings::class)->saveSection('payments', ['methods' => ['xendit' => ['active' => true, 'sandbox' => $sandbox]]]);
    app()->forgetScopedInstances();
    actingAsUserWith(['commerce.settings.payments']);

    $form = $this->get('/admin/commerce/settings/payments/xendit')->assertOk()->viewData('page')['props']['form'];
    $help = collect($form['fields'])->firstWhere('handle', 'sandbox')['instructions'];
    $switch = $locale === 'id' ? 'Aktif: pembayaran hanya uji coba dan tidak ada uang yang ditagih. Nonaktif: pelanggan membayar dengan uang sungguhan.'
        : 'On: payments are only tests and no money is charged. Off: customers pay real money.';

    expect($help)->toBe("{$says} {$switch}")
        ->and(json_encode($form))->not->toContain('XENDIT_', '.env', 'webhooks', 'key-of-');
})->with([
    'nothing set' => ['en', true, null, null, 'Xendit isn\'t connected in test mode yet, so checkout doesn\'t offer it. Ask your developer to add the Xendit test keys.'],
    'test only' => ['en', true, 'key-of-test', null, 'Xendit is connected in test mode. Real payments aren\'t connected yet: ask your developer to add the live Xendit keys before you switch this off.'],
    'both, in test mode' => ['en', true, 'key-of-test', 'key-of-live', 'Xendit is connected in test mode.'],
    'live without its keys' => ['en', false, 'key-of-test', null, 'Xendit isn\'t connected for real payments yet, so checkout doesn\'t offer it. Ask your developer to add the live Xendit keys.'],
    'live' => ['en', false, null, 'key-of-live', 'Xendit is connected for real payments.'],
    'nothing set, Indonesian' => ['id', true, null, null, 'Xendit belum terhubung dalam mode uji, jadi belum muncul di checkout. Minta developer Anda memasang kunci uji Xendit.'],
    'test only, Indonesian' => ['id', true, 'key-of-test', null, 'Xendit sudah terhubung dalam mode uji. Pembayaran sungguhan belum terhubung: minta developer Anda memasang kunci live Xendit sebelum mode ini dinonaktifkan.'],
    'live, Indonesian' => ['id', false, null, 'key-of-live', 'Xendit sudah terhubung untuk pembayaran sungguhan.'],
]);

it('describes itself in Features in the panel\'s language, without server variables', function () {
    config(['sunrice-admin.locale' => 'id']);
    actingAsUserWith(['commerce.settings.features']);

    $groups = $this->get('/admin/commerce/settings/features')->assertOk()->viewData('page')['props']['groups'];

    expect(collect($groups)->pluck('features')->flatten(1)->firstWhere('key', 'xendit')['description'])
        ->toBe('Pelanggan membayar dengan kartu, e-wallet, QRIS, atau virtual account di halaman pembayaran Xendit. Butuh akun Xendit.');
});

it('shows the sandbox switch on for a method never saved, as it runs', function () {
    app(StoreSettings::class)->saveSection('payments', ['methods' => []]);
    app()->forgetScopedInstances();
    actingAsUserWith(['commerce.settings.payments']);

    $values = $this->get('/admin/commerce/settings/payments/xendit')->assertOk()->viewData('page')['props']['form']['values'];

    expect($values['sandbox'])->toBeTrue()->and(app(PaymentManager::class)->get('xendit')->sandbox())->toBeTrue();
});
