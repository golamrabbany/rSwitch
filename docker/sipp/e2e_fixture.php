<?php

/**
 * Test tenant for docker/sipp/run-e2e.sh, created through the real models and
 * provisioning services so FreeSWITCH is provisioned exactly as in production.
 *
 *   php docker/sipp/e2e_fixture.php up <carrier_ip> <carrier503_ip>   prints shell assignments
 *   php docker/sipp/e2e_fixture.php balance <amount>                 sets the test client's balance
 *   php docker/sipp/e2e_fixture.php broadcast <simple|survey> <ring_timeout>   one-number broadcast
 *   php docker/sipp/e2e_fixture.php down                             removes everything it created
 *
 * Everything is isolated from real data: destination prefix 999 (untouched by BD
 * MNP), SIP users 7770001/7770002, DID 09610000001, names prefixed "E2E ".
 * The ids of every created row are kept in storage/framework/testing/e2e-state.json.
 */

use App\Models\Did;
use App\Models\Rate;
use App\Models\RateGroup;
use App\Models\SipAccount;
use App\Models\Trunk;
use App\Models\TrunkRoute;
use App\Models\User;
use App\Services\SipProvisioningService;
use App\Services\TrunkProvisioningService;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$statePath = storage_path('framework/testing/e2e-state.json');
$action = $argv[1] ?? '';

function state(string $path): array
{
    return is_file($path) ? json_decode(file_get_contents($path), true) : [];
}

