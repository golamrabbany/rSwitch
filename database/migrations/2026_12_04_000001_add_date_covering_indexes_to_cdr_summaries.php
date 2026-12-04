<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin reports and the dashboard read the summary tables by date range only, but the
 * tables were indexed by (user_id, …) / (reseller_id, …) — so each page scanned the whole
 * table (1.9 M hourly rows for "today"). These indexes start with the date and carry the
 * summed columns, so MySQL reads only the requested range, from the index alone.
 *
 * Built online (ALGORITHM=INPLACE, LOCK=NONE): cdr:aggregate keeps writing meanwhile, and
 * nothing on the call path touches these tables.
 */
return new class extends Migration
{
    private const HOURLY = ['hour_start', 'total_calls', 'answered_calls', 'failed_calls', 'total_duration'];

    private const DAILY = ['date', 'reseller_id', 'total_calls', 'answered_calls', 'total_duration',
        'total_billable', 'total_cost', 'total_reseller_cost', 'total_trunk_cost'];

    public function up(): void
    {
        $this->add('cdr_summary_hourly', 'idx_hour_cover', self::HOURLY);
        $this->add('cdr_summary_daily', 'idx_date_cover', self::DAILY);
    }

    public function down(): void
    {
        Schema::table('cdr_summary_hourly', fn ($t) => $t->dropIndex('idx_hour_cover'));
        Schema::table('cdr_summary_daily', fn ($t) => $t->dropIndex('idx_date_cover'));
    }

    private function add(string $table, string $name, array $columns): void
    {
        if (DB::getDriverName() === 'mysql') {
            $cols = implode(', ', array_map(fn ($c) => "`$c`", $columns));
            DB::statement("ALTER TABLE `$table` ADD INDEX `$name` ($cols), ALGORITHM=INPLACE, LOCK=NONE");

            return;
        }
        Schema::table($table, fn ($t) => $t->index($columns, $name));
    }
};
