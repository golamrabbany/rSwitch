<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The exact SIP accounts the KYC API created. List and password reset are limited to these,
 * so a SIP account an admin later adds by hand to a KYC client is never touched by the API.
 * A separate table (not a column on sip_accounts) keeps DDL off a table FreeSWITCH reads live.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kyc_api_sip_accounts', function (Blueprint $table) {
            $table->foreignId('sip_account_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignId('kyc_api_account_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kyc_api_sip_accounts');
    }
};
