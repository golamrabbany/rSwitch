<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The domain put in the From header of calls out through a trunk. Under Asterisk
 * it was set by hand on ps_endpoints.from_domain (RG: 10.246.31.4 for trunk-both-4);
 * FreeSWITCH gateways are generated from the trunks table, so it lives here now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trunks', function (Blueprint $table) {
            $table->string('from_domain', 255)->nullable()->after('port');
        });
    }

    public function down(): void
    {
        Schema::table('trunks', function (Blueprint $table) {
            $table->dropColumn('from_domain');
        });
    }
};
