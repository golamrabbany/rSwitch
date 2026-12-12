<?php

namespace App\Http\Requests\Api\Kyc;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Body of POST /api/kyc/accounts (sent by KYC's BillingClient::createAccount()).
 * Numbers and NID must be JSON strings: an integer would already have lost its leading zero.
 */
class CreateKycAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the kyc.api middleware has already authenticated the caller
    }

    public function rules(): array
    {
        return [
            'reference'         => ['required', 'string', 'regex:/^kyc-[0-9]{1,12}$/'],
            'nid'               => ['required', 'string', 'regex:/^[0-9]{10,17}$/'],
            'full_name'         => ['required', 'string', 'max:150'],
            'phone'             => ['required', 'string', 'max:20'],
            'email'             => ['nullable', 'email', 'max:255'],
            'present_address'   => ['nullable', 'string', 'max:255'],
            'permanent_address' => ['nullable', 'string', 'max:255'],
            'registration_type' => ['nullable', 'string', 'max:30'],
            'company_name'      => ['nullable', 'string', 'max:150'],
            'account_limit'     => ['nullable', 'integer'], // accepted, ignored: rSwitch's own cap applies
            'numbers'           => ['required', 'array', 'min:1', 'max:20'],
            'numbers.*'         => ['required', 'string', 'distinct', 'regex:/^[0-9]{6,20}$/'],
            'source'            => ['nullable', 'string', 'max:150'],
        ];
    }
}
