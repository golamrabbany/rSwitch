<?php

namespace App\Services;

use App\Models\SipAccount;
use App\Models\User;
use App\Support\SipAccountListFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * SIP Accounts → "Bulk Edit": change Channels, Allow P2P, Allow Recording,
 * Random Caller ID and Call Forwarding on one, several, or all SIP accounts
 * matching the list filter. Only the fields the admin picks change.
 *
 * No switch reload is needed: none of these columns are in the FreeSWITCH
 * directory (call_control/fs_xml.py). The engine reads them from the database
 * when each call is set up, so calls in progress are not touched and the next
 * call uses the new values.
 */
class SipBulkEditService
{
    private const CHUNK = 500;

    /** Columns a bulk edit may write. */
    public const FIELDS = [
        'max_channels', 'allow_p2p', 'allow_recording', 'random_caller_id',
        'call_forward_enabled', 'call_forward_type', 'call_forward_dest_type',
        'call_forward_destination', 'call_forward_timeout',
    ];

    /**
     * @param array{mode:string, ids?:array, filters?:array} $selection
     */
    public function selectionQuery(User $actor, array $selection): Builder
    {
        $q = SipAccount::query();

        if (($selection['mode'] ?? '') === 'filter') {
            $filters = array_intersect_key($selection['filters'] ?? [], array_flip(SipAccountListFilters::KEYS));
            SipAccountListFilters::apply($q, $filters, $actor);
        } else {
            SipAccountListFilters::apply($q, [], $actor); // scope only
            $ids = array_values(array_filter(array_map('intval', (array) ($selection['ids'] ?? []))));
            $q->whereIn('id', $ids ?: [0]);
        }

        return $q;
    }

    /**
     * @param array<string,mixed> $changes column => new value (subset of FIELDS)
     * @return array{updated:int}
     */
    public function apply(User $actor, array $selection, array $changes): array
    {
        $changes = array_intersect_key($changes, array_flip(self::FIELDS));
        if (!$changes) {
            return ['updated' => 0];
        }

        $ids = $this->selectionQuery($actor, $selection)->pluck('id');

        // For the audit log: per changed column, previous value => ids (enough to undo).
        $previous = [];
        foreach ($ids->chunk(5000) as $chunk) {
            foreach (DB::table('sip_accounts')->whereIn('id', $chunk->all())->get(array_merge(['id'], array_keys($changes))) as $row) {
                foreach (array_keys($changes) as $col) {
                    $key = $row->$col === null ? 'null' : (string) $row->$col;
                    $previous[$col][$key][] = $row->id;
                }
            }
        }

        $updated = 0;
        foreach ($ids->chunk(self::CHUNK) as $chunk) {
            $updated += DB::transaction(fn () => DB::table('sip_accounts')
                ->whereIn('id', $chunk->all())
                ->update($changes + ['updated_at' => now()]));
        }

        AuditService::logAction('sip_account.bulk_updated', null, [
            'by' => $actor->id,
            'count' => $ids->count(),
            'changes' => $changes,
            'previous' => $previous,
        ]);

        return ['updated' => $ids->count()];
    }
}
