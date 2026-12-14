<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RateGroup;
use App\Models\User;
use App\Services\ClientMoveService;
use Illuminate\Http\Request;

/**
 * Client Accounts → "Move to Reseller": one client, several, or every client
 * matching the list filter. Preview first (checks), then confirm.
 */
class ClientMoveController extends Controller
{
    public function __construct(private ClientMoveService $service)
    {
    }

    /** Rate groups to offer for a destination (admin groups + the reseller's own). */
    public function rateGroups(Request $request)
    {
        $target = $this->service->resolveTarget($request->user(), $request->input('target'));

        return response()->json([
            'reseller_rate_group' => $target->isReseller() ? $target->rateGroup?->name : null,
            'groups' => RateGroup::whereIn('id', $this->service->allowedRateGroupIds($target))
                ->orderBy('type')->orderBy('name')
                ->get(['id', 'name', 'type']),
        ]);
    }

    public function preview(Request $request)
    {
        [$selection, $target, $rateGroupId] = $this->input($request);

        return response()->json($this->service->check($request->user(), $selection, $target, $rateGroupId));
    }

    public function store(Request $request)
    {
        [$selection, $target, $rateGroupId] = $this->input($request);
        $actor = $request->user();

        $check = $this->service->check($actor, $selection, $target, $rateGroupId);
        if ($check['blockers']) {
            return back()->with('error', 'Nothing moved: ' . implode(' ', $check['blockers']));
        }
        if ($check['warnings'] && !$request->boolean('accept_warnings')) {
            return back()->with('error', 'Nothing moved: please review the warnings and confirm.');
        }

        $result = $this->service->move($actor, $selection, $target, $rateGroupId);

        return back()->with('success', "Moved {$result['moved']} client(s) to {$check['target']}.");
    }

    private function input(Request $request): array
    {
        $v = $request->validate([
            'mode' => ['required', 'in:selected,filter'],
            'user_ids' => ['required_if:mode,selected', 'array', 'max:1000'],
            'user_ids.*' => ['integer'],
            'filters' => ['nullable', 'array'],
            'target' => ['required'],
            'rate_group_id' => ['nullable', 'integer', 'exists:rate_groups,id'],
        ]);

        $target = $this->service->resolveTarget($request->user(), $v['target']);
        $selection = ['mode' => $v['mode'], 'user_ids' => $v['user_ids'] ?? [], 'filters' => $v['filters'] ?? []];

        return [$selection, $target, isset($v['rate_group_id']) ? (int) $v['rate_group_id'] : null];
    }
}
