<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * API users log in with username + password and get a JWT; request signing is gone. Existing rows get
 * a username from their name and NO password (an admin sets one before the user can log in).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kyc_api_clients', function (Blueprint $table) {
            $table->string('username', 50)->nullable()->after('name');
            $table->string('password')->nullable()->after('username');
            $table->unsignedInteger('token_version')->default(1)->after('password');
        });

        $taken = [];
        foreach (DB::table('kyc_api_clients')->orderBy('id')->get(['id', 'name']) as $row) {
            $base = Str::limit(Str::slug($row->name, '_'), 45, '');
            $base = strlen($base) >= 3 ? $base : 'kyc_api_' . $row->id;
            $name = $base;
            for ($n = 2; in_array($name, $taken, true); $n++) {
                $name = $base . '_' . $n;
            }
            $taken[] = $name;
            DB::table('kyc_api_clients')->where('id', $row->id)->update(['username' => $name]);
        }

        Schema::table('kyc_api_clients', function (Blueprint $table) {
            $table->string('username', 50)->nullable(false)->change();
            $table->unique('username');
            $table->dropUnique(['token_sha256']);
            $table->dropColumn(['token_sha256', 'signing_secret']);
        });
    }

    public function down(): void
    {
        Schema::table('kyc_api_clients', function (Blueprint $table) {
            $table->char('token_sha256', 64)->nullable()->unique()->after('name');
            $table->text('signing_secret')->nullable()->after('token_sha256');
            $table->dropUnique(['username']);
            $table->dropColumn(['username', 'password', 'token_version']);
        });
    }
};
