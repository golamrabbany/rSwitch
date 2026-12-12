<?php

namespace App\Services\KycApi;

use App\Models\KycApiClient;

/**
 * Access tokens for API users: HS256 JWTs valid 15 minutes, signed with a key derived from APP_KEY.
 * A token names its API user (sub) and that user's token_version (ver): a password change or
 * disable bumps the version, so older tokens stop working at once.
 */
class KycApiTokens
{
    public const TTL_SECONDS = 900;
    public const AUDIENCE = 'kyc-api';
    private const LEEWAY_SECONDS = 30;

    /** @return array{access_token: string, token_type: string, expires_in: int} */
    public function issue(KycApiClient $client): array
    {
        $now = now()->getTimestamp();

        return [
            'access_token' => JwtCodec::encode([
                'iss' => self::issuer(),
                'aud' => self::AUDIENCE,
                'sub' => $client->id,
                'ver' => (int) $client->token_version,
                'iat' => $now,
                'exp' => $now + self::TTL_SECONDS,
                'jti' => bin2hex(random_bytes(16)),
            ], self::key()),
            'token_type'   => 'Bearer',
            'expires_in'   => self::TTL_SECONDS,
        ];
    }

    /** The active API user this token belongs to, or null if the token is not acceptable now. */
    public function verify(string $jwt): ?KycApiClient
    {
        $c = $jwt === '' ? null : JwtCodec::decode($jwt, self::key());
        if ($c === null) {
            return null;
        }

        $now = now()->getTimestamp();
        foreach (['sub', 'ver', 'iat', 'exp'] as $k) {
            if (! is_int($c[$k] ?? null)) {
                return null;
            }
        }
        if (($c['iss'] ?? null) !== self::issuer() || ($c['aud'] ?? null) !== self::AUDIENCE
            || $c['exp'] < $now - self::LEEWAY_SECONDS || $c['iat'] > $now + self::LEEWAY_SECONDS) {
            return null;
        }

        $client = KycApiClient::whereKey($c['sub'])->where('is_active', true)->first();

        return $client !== null && (int) $client->token_version === $c['ver'] ? $client : null;
    }

    /** 32-byte key derived from APP_KEY, so no separate secret has to be kept. */
    public static function key(): string
    {
        $appKey = (string) config('app.key');
        if (str_starts_with($appKey, 'base64:')) {
            $appKey = base64_decode(substr($appKey, 7), true) ?: $appKey;
        }

        return hash_hmac('sha256', 'kyc-api-jwt-v1', $appKey, true);
    }

    private static function issuer(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
