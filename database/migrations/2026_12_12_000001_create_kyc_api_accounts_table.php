<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per KYC registration provisioned through /api/kyc. This table is how the API
 * recognises "its" customers: accounts that existed before the API are never in it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kyc_api_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 40)->unique();   // kyc-{registration id}
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('nid', 20)->index();
            $table->string('source', 150)->nullable();   // agent name or "Self sign-up"
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kyc_api_accounts');
    }
};
