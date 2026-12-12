<?php

namespace App\Http\Controllers\Api\Kyc;

use App\Http\Controllers\Controller;
use App\Models\KycApiClient;
use App\Services\KycApi\KycApiSettings;
use App\Services\KycApi\KycApiTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/kyc/auth/token — an API user exchanges username + password for a 15-minute JWT.
 * Order: ready -> IP on any active API user -> credentials -> IP on this API user. Every credential
 * failure gives the same 401 so usernames cannot be probed. The password is never logged.
 */
class AuthTokenController extends Controller
{
    public function __construct(private KycApiSettings $settings, private KycApiTokens $tokens) {}

    public function store(Request $request): JsonResponse
    {
        if (! $this->settings->isReady()) {
            return new JsonResponse(['message' => 'KYC API is not available.'], 503);
        }

        $ip = (string) $request->ip();
        if (! KycApiClient::anyActiveAllows($ip)) {
            return $this->reject($request, 'ip_not_allowed', 403, 'Forbidden.');
        }

        $username = $request->input('username');
        $password = $request->input('password');
        if (! is_string($username) || ! is_string($password) || $username === '' || $password === '') {
            return $this->reject($request, 'missing_credentials');
        }

        $client = KycApiClient::findActiveByUsername($username);
        if ($client === null || ! $client->checkPassword($password)) {
            return $this->reject($request, 'bad_credentials');
        }

        if (! $client->allowsIp($ip)) {
            return $this->reject($request, 'ip_not_for_client', 403, 'Forbidden.');
        }

        $client->touchUsed($ip);

        return new JsonResponse($this->tokens->issue($client));
    }

    private function reject(Request $request, string $reason, int $status = 401, string $message = 'Unauthorized.'): JsonResponse
    {
        $username = $request->input('username');
        Log::warning('kyc_api.login_rejected', [
            'reason'   => $reason,
            'ip'       => $request->ip(),
            'username' => is_string($username) ? mb_substr($username, 0, 50) : null,
        ]);

        return new JsonResponse(['message' => $message], $status);
    }
}
