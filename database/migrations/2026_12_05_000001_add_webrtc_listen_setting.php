<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (!DB::table('system_settings')->where('key', 'webrtc_listen_enabled')->exists()) {
            DB::table('system_settings')->insert([
                'key' => 'webrtc_listen_enabled',
                'value' => '0',
                'type' => 'boolean',
                'group' => 'listen',
                'sort_order' => 1,
                'label' => 'WebRTC live listening',
                'description' => 'Allow the super admin to listen to live calls from the browser over WebRTC.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        Cache::forget('setting:webrtc_listen_enabled');
    }

    public function down(): void
    {
        DB::table('system_settings')->where('key', 'webrtc_listen_enabled')->delete();
        Cache::forget('setting:webrtc_listen_enabled');
    }
};