if ($action === 'up') {
    [$carrierIp, $carrier503Ip] = [$argv[2] ?? '', $argv[3] ?? ''];
    if (! filter_var($carrierIp, FILTER_VALIDATE_IP) || ! filter_var($carrier503Ip, FILTER_VALIDATE_IP)) {
        fwrite(STDERR, "usage: up <carrier_ip> <carrier503_ip>\n");
        exit(2);
    }
    if (is_file($statePath)) {
        fwrite(STDERR, "e2e tenant already exists; run 'down' first\n");
        exit(2);
    }

    $s = DB::transaction(function () use ($carrierIp, $carrier503Ip) {
        $admin = User::where('role', 'super_admin')->orderBy('id')->firstOrFail();

        $resellerRates = RateGroup::factory()->create(['name' => 'E2E reseller rates', 'created_by' => $admin->id]);
        $clientRates = RateGroup::factory()->create(['name' => 'E2E client rates', 'created_by' => $admin->id]);
        foreach ([[$resellerRates, '0.010000'], [$clientRates, '0.020000']] as [$group, $perMinute]) {
            Rate::factory()->create([
                'rate_group_id' => $group->id, 'prefix' => '999', 'destination' => 'E2E test',
                'rate_per_minute' => $perMinute, 'min_duration' => 0, 'billing_increment' => 1,
            ]);
            // Phone-to-phone: the engine's rate gate runs before its P2P check, so a
            // dialled SIP username (777xxxx) must match a rate to reach it (as on RG).
            Rate::factory()->create([
                'rate_group_id' => $group->id, 'prefix' => '777', 'destination' => 'E2E P2P',
                'rate_per_minute' => $perMinute, 'min_duration' => 0, 'billing_increment' => 1,
            ]);
        }

        $reseller = User::factory()->reseller()->create([
            'name' => 'E2E reseller', 'email' => 'e2e-reseller@example.test', 'username' => 'e2e-reseller',
            'balance' => '1000.0000', 'billing_type' => 'prepaid', 'rate_group_id' => $resellerRates->id,
        ]);
        $client = User::factory()->client()->create([
            'name' => 'E2E client', 'email' => 'e2e-client@example.test', 'username' => 'e2e-client',
            'parent_id' => $reseller->id, 'balance' => '100.0000', 'billing_type' => 'prepaid',
            'rate_group_id' => $clientRates->id,
        ]);

        $sipA = SipAccount::factory()->create([
            'user_id' => $client->id, 'username' => '7770001', 'password' => 'e2eSecretA1x',
            'auth_type' => 'password', 'caller_id_number' => '7770001', 'allow_recording' => false,
        ]);
        $sipB = SipAccount::factory()->create([
            'user_id' => $client->id, 'username' => '7770002', 'password' => 'e2eSecretB2x',
            'auth_type' => 'password', 'caller_id_number' => '7770002', 'allow_recording' => true,
        ]);

        $trunkFields = ['direction' => 'both', 'port' => 5060, 'username' => null, 'password' => null,
            'register' => false, 'codec_allow' => 'ulaw,alaw,g729', 'status' => 'active'];
        $trunk = Trunk::factory()->create($trunkFields + ['name' => 'E2E carrier', 'host' => $carrierIp]);
        $trunk503 = Trunk::factory()->create($trunkFields + ['name' => 'E2E carrier 503', 'host' => $carrier503Ip]);

        $routes = [
            // Generic route for 999...; longer prefixes below win over it.
            TrunkRoute::factory()->create(['trunk_id' => $trunk->id, 'prefix' => '999', 'priority' => 5]),
            // 9995...: primary always fails (503), failover answers.
            TrunkRoute::factory()->create(['trunk_id' => $trunk503->id, 'prefix' => '9995', 'priority' => 1]),
            TrunkRoute::factory()->create(['trunk_id' => $trunk->id, 'prefix' => '9995', 'priority' => 2]),
            // 9997...: a route usable only UTC now+2h..+3h that dials with a '55' prefix.
            // Outside that window the call must use the generic '999' route instead (no
            // prefix). Same trunk, so trunk health cannot decide it.
            TrunkRoute::factory()->create(['trunk_id' => $trunk->id, 'prefix' => '9997', 'priority' => 1,
                'add_prefix' => '55',
                'timezone' => 'UTC',
                'time_start' => now('UTC')->addHours(2)->format('H:i:00'),
                'time_end' => now('UTC')->addHours(3)->format('H:i:00')]),
        ];

        $did = Did::factory()->create([
            'number' => '09610000001', 'provider' => 'E2E', 'trunk_id' => $trunk->id,
            'destination_type' => 'sip_account', 'destination_id' => $sipA->id,
            'assigned_to_user_id' => $client->id, 'status' => 'active',
        ]);

        return [
            'rate_groups' => [$resellerRates->id, $clientRates->id],
            'users' => [$client->id, $reseller->id],
            'sip_accounts' => [$sipA->id, $sipB->id],
            'trunks' => [$trunk->id, $trunk503->id],
            'routes' => array_map(fn ($r) => $r->id, $routes),
            'dids' => [$did->id],
        ];
    });

    @mkdir(dirname($statePath), 0775, true);
    file_put_contents($statePath, json_encode($s));

    $sip = app(SipProvisioningService::class);
    foreach (SipAccount::whereIn('id', $s['sip_accounts'])->get() as $acct) {
        $sip->provision($acct);
    }
    $trunks = app(TrunkProvisioningService::class);
    foreach (Trunk::whereIn('id', $s['trunks'])->get() as $t) {
        $trunks->provision($t);
    }

    [$trunkId, $trunk503Id] = $s['trunks'];
    echo "CLIENT_ID={$s['users'][0]}\nRESELLER_ID={$s['users'][1]}\n";
    echo "TRUNK_ID={$trunkId}\nTRUNK503_ID={$trunk503Id}\n";
    echo "SIP_A=7770001\nSIP_A_PW=e2eSecretA1x\nSIP_B=7770002\nSIP_B_PW=e2eSecretB2x\nDID=09610000001\n";
    exit(0);
}

if ($action === 'balance') {
    $s = state($statePath);
    User::whereKey($s['users'][0] ?? 0)->update(['balance' => $argv[2] ?? '0']);
    exit(0);
}

