<?php

namespace App\Services\KycApi;

use App\Models\Did;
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
        return $this->taken([$number]) === [];
    }

    /**
     * Which of $numbers are taken: held by a SIP account, or used as a DID, in any Bangladesh form.
     * Inbound calls are matched against SIP usernames BEFORE DIDs, so a SIP account named like an
     * existing number would take that number's calls.
     *
     * @return array<string, string> number => why it is taken: 'sip_account' (wins) or 'did'
     */
    public function taken(array $numbers): array
    {
        // SIP usernames and DIDs may both be stored as 0X, 880X or +880X: check every form.
        // form => every asked number it stands for (two forms of one number may be asked together).
        $variants = [];
        foreach ($numbers as $n) {
            foreach (self::forms($n) as $form) {
                $variants[$form][] = $n;
            }
        }

        // PHP turns numeric keys ("8809…") into ints: bind strings, or MySQL casts every row and skips the index.
        $forms = array_map('strval', array_keys($variants));

        $taken = [];
        foreach (SipAccount::whereIn('username', $forms)->pluck('username') as $u) {
            foreach ($variants[$u] as $n) {
                $taken[$n] = 'sip_account';
            }
        }
        foreach (Did::whereIn('number', $forms)->pluck('number') as $didNumber) {
            foreach ($variants[$didNumber] as $n) {
                $taken[$n] ??= 'did';
            }
        }

        return $taken;
    }

    /**
     * Availability of each number, in the order given: null when free, otherwise why not —
     * 'sip_account', 'did', or 'outside_range' (the reseller's SIP ranges).
     *
     * @return array<string, ?string>
     */
    public function status(array $numbers, ?array $ranges): array
    {
        $taken = $this->taken($numbers);
        $out = [];
        foreach ($numbers as $n) {
            $out[$n] = $taken[$n] ?? ($this->inRanges($n, $ranges) ? null : 'outside_range');
        }

        return $out;
    }

    /** The forms a Bangladesh number may be stored in (SIP usernames and DIDs). */
    private static function forms(string $n): array
    {
        $national = match (true) {
            str_starts_with($n, '0')    => $n,
            str_starts_with($n, '880')  => '0' . substr($n, 3),
            str_starts_with($n, '+880') => '0' . substr($n, 4),
            default                     => null, // not a BD number: only itself and +itself
        };

        return $national === null
            ? [$n, '+' . $n]
            : array_values(array_unique([$n, $national, '88' . $national, '+88' . $national]));
    }

    /** Same rule as the reseller SIP form: start <= number <= end by string comparison. No ranges = no limit. */
    public function inRanges(string $number, ?array $ranges): bool
    {
        if (empty($ranges)) {
            return true;
        }

        return $this->rangeOf($number, $ranges) !== null;
    }

    /** First free number >= $from (see freeNumbers), or null. */
    public function nextFree(string $from, ?array $ranges = null, array $exclude = []): ?string
    {
        return $this->freeNumbers($from, $ranges, 1, $exclude)[0] ?? null;
    }

    /**
     * Up to $limit free numbers >= $from (same width), skipping $exclude, staying inside the range
     * that contains $from, looking at no more than config('kyc_api.next_number_search_cap')
     * candidates. Empty when $from is outside the ranges.
     *
     * @return list<string>
     */
    public function freeNumbers(string $from, ?array $ranges, int $limit, array $exclude = []): array
    {
        $end = null;
        if (! empty($ranges)) {
            $range = $this->rangeOf($from, $ranges);
            if ($range === null) {
                return [];
            }
            $end = (string) $range['end'];
        }

        $cap = (int) config('kyc_api.next_number_search_cap', 10000);
        $width = strlen($from);
        $leadingZero = str_starts_with($from, '0'); // 0999… + 1 = 1000…: same width, but not a 0… number any more
        $exclude = array_flip($exclude);
        $candidate = $from;
        $checked = 0;
        $found = [];

        while (count($found) < $limit) {
            // Next batch of candidates, then one query for which of them are taken.
            $batch = [];
            while (count($batch) < self::BATCH
                && $checked < $cap
                && strlen($candidate) === $width                       // 0999 + 1 overflowed the width
                && (! $leadingZero || $candidate[0] === '0')          // lost the leading zero
                && ($end === null || strcmp($candidate, $end) <= 0)) {  // left the range
                $batch[] = $candidate;
                $checked++;
                $candidate = str_pad(bcadd($candidate, '1'), $width, '0', STR_PAD_LEFT);
            }

            if ($batch === []) {
                break;
            }

            $taken = $this->taken($batch);
            foreach ($batch as $n) {
                if (! isset($taken[$n]) && ! isset($exclude[$n])) {
                    $found[] = $n;
                    if (count($found) === $limit) {
                        break 2;
                    }
                }
            }

            if (count($batch) < self::BATCH) {
                break; // stopped early: cap, width or range end reached
            }
        }

        return $found;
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
