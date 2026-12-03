<?php

namespace Tests\Feature\FreeSwitch;

use App\Models\SipAccount;
use App\Services\FreeSwitch\EslClient;
use App\Services\SipProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * SIP accounts are no longer copied into Asterisk's ps_* tables: FreeSWITCH reads
 * them live from the engine (mod_xml_curl). Provisioning now only tells
 * FreeSWITCH to drop its cached copy, and reloads the ACL for IP-auth accounts.
 */
class SipProvisioningServiceTest extends TestCase
{
    use RefreshDatabase;

    private FakeEslClient $esl;

    protected function setUp(): void
    {
        parent::setUp();
        config(['freeswitch.domain' => 'rswitch.local']);
        $this->esl = new FakeEslClient();
        $this->app->instance(EslClient::class, $this->esl);
    }

    private function service(): SipProvisioningService
    {
        return $this->app->make(SipProvisioningService::class);
    }

    public function test_provision_password_account_flushes_cache(): void
    {
        $sip = SipAccount::factory()->create(['username' => '1001', 'auth_type' => 'password']);
        $before = DB::table('ps_endpoints')->count();

        $this->service()->provision($sip);

        // Always reloadacl: an account that just stopped being IP-auth must leave the ACL.
        $this->assertSame(['xml_flush_cache id 1001 rswitch.local', 'reloadacl'], $this->esl->commands);
        $this->assertSame($before, DB::table('ps_endpoints')->count());
    }

    public function test_provision_ip_account_reloads_acl(): void
    {
        $sip = SipAccount::factory()->create(['username' => '1002', 'auth_type' => 'ip', 'allowed_ips' => '1.2.3.4']);

        $this->service()->provision($sip);

        $this->assertSame(['xml_flush_cache id 1002 rswitch.local', 'reloadacl'], $this->esl->commands);
    }

    public function test_switching_away_from_ip_auth_reloads_acl(): void
    {
        $sip = SipAccount::factory()->create(['username' => '1007', 'auth_type' => 'ip', 'allowed_ips' => '1.2.3.4']);
        $sip->update(['auth_type' => 'password']);

        $this->service()->provision($sip->fresh());

        $this->assertContains('reloadacl', $this->esl->commands);
    }

    public function test_provision_skip_reload_does_not_reloadacl(): void
    {
        $sip = SipAccount::factory()->create(['username' => '1003', 'auth_type' => 'ip', 'allowed_ips' => '1.2.3.4']);

        $this->service()->provision($sip, skipReload: true);

        $this->assertSame(['xml_flush_cache id 1003 rswitch.local'], $this->esl->commands);
    }

    public function test_deprovision_kicks_registration(): void
    {
        $sip = SipAccount::factory()->create(['username' => '1004']);

        $this->service()->deprovision($sip);

        $this->assertSame([
            'xml_flush_cache id 1004 rswitch.local',
            'sofia profile internal flush_inbound_reg 1004@rswitch.local reboot',
            'reloadacl',
        ], $this->esl->commands);
    }

    public function test_reload_switch_reloads_acl(): void
    {
        $this->service()->reloadSwitch();

        $this->assertSame(['reloadacl'], $this->esl->commands);
    }

    public function test_esl_down_does_not_throw(): void
    {
        Log::spy();
        $this->esl->down = true;
        $sip = SipAccount::factory()->create(['username' => '1005']);

        $this->service()->provision($sip);
        $this->service()->deprovision($sip);
        $this->service()->reloadSwitch();

        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_username_with_spaces_is_not_sent_to_freeswitch(): void
    {
        // The username becomes part of an ESL command line; it must not smuggle a second argument.
        Log::spy();
        $sip = SipAccount::factory()->create(['username' => '1006 reloadxml']);

        $this->service()->provision($sip);

        $this->assertSame([], $this->esl->commands);
    }

    public function test_is_provisioned_follows_account_and_user_status(): void
    {
        $sip = SipAccount::factory()->create(['status' => 'active']);
        $this->assertTrue($this->service()->isProvisioned($sip));

        $sip->update(['status' => 'suspended']);
        $this->assertFalse($this->service()->isProvisioned($sip->fresh()));
    }
}
