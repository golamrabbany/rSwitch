<?php

namespace App\Services\KycApi;

use RuntimeException;

/** A refusal the KYC portal should show to its admin. The message is safe to display. */
class KycApiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }
}
