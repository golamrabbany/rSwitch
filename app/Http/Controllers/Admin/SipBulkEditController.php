<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SipBulkEditService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * SIP Accounts list → "Bulk Edit" modal.
 * Each field is "No change" unless the admin picks a value.
 */
class SipBulkEditController extends Controller
{
    public function __construct(private SipBulkEditService $service)
    {
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'mode' => ['required', 'in:selected,filter'],
            'ids' => ['required_if:mode,selected', 'array', 'max:1000'],
            'ids.*' => ['integer'],
            'filters' => ['nullable', 'array'],
            'max_channels' => ['nullable', 'integer', 'min:1', 'max:300'],
            'allow_p2p' => ['nullable', 'in:0,1'],
            'allow_recording' => ['nullable', 'in:0,1'],
            'random_caller_id' => ['nullable', 'in:0,1'],
            'forward' => ['nullable', 'in:enable,disable'],
            'call_forward_type' => ['required_if:forward,enable', 'nullable', Rule::in(['cfu', 'cfnr', 'cfb', 'cfnr_cfb'])],
            'call_forward_dest_type' => ['required_if:forward,enable', 'nullable', Rule::in(['number', 'route'])],
            'call_forward_destination' => ['nullable', 'string', 'max:50', 'regex:/^\+?[0-9]+$/'],
            'call_forward_timeout' => ['nullable', 'integer', 'min:5', 'max:120'],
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

        if (!$changes) {
            return back()->with('error', 'Nothing changed: pick at least one setting.');
        }

        $result = $this->service->apply($actor, [
            'mode' => $v['mode'], 'ids' => $v['ids'] ?? [], 'filters' => $v['filters'] ?? [],
        ], $changes);

        return back()->with('success', "Updated {$result['updated']} SIP account(s).");
    }
}
