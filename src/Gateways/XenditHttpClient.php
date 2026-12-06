<?php

declare(strict_types=1);

namespace Sunrice\CommerceXendit\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Sunrice\CommerceXendit\XenditException;
use Throwable;

/**
 * XenditClient over Laravel's HTTP client: the secret key as basic auth,
 * connect and total timeouts, quick retries on no answer or a server
 * error (config commerce-xendit.http). Creating an invoice is not sent
 * twice blindly: after a lost answer the invoice is looked up by its
 * external id first, so a retry can't open a second invoice to pay.
 */
class XenditHttpClient implements XenditClient
{
    public function installed(): bool
    {
        return true;
    }

    public function createInvoice(array $params, string $secretKey): array
    {
        try {
            return $this->send(fn () => $this->http($secretKey, retry: false)->post('/v2/invoices', $params), 'create an invoice');
        } catch (XenditException $e) {
            if (! $e->unavailable() || ! is_string($params['external_id'] ?? null)) {
                throw $e;
            }
        }
        // No answer: Xendit may have made it all the same. Take that one, or try once more.
        $found = $this->send(fn () => $this->http($secretKey)->get('/v2/invoices', ['external_id' => $params['external_id']]), 'look up an invoice');
        $existing = array_values(array_filter($found, fn ($invoice) => is_array($invoice) && ($invoice['status'] ?? '') === 'PENDING'))[0] ?? null;

        return is_array($existing) ? $existing : $this->send(fn () => $this->http($secretKey, retry: false)->post('/v2/invoices', $params), 'create an invoice');
    }

    public function getInvoice(string $id, string $secretKey): array
    {
        return $this->send(fn () => $this->http($secretKey)->get('/v2/invoices/'.rawurlencode($id)), 'read an invoice');
    }

    public function expireInvoice(string $id, string $secretKey): array
    {
        return $this->send(fn () => $this->http($secretKey)->post('/invoices/'.rawurlencode($id).'/expire!'), 'expire an invoice');
    }

    public function refund(array $params, string $idempotencyKey, string $secretKey): array
    {
        return $this->send(fn () => $this->http($secretKey)->withHeaders(['Idempotency-key' => $idempotencyKey])->post('/refunds', $params), 'refund a payment');
    }

    /**
     * @param  callable(): Response  $call
     * @return array<mixed>
     */
    protected function send(callable $call, string $what): array
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            throw new XenditException("Xendit could not be reached to {$what}.", 0);
        }
        $json = (array) $response->json();
        if ($response->failed()) {
            $code = isset($json['error_code']) ? (string) $json['error_code'] : null;
            throw new XenditException("Xendit could not {$what}: ".(string) ($json['message'] ?? $code ?? 'HTTP '.$response->status()), $response->status(), $code);
        }

        return $json;
    }

    protected function http(string $secretKey, bool $retry = true): PendingRequest
    {
        $config = (array) config('commerce-xendit.http', []);
        $request = Http::baseUrl(rtrim((string) ($config['base_url'] ?? 'https://api.xendit.co'), '/'))
            ->withBasicAuth($secretKey, '')->acceptJson()->asJson()
            ->connectTimeout((int) ($config['connect_timeout'] ?? 5))
            ->timeout((int) ($config['timeout'] ?? 15));

        if ($retry && ($tries = (int) ($config['retries'] ?? 2)) > 0) {
            $request = $request->retry($tries + 1, (int) ($config['retry_delay_ms'] ?? 300),
                fn (Throwable $e) => $e instanceof ConnectionException || ($e instanceof RequestException && $e->response->serverError()),
                throw: false);
        }

        return $request;
    }
}
