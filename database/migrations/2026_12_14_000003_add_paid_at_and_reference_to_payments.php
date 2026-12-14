<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adjust Balance → payments received outside the system (bank, bKash, cash...):
 * when the client actually paid, and the bank/wallet transaction reference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dateTime('paid_at')->nullable()->after('completed_at');
            $table->string('payment_reference', 100)->nullable()->after('paid_at');
            $table->index('payment_reference', 'idx_payment_reference');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('idx_payment_reference');
            $table->dropColumn(['paid_at', 'payment_reference']);
        });
    }
};
