<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/** Stored first response of a POST /api/kyc/accounts. See IdempotencyGuard. */
class KycApiIdempotency extends Model
{
    use MassPrunable;

    protected $table = 'kyc_api_idempotency';
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';
    public const UPDATED_AT = null;

    protected $fillable = ['key', 'request_hash', 'status_code', 'response', 'created_at', 'completed_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    /** Rows past the replay window (they hold encrypted passwords: keep them no longer than needed). */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subHours((int) config('kyc_api.idempotency_ttl_hours', 24)));
    }
}
