<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * The admin Users / Client Accounts list filters. Shared by the list itself and
 * by "Move to Reseller → all matching the filter", so the move acts on exactly
 * the rows the admin is looking at.
 */
class UserListFilters
{
    public const KEYS = ['role', 'status', 'parent_id', 'search', 'billing_type', 'rate_group_id', 'kyc_status'];

    public static function apply(Builder $query, array $f): Builder
    {
        if (!empty($f['role'])) {
            $query->where('role', $f['role']);
        }
        if (!empty($f['status'])) {
            $query->where('status', $f['status']);
        }
        if (!empty($f['parent_id'])) {
            $query->where('parent_id', $f['parent_id']);
        }
        if (!empty($f['search'])) {
            $search = $f['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('company_name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%");
            });
        }
        if (!empty($f['billing_type'])) {
            $query->where('billing_type', $f['billing_type']);
        }
        if (!empty($f['rate_group_id'])) {
            $query->where('rate_group_id', $f['rate_group_id']);
        }
        if (!empty($f['kyc_status'])) {
            $query->where('kyc_status', $f['kyc_status']);
        }

        return $query;
    }
}
