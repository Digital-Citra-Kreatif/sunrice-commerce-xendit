<?php

declare(strict_types=1);

namespace Sunrice\CommerceXendit;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Sunrice\Commerce\Payments\Events\PaymentRecorded;
use Sunrice\Commerce\Payments\PaymentManager;

/**
 * When Commerce closes a Xendit payment (the customer chose another
 * method on the pay page, the order was cancelled or expired), its
 * invoice is expired at Xendit too, so the old invoice can't take money
 * the order no longer expects. Queued, retried while Xendit is down.
 */
class ExpireInvoice implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 4;

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    /** Only this gateway's closed payments become jobs. */
    public function shouldQueue(PaymentRecorded $event): bool
    {
        return $event->payment->method === Xendit::key() && in_array($event->result->status, ['cancelled', 'expired'], true);
    }

    public function handle(PaymentRecorded $event): void
    {
        $payment = $event->payment->fresh() ?? $event->payment;
        if ($payment->method !== Xendit::key() || ! in_array($event->result->status, ['cancelled', 'expired'], true)
            || ! in_array($payment->status, ['cancelled', 'expired'], true) || ! isset($payment->meta['invoice_id'])) {
            return;
        }
        $method = app(PaymentManager::class)->get(Xendit::key());
        if ($method instanceof Xendit) {
            $method->cancel($payment);
        }
    }
}
