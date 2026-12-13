<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FreeSWITCH reports talk time in milliseconds. billsec stays whole seconds
 * rounded down (what the customer is billed on); billmsec keeps the exact value
 * so trunk cost can round UP like the carrier (python-services
 * billing.cost_basis.trunk_billable_seconds) instead of Asterisk's +1 estimate.
 * NULL on Asterisk-era rows. Nullable and last, so MySQL adds it instantly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('call_records', function (Blueprint $table) {
            $table->unsignedInteger('billmsec')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('call_records', function (Blueprint $table) {
            $table->dropColumn('billmsec');
        });
    }
};
