<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * System Settings → SIP: how the engine applies users.max_channels: the client
 * account's limit, all its SIP accounts together (checked after the SIP limit).
 * off | log (count + log "would reject", refuse nothing) | enforce.
 * Starts in "log" so real usage can be checked before anything is refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!DB::table('system_settings')->where('key', 'account_channel_limit_mode')->exists()) {
            DB::table('system_settings')->insert([
                'key' => 'account_channel_limit_mode',
                'value' => 'log',
                'type' => 'string',
                'group' => 'sip',
                'sort_order' => 51,
                'label' => 'Account channel limit',
                'description' => "How each client account's Max Channels (all its SIP accounts together) is applied to its outgoing calls. Log only counts and logs calls that would be refused; Enforce refuses them with 486 Busy. Takes effect within 15 seconds.",
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        Cache::forget('setting:account_channel_limit_mode');
    }

    public function down(): void
    {
        DB::table('system_settings')->where('key', 'account_channel_limit_mode')->delete();
        Cache::forget('setting:account_channel_limit_mode');
    }
};
