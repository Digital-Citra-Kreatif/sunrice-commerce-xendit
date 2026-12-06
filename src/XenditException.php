<?php

declare(strict_types=1);

namespace Sunrice\CommerceXendit;

use RuntimeException;

/**
 * Xendit couldn't be reached or refused a call. The code is the HTTP
 * status (0: no answer), the error code Xendit's (`INVOICE_NOT_FOUND_ERROR`…);
 * the message never holds the secret key.
 */
class XenditException extends RuntimeException
{
    public function __construct(string $message, int $code = 0, public readonly ?string $errorCode = null)
    {
        parent::__construct($message, $code);
    }

    /** Xendit didn't answer, or answered with a server error: worth trying again later. */
    public function unavailable(): bool
    {
        return $this->getCode() === 0 || $this->getCode() >= 500;
    }
}
