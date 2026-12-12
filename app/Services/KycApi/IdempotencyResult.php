<?php

namespace App\Services\KycApi;

final class IdempotencyResult
{
    private function __construct(
        public readonly string $action, // 'proceed' | 'replay' | 'conflict'
        public readonly ?int $status = null,
        public readonly ?array $body = null,
        public readonly ?string $message = null,
    ) {}

    public static function proceed(): self
    {
        return new self('proceed');
    }

    public static function replay(int $status, array $body): self
    {
        return new self('replay', $status, $body);
    }

    public static function conflict(string $message): self
    {
        return new self('conflict', 409, null, $message);
    }
}
