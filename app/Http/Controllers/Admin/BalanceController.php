<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Support\ExternalPayment;
use App\Support\PaymentSources;
use App\Models\User;
use App\Services\AuditService;
use App\Services\BalanceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BalanceController extends Controller
{
    public function __construct(
        private BalanceService $balanceService,
    ) {}

    public function create()
    {
        $authUser = auth()->user();
        $users = User::whereIn('role', ['reseller', 'client'])
            ->when(!$authUser->isSuperAdmin(), fn ($q) => $q->visibleTo($authUser))
            ->with(['parent:id,name,role'])
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'balance', 'role', 'parent_id']);

        return view('admin.balance.create', compact('users'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'operation' => ['required', Rule::in(['credit', 'debit'])],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999.99'],
            'source' => ['required', Rule::in(PaymentSources::keys())],
            'remarks' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            'adjust_reseller' => ['nullable', 'boolean'],
        ] + ExternalPayment::rules());

        $user = User::findOrFail($validated['user_id']);
        abort_unless(auth()->user()->canManage($user), 403);
        $amount = number_format((float) $validated['amount'], 4, '.', '');
        $notes = $validated['notes'] ?? '';
        $source = $validated['source'] ?? null;
        $remarks = $validated['remarks'] ?? null;
        $adjustReseller = (bool) ($validated['adjust_reseller'] ?? false);

        // Find parent reseller if checkbox was checked
        $reseller = null;
        if ($adjustReseller && $user->parent_id) {
            $reseller = User::find($user->parent_id);
            if (!$reseller || !$reseller->isReseller()) {
                $reseller = null;
            }
        }

        if ($validated['operation'] === 'credit') {
            $external = ExternalPayment::fields($validated, auth()->user());
            // Credit(s) and payment record land together or not at all.
            [$transaction, $resellerTxn] = DB::transaction(function () use ($user, $reseller, $amount, $notes, $source, $remarks, $external) {
                $transaction = $this->balanceService->credit(
                    user: $user,
                    amount: $amount,
                    type: 'topup',
                    referenceType: 'manual_admin',
                    description: $notes ?: "Admin topup by " . auth()->user()->name,
                    createdBy: auth()->id(),
                    source: $source,
                    remarks: $remarks,
                );

                // Also credit parent reseller
                $resellerTxn = null;
                if ($reseller) {
                    $resellerTxn = $this->balanceService->credit(
                        user: $reseller,
                        amount: $amount,
                        type: 'client_payment',
                        referenceType: 'manual_admin',
                        description: "Client topup ({$user->name}) by " . auth()->user()->name,
                        createdBy: auth()->id(),
                        source: $source,
                        remarks: $remarks,
                    );
                }

                Payment::create([
                    'user_id' => $user->id,
                    'amount' => $amount,
                    'currency' => 'USD',
                    'payment_method' => 'manual_admin',
                    'recharged_by' => auth()->id(),
                    'notes' => $notes ?: 'Admin manual topup',
                    'status' => 'completed',
                    'completed_at' => now(),
                    'transaction_id' => $transaction->id,
                    'reseller_transaction_id' => $resellerTxn?->id,
                ] + $external);

                return [$transaction, $resellerTxn];
            });

            AuditService::logAction('balance.credit', $user, [
                'amount' => $amount,
                'notes' => $notes,
                'paid_at' => $external['paid_at'],
                'payment_reference' => $external['payment_reference'],
                'transaction_id' => $transaction->id,
                'reseller_credited' => $reseller ? true : false,
            ]);

            $msg = "Credited \${$amount} to {$user->name}.";
            if ($reseller) {
                $msg .= " Also credited to reseller {$reseller->name}.";
            }

            return redirect()->route('admin.transactions.index', ['user_id' => $user->id])
                ->with('success', $msg);
        }

        $transaction = $this->balanceService->debit(
            user: $user,
            amount: $amount,
            type: 'adjustment',
            referenceType: 'manual_admin',
            description: $notes ?: "Admin debit by " . auth()->user()->name,
            createdBy: auth()->id(),
            source: $source,
            remarks: $remarks,
        );

        // Also debit parent reseller
        if ($reseller) {
            $this->balanceService->debit(
                user: $reseller,
                amount: $amount,
                type: 'adjustment',
                referenceType: 'manual_admin',
                description: "Client debit ({$user->name}) by " . auth()->user()->name,
                createdBy: auth()->id(),
                source: $source,
                remarks: $remarks,
            );
        }

        AuditService::logAction('balance.debit', $user, [
            'amount' => $amount,
            'notes' => $notes,
            'transaction_id' => $transaction->id,
            'reseller_debited' => $reseller ? true : false,
        ]);

        $msg = "Debited \${$amount} from {$user->name}.";
        if ($reseller) {
            $msg .= " Also debited from reseller {$reseller->name}.";
        }

        return redirect()->route('admin.transactions.index', ['user_id' => $user->id])
            ->with('success', $msg);
    }
}
