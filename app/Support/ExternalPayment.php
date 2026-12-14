<?php

namespace App\Support;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Adjust Balance (credit): a payment the client made outside the system —
 * when they paid and the bank/wallet transaction reference.
 * Both optional; a reference already recorded (any method) is refused, since
 * that is almost always the same payment entered twice.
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
        ];
    }

    /**
     * Columns for Payment::create(); throws if the reference was already used.
     *
     * @return array{paid_at:?string, payment_reference:?string}
     */
    public static function fields(array $validated, ?User $actor = null): array
    {
        $ref = trim((string) ($validated['payment_reference'] ?? ''));
        $ref = $ref === '' ? null : $ref;

        if ($ref !== null) {
            $dup = Payment::where('payment_reference', $ref)->where('status', 'completed')->first();
            if ($dup) {
                // Details only for someone who may see that account (no cross-tenant leak).
                $visible = $actor === null || $actor->isSuperAdmin() || ($dup->user && $actor->canManage($dup->user));
                throw ValidationException::withMessages([
                    'payment_reference' => $visible
                        ? "Transaction {$ref} is already recorded (payment #{$dup->id}, "
                            . $dup->created_at?->format('d M Y H:i') . '). Check it is not the same payment.'
                        : "Transaction {$ref} is already recorded. Check it is not the same payment.",
                ]);
            }
        }

        return [
            'paid_at' => !empty($validated['paid_at']) ? date('Y-m-d H:i:s', strtotime($validated['paid_at'])) : null,
            'payment_reference' => $ref,
        ];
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

        return implode(', ', $parts);
    }
}
