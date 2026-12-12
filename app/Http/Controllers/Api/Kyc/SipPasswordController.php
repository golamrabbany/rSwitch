<?php

namespace App\Http\Controllers\Api\Kyc;

use App\Http\Controllers\Controller;
use App\Services\KycApi\KycApiException;
use App\Services\KycApi\KycProvisioningService;
use Illuminate\Http\JsonResponse;

class SipPasswordController extends Controller
{
    public function __construct(private KycProvisioningService $service) {}

    /** POST /api/kyc/sip-accounts/{number}/reset-password — the new password is in this response only. */
    public function reset(string $number): JsonResponse
    {
        try {
            return response()->json(['number' => $number, 'secret' => $this->service->resetSipPassword($number)]);
        } catch (KycApiException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
    }
}
