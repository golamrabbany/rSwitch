<?php

namespace App\Services\KycApi;

use App\Models\SipAccount;

/**
 * Which SIP numbers are free, and which one to hand out instead of a taken one.
 *
 * Read-only against sip_accounts: a number held by ANY SIP account (KYC-created or not) is taken.
 * Numbers are strings; width and leading zeros are always kept (09603… stays 11 digits).
 */
class NumberAllocator
{
    private const BATCH = 500;

    public function isFree(string $number): bool
    {
        return ! SipAccount::where('username', $number)->exists();
    }

    /** Same rule as the reseller SIP form: start <= number <= end by string comparison. No ranges = no limit. */
    public function inRanges(string $number, ?array $ranges): bool
    {
        if (empty($ranges)) {
            return true;
        }

        return $this->rangeOf($number, $ranges) !== null;
    }

    /**
     * First free number >= $from (same width), skipping $exclude, staying inside the range that
     * contains $from, giving up after config('kyc_api.next_number_search_cap') candidates.
     */
    public function nextFree(string $from, ?array $ranges = null, array $exclude = []): ?string
    {
        $end = null;
        if (! empty($ranges)) {
            $range = $this->rangeOf($from, $ranges);
            if ($range === null) {
                return null;
            }
            $end = (string) $range['end'];
        }

        $cap = (int) config('kyc_api.next_number_search_cap', 10000);
        $width = strlen($from);
        $exclude = array_flip($exclude);
        $candidate = $from;
        $checked = 0;

        while (true) {
            // Next batch of candidates, then one query for which of them are taken.
            $batch = [];
            while (count($batch) < self::BATCH
                && $checked < $cap
                && strlen($candidate) === $width                       // 0999 + 1 overflowed the width
                && ($end === null || strcmp($candidate, $end) <= 0)) {  // left the range
                $batch[] = $candidate;
                $checked++;
                $candidate = str_pad(bcadd($candidate, '1'), $width, '0', STR_PAD_LEFT);
            }

            if ($batch === []) {
                return null;
            }

            $taken = array_flip(SipAccount::whereIn('username', $batch)->pluck('username')->all());
            foreach ($batch as $n) {
                if (! isset($taken[$n]) && ! isset($exclude[$n])) {
                    return $n;
                }
            }

            if (count($batch) < self::BATCH) {
                return null; // stopped early: cap, width or range end reached
            }
        }
    }

    private function rangeOf(string $number, array $ranges): ?array
    {
        foreach ($ranges as $range) {
            if (isset($range['start'], $range['end'])
                && strcmp($number, (string) $range['start']) >= 0
                && strcmp($number, (string) $range['end']) <= 0) {
                return $range;
            }
        }

        return null;
    }
}
