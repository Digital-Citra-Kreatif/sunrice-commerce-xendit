<?php

declare(strict_types=1);

namespace Sunrice\CommerceXendit;

use Illuminate\Support\Facades\Event;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Sunrice\Commerce\Facades\Commerce;
use Sunrice\Commerce\Features\Feature;
use Sunrice\Commerce\Payments\Events\PaymentRecorded;
use Sunrice\CommerceXendit\Gateways\XenditClient;
use Sunrice\CommerceXendit\Gateways\XenditHttpClient;

/**
 * The `xendit` module (Payments; needs `payments`, off by default), the
 * Xendit method, key `xendit`, so its webhook is commerce's
 * /commerce/webhooks/xendit, and its health check. Keys come from
 * config/commerce-xendit.php (.env).
 */
class XenditServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package->name('commerce-xendit')
            ->hasConfigFile();
    }

    public function packageRegistered(): void
    {
        $this->app->bindIf(XenditClient::class, XenditHttpClient::class);
        $this->app->singleton(Outage::class, fn () => new Outage('xendit'));
    }

    public function packageBooted(): void
    {
        // The settings form's status line and refund messages in the panel's language (Indonesian ships).
        $this->loadJsonTranslationsFrom(__DIR__.'/../resources/lang');
        Commerce::registerFeature(new Feature('xendit', 'payments', 'Xendit', 'Virtual accounts, e-wallets, QRIS and cards on a Xendit invoice. Needs XENDIT_SECRET_KEY and XENDIT_CALLBACK_TOKEN.', ['payments'], ['shop', 'quote'], default: false));
        Commerce::registerPaymentMethod(Xendit::class);
        Commerce::registerHealthCheck(XenditHealthCheck::class);
        Event::listen(PaymentRecorded::class, ExpireInvoice::class);
    }
}