if ($action === 'broadcast') {
    // A one-number broadcast to 99912345 for the test client, voice file e2e_voice
    // (run-e2e.sh writes e2e_voice.wav into the voice volume).
    $s = state($statePath);
    [$type, $ringTimeout] = [$argv[2] ?? 'simple', (int) ($argv[3] ?? 30)];
    $client = User::findOrFail($s['users'][0]);
    $admin = User::where('role', 'super_admin')->orderBy('id')->firstOrFail();
    $voiceId = $s['voice_file'] ?? DB::table('voice_files')->insertGetId([
        'user_id' => $client->id, 'name' => 'E2E voice', 'original_filename' => 'e2e.wav',
        'file_path' => 'e2e/e2e.wav', 'format' => 'wav', 'file_path_asterisk' => 'e2e_voice',
        'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $survey = $type === 'survey' ? json_encode(['version' => 2, 'questions' => [[
        'type' => 'question', 'key' => 'q1', 'voice_file_path' => 'e2e_voice',
        'max_digits' => 1, 'timeout' => 8, 'max_retries' => 0, 'options' => ['1' => 'yes'],
    ]]]) : null;
    $bid = DB::table('broadcasts')->insertGetId([
        'user_id' => $client->id, 'created_by' => $admin->id, 'name' => "E2E {$type}",
        'type' => $type, 'phone_list_type' => 'manual', 'voice_file_id' => $voiceId,
        'sip_account_id' => $s['sip_accounts'][0], 'caller_id_number' => '0960',
        'max_concurrent' => 5, 'retry_attempts' => 0, 'retry_delay' => 60, 'ring_timeout' => $ringTimeout,
        'survey_config' => $survey, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $nid = DB::table('broadcast_numbers')->insertGetId([
        'broadcast_id' => $bid, 'phone_number' => '99912345', 'status' => 'pending',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $s['voice_file'] = $voiceId;
    $s['broadcasts'][] = $bid;
    file_put_contents($statePath, json_encode($s));
    echo "BROADCAST_ID={$bid}\nNUMBER_ID={$nid}\n";
    exit(0);
}

if ($action === 'down') {
    $s = state($statePath);
    if (! $s) {
        exit(0);
    }
    $sip = app(SipProvisioningService::class);
    foreach (SipAccount::whereIn('id', $s['sip_accounts'])->get() as $acct) {
        $sip->deprovision($acct, skipReload: true);
    }
    $trunks = app(TrunkProvisioningService::class);
    foreach (Trunk::whereIn('id', $s['trunks'])->get() as $t) {
        $trunks->deprovision($t);
    }

    DB::transaction(function () use ($s) {
        DB::table('broadcast_numbers')->whereIn('broadcast_id', $s['broadcasts'] ?? [])->delete();
        DB::table('broadcasts')->whereIn('id', $s['broadcasts'] ?? [])->delete();
        DB::table('voice_files')->where('id', $s['voice_file'] ?? 0)->delete();
        DB::table('call_records')->whereIn('user_id', $s['users'])
            ->where('call_start', '>=', now()->subDay())->delete();
        DB::table('transactions')->whereIn('user_id', $s['users'])->delete();
        DB::table('dids')->whereIn('id', $s['dids'])->delete();
        DB::table('trunk_routes')->whereIn('id', $s['routes'])->delete();
        DB::table('trunks')->whereIn('id', $s['trunks'])->delete();
        DB::table('sip_accounts')->whereIn('id', $s['sip_accounts'])->delete();
        // Client before reseller (parent_id), then the rate groups they used.
        DB::table('users')->whereIn('id', $s['users'])->orderByDesc('parent_id')->get()
            ->each(fn ($u) => DB::table('users')->where('id', $u->id)->delete());
        DB::table('rates')->whereIn('rate_group_id', $s['rate_groups'])->delete();
        DB::table('rate_groups')->whereIn('id', $s['rate_groups'])->delete();
    });
    $sip->reloadSwitch();
    unlink($statePath);
    exit(0);
}

fwrite(STDERR, "usage: up <carrier_ip> <carrier503_ip> | balance <amount> | down\n");
exit(2);
