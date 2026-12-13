<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * days_of_week holds the admin form's day checkboxes as "mon,tue,...". At 20
 * characters only five days fit: six ("mon,tue,wed,thu,fri,sat", 23) or all
 * seven (27) failed to save with "Data too long". 30 fits all seven.
 * VARCHAR 20 -> 30 stays under 256 bytes in utf8mb4, so MySQL changes it in
 * place without rebuilding the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trunk_routes', function (Blueprint $table) {
            $table->string('days_of_week', 30)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('trunk_routes', function (Blueprint $table) {
            $table->string('days_of_week', 20)->nullable()->change();
        });
    }
};
