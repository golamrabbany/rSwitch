<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * cdr:aggregate groups calls by (client, reseller) but the summary tables were
 * unique on (client, day/hour): when a client changed reseller mid-day the second
 * group overwrote the first. On 14 Dec (15,002 clients moved at 15:37) that hid
 * 75,119 of 130,596 calls from the daily report. Make the reseller part of the key.
 *
 * reseller_id is nullable and a unique index treats NULLs as distinct, which would
 * let every rerun add another row for clients without a reseller: the key uses
 * IFNULL(reseller_id, 0) (a MySQL 8 functional key part). The new key is added
 * before the old one is dropped, so the table is never without a unique key.
 */
return new class extends Migration
{
    private const KEYS = [
        'cdr_summary_daily' => ['old' => 'idx_user_date', 'new' => 'uniq_user_reseller_date', 'col' => 'date'],
        'cdr_summary_hourly' => ['old' => 'idx_user_hour', 'new' => 'uniq_user_reseller_hour', 'col' => 'hour_start'],
    ];

    public function up(): void
    {
        foreach (self::KEYS as $table => $k) {
            if (!$this->hasIndex($table, $k['new'])) {
                DB::statement("ALTER TABLE `{$table}` ADD UNIQUE KEY `{$k['new']}` (`user_id`, (IFNULL(`reseller_id`, 0)), `{$k['col']}`)");
            }
            if ($this->hasIndex($table, $k['old'])) {
                DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$k['old']}`");
            }
        }
    }

    public function down(): void
    {
        // Only possible while no client has two resellers on one day/hour.
        foreach (self::KEYS as $table => $k) {
            if (!$this->hasIndex($table, $k['old'])) {
                DB::statement("ALTER TABLE `{$table}` ADD UNIQUE KEY `{$k['old']}` (`user_id`, `{$k['col']}`)");
            }
            if ($this->hasIndex($table, $k['new'])) {
                DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$k['new']}`");
            }
        }
    }

    private function hasIndex(string $table, string $index): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)->where('INDEX_NAME', $index)->exists();
    }
};
