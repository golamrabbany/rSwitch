<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A KYC registration provisioned through /api/kyc, and the rSwitch client it maps to. */
class KycApiAccount extends Model
{
    protected $fillable = ['reference', 'user_id', 'nid', 'source'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
