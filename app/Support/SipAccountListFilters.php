<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The admin SIP Accounts list scope + filters. Shared by the list and by
 * "Bulk Edit → all matching the filter", so a bulk edit touches exactly the
 * rows the admin is looking at.
 */
class SipAccountListFilters
{
    public const KEYS = ['reseller_id', 'client_id', 'status', 'search'];

    public static function apply(Builder $query, array $f, User $actor): Builder
    {
        if (!$actor->isSuperAdmin()) {
            $query->whereIn('user_id', $actor->descendantIds());
        }

        if (!empty($f['reseller_id'])) {
            $resellerId = (int) $f['reseller_id'];
            if (!$actor->isSuperAdmin() && !in_array($resellerId, $actor->managedResellerIds())) {
                abort(403);
            }
            $clientIds = User::where('parent_id', $resellerId)->pluck('id')->toArray();
            $query->whereIn('user_id', array_merge([$resellerId], $clientIds));
        }

        if (!empty($f['client_id'])) {
            $query->where('user_id', $f['client_id']);
        }

        if (!empty($f['status'])) {
            $query->where('status', $f['status']);
        }

        if (!empty($f['search'])) {
            $search = $f['search'];
            $query->where(function ($q) use ($search) {
                $q->where('username', 'like', "{$search}%")
                  ->orWhere('caller_id_number', 'like', "{$search}%")
                  ->orWhereIn('user_id', User::where('name', 'like', "%{$search}%")->pluck('id'));
            });
        }

        return $query;
    }
}
