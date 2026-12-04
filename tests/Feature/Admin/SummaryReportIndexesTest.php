<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The admin Hourly / Daily / Monthly / Profit-Loss reports and the dashboard filter the
 * summary tables by date only (an admin sees every client). The tables hold one row per
 * client per hour/day — on RG (Dec 2026) 1.9 M hourly and 0.5 M daily rows — and were
 * indexed only by (user_id, …) and (reseller_id, …), so every one of those pages read
 * the whole table: Hourly 2.2 s for "today". An index that starts with the date and
 * carries the columns these pages sum lets MySQL read just the requested range.
 */
class SummaryReportIndexesTest extends TestCase
{
    use RefreshDatabase;

    private function indexStartingWith(string $table, string $column): ?array
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['columns'][0] ?? null) === $column) {
                return $index;
            }
        }

        return null;
    }

    public function test_hourly_summary_has_a_covering_index_led_by_the_hour(): void
    {
        $index = $this->indexStartingWith('cdr_summary_hourly', 'hour_start');

        $this->assertNotNull($index, 'no index starts with hour_start');
        foreach (['total_calls', 'answered_calls', 'failed_calls', 'total_duration'] as $col) {
            $this->assertContains($col, $index['columns']);
        }
    }

    public function test_daily_summary_has_a_covering_index_led_by_the_date(): void
    {
        $index = $this->indexStartingWith('cdr_summary_daily', 'date');

        $this->assertNotNull($index, 'no index starts with date');
        foreach (['reseller_id', 'total_calls', 'answered_calls', 'total_duration', 'total_billable',
                  'total_cost', 'total_reseller_cost', 'total_trunk_cost'] as $col) {
            $this->assertContains($col, $index['columns']);
        }
    }
}
