<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\SipAccount;
use App\Models\User;
use App\Services\FreeSwitch\EslClient;
use Tests\Feature\FreeSwitch\FakeEslClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * SIP Accounts → "Bulk Edit": channels, P2P, recording, random CLI, forwarding,
 * status, codecs and account channels on selected accounts or all matching the
 * filter; untouched fields stay as-is.
 */
class SipBulkEditTest extends TestCase
{
    use RefreshDatabase;

    private User $super;
    private User $reseller;
    private User $client;
    private FakeEslClient $esl;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super_admin', 'admin', 'recharge_admin', 'reseller', 'client'] as $r) {
            Role::create(['name' => $r]);
        }
        $this->super = User::factory()->create(['role' => 'super_admin']);
        $this->super->assignRole('super_admin');
        $this->reseller = User::factory()->reseller()->create();
        $this->reseller->assignRole('reseller');
        $this->client = User::factory()->create(['role' => 'client', 'parent_id' => $this->reseller->id]);
        $this->client->assignRole('client');
        config(['freeswitch.domain' => 'rswitch.local']);
        $this->esl = new FakeEslClient();
        $this->app->instance(EslClient::class, $this->esl);
    }

    private function sip(?User $owner = null, array $attrs = []): SipAccount
    {
        return SipAccount::factory()->create($attrs + [
            'user_id' => ($owner ?? $this->client)->id,
            'max_channels' => 2, 'allow_p2p' => false, 'allow_recording' => false, 'random_caller_id' => false,
            'call_forward_enabled' => false, 'status' => 'active',
        ]);
    }

    private function bulk(array $body, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->super)->post(route('admin.sip-accounts.bulk-edit'), $body);
    }

    public function test_changes_only_the_picked_fields_on_selected_accounts(): void
    {
        $a = $this->sip(null, ['caller_id_number' => '111', 'allow_recording' => true]);
        $b = $this->sip();
        $other = $this->sip();

        $this->bulk(['mode' => 'selected', 'ids' => [$a->id, $b->id], 'max_channels' => 10, 'allow_p2p' => '1', 'allow_recording' => ''])
            ->assertSessionHas('success', 'Updated 2 SIP account(s).');

        foreach ([$a, $b] as $s) {
            $s->refresh();
            $this->assertSame(10, $s->max_channels);
            $this->assertTrue($s->allow_p2p);
        }
        $this->assertTrue($a->fresh()->allow_recording, '"No change" keeps the value');
        $this->assertFalse($b->fresh()->allow_recording);
        $this->assertSame('111', $a->fresh()->caller_id_number);
        $this->assertSame(2, $other->fresh()->max_channels);
        $this->assertFalse($other->fresh()->allow_p2p);
    }

    public function test_nothing_picked_changes_nothing(): void
    {
        $a = $this->sip();
        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'max_channels' => '', 'allow_p2p' => ''])
            ->assertSessionHas('error');
        $this->assertSame(0, AuditLog::where('action', 'sip_account.bulk_updated')->count());
    }

    public function test_all_matching_the_filter(): void
    {
        $otherReseller = User::factory()->reseller()->create();
        $otherClient = User::factory()->create(['role' => 'client', 'parent_id' => $otherReseller->id]);
        $mine = [$this->sip(), $this->sip(), $this->sip(null, ['status' => 'suspended'])];
        $theirs = $this->sip($otherClient);

        $this->bulk(['mode' => 'filter', 'filters' => ['reseller_id' => $this->reseller->id, 'status' => 'active'], 'allow_recording' => '1'])
            ->assertSessionHas('success', 'Updated 2 SIP account(s).');

        $this->assertTrue($mine[0]->fresh()->allow_recording);
        $this->assertTrue($mine[1]->fresh()->allow_recording);
        $this->assertFalse($mine[2]->fresh()->allow_recording, 'status filter respected');
        $this->assertFalse($theirs->fresh()->allow_recording);
    }

    public function test_forwarding_route_mode_and_disable_clears_destination(): void
    {
        $a = $this->sip();
        $b = $this->sip(null, ['call_forward_enabled' => true, 'call_forward_destination' => '01711000000']);

        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'forward' => 'enable',
            'call_forward_type' => 'cfnr', 'call_forward_dest_type' => 'route', 'call_forward_timeout' => 25])
            ->assertSessionHas('success');
        $a->refresh();
        $this->assertTrue($a->call_forward_enabled);
        $this->assertSame('route', $a->call_forward_dest_type);
        $this->assertSame('cfnr', $a->call_forward_type);
        $this->assertNull($a->call_forward_destination);
        $this->assertSame(25, (int) $a->call_forward_timeout);

        $this->bulk(['mode' => 'selected', 'ids' => [$b->id], 'forward' => 'disable'])->assertSessionHas('success');
        $this->assertFalse($b->fresh()->call_forward_enabled);
        $this->assertNull($b->fresh()->call_forward_destination);
    }

    public function test_forwarding_to_one_number_needs_the_number(): void
    {
        $a = $this->sip();
        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'forward' => 'enable',
            'call_forward_type' => 'cfu', 'call_forward_dest_type' => 'number'])
            ->assertSessionHasErrors('call_forward_destination');
        $this->assertFalse($a->fresh()->call_forward_enabled);

        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'forward' => 'enable',
            'call_forward_type' => 'cfu', 'call_forward_dest_type' => 'number', 'call_forward_destination' => '8801711000000'])
            ->assertSessionHas('success');
        $this->assertSame('8801711000000', $a->fresh()->call_forward_destination);
    }

    public function test_random_caller_id_is_super_admin_only(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->assignRole('admin');
        DB::table('admin_resellers')->insert(['admin_id' => $admin->id, 'reseller_id' => $this->reseller->id, 'created_at' => now(), 'updated_at' => now()]);
        $a = $this->sip();

        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'random_caller_id' => '1'], $admin)
            ->assertSessionHasErrors('random_caller_id');
        $this->assertFalse($a->fresh()->random_caller_id);

        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'random_caller_id' => '1'])->assertSessionHas('success');
        $this->assertTrue($a->fresh()->random_caller_id);
    }

    public function test_regular_admin_only_touches_accounts_in_scope(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->assignRole('admin');
        DB::table('admin_resellers')->insert(['admin_id' => $admin->id, 'reseller_id' => $this->reseller->id, 'created_at' => now(), 'updated_at' => now()]);
        $outsideReseller = User::factory()->reseller()->create();
        $outsideClient = User::factory()->create(['role' => 'client', 'parent_id' => $outsideReseller->id]);
        $mine = $this->sip();
        $foreign = $this->sip($outsideClient);

        $this->bulk(['mode' => 'selected', 'ids' => [$mine->id, $foreign->id], 'max_channels' => 7], $admin)
            ->assertSessionHas('success', 'Updated 1 SIP account(s).');
        $this->assertSame(7, $mine->fresh()->max_channels);
        $this->assertSame(2, $foreign->fresh()->max_channels);

        // All-matching with no filter: still only in scope.
        $this->bulk(['mode' => 'filter', 'max_channels' => 9], $admin)->assertSessionHas('success', 'Updated 1 SIP account(s).');
        $this->assertSame(2, $foreign->fresh()->max_channels);
    }

    public function test_audit_keeps_previous_values(): void
    {
        $a = $this->sip(null, ['max_channels' => 3]);
        $b = $this->sip(null, ['max_channels' => 4]);

        $this->bulk(['mode' => 'selected', 'ids' => [$a->id, $b->id], 'max_channels' => 10]);

        $log = AuditLog::where('action', 'sip_account.bulk_updated')->firstOrFail();
        $data = json_encode([$log->old_values, $log->new_values]);
        $this->assertStringContainsString('"3":[' . $a->id . ']', $data);
        $this->assertStringContainsString('"4":[' . $b->id . ']', $data);
    }

    public function test_list_renders_checkboxes_and_modal(): void
    {
        $a = $this->sip();
        $html = $this->actingAs($this->super)->get(route('admin.sip-accounts.index'))->assertOk()->getContent();

        $this->assertStringContainsString('value="' . $a->id . '" x-model.number="ids"', $html);
        $this->assertStringContainsString(route('admin.sip-accounts.bulk-edit'), $html);
        $this->assertStringContainsString('name="random_caller_id"', $html);
    }

    // --- status, codecs, account channels ---------------------------------------

    public function test_suspend_reaches_the_switch_and_signs_out_registered_phones(): void
    {
        $a = $this->sip(null, ['username' => '3001']);
        $b = $this->sip(null, ['username' => '3002']);
        $this->esl->replies['show registrations as json'] = json_encode(['rows' => [['reg_user' => '3001']]]);

        $this->bulk(['mode' => 'selected', 'ids' => [$a->id, $b->id], 'status' => 'suspended'])
            ->assertSessionHas('success', 'Updated 2 SIP account(s), 1 registered phone(s) signed out.');

        $this->assertSame(['suspended', 'suspended'], SipAccount::whereIn('id', [$a->id, $b->id])->pluck('status')->all());
        $this->assertSame([
            'xml_flush_cache', 'show registrations as json',
            'sofia profile internal flush_inbound_reg 3001@rswitch.local reboot', 'reloadacl',
        ], $this->esl->commands);
    }

    public function test_activate_flushes_the_switch_cache_without_signing_anyone_out(): void
    {
        $a = $this->sip(null, ['status' => 'suspended']);
        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'status' => 'active'])->assertSessionHas('success');
        $this->assertSame('active', $a->fresh()->status);
        $this->assertSame(['xml_flush_cache', 'reloadacl'], $this->esl->commands);
    }

    public function test_codecs_are_stored_in_the_offered_order_and_reach_the_switch(): void
    {
        $a = $this->sip(null, ['codec_allow' => 'ulaw,alaw,g729']);
        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'codec_allow' => ['g729', 'ulaw']])->assertSessionHas('success');
        $this->assertSame('ulaw,g729', $a->fresh()->codec_allow);
        $this->assertSame(['xml_flush_cache', 'reloadacl'], $this->esl->commands);
    }

    public function test_unknown_or_empty_codec_list_is_refused(): void
    {
        $a = $this->sip(null, ['codec_allow' => 'ulaw']);
        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'codec_allow' => ['opus']])->assertSessionHasErrors('codec_allow.0');
        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'codec_allow' => []])->assertSessionHasErrors('codec_allow');
        $this->assertSame('ulaw', $a->fresh()->codec_allow);
    }

    public function test_other_fields_do_not_touch_the_switch(): void
    {
        $a = $this->sip();
        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'allow_p2p' => '1', 'max_channels' => 5]);
        $this->assertSame([], $this->esl->commands);
    }

    public function test_account_channels_set_on_the_owning_client_accounts_only(): void
    {
        $other = User::factory()->create(['role' => 'client', 'parent_id' => $this->reseller->id, 'max_channels' => 10]);
        $this->client->update(['max_channels' => 10]);
        $a = $this->sip();
        $b = $this->sip();
        $untouched = $this->sip($other);

        $this->bulk(['mode' => 'selected', 'ids' => [$a->id, $b->id], 'account_max_channels' => 300])
            ->assertSessionHas('success', 'Set account channels to 300 on 1 client account(s).');

        $this->assertSame(300, (int) $this->client->fresh()->max_channels);
        $this->assertSame(10, (int) $other->fresh()->max_channels);
        $this->assertSame(2, (int) $a->fresh()->max_channels);   // SIP limit unchanged
        $log = AuditLog::where('action', 'sip_account.bulk_updated')->latest('id')->firstOrFail();
        $data = json_encode([$log->old_values, $log->new_values]);
        $this->assertStringContainsString('"previous_account_max_channels":{"10":[' . $this->client->id . ']}', $data);
        $this->assertSame([], $this->esl->commands);
    }

    public function test_account_channels_range(): void
    {
        $a = $this->sip();
        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'account_max_channels' => 0])->assertSessionHasErrors('account_max_channels');
        $this->bulk(['mode' => 'selected', 'ids' => [$a->id], 'account_max_channels' => 1001])->assertSessionHasErrors('account_max_channels');
    }

    public function test_modal_offers_the_new_options(): void
    {
        $this->sip();
        $html = $this->actingAs($this->super)->get(route('admin.sip-accounts.index'))->assertOk()->getContent();
        $this->assertStringContainsString('name="account_max_channels"', $html);
        $this->assertStringContainsString('name="status"', $html);
        $this->assertStringContainsString('name="codec_allow[]"', $html);
    }

    // --- range of SIP numbers ----------------------------------------------------

    public function test_range_selects_same_length_numbers_between_from_and_to(): void
    {
        $in1 = $this->sip(null, ['username' => '09603100000']);
        $in2 = $this->sip(null, ['username' => '09603100500']);
        $edge = $this->sip(null, ['username' => '09603101999']);
        $above = $this->sip(null, ['username' => '09603102000']);
        $shorter = $this->sip(null, ['username' => '9603100100']);   // 10 digits: not in an 11-digit range

        $this->bulk(['mode' => 'range', 'range_from' => '09603100000', 'range_to' => '09603101999', 'max_channels' => 6])
            ->assertSessionHas('success', 'Updated 3 SIP account(s).');

        foreach ([$in1, $in2, $edge] as $sip) {
            $this->assertSame(6, $sip->fresh()->max_channels);
        }
        $this->assertSame(2, $above->fresh()->max_channels);
        $this->assertSame(2, $shorter->fresh()->max_channels);
    }

    public function test_range_count_preview(): void
    {
        $this->sip(null, ['username' => '09603100001']);
        $this->sip(null, ['username' => '09603100002']);
        $this->sip(null, ['username' => '09603199999']);

        $this->actingAs($this->super)->postJson(route('admin.sip-accounts.bulk-edit.count'),
            ['mode' => 'range', 'range_from' => '09603100000', 'range_to' => '09603100009'])
            ->assertOk()->assertExactJson(['count' => 2]);
    }

    public function test_range_must_be_same_length_and_in_order(): void
    {
        $a = $this->sip(null, ['username' => '09603100001']);
        $this->bulk(['mode' => 'range', 'range_from' => '09603100000', 'range_to' => '0960310009', 'max_channels' => 6])
            ->assertSessionHasErrors('range_to');
        $this->bulk(['mode' => 'range', 'range_from' => '09603100009', 'range_to' => '09603100000', 'max_channels' => 6])
            ->assertSessionHasErrors('range_to');
        $this->bulk(['mode' => 'range', 'range_from' => '0960310000x', 'range_to' => '09603100009', 'max_channels' => 6])
            ->assertSessionHasErrors('range_from');
        $this->assertSame(2, $a->fresh()->max_channels);
    }

    public function test_range_stays_in_the_admins_scope(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->assignRole('admin');
        DB::table('admin_resellers')->insert(['admin_id' => $admin->id, 'reseller_id' => $this->reseller->id, 'created_at' => now(), 'updated_at' => now()]);
        $outsideClient = User::factory()->create(['role' => 'client', 'parent_id' => User::factory()->reseller()->create()->id]);
        $mine = $this->sip(null, ['username' => '09603100001']);
        $foreign = $this->sip($outsideClient, ['username' => '09603100002']);

        $this->bulk(['mode' => 'range', 'range_from' => '09603100000', 'range_to' => '09603100009', 'max_channels' => 7], $admin)
            ->assertSessionHas('success', 'Updated 1 SIP account(s).');
        $this->assertSame(7, $mine->fresh()->max_channels);
        $this->assertSame(2, $foreign->fresh()->max_channels);
    }
}
