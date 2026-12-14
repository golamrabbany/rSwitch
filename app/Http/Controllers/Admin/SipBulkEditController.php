<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use App\Services\SipBulkEditService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * SIP Accounts list → "Bulk Edit" modal.
 * Each field is "No change" unless the admin picks a value.
 * Status and codecs reach the switch (cache flush, switched-off phones signed out);
 * account channels set users.max_channels on the client accounts that own the selection.
 */
class SipBulkEditController extends Controller
{
    public function __construct(private SipBulkEditService $service)
    {
    }

    public function store(Request $request)
    {
        $v = $request->validate(self::selectionRules() + [
            'max_channels' => ['nullable', 'integer', 'min:1', 'max:300'],
            'allow_p2p' => ['nullable', 'in:0,1'],
            'allow_recording' => ['nullable', 'in:0,1'],
            'random_caller_id' => ['nullable', 'in:0,1'],
            'forward' => ['nullable', 'in:enable,disable'],
            'call_forward_type' => ['required_if:forward,enable', 'nullable', Rule::in(['cfu', 'cfnr', 'cfb', 'cfnr_cfb'])],
            'call_forward_dest_type' => ['required_if:forward,enable', 'nullable', Rule::in(['number', 'route'])],
            'call_forward_destination' => ['nullable', 'string', 'max:50', 'regex:/^\+?[0-9]+$/'],
            'call_forward_timeout' => ['nullable', 'integer', 'min:5', 'max:120'],
            'status' => ['nullable', Rule::in(['active', 'suspended', 'disabled'])],
            'codec_allow' => ['nullable', 'array', 'min:1'],
            'codec_allow.*' => ['string', Rule::in($this->availableCodecs())],
            'account_max_channels' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $actor = $request->user();
        $changes = [];

        if (isset($v['max_channels'])) {
            $changes['max_channels'] = (int) $v['max_channels'];
        }
        foreach (['allow_p2p', 'allow_recording'] as $f) {
            if (isset($v[$f])) {
                $changes[$f] = (bool) $v[$f];
            }
        }
        if (isset($v['random_caller_id'])) {
            // Same rule as the single edit form: super admin only.
            if (!$actor->isSuperAdmin()) {
                throw ValidationException::withMessages(['random_caller_id' => 'Only a super admin can change Random Caller ID.']);
            }
            $changes['random_caller_id'] = (bool) $v['random_caller_id'];
        }

        if (($v['forward'] ?? null) === 'disable') {
            // Same as the single edit form: switching off clears the destination.
            $changes['call_forward_enabled'] = false;
            $changes['call_forward_destination'] = null;
        } elseif (($v['forward'] ?? null) === 'enable') {
            $isNumber = $v['call_forward_dest_type'] === 'number';
            if ($isNumber && empty($v['call_forward_destination'])) {
                throw ValidationException::withMessages(['call_forward_destination' => 'Enter the number to forward to.']);
            }
            $changes += [
                'call_forward_enabled' => true,
                'call_forward_type' => $v['call_forward_type'],
                'call_forward_dest_type' => $v['call_forward_dest_type'],
                // Route mode forwards each account to its own number; no destination stored.
                'call_forward_destination' => $isNumber ? $v['call_forward_destination'] : null,
                'call_forward_timeout' => (int) ($v['call_forward_timeout'] ?? 20),
            ];
        }

        if (!empty($v['status'])) {
            $changes['status'] = $v['status'];
        }
        if (!empty($v['codec_allow'])) {
            // Stored in the offered order, as the single edit form does.
            $changes['codec_allow'] = implode(',', array_values(array_intersect($this->availableCodecs(), $v['codec_allow'])));
        }
        $accountChannels = isset($v['account_max_channels']) ? (int) $v['account_max_channels'] : null;

        if (!$changes && $accountChannels === null) {
            return back()->with('error', 'Nothing changed: pick at least one setting.');
        }

        $result = $this->service->apply($actor, self::selection($v), $changes, $accountChannels);

        $parts = [];
        if ($changes) {
            $parts[] = "Updated {$result['updated']} SIP account(s)";
        }
        if ($accountChannels !== null) {
            $parts[] = ($changes ? 'set' : 'Set') . " account channels to {$accountChannels} on {$result['accounts']} client account(s)";
        }
        if ($result['registrations_dropped'] > 0) {
            $parts[] = "{$result['registrations_dropped']} registered phone(s) signed out";
        }

        return back()->with('success', implode(', ', $parts) . '.');
    }

    /** How many SIP accounts a selection covers (the modal's range preview). */
    public function count(Request $request)
    {
        $v = $request->validate(self::selectionRules());

        return response()->json(['count' => $this->service->selectionQuery($request->user(), self::selection($v))->count()]);
    }

    private static function selectionRules(): array
    {
        return [
            'mode' => ['required', 'in:selected,filter,range'],
            'ids' => ['required_if:mode,selected', 'array', 'max:1000'],
            'ids.*' => ['integer'],
            'filters' => ['nullable', 'array'],
            'range_from' => ['required_if:mode,range', 'nullable', 'regex:/^[0-9]{3,20}$/'],
            'range_to' => ['required_if:mode,range', 'nullable', 'regex:/^[0-9]{3,20}$/',
                function ($attr, $value, $fail) {
                    $from = (string) request('range_from');
                    if (request('mode') !== 'range' || $value === null || $from === '') {
                        return;
                    }
                    if (strlen($value) !== strlen($from)) {
                        $fail('From and To must have the same number of digits.');
                    } elseif (strcmp($value, $from) < 0) {
                        $fail('To must not be lower than From.');
                    }
                }],
        ];
    }

    private static function selection(array $v): array
    {
        return [
            'mode' => $v['mode'], 'ids' => $v['ids'] ?? [], 'filters' => $v['filters'] ?? [],
            'range_from' => $v['range_from'] ?? null, 'range_to' => $v['range_to'] ?? null,
        ];
    }

    /** @return list<string> codecs an account may use (same list as the edit form) */
    private function availableCodecs(): array
    {
        return array_values(array_filter(array_map('trim',
            explode(',', (string) SystemSetting::get('default_codec_allow', 'ulaw,alaw,g729')))));
    }
}
