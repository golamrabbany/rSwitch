<?php

namespace App\Http\Controllers\Api\Kyc;

use App\Http\Controllers\Controller;
use App\Services\KycApi\KycApiSettings;
use App\Services\KycApi\NumberAllocator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Number availability for the KYC portal. Read-only. */
class NumberController extends Controller
{
    public function __construct(private NumberAllocator $numbers, private KycApiSettings $settings) {}

    /** GET /api/kyc/numbers/{number} */
    public function show(string $number): JsonResponse
    {
        return response()->json(['number' => $number, 'free' => $this->numbers->isFree($number)]);
    }

    /** GET /api/kyc/numbers/next?from= */
    public function next(Request $request): JsonResponse
    {
        $from = $request->validate(['from' => ['required', 'string', 'regex:/^[0-9]{6,20}$/']])['from'];

        $number = $this->numbers->nextFree($from, $this->settings->parent()?->sip_ranges);

        return $number === null
            ? response()->json(['message' => "No free number found after {$from}."], 404)
            : response()->json(['number' => $number]);
    }
}
