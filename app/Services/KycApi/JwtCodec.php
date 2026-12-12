<?php

namespace App\Services\KycApi;

/**
 * Minimal JWT (RFC 7519) for one algorithm only: HS256. The header is checked, never trusted:
 * anything but exactly {"alg":"HS256"} is rejected, so "alg: none" and algorithm swaps cannot work.
 * Claims (exp, aud, ...) are checked by the caller.
 */
final class JwtCodec
{
    public static function encode(array $claims, string $key): string
    {
        $head = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR))
            . '.' . self::b64(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $head . '.' . self::b64(hash_hmac('sha256', $head, $key, true));
    }

    /** The claims, or null for anything malformed, not HS256, or not signed with $key. */
    public static function decode(string $jwt, string $key): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3 || $parts[2] === '') {
            return null;
        }
        [$h, $p, $s] = $parts;

        $header = json_decode((string) self::unb64($h), true);
        if (! is_array($header) || ($header['alg'] ?? null) !== 'HS256') {
            return null;
        }

        $signature = self::unb64($s);
        if ($signature === null || ! hash_equals(hash_hmac('sha256', $h . '.' . $p, $key, true), $signature)) {
            return null;
        }

        $claims = json_decode((string) self::unb64($p), true);

        return is_array($claims) && ! array_is_list($claims) ? $claims : null;
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function unb64(string $text): ?string
    {
        if ($text === '' || preg_match('/[^A-Za-z0-9_-]/', $text)) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }
}
