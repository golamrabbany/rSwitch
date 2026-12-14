<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * cdr_summary_destination is unique on (date, matched_prefix, outgoing_trunk_id),
 * but outgoing_trunk_id is NULL for calls refused before a trunk was chosen, and a
 * unique index treats NULLs as distinct: every 5-minute rerun would add another
 * row. Key on IFNULL(outgoing_trunk_id, 0) instead (MySQL 8 functional key part).
 * The table has always been empty on RG (cdr:aggregate filtered a call_flow no
 * call has), so this is instant there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!$this->hasIndex('uniq_date_prefix_trunk')) {
            DB::statement('ALTER TABLE `cdr_summary_destination` ADD UNIQUE KEY `uniq_date_prefix_trunk` (`date`, `matched_prefix`, (IFNULL(`outgoing_trunk_id`, 0)))');
        }
        if ($this->hasIndex('idx_date_prefix_trunk')) {
            DB::statement('ALTER TABLE `cdr_summary_destination` DROP INDEX `idx_date_prefix_trunk`');
        }
    }

    public function down(): void
    {
        if (!$this->hasIndex('idx_date_prefix_trunk')) {
            DB::statement('ALTER TABLE `cdr_summary_destination` ADD UNIQUE KEY `idx_date_prefix_trunk` (`date`, `matched_prefix`, `outgoing_trunk_id`)');
        }
        if ($this->hasIndex('uniq_date_prefix_trunk')) {
            DB::statement('ALTER TABLE `cdr_summary_destination` DROP INDEX `uniq_date_prefix_trunk`');
        }
    }

    private function hasIndex(string $index): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'cdr_summary_destination')->where('INDEX_NAME', $index)->exists();
    }
};
