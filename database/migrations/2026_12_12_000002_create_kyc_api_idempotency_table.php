<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * First response of each POST /api/kyc/accounts, kept 24 h (encrypted: it holds passwords)
 * so a retry after a timeout gets the same answer instead of a second account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kyc_api_idempotency', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->longText('response')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->timestamp('completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kyc_api_idempotency');
    }
};
