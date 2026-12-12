<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Hash;

/**
 * An "API user" of /api/kyc: one calling server (e.g. the KYC portal) with a username, a password and
 * its allowed IPs. It logs in at /api/kyc/auth/token for a JWT (KycApiTokens). Not a rSwitch user:
 * it can never log in to any rSwitch page. Managed by super admins.
 */
class KycApiClient extends Model
{
    protected $fillable = [
        'name', 'username', 'password', 'allowed_ips', 'is_active',
        'last_used_at', 'last_used_ip', 'created_by',
    ];

    protected $hidden = ['password'];

    /** Same as the column defaults, so a just-created model already has them. */
    protected $attributes = ['token_version' => 1, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'password'       => 'hashed',
            'token_version'  => 'integer',
            'allowed_ips'    => 'array',
            'is_active'      => 'boolean',
            'last_used_at'   => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Store IPs in canonical form (IPv6 compressed, lower case) so they compare equal to request()->ip().
        static::saving(function (self $client) {
            $client->allowed_ips = array_values(array_unique(array_map(
                fn ($ip) => self::normalizeIp((string) $ip) ?? (string) $ip,
                (array) $client->allowed_ips
            )));
        });
    }

    /** Canonical text form of an IP ("2001:DB8:0::1" -> "2001:db8::1"), or null if it is not an IP. */
    public static function normalizeIp(string $ip): ?string
    {
        $bin = filter_var($ip, FILTER_VALIDATE_IP) !== false ? @inet_pton($ip) : false;

        return $bin === false ? null : inet_ntop($bin);
    }

    public static function findActiveByUsername(string $username): ?self
    {
        if ($username === '') {
            return null;
        }

        return static::where('username', strtolower($username))->where('is_active', true)->first();
    }

    /** False when no password has been set yet: such a user cannot log in. */
    public function checkPassword(string $password): bool
    {
        $hash = $this->getAttributes()['password'] ?? null;

        return is_string($hash) && $hash !== '' && Hash::check($password, $hash);
    }

    /** Invalidate every JWT issued so far (their "ver" claim no longer matches). */
    public function revokeTokens(): void
    {
        $this->increment('token_version');
    }

    public function allowsIp(string $ip): bool
    {
        $ip = self::normalizeIp($ip);

        return $ip !== null && in_array($ip, (array) $this->allowed_ips, true);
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
