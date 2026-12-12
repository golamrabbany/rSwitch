<?php

namespace App\Http\Middleware;

use App\Models\KycApiClient;
use App\Services\KycApi\KycApiSettings;
use App\Services\KycApi\KycApiTokens;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate for /api/kyc/* (all routes except the login). The caller is an API user (kyc_api_clients):
 * it presents the JWT it got from /api/kyc/auth/token, and the request must come from one of that
 * API user's IPs.
 *
 * Order: ready -> IP on any active API user -> JWT valid (signature, iss, aud, time, user active,
 * token_version) -> IP on this API user. Every JWT failure answers the same 401; the reason is
 * logged (never the token).
 */
class VerifyKycApiRequest
{
    public function __construct(private KycApiSettings $settings, private KycApiTokens $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->settings->isReady()) {
            return new JsonResponse(['message' => 'KYC API is not available.'], 503);
        }

        $ip = (string) $request->ip();
        if (! KycApiClient::anyActiveAllows($ip)) {
            return $this->reject($request, 'ip_not_allowed', 403, 'Forbidden.');
        }

        $client = $this->tokens->verify((string) $request->bearerToken());
        if ($client === null) {
            return $this->reject($request, 'bad_token');
        }

        if (! $client->allowsIp($ip)) {
            return $this->reject($request, 'ip_not_for_client', 403, 'Forbidden.', $client);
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
