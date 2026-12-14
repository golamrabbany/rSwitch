<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AggregateCdr extends Command
{
    protected $signature = 'cdr:aggregate {--date= : Specific date (Y-m-d), defaults to today}';

    protected $description = 'Aggregate call records into summary tables (hourly, daily, destination)';

    public function handle(): int
    {
        $date = $this->option('date') ?: now()->toDateString();
        $dateStart = $date . ' 00:00:00';
        $dateEnd = $date . ' 23:59:59';

        $this->info("Aggregating CDR summaries for {$date}...");

        $this->aggregateDaily($date, $dateStart, $dateEnd);
        $this->aggregateHourly($date, $dateStart, $dateEnd);
        $this->aggregateDestination($date, $dateStart, $dateEnd);

        $this->info('CDR aggregation complete.');

        return self::SUCCESS;
    }

    private function aggregateDaily(string $date, string $start, string $end): void
    {
        $rows = DB::select("
            SELECT
                user_id,
                reseller_id,
                ? AS `date`,
                COUNT(*) AS total_calls,
                SUM(CASE WHEN disposition = 'ANSWERED' AND duration > 0 THEN 1 ELSE 0 END) AS answered_calls,
                COALESCE(SUM(CASE WHEN disposition = 'ANSWERED' THEN billsec ELSE 0 END), 0) AS total_duration,
                COALESCE(SUM(billable_duration), 0) AS total_billable,
                COALESCE(SUM(total_cost), 0) AS total_cost,
                COALESCE(SUM(reseller_cost), 0) AS total_reseller_cost,
                COALESCE(SUM(trunk_cost), 0) AS total_trunk_cost
            FROM call_records
            WHERE call_start BETWEEN ? AND ?
              AND user_id IS NOT NULL
            GROUP BY user_id, reseller_id
        ", [$date, $start, $end]);

        $count = $this->upsert('cdr_summary_daily', array_map(fn ($row) => [
            'user_id' => $row->user_id,
            'reseller_id' => $row->reseller_id,
            'date' => $date,
            'total_calls' => (int) $row->total_calls,
            'answered_calls' => (int) $row->answered_calls,
            'total_duration' => $row->total_duration,
            'total_billable' => $row->total_billable,
            'total_cost' => $row->total_cost,
            'total_reseller_cost' => $row->total_reseller_cost,
            'total_trunk_cost' => $row->total_trunk_cost,
        ] + $this->ratios($row), $rows), ['user_id', 'reseller_id', 'date']);

        $this->line("  Daily: {$count} user-day rows upserted.");
    }

    private function aggregateHourly(string $date, string $start, string $end): void
    {
        $rows = DB::select("
            SELECT
                user_id,
                reseller_id,
                DATE_FORMAT(call_start, '%Y-%m-%d %H:00:00') AS hour_start,
                COUNT(*) AS total_calls,
                SUM(CASE WHEN disposition = 'ANSWERED' AND duration > 0 THEN 1 ELSE 0 END) AS answered_calls,
                SUM(CASE WHEN disposition != 'ANSWERED' THEN 1 ELSE 0 END) AS failed_calls,
                COALESCE(SUM(CASE WHEN disposition = 'ANSWERED' THEN billsec ELSE 0 END), 0) AS total_duration,
                COALESCE(SUM(billable_duration), 0) AS total_billable,
                COALESCE(SUM(total_cost), 0) AS total_cost,
                COALESCE(SUM(reseller_cost), 0) AS total_reseller_cost,
                COALESCE(SUM(trunk_cost), 0) AS total_trunk_cost
            FROM call_records
            WHERE call_start BETWEEN ? AND ?
              AND user_id IS NOT NULL
            GROUP BY user_id, reseller_id, DATE_FORMAT(call_start, '%Y-%m-%d %H:00:00')
        ", [$start, $end]);

        $count = $this->upsert('cdr_summary_hourly', array_map(fn ($row) => [
            'user_id' => $row->user_id,
            'reseller_id' => $row->reseller_id,
            'hour_start' => $row->hour_start,
            'total_calls' => (int) $row->total_calls,
            'answered_calls' => (int) $row->answered_calls,
            'failed_calls' => (int) $row->failed_calls,
            'total_duration' => $row->total_duration,
            'total_billable' => $row->total_billable,
            'total_cost' => $row->total_cost,
            'total_reseller_cost' => $row->total_reseller_cost,
            'total_trunk_cost' => $row->total_trunk_cost,
        ] + $this->ratios($row), $rows), ['user_id', 'reseller_id', 'hour_start']);

        $this->line("  Hourly: {$count} user-hour rows upserted.");
    }

    /**
     * Outgoing calls per rated prefix and trunk (dashboard Top Destinations).
     * One row per (day, prefix, trunk), the table's key: grouping by the dialled
     * number as well let numbers overwrite each other. `destination` keeps the
     * prefix (the column is NOT NULL and no reader uses it).
     */
    private function aggregateDestination(string $date, string $start, string $end): void
    {
        $rows = DB::select("
            SELECT
                matched_prefix,
                outgoing_trunk_id,
                COUNT(*) AS total_calls,
                SUM(CASE WHEN disposition = 'ANSWERED' AND duration > 0 THEN 1 ELSE 0 END) AS answered_calls,
                COALESCE(SUM(CASE WHEN disposition = 'ANSWERED' THEN billsec ELSE 0 END), 0) AS total_duration,
                COALESCE(SUM(total_cost), 0) AS total_cost
            FROM call_records
            WHERE call_start BETWEEN ? AND ?
              AND call_flow IN ('sip_to_trunk', 'trunk_to_trunk')
              AND matched_prefix IS NOT NULL
            GROUP BY matched_prefix, outgoing_trunk_id
        ", [$start, $end]);

        $count = $this->upsert('cdr_summary_destination', array_map(fn ($row) => [
            'date' => $date,
            'matched_prefix' => $row->matched_prefix,
            'destination' => substr($row->matched_prefix, 0, 100),
            'outgoing_trunk_id' => $row->outgoing_trunk_id,
            'total_calls' => (int) $row->total_calls,
            'answered_calls' => (int) $row->answered_calls,
            'total_duration' => $row->total_duration,
            'total_cost' => $row->total_cost,
        ] + $this->ratios($row), $rows), ['date', 'matched_prefix', 'outgoing_trunk_id']);

        $this->line("  Destination: {$count} prefix-trunk rows upserted.");
    }

    /** ASR (%) and ACD (talk seconds per answered call) for one summary row. */
    private function ratios(object $row): array
    {
        $total = (int) $row->total_calls;
        $answered = (int) $row->answered_calls;

        return [
            'asr' => $total > 0 ? round($answered / $total * 100, 2) : null,
            'acd' => $answered > 0 ? round($row->total_duration / $answered, 2) : null,
        ];
    }

    /**
     * Insert-or-replace summary rows, 500 per statement in one transaction.
     * One statement per row cost ~34 s for a day of ~36,000 client-hours on RG,
     * almost all of it in per-row commits; batched it is about a second.
     * Every column except the unique key is overwritten, so a rerun replaces
     * the figures rather than adding to them.
     */
    private function upsert(string $table, array $rows, array $key): int
    {
        if ($rows === []) {
            return 0;
        }

        $now = now()->toDateTimeString();
        $rows = array_map(fn ($r) => $r + ['updated_at' => $now], $rows);
        $update = array_values(array_diff(array_keys($rows[0]), $key));

        DB::transaction(function () use ($table, $rows, $key, $update) {
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table($table)->upsert($chunk, $key, $update);
            }
        });

        return count($rows);
    }
}
