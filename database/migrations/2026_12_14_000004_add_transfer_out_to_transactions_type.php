<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reseller → client balance transfer writes the reseller's debit as type
 * 'transfer_out' (since a82d89d, Mar 2026) but the ENUM never had it: every
 * transfer failed with "Data truncated for column 'type'".
 *
 * Reads the live ENUM and appends 'transfer_out' LAST only when missing, so any
 * value added by hand on a server is kept, and the change stays metadata-only
 * (no table rebuild, no long lock).
 */
return new class extends Migration
{
    private function values(): array
    {
        $type = DB::selectOne(
            "SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'transactions' AND COLUMN_NAME = 'type'"
        )->t;
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $type, $m);

        return $m[1];
    }

    private function setValues(array $values): void
    {
        $list = implode(', ', array_map(fn ($v) => DB::getPdo()->quote($v), $values));
        DB::statement("ALTER TABLE transactions MODIFY COLUMN type ENUM({$list}) NOT NULL");
    }

    public function up(): void
    {
        $values = $this->values();
        if (!in_array('transfer_out', $values, true)) {
            $this->setValues([...$values, 'transfer_out']);
        }
    }

    public function down(): void
    {
        if (DB::table('transactions')->where('type', 'transfer_out')->exists()) {
            return; // rows use it: keep the value
        }
        $this->setValues(array_values(array_diff($this->values(), ['transfer_out'])));
    }
};
