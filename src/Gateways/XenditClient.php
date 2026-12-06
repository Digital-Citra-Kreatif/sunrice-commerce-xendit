<?php

declare(strict_types=1);

namespace Sunrice\CommerceXendit\Gateways;

/**
 * The calls the Xendit method makes (bound to XenditHttpClient: Xendit's
 * Invoice and Refund APIs over Laravel's HTTP client, with timeouts and
 * retries). Swap it in the container to test without the network. Calls
 * throw XenditException when Xendit can't be reached or refuses.
 */
interface XenditClient
{
    /** Whether the client can be used (kept for older bindings; the HTTP client always can). */
    public function installed(): bool;

    /**
     * POST /v2/invoices: the invoice's fields (id, external_id, status, amount, invoice_url…).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function createInvoice(array $params, string $secretKey): array;

    /**
     * GET /v2/invoices/{id}.
     *
     * @return array<string, mixed>
     */
    public function getInvoice(string $id, string $secretKey): array;

    /**
     * POST /invoices/{id}/expire!: the invoice can't be paid any more.
     *
     * @return array<string, mixed>
     */
    public function expireInvoice(string $id, string $secretKey): array;

    /**
     * POST /refunds for an invoice paid with a channel Xendit can refund (e-wallets, cards).
     *
     * @param  array{invoice_id: string, amount: int|float, currency: string, reason: string}  $params
     * @return array<string, mixed>
     */
    public function refund(array $params, string $idempotencyKey, string $secretKey): array;
}
