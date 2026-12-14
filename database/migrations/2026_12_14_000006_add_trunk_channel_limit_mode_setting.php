<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * System Settings → SIP: how the engine applies trunks.max_channels to outgoing
 * calls (python-services/call_control/channel_limit.py, realm rswitch_trunk).
 * off | log (count + log "would reject") | enforce (skip a full trunk for the next
 * one on the route; 486 Busy when none has room). Starts in "enforce": the user
 * asked for it, and the only trunk's 600 is about 4x its daily peak.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!DB::table('system_settings')->where('key', 'trunk_channel_limit_mode')->exists()) {
            DB::table('system_settings')->insert([
                'key' => 'trunk_channel_limit_mode',
                'value' => 'enforce',
                'type' => 'string',
                'group' => 'sip',
                'sort_order' => 52,
                'label' => 'Trunk channel limit',
                'description' => "How each trunk's Max Channels is applied to outgoing calls. A full trunk is skipped for the next trunk on the route; when none has room the call gets 486 Busy. Log only counts and logs. Takes effect within 15 seconds.",
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        Cache::forget('setting:trunk_channel_limit_mode');
    }

    public function down(): void
    {
        DB::table('system_settings')->where('key', 'trunk_channel_limit_mode')->delete();
        Cache::forget('setting:trunk_channel_limit_mode');
    }
};
