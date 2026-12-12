<?php

namespace App\Services\KycApi;

use App\Models\KycApiClient;
use Illuminate\Support\Str;

/**
 * Issues API-user credentials. The plain token and secret exist only in the return value: the
 * caller shows them once and drops them. The token is stored as its SHA-256, the secret encrypted.
 */
class KycApiClientIssuer
{
    /** @return array{0: KycApiClient, 1: string, 2: string} [client, token, secret] */
    public function create(string $name, array $ips, ?int $createdBy): array
    {
        $token = self::newToken();
        $secret = self::newSecret();

        $client = KycApiClient::create([
            'name'           => $name,
            'token_sha256'   => hash('sha256', $token),
            'signing_secret' => $secret,
            'allowed_ips'    => array_values($ips),
            'is_active'      => true,
            'created_by'     => $createdBy,
        ]);

        return [$client, $token, $secret];
    }

    public function rotateToken(KycApiClient $client): string
    {
        $token = self::newToken();
        $client->forceFill(['token_sha256' => hash('sha256', $token)])->save();

        return $token;
    }

    public function rotateSecret(KycApiClient $client): string
    {
        $secret = self::newSecret();
        $client->forceFill(['signing_secret' => $secret])->save();

        return $secret;
    }

    /** The lines the KYC portal puts in its .env (only the ones given). */
    public static function envBlock(?string $token, ?string $secret): string
    {
        $lines = ['BILLING_API_URL=' . rtrim((string) config('app.url'), '/') . '/api'];
        if ($token !== null) {
            $lines[] = 'BILLING_API_TOKEN=' . $token;
        }
        if ($secret !== null) {
            $lines[] = 'BILLING_API_SIGNING_SECRET=' . $secret;
        }

        return implode("\n", $lines);
    }

    private static function newToken(): string
    {
        return Str::random(48);
    }

    private static function newSecret(): string
    {
        return bin2hex(random_bytes(32));
    }
}
