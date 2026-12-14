<?php

namespace App\Services;

use App\Models\RateGroup;
use App\Models\User;
use App\Support\UserListFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Move clients to another reseller (or to Direct), optionally changing their
 * rate group, without disturbing billing or calls.
 *
 * Why it is safe for calls in progress: the engine writes reseller_id onto the
 * CDR when the call is set up and rating reads it from the CDR, so a call that
 * started before the move is billed to the old reseller to the end. Only calls
 * set up after the move see the new parent.
 *
 * What CAN break new calls is the engine's admission gate
 * (python-services/call_control/outbound_handler.py, "4b"): a reseller parent
 * without a rate group, without a rate for the dialled prefix, or prepaid with
 * balance + credit_limit <= 0 rejects the call. check() mirrors those rules so
 * the admin sees them before anything moves.
 */
class ClientMoveService
{
    private const CHUNK = 500;

    /**
     * Resolve the selection into a query of movable clients, scoped to what the
     * acting admin may see.
     *
     * @param array{mode:string, user_ids?:array, filters?:array} $selection
     */
    public function selectionQuery(User $actor, array $selection): Builder
    {
        $q = User::query()->where('role', 'client');
        if (!$actor->isSuperAdmin()) {
            $q->visibleTo($actor);
        }

        if (($selection['mode'] ?? '') === 'filter') {
            $filters = array_intersect_key($selection['filters'] ?? [], array_flip(UserListFilters::KEYS));
            unset($filters['role']);
            UserListFilters::apply($q, $filters);
        } else {
            $ids = array_values(array_filter(array_map('intval', (array) ($selection['user_ids'] ?? []))));
            $q->whereIn('id', $ids ?: [0]);
        }

        return $q;
    }

    /**
     * Resolve the destination: a reseller in scope, or "direct" (super admin only).
     */
    public function resolveTarget(User $actor, string|int|null $target): User
    {
        if ($target === 'direct') {
            if (!$actor->isSuperAdmin()) {
                throw ValidationException::withMessages(['target' => 'Only a super admin can make clients Direct.']);
            }

            return $actor;
        }

        $reseller = User::where('role', 'reseller')->find((int) $target);
        if (!$reseller) {
            throw ValidationException::withMessages(['target' => 'Choose a reseller.']);
        }
        if (!$actor->isSuperAdmin() && !in_array($reseller->id, $actor->managedResellerIds(), true)) {
            throw ValidationException::withMessages(['target' => 'That reseller is outside your scope.']);
        }

        return $reseller;
    }

    /**
     * Rate groups a client may be given under $target: admin rate groups, plus
     * the target reseller's own rate groups.
     */
    public function allowedRateGroupIds(User $target): array
    {
        return RateGroup::where('type', 'admin')
            ->when($target->isReseller(), fn ($q) => $q->orWhere('created_by', $target->id))
            ->pluck('id')->all();
    }

    /**
     * Everything the admin must see before confirming. Blockers stop the move;
     * warnings need an explicit confirm.
     */
    public function check(User $actor, array $selection, User $target, ?int $newRateGroupId): array
    {
        $base = $this->selectionQuery($actor, $selection);
        $total = (clone $base)->count();
        $movable = $this->notUnder(clone $base, $target);
        $count = (clone $movable)->count();

        $blockers = [];
        $warnings = [];
        $info = [];

        if ($total === 0) {
            $blockers[] = 'No clients selected.';
        } elseif ($count === 0) {
            $blockers[] = 'All selected clients are already under ' . $this->targetLabel($target) . '.';
        }

        if ($newRateGroupId !== null && !in_array($newRateGroupId, $this->allowedRateGroupIds($target), true)) {
            $blockers[] = 'That rate group cannot be used under ' . $this->targetLabel($target) . '.';
        }

        if ($target->isReseller()) {
            if (!$target->rate_group_id) {
                $blockers[] = "{$target->name} has no rate group — the switch would reject every call of the moved clients.";
            }
            if ($target->status !== 'active') {
                $warnings[] = "{$target->name} is {$target->status}.";
            }
            if ($target->billing_type === 'prepaid'
                && (float) $target->balance + (float) $target->credit_limit <= 0) {
                $warnings[] = "{$target->name} has no balance (" . format_currency($target->balance)
                    . ') — calls of the moved clients will be rejected until the reseller is topped up.';
            }
        }

        if ($count > 0) {
            // Client rate group after the move.
            $clientGroupIds = $newRateGroupId !== null
                ? [$newRateGroupId]
                : (clone $movable)->whereNotNull('rate_group_id')->distinct()->pluck('rate_group_id')->all();

            if ($newRateGroupId === null) {
                $noRate = (clone $movable)->whereNull('rate_group_id')->count();
                if ($noRate > 0) {
                    $warnings[] = "{$noRate} client(s) have no rate group — their calls are rejected today and will stay rejected.";
                }
            }

            // Every prefix a client can be billed for must also be billable to the reseller,
            // or the engine rejects the call (RESELLER_NO_RATE).
            if ($target->isReseller() && $target->rate_group_id) {
                foreach ($this->uncoveredPrefixes($clientGroupIds, (int) $target->rate_group_id) as $gap) {
                    $sample = implode(', ', $gap['sample']);
                    $warnings[] = "Rate group \"{$gap['name']}\": {$gap['count']} prefix(es) have no rate in {$target->name}'s rate group"
                        . " — calls to them will be rejected (e.g. {$sample}).";
                }
            }

            $ids = (clone $movable)->pluck('id');
            $randomCli = $ids->chunk(1000)->sum(fn ($c) => DB::table('sip_accounts')
                ->whereIn('user_id', $c->all())->where('random_caller_id', true)->count());
            if ($randomCli > 0) {
                $info[] = "{$randomCli} SIP account(s) use Random Caller ID — after the move they draw numbers from "
                    . $this->targetLabel($target) . "'s pool.";
            }

            // call_records is partitioned on call_start; calls are capped at 2 h.
            $live = $ids->chunk(1000)->sum(fn ($c) => DB::table('call_records')
                ->where('call_start', '>=', now()->subHours(3))
                ->where('status', 'in_progress')
                ->whereIn('user_id', $c->all())->count());
            if ($live > 0) {
                $info[] = "{$live} call(s) in progress — they continue and are billed to the current reseller.";
            }

            $info[] = 'Balances, past calls, invoices and payments stay as they are.';
        }

        $from = (clone $movable)
            ->select('parent_id', DB::raw('COUNT(*) AS n'))
            ->groupBy('parent_id')
            ->get()
            ->map(function ($row) {
                $p = User::find($row->parent_id);

                return [
                    'name' => !$p ? '—' : ($p->isSuperAdmin() ? 'Direct' : $p->name),
                    'count' => (int) $row->n,
                ];
            })->values()->all();

        return [
            'total' => $total,
            'count' => $count,
            'already' => $total - $count,
            'target' => $this->targetLabel($target),
            'from' => $from,
            'blockers' => $blockers,
            'warnings' => $warnings,
            'info' => $info,
        ];
    }

