<?php

namespace App\Http\Middleware;

use App\Services\KycApi\KycApiSettings;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate for /api/kyc/*. Only the KYC portal's server, holding both the token and the signing
 * secret, gets through, and each signed request is accepted once.
 *
 * Order: ready -> IP -> token -> timestamp -> signature -> replay. Every failure after the IP
 * check answers the same 401 so a caller cannot tell which part was wrong; the reason is logged
 * (never the token, secret, signature or body).
 */
class VerifyKycApiRequest
{
    public const TIMESTAMP_HEADER = 'X-KYC-Timestamp';
    public const SIGNATURE_HEADER = 'X-KYC-Signature';

    public function __construct(private KycApiSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->settings->isReady()) {
            return new JsonResponse(['message' => 'KYC API is not available.'], 503);
        }

        if (! in_array($request->ip(), $this->settings->allowedIps(), true)) {
            return $this->reject($request, 'ip_not_allowed', 403, 'Forbidden.');
        }

        $token = (string) $request->bearerToken();
        if ($token === '' || ! hash_equals((string) $this->settings->tokenSha256(), hash('sha256', $token))) {
            return $this->reject($request, 'bad_token');
        }

        $timestamp = (string) $request->header(self::TIMESTAMP_HEADER, '');
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > (int) config('kyc_api.max_clock_skew_seconds', 300)) {
            return $this->reject($request, 'bad_timestamp');
        }

        $signature = strtolower((string) $request->header(self::SIGNATURE_HEADER, ''));
        $expected = hash_hmac(
            'sha256',
            strtoupper($request->getMethod()) . "\n" . $request->getRequestUri() . "\n" . $timestamp . "\n" . $request->getContent(),
            (string) $this->settings->signingSecret()
        );
        if ($signature === '' || ! hash_equals($expected, $signature)) {
            return $this->reject($request, 'bad_signature');
        }

        // Accept each signature once. add() is atomic: only the first caller stores the key.
        if (! Cache::add('kycapi:sig:' . $signature, 1, (int) config('kyc_api.replay_ttl_seconds', 600))) {
            return $this->reject($request, 'replayed');
        }

        return $next($request);
    }

    private function reject(Request $request, string $reason, int $status = 401, string $message = 'Unauthorized.'): JsonResponse
    {
        Log::warning('kyc_api.rejected', [
            'reason' => $reason,
            'ip'     => $request->ip(),
            'method' => $request->getMethod(),
            'path'   => $request->path(),
        ]);

        return new JsonResponse(['message' => $message], $status);
    }
}
