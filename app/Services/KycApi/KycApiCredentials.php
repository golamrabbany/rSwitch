<?php

namespace App\Services\KycApi;

use Illuminate\Support\Str;

/** Password generation and the .env lines handed to the calling server. */
class KycApiCredentials
{
    public const MIN_PASSWORD = 12;

    /** bcrypt only reads the first 72 bytes. */
    public const MAX_PASSWORD_BYTES = 72;

    public static function generatePassword(): string
    {
        return Str::password(24, symbols: false);
    }

    /** The lines the KYC portal puts in its .env (password only when it was just set). */
    public static function envBlock(string $username, ?string $password): string
    {
        $lines = [
            'BILLING_API_URL=' . rtrim((string) config('app.url'), '/') . '/api',
            'BILLING_API_USERNAME=' . $username,
        ];
        if ($password !== null) {
            $lines[] = 'BILLING_API_PASSWORD=' . $password;
        }

        return implode("\n", $lines);
    }
}