    /**
     * Move the clients. Updates in short chunks so the users rows that the
     * billing engine locks are only held for a moment.
     *
     * @return array{moved:int}
     */
    public function move(User $actor, array $selection, User $target, ?int $newRateGroupId): array
    {
        $ids = $this->notUnder($this->selectionQuery($actor, $selection), $target)->pluck('id');

        // For the audit log: enough to undo the move.
        $before = User::whereIn('id', $ids->all() ?: [0])->get(['id', 'parent_id', 'rate_group_id']);
        $byParent = $before->groupBy('parent_id')->map(fn ($g) => $g->pluck('id')->all())->all();
        $byRateGroup = $newRateGroupId === null ? null
            : $before->groupBy(fn ($u) => $u->rate_group_id ?? 'none')->map(fn ($g) => $g->pluck('id')->all())->all();

        $path = $target->hierarchy_path ?: '/' . $target->id . '/';
        $moved = 0;

        foreach ($ids->chunk(self::CHUNK) as $chunk) {
            $values = [
                'parent_id' => $target->id,
                // Bulk update skips the HasHierarchy "updating" hook, so set the
                // path here. Clients never have children, so nothing below moves.
                'hierarchy_path' => DB::raw('CONCAT(' . DB::getPdo()->quote($path) . ', id, \'/\')'),
                'updated_at' => now(),
            ];
            if ($newRateGroupId !== null) {
                $values['rate_group_id'] = $newRateGroupId;
            }

            $moved += DB::transaction(fn () => User::whereIn('id', $chunk->all())
                ->where('role', 'client')
                ->update($values));
        }

        foreach (array_unique(array_merge(array_keys($byParent), [$target->id])) as $pid) {
            Cache::forget("user_descendants_{$pid}");
            Cache::forget("user_clients_{$pid}");
        }

        AuditService::logAction('client.moved_to_reseller', $target, [
            'to_parent_id' => $target->id,
            'to' => $this->targetLabel($target),
            'rate_group_id' => $newRateGroupId,
            'moved' => $moved,
            'from_parent_ids' => $byParent,
            'previous_rate_group_ids' => $byRateGroup,
        ]);

        return ['moved' => $moved];
    }

    /**
     * For each client rate group, active prefixes with no matching active rate
     * in the reseller's rate group (same longest-prefix test the engine uses:
     * the dialled number must start with the reseller rate's prefix).
     */
    private function uncoveredPrefixes(array $clientGroupIds, int $resellerGroupId): array
    {
        $out = [];
        foreach ($clientGroupIds as $gid) {
            if ((int) $gid === $resellerGroupId) {
                continue;
            }
            $missing = DB::table('rates as c')
                ->where('c.rate_group_id', $gid)
                ->where('c.status', 'active')
                ->where(fn ($q) => $q->whereNull('c.end_date')->orWhere('c.end_date', '>', now()->toDateString()))
                ->whereNotExists(function ($q) use ($resellerGroupId) {
                    $q->select(DB::raw(1))->from('rates as r')
                        ->where('r.rate_group_id', $resellerGroupId)
                        ->where('r.status', 'active')
                        ->where('r.effective_date', '<=', now()->toDateString())
                        ->where(fn ($w) => $w->whereNull('r.end_date')->orWhere('r.end_date', '>', now()->toDateString()))
                        ->whereRaw("c.prefix LIKE CONCAT(r.prefix, '%')");
                })
                ->pluck('c.prefix');

            if ($missing->isNotEmpty()) {
                $out[] = [
                    'name' => RateGroup::find($gid)?->name ?? "#{$gid}",
                    'count' => $missing->count(),
                    'sample' => $missing->sort()->take(5)->values()->all(),
                ];
            }
        }

        return $out;
    }

    /** Clients not already under $target (a NULL parent counts as "not under"). */
    private function notUnder(Builder $q, User $target): Builder
    {
        return $q->where(fn ($w) => $w->whereNull('parent_id')->orWhere('parent_id', '!=', $target->id));
    }

    private function targetLabel(User $target): string
    {
        return $target->isSuperAdmin() ? 'Direct (no reseller)' : $target->name;
    }
}
