<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 'signup_credit': the signup balance a new KYC-API client receives (System Settings > KYC API).
 * Appended LAST on purpose: adding a value at the end of an ENUM is a metadata-only change in
 * MySQL 8, so it does not rebuild or lock the transactions table.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            ALTER TABLE transactions
            MODIFY COLUMN type ENUM(
                'topup',
                'call_charge',
                'did_charge',
                'refund',
                'adjustment',
                'invoice_payment',
                'payment_failed',
                'payment_cancelled',
                'daily_call_charge',
                'daily_reseller_charge',
                'signup_credit'
            ) NOT NULL
        ");
    }

    public function down(): void
    {
        DB::statement("
            ALTER TABLE transactions
            MODIFY COLUMN type ENUM(
                'topup',
                'call_charge',
                'did_charge',
                'refund',
                'adjustment',
                'invoice_payment',
                'payment_failed',
                'payment_cancelled',
                'daily_call_charge',
                'daily_reseller_charge'
            ) NOT NULL
        ");
    }
};
