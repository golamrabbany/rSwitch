<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * API users of /api/kyc: who may call it, from where, with which secrets. The token is kept only
 * as its SHA-256; the signing secret is encrypted with APP_KEY (it must be readable to check
 * signatures). Accounts the API creates point back to the API user that created them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kyc_api_clients', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->char('token_sha256', 64)->unique();
            $table->text('signing_secret');
            $table->json('allowed_ips');
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('kyc_api_accounts', function (Blueprint $table) {
            $table->foreignId('kyc_api_client_id')->nullable()->after('user_id')
                ->constrained('kyc_api_clients')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('kyc_api_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('kyc_api_client_id');
        });
        Schema::dropIfExists('kyc_api_clients');
    }
};
