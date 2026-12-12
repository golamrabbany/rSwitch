<?php

namespace App\Http\Middleware;

use App\Models\KycApiClient;
use App\Services\KycApi\KycApiSettings;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate for /api/kyc/*. The caller is an API user (kyc_api_clients, managed in the admin panel):
 * its bearer token names it, the request must come from one of ITS IPs and be signed with ITS
 * secret, and each signed request is accepted once.
 *
 * Order: ready -> IP on any active API user -> token -> IP on this API user -> timestamp ->
 * signature -> replay. Token/timestamp/signature/replay failures all answer the same 401 so a
 * caller cannot tell which part was wrong; the reason is logged (never token, secret,
 * signature or body).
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

        $ip = (string) $request->ip();
        if (! KycApiClient::anyActiveAllows($ip)) {
            return $this->reject($request, 'ip_not_allowed', 403, 'Forbidden.');
        }

        $client = KycApiClient::findActiveByToken((string) $request->bearerToken());
        if ($client === null) {
            return $this->reject($request, 'bad_token');
        }

        if (! $client->allowsIp($ip)) {
            return $this->reject($request, 'ip_not_for_client', 403, 'Forbidden.', $client);
        }

        $timestamp = (string) $request->header(self::TIMESTAMP_HEADER, '');
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > (int) config('kyc_api.max_clock_skew_seconds', 300)) {
            return $this->reject($request, 'bad_timestamp', client: $client);
        }

        $signature = strtolower((string) $request->header(self::SIGNATURE_HEADER, ''));
        $expected = hash_hmac(
            'sha256',
            strtoupper($request->getMethod()) . "\n" . $request->getRequestUri() . "\n" . $timestamp . "\n" . $request->getContent(),
            (string) $client->signing_secret
        );
        if ($signature === '' || ! hash_equals($expected, $signature)) {
            return $this->reject($request, 'bad_signature', client: $client);
        }

        // Accept each signature once. add() is atomic: only the first caller stores the key.
        if (! Cache::add('kycapi:sig:' . $signature, 1, (int) config('kyc_api.replay_ttl_seconds', 600))) {
            return $this->reject($request, 'replayed', client: $client);
        }

        $client->touchUsed($ip);
        $request->attributes->set('kyc_api_client', $client);

        return $next($request);
    }

    private function reject(Request $request, string $reason, int $status = 401, string $message = 'Unauthorized.', ?KycApiClient $client = null): JsonResponse
    {
        Log::warning('kyc_api.rejected', [
            'reason' => $reason,
            'client_id' => $client?->id,
            'ip'     => $request->ip(),
            'method' => $request->getMethod(),
            'path'   => $request->path(),
        ]);

        return new JsonResponse(['message' => $message], $status);
    }
}
