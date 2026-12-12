<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An "API user" of /api/kyc: one caller (e.g. the KYC portal) with its own token, signing secret
 * and allowed IPs. Managed by super admins; secrets are issued by KycApiClientIssuer.
 */
class KycApiClient extends Model
{
    protected $fillable = [
        'name', 'token_sha256', 'signing_secret', 'allowed_ips', 'is_active',
        'last_used_at', 'last_used_ip', 'created_by',
    ];

    protected $hidden = ['signing_secret', 'token_sha256'];

    protected function casts(): array
    {
        return [
            'signing_secret' => 'encrypted',
            'allowed_ips'    => 'array',
            'is_active'      => 'boolean',
            'last_used_at'   => 'datetime',
        ];
    }

    /** The active API user holding this bearer token, if any. One indexed lookup by hash. */
    public static function findActiveByToken(string $token): ?self
    {
        if ($token === '') {
            return null;
        }

        return static::where('token_sha256', hash('sha256', $token))->where('is_active', true)->first();
    }

    public function allowsIp(string $ip): bool
    {
        return $ip !== '' && in_array($ip, (array) $this->allowed_ips, true);
    }

    /** Is this IP on any active API user's list? Cheap first rejection before the token is looked at. */
    public static function anyActiveAllows(string $ip): bool
    {
        if ($ip === '') {
            return false;
        }

        return static::where('is_active', true)->get(['id', 'allowed_ips'])
            ->contains(fn (self $c) => $c->allowsIp($ip));
    }

    /** Record use, at most once a minute so a burst of calls is not a write per request. */
    public function touchUsed(string $ip): void
    {
        if ($this->last_used_at !== null && $this->last_used_at->gt(now()->subSeconds(60))) {
            return;
        }

        $this->forceFill(['last_used_at' => now(), 'last_used_ip' => $ip])->saveQuietly();
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(KycApiAccount::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
