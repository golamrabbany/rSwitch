<?php

namespace App\Support;

/**
 * Where a balance credit/debit came from — Bangladeshi sources only, grouped
 * MFS / Bank / Cash (+ Adjustment for non-payment reasons, admins only).
 * Stored as the key in transactions.source (max 50 chars).
 */
class PaymentSources
{
    public const GROUPS = [
        'mfs' => [
            'label' => 'MFS',
            'items' => [
                'bkash' => 'bKash',
                'nagad' => 'Nagad',
                'rocket' => 'Rocket',
                'upay' => 'Upay',
                'tap' => 'Tap',
            ],
        ],
        'bank' => [
            'label' => 'Bank',
            'items' => [
                'bank_asia' => 'Bank Asia',
                'brac_bank' => 'BRAC Bank',
                'city_bank' => 'City Bank',
                'dhaka_bank' => 'Dhaka Bank',
                'dbbl' => 'Dutch-Bangla Bank',
                'ebl' => 'Eastern Bank',
                'ific_bank' => 'IFIC Bank',
                'islami_bank' => 'Islami Bank Bangladesh',
                'al_arafah' => 'Al-Arafah Islami Bank',
                'janata_bank' => 'Janata Bank',
                'agrani_bank' => 'Agrani Bank',
                'mtb' => 'Mutual Trust Bank',
                'prime_bank' => 'Prime Bank',
                'pubali_bank' => 'Pubali Bank',
                'rupali_bank' => 'Rupali Bank',
                'sonali_bank' => 'Sonali Bank',
                'southeast_bank' => 'Southeast Bank',
                'standard_chartered' => 'Standard Chartered',
                'ucb' => 'United Commercial Bank',
                'other_bank' => 'Other bank',
            ],
        ],
        'cash' => [
            'label' => 'Cash',
            'items' => ['cash' => 'Cash'],
        ],
        'adjustment' => [
            'label' => 'Adjustment',
            'items' => [
                'adjustment' => 'Manual adjustment',
                'refund' => 'Refund',
                'bonus' => 'Bonus / promotion',
                'correction' => 'Correction',
            ],
        ],
    ];

    /** Names for keys used before the Bangladeshi list (old transactions). */
    private const LEGACY = [
        'bank_transfer' => 'Bank transfer', 'wire_transfer' => 'Wire transfer', 'cheque' => 'Cheque',
        'stripe' => 'Stripe', 'paypal' => 'PayPal', 'wise' => 'Wise', 'payoneer' => 'Payoneer',
        'crypto' => 'Crypto', 'promotional' => 'Promotional', 'credit_card' => 'Credit card', 'other' => 'Other',
    ];

    /** @return array<string, array{label:string, items:array<string,string>}> */
    public static function groups(bool $withAdjustments = true): array
    {
        return $withAdjustments ? self::GROUPS : array_diff_key(self::GROUPS, ['adjustment' => true]);
    }

    /** @return list<string> */
    public static function keys(bool $withAdjustments = true): array
    {
        return array_merge(...array_map(fn ($g) => array_keys($g['items']), array_values(self::groups($withAdjustments))));
    }

    public static function groupOf(?string $key): ?string
    {
        foreach (self::GROUPS as $g => $def) {
            if ($key !== null && isset($def['items'][$key])) {
                return $g;
            }
        }

        return null;
    }

    /** MFS and bank payments carry the account the client paid from. */
    public static function needsAccount(?string $key): bool
    {
        return in_array(self::groupOf($key), ['mfs', 'bank'], true);
    }

    public static function label(?string $key): string
    {
        if ($key === null || $key === '') {
            return '';
        }
        $g = self::groupOf($key);

        return $g ? self::GROUPS[$g]['items'][$key] : (self::LEGACY[$key] ?? ucfirst(str_replace('_', ' ', $key)));
    }
}
