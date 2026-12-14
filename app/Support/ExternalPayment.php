<?php

namespace App\Support;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Adjust Balance (credit): a payment the client made outside the system —
 * when they paid and the bank/wallet transaction reference.
 * Both optional; a reference already recorded (any method, within what the
 * actor can see) is refused, since that is almost always the same payment twice.
 */
class ExternalPayment
{
    /** payments.payment_method is an ENUM: these are the values it takes. */
    public const METHODS = [
        'online_stripe', 'online_paypal', 'online_sslcommerz', 'online_bkash', 'online_nagad',
        'bank_transfer', 'manual_admin', 'manual_reseller', 'reseller_transfer', 'recharge_admin',
    ];

    /** A form's Source as a payment_method: kept when the column allows it, else manual_admin. */
    public static function method(?string $source): string
    {
        return in_array($source, self::METHODS, true) ? $source : 'manual_admin';
    }

    /** Validation rules to merge into a balance form's rules. */
    public static function rules(): array
    {
        return [
            'paid_at' => ['nullable', 'date', 'before_or_equal:' . now()->addMinutes(5)->format('Y-m-d H:i:s')],
            'payment_reference' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9 ._\/#:-]+$/'],
            'payer_account' => ['nullable', 'string', 'max:30'],
        ];
    }

    /**
     * Columns for Payment::create(); throws if the reference was already used.
     *
     * @return array{payer_account:?string, paid_at:?string, payment_reference:?string}
     */
    public static function fields(array $validated, ?User $actor = null): array
    {
        $ref = trim((string) ($validated['payment_reference'] ?? ''));
        $ref = $ref === '' ? null : $ref;

        if ($ref !== null) {
            // Only payments the actor can see: the check never tells a reseller
            // whether a reference exists in someone else's accounts.
            $dup = Payment::where('payment_reference', $ref)->where('status', 'completed')
                ->when($actor && !$actor->isSuperAdmin(), fn ($q) => $q->whereIn('user_id', User::visibleTo($actor)->select('users.id')))
                ->first();
            if ($dup) {
                throw ValidationException::withMessages([
                    'payment_reference' => "Transaction {$ref} is already recorded (payment #{$dup->id}, "
                        . $dup->created_at?->format('d M Y H:i') . '). Check it is not the same payment.',
                ]);
            }
        }

        $account = self::payerAccount($validated['source'] ?? null, (string) ($validated['payer_account'] ?? ''));

        return [
            'payer_account' => $account,
            'paid_at' => !empty($validated['paid_at']) ? date('Y-m-d H:i:s', strtotime($validated['paid_at'])) : null,
            'payment_reference' => $ref,
        ];
    }

    /**
     * The MFS number / bank account the client paid from: required for MFS and
     * bank sources, normalised (spaces, dashes and +880 removed); null otherwise.
     */
    private static function payerAccount(?string $source, string $raw): ?string
    {
        if (!PaymentSources::needsAccount($source)) {
            return null;
        }
        $v = preg_replace('/[\s-]+/', '', $raw);
        if ($v === '') {
            throw ValidationException::withMessages(['payer_account' => 'Enter the number the client paid from.']);
        }
        if (PaymentSources::groupOf($source) === 'mfs') {
            $v = preg_replace('/^(\+?880)/', '0', $v);
            if (!preg_match('/^01[3-9][0-9]{8}$/', $v)) {
                throw ValidationException::withMessages(['payer_account' => 'Enter an 11-digit mobile number, e.g. 01712345678.']);
            }
        } elseif (!preg_match('/^[0-9]{6,20}$/', $v)) {
            throw ValidationException::withMessages(['payer_account' => 'Enter the bank account number (6–20 digits).']);
        }

        return $v;
    }

    /** "paid 14 Dec 2026 10:30, ref TX123" for remarks/audit; '' when neither is given. */
    public static function summary(array $fields): string
    {
        $parts = [];
        if ($fields['paid_at']) {
            $parts[] = 'paid ' . date('d M Y H:i', strtotime($fields['paid_at']));
        }
        if ($fields['payment_reference']) {
            $parts[] = 'ref ' . $fields['payment_reference'];
        }
        if (!empty($fields['payer_account'])) {
            $parts[] = 'from ' . $fields['payer_account'];
        }

        return implode(', ', $parts);
    }
}
