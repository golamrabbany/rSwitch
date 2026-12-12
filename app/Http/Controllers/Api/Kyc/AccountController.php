<?php

namespace App\Http\Controllers\Api\Kyc;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Kyc\CreateKycAccountRequest;
use App\Services\KycApi\IdempotencyGuard;
use App\Services\KycApi\KycApiException;
use App\Services\KycApi\KycProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    public function __construct(
        private KycProvisioningService $service,
        private IdempotencyGuard $idempotency,
    ) {}

    /** GET /api/kyc/accounts — KYC-created SIP accounts, never with passwords. */
    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->service->listAccounts()]);
    }

    /** POST /api/kyc/accounts — called once per approved KYC registration. */
    public function store(Request $request): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key', '');
        if ($key === '' || strlen($key) > 100) {
            return response()->json(['message' => 'Idempotency-Key header is required.'], 400);
        }

        $claim = $this->idempotency->begin($key, hash('sha256', $request->getContent()));
        if ($claim->action === 'replay') {
            return response()->json($claim->body, $claim->status);
        }
        if ($claim->action === 'conflict') {
            return response()->json(['message' => $claim->message], 409);
        }

        try {
            $validated = app(CreateKycAccountRequest::class)->validated();
            // The service stores the reply under $key in the same commit as the accounts.
            $body = $this->service->provision($validated, $key);
        } catch (ValidationException $e) {
            $this->idempotency->abandon($key);
            throw $e;
        } catch (KycApiException $e) {
            $this->idempotency->abandon($key);

            return response()->json(['message' => $e->getMessage()], $e->status);
        } catch (\Throwable $e) {
            $this->idempotency->abandon($key);
            Log::error('kyc_api.create_failed', ['reference' => $request->input('reference'), 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Could not create the account. Please try again.'], 500);
        }

        return response()->json($body, 201);
    }
}
