<?php

declare(strict_types=1);

namespace Sunrice\CommerceXendit;

use Sunrice\Commerce\Health\HealthCheck;
use Sunrice\Commerce\Health\HealthResult;
use Sunrice\Commerce\Payments\PaymentManager;
use Sunrice\Commerce\Settings\StoreSettings;

/**
 * Xendit on the dashboard's health card and in commerce:doctor:
 * "Not configured" while the keys are missing (fine while the method is
 * off), a warning when it's switched on without them, in test mode on a
 * production app, or down after repeated failures.
 */
class XenditHealthCheck implements HealthCheck
{
    public function key(): string
    {
        return 'xendit';
    }

    public function label(): string
    {
        return 'Xendit payments';
    }

    public function run(): HealthResult
    {
        $method = app(PaymentManager::class)->get(Xendit::key());
        $on = commerce_feature('xendit') && (bool) app(StoreSettings::class)->get('payments.methods.xendit.active', false);
        if (! $method instanceof Xendit || ! $method->configured()) {
            return $on
                ? HealthResult::warning('Not configured: Xendit is switched on without its secret key and callback token, so checkout doesn\'t offer it.', 'Add XENDIT_SANDBOX_SECRET_KEY and XENDIT_SANDBOX_CALLBACK_TOKEN (test) or XENDIT_SECRET_KEY and XENDIT_CALLBACK_TOKEN (live) to .env, then run php artisan config:cache.')
                : HealthResult::ok('Not configured.');
        }
        if (! $on) {
            return HealthResult::ok('Configured, switched off.');
        }
        if (($until = app(Outage::class)->until()) !== null) {
            return HealthResult::warning('Xendit failed several times in a row: checkout offers the other payment methods until '.commerce_date($until, 'H:i').'.', 'Check status.xendit.co and the log; it comes back by itself.');
        }
        if ($method->sandbox() && app()->isProduction()) {
            return HealthResult::warning('Xendit is in test mode: customers can\'t really pay.', 'Switch off Sandbox in Settings → Store → Payments → Xendit once XENDIT_SECRET_KEY and XENDIT_CALLBACK_TOKEN are set.');
        }

        return HealthResult::ok($method->sandbox() ? 'Test mode.' : 'Live.');
    }
}
