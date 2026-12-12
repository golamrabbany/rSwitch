<?php

use App\Http\Controllers\Api\Kyc;
use App\Http\Controllers\Api\V1;
use Illuminate\Support\Facades\Route;

// Public: issue API token
Route::post('v1/auth/token', [V1\AuthController::class, 'token'])->middleware('throttle:5,1');

// Authenticated API routes
Route::prefix('v1')->middleware(['auth:sanctum', 'throttle:api'])->group(function () {

    // Auth
    Route::get('auth/me', [V1\AuthController::class, 'me']);
    Route::post('auth/revoke', [V1\AuthController::class, 'revoke']);

    // SIP Accounts
    Route::apiResource('sip-accounts', V1\SipAccountController::class);

    // DIDs (read-only for non-admin)
    Route::get('dids', [V1\DidController::class, 'index']);
    Route::get('dids/{did}', [V1\DidController::class, 'show']);

    // CDR
    Route::get('cdr', [V1\CdrController::class, 'index']);
    Route::get('cdr/{uuid}', [V1\CdrController::class, 'show']);

    // Balance
    Route::get('balance', [V1\BalanceController::class, 'show']);
    Route::post('balance/topup', [V1\BalanceController::class, 'topup']);

    // Rate lookup
    Route::get('rates/lookup', [V1\RateLookupController::class, 'lookup']);
});

// KYC portal provisioning API: API users log in for a JWT; every call must come from their IPs (see VerifyKycApiRequest).
// KYC portal login: username + password -> 15-minute JWT (checks its own readiness and IPs).
Route::post('kyc/auth/token', [Kyc\AuthTokenController::class, 'store'])->middleware('throttle:kyc-api-login');

Route::prefix('kyc')->middleware(['kyc.api', 'throttle:kyc-api'])->group(function () {
    Route::get('accounts', [Kyc\AccountController::class, 'index']);
    Route::post('accounts', [Kyc\AccountController::class, 'store']);
    Route::post('sip-accounts/{number}/reset-password', [Kyc\SipPasswordController::class, 'reset'])->where('number', '[0-9]{6,20}');
    Route::get('numbers/next', [Kyc\NumberController::class, 'next']);
    Route::get('numbers/available', [Kyc\NumberController::class, 'available']);
    Route::get('numbers/ranges', [Kyc\NumberController::class, 'ranges']);
    Route::post('numbers/check', [Kyc\NumberController::class, 'check']);
    Route::get('numbers/{number}', [Kyc\NumberController::class, 'show'])->where('number', '[0-9]{6,20}');
});
