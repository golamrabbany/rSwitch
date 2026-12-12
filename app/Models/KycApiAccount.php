<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A KYC registration provisioned through /api/kyc, and the rSwitch client it maps to. */
class KycApiAccount extends Model
{
    protected $fillable = ['reference', 'user_id', 'kyc_api_client_id', 'nid', 'source'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The API user whose call created this account (null for rows from before API users). */
    public function client(): BelongsTo
    {
        return $this->belongsTo(KycApiClient::class, 'kyc_api_client_id');
    }
}
