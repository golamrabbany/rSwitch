<?php

namespace Tests\Feature\KycApi;

use App\Services\KycApi\JwtCodec;
use Tests\TestCase;

class JwtCodecTest extends TestCase
{
    private const KEY = 'k3y-for-tests-0123456789abcdef';

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public function test_round_trip(): void
    {
        $jwt = JwtCodec::encode(['sub' => 7, 'aud' => 'kyc-api'], self::KEY);

        $this->assertSame(2, substr_count($jwt, '.'));
        $this->assertSame(['alg' => 'HS256', 'typ' => 'JWT'], json_decode(base64_decode(strtr(explode('.', $jwt)[0], '-_', '+/')), true));
        $this->assertSame(['sub' => 7, 'aud' => 'kyc-api'], JwtCodec::decode($jwt, self::KEY));
    }

    public function test_tampered_payload_rejected(): void
    {
        [$h, , $s] = explode('.', JwtCodec::encode(['sub' => 7], self::KEY));
        $this->assertNull(JwtCodec::decode($h . '.' . self::b64('{"sub":8}') . '.' . $s, self::KEY));
    }

    public function test_wrong_key_rejected(): void
    {
        $this->assertNull(JwtCodec::decode(JwtCodec::encode(['sub' => 7], self::KEY), 'other-key'));
    }

    public function test_alg_none_rejected(): void
    {
        $jwt = self::b64('{"alg":"none","typ":"JWT"}') . '.' . self::b64('{"sub":7}') . '.';
        $this->assertNull(JwtCodec::decode($jwt, self::KEY));
    }

    public function test_alg_hs512_rejected(): void
    {
        $head = self::b64('{"alg":"HS512","typ":"JWT"}') . '.' . self::b64('{"sub":7}');
        $jwt = $head . '.' . self::b64(hash_hmac('sha512', $head, self::KEY, true));
        $this->assertNull(JwtCodec::decode($jwt, self::KEY));
    }

    public function test_hs256_with_wrong_header_typ_still_needs_exact_alg(): void
    {
        $head = self::b64('{"alg":"hs256","typ":"JWT"}') . '.' . self::b64('{"sub":7}');
        $jwt = $head . '.' . self::b64(hash_hmac('sha256', $head, self::KEY, true));
        $this->assertNull(JwtCodec::decode($jwt, self::KEY));
    }

    public function test_malformed_rejected(): void
    {
        foreach (['', 'a.b', 'a.b.c.d', '!!!.@@@.###', self::b64('x') . '.' . self::b64('y') . '.' . self::b64('z'), self::b64('{"alg":"HS256"}') . '.' . self::b64('not json') . '.x'] as $bad) {
            $this->assertNull(JwtCodec::decode($bad, self::KEY), $bad);
        }
    }

    public function test_payload_must_be_an_object(): void
    {
        $head = self::b64('{"alg":"HS256","typ":"JWT"}') . '.' . self::b64('"just a string"');
        $jwt = $head . '.' . self::b64(hash_hmac('sha256', $head, self::KEY, true));
        $this->assertNull(JwtCodec::decode($jwt, self::KEY));
    }
}
