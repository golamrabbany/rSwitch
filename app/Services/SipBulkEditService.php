<?php

namespace App\Services;

use App\Models\SipAccount;
use App\Models\User;
use App\Support\SipAccountListFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * SIP Accounts → "Bulk Edit": change Channels, Allow P2P, Allow Recording,
 * Random Caller ID, Call Forwarding, Status and Codecs on one, several, or all
 * SIP accounts matching the list filter, and the owning client accounts'
 * channels (users.max_channels). Only the fields the admin picks change.
 *
 * Most columns are read by the engine when each call is set up, so the next
 * call uses them. Status and codecs are also in the FreeSWITCH directory
 * (call_control/fs_xml.py), cached by the switch: after changing them the
 * switch cache is flushed once and switched-off accounts lose their live
 * registration. Calls in progress are never touched.
 */
class SipBulkEditService
{
    private const CHUNK = 500;

    /** Columns that FreeSWITCH caches in its user directory. */
    private const SWITCH_FIELDS = ['status', 'codec_allow'];

    public function __construct(private SipProvisioningService $provisioning)
    {
    }

    /** Columns a bulk edit may write. */
    public const FIELDS = [
        'max_channels', 'allow_p2p', 'allow_recording', 'random_caller_id',
        'call_forward_enabled', 'call_forward_type', 'call_forward_dest_type',
        'call_forward_destination', 'call_forward_timeout', 'status', 'codec_allow',
    ];

    /**
     * @param array{mode:string, ids?:array, filters?:array, range_from?:string, range_to?:string} $selection
     */
    public function selectionQuery(User $actor, array $selection): Builder
    {
        $q = SipAccount::query();

        if (($selection['mode'] ?? '') === 'filter') {
            $filters = array_intersect_key($selection['filters'] ?? [], array_flip(SipAccountListFilters::KEYS));
            SipAccountListFilters::apply($q, $filters, $actor);
        } elseif (($selection['mode'] ?? '') === 'range') {
            // From/to SIP numbers of the same length (validated by the controller):
            // same-length digit strings compare in numeric order, leading 0 kept.
            SipAccountListFilters::apply($q, [], $actor); // scope only
            $from = (string) ($selection['range_from'] ?? '');
            $to = (string) ($selection['range_to'] ?? '');
            $q->whereRaw('CHAR_LENGTH(username) = ?', [strlen($from)])
                ->whereBetween('username', [$from, $to]);
        } else {
            SipAccountListFilters::apply($q, [], $actor); // scope only
            $ids = array_values(array_filter(array_map('intval', (array) ($selection['ids'] ?? []))));
            $q->whereIn('id', $ids ?: [0]);
        }

        return $q;
    }

    /**
     * @param array<string,mixed> $changes column => new value (subset of FIELDS)
     * @param int|null $accountChannels new users.max_channels for the client accounts owning the selection
     * @return array{updated:int, accounts:int, registrations_dropped:int}
     */
    public function apply(User $actor, array $selection, array $changes, ?int $accountChannels = null): array
    {
        $changes = array_intersect_key($changes, array_flip(self::FIELDS));
        if (!$changes && $accountChannels === null) {
            return ['updated' => 0, 'accounts' => 0, 'registrations_dropped' => 0];
        }

        $ids = $this->selectionQuery($actor, $selection)->pluck('id');
        $audit = ['by' => $actor->id, 'count' => $ids->count()];

        if ($changes) {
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

            foreach ($ids->chunk(self::CHUNK) as $chunk) {
                DB::transaction(fn () => DB::table('sip_accounts')
                    ->whereIn('id', $chunk->all())
                    ->update($changes + ['updated_at' => now()]));
            }
            $audit += ['changes' => $changes, 'previous' => $previous];
        }

        // Client accounts that own the selected SIP accounts.
        $accounts = 0;
        if ($accountChannels !== null) {
            $userIds = collect();
            foreach ($ids->chunk(5000) as $chunk) {
                $userIds = $userIds->merge(DB::table('sip_accounts')->whereIn('id', $chunk->all())->distinct()->pluck('user_id'));
            }
            $userIds = DB::table('users')->whereIn('id', $userIds->unique()->values()->all())
                ->where('role', 'client')->pluck('max_channels', 'id');
            $prevAccounts = [];
            foreach ($userIds as $uid => $old) {
                $prevAccounts[(string) $old][] = $uid;
            }
            foreach ($userIds->keys()->chunk(self::CHUNK) as $chunk) {
                DB::transaction(fn () => DB::table('users')->whereIn('id', $chunk->all())
                    ->update(['max_channels' => $accountChannels, 'updated_at' => now()]));
            }
            $accounts = $userIds->count();
            $audit += ['account_max_channels' => $accountChannels, 'accounts' => $accounts,
                'previous_account_max_channels' => $prevAccounts];
        }

        $dropped = 0;
        if (array_intersect_key($changes, array_flip(self::SWITCH_FIELDS))) {
            $off = isset($changes['status']) && $changes['status'] !== 'active'
                ? SipAccount::whereIn('id', $ids->all())->pluck('username')
                : collect();
            $dropped = $this->provisioning->syncBulk($off);
            $audit['registrations_dropped'] = $dropped;
        }

        AuditService::logAction('sip_account.bulk_updated', null, $audit);

        return ['updated' => $changes ? $ids->count() : 0, 'accounts' => $accounts, 'registrations_dropped' => $dropped];
    }
}
