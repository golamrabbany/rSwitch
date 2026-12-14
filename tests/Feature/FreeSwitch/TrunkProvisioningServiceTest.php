<?php

namespace Tests\Feature\FreeSwitch;

use App\Models\Trunk;
use App\Services\FreeSwitch\EslClient;
use App\Services\TrunkProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Outgoing trunks become Sofia gateways: one XML file per trunk in the
 * external profile's gateway directory, named like the old PJSIP endpoint
 * (trunk-{direction}-{id}) so routing and CDR trunk ids are unchanged.
 * Incoming IPs come from the ACL the engine serves, so every change ends in reloadacl.
 */
class TrunkProvisioningServiceTest extends TestCase
{
    use RefreshDatabase;

    private FakeEslClient $esl;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/gateways-'.uniqid());
        File::ensureDirectoryExists($this->dir);
        config(['freeswitch.gateway_dir' => $this->dir]);
        $this->esl = new FakeEslClient();
        $this->app->instance(EslClient::class, $this->esl);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function service(): TrunkProvisioningService
    {
        return $this->app->make(TrunkProvisioningService::class);
    }

    private function rgTrunk(array $overrides = []): Trunk
    {
        return Trunk::factory()->create(array_merge([
            'direction' => 'both', 'host' => '10.246.31.4', 'port' => 5060,
            'from_domain' => '10.246.31.4', 'codec_allow' => 'g729,alaw,ulaw',
            'username' => null, 'password' => null, 'register' => false,
        ], $overrides));
    }

    private function gatewayParams(string $file): array
    {
        $xml = simplexml_load_string(File::get($file), 'SimpleXMLElement', LIBXML_NONET);
        $params = [];
        foreach ($xml->gateway->param as $p) {
            $params[(string) $p['name']] = (string) $p['value'];
        }

        return ['name' => (string) $xml->gateway['name'], 'params' => $params];
    }

    public function test_trunk_gateway_xml(): void
    {
        $trunk = $this->rgTrunk();
        $id = "trunk-both-{$trunk->id}";

        $this->service()->provision($trunk);

        $gw = $this->gatewayParams("{$this->dir}/{$id}.xml");
        $this->assertSame($id, $gw['name']);
        $this->assertSame('10.246.31.4:5060', $gw['params']['proxy']);
        $this->assertSame('10.246.31.4', $gw['params']['from-domain']);
        $this->assertSame('G729,PCMA,PCMU', $gw['params']['codec-prefs']);
        $this->assertSame('false', $gw['params']['register']);
        $this->assertSame('true', $gw['params']['caller-id-in-from']);
        $this->assertSame('0', $gw['params']['ping']);
        $this->assertArrayNotHasKey('password', $gw['params']);
        $this->assertSame([
            "sofia profile external killgw {$id}",
            'sofia profile external rescan',
            'reloadacl',
        ], $this->esl->commands);
    }

    public function test_trunk_with_credentials_and_registration(): void
    {
        $trunk = $this->rgTrunk(['username' => 'acct', 'password' => 'p<&"w', 'register' => true]);

        $this->service()->provision($trunk);

        $gw = $this->gatewayParams("{$this->dir}/trunk-both-{$trunk->id}.xml");
        $this->assertSame('acct', $gw['params']['username']);
        $this->assertSame('p<&"w', $gw['params']['password']);
        $this->assertSame('true', $gw['params']['register']);
        // The file holds the trunk password: not world-readable.
        $this->assertSame('0640', substr(sprintf('%o', fileperms("{$this->dir}/trunk-both-{$trunk->id}.xml")), -4));
    }

    public function test_incoming_only_trunk_writes_no_gateway_but_reloads_acl(): void
    {
        $trunk = $this->rgTrunk(['direction' => 'incoming']);

        $this->service()->provision($trunk);

        $this->assertSame([], File::files($this->dir));
        $this->assertSame(['reloadacl'], $this->esl->commands);
    }

    public function test_deprovision_removes_gateway_file(): void
    {
        $trunk = $this->rgTrunk();
        $this->service()->provision($trunk);
        $this->esl->commands = [];

        $this->service()->deprovision($trunk);

        $this->assertFileDoesNotExist("{$this->dir}/trunk-both-{$trunk->id}.xml");
        $this->assertSame(["sofia profile external killgw trunk-both-{$trunk->id}", 'reloadacl'], $this->esl->commands);
    }

    public function test_provision_all_removes_stale_gateways(): void
    {
        $active = $this->rgTrunk();
        File::put("{$this->dir}/trunk-outgoing-999.xml", '<include/>');
        File::put("{$this->dir}/not-a-trunk.txt", 'keep');

        $this->service()->provisionAll();

        $this->assertFileExists("{$this->dir}/trunk-both-{$active->id}.xml");
        $this->assertFileDoesNotExist("{$this->dir}/trunk-outgoing-999.xml");
        $this->assertFileExists("{$this->dir}/not-a-trunk.txt");
        $this->assertContains('sofia profile external killgw trunk-outgoing-999', $this->esl->commands);
    }

    public function test_is_provisioned(): void
    {
        $trunk = $this->rgTrunk();
        $this->assertFalse($this->service()->isProvisioned($trunk));
        $this->service()->provision($trunk);
        $this->assertTrue($this->service()->isProvisioned($trunk));

        $incoming = $this->rgTrunk(['direction' => 'incoming']);
        $this->assertTrue($this->service()->isProvisioned($incoming));
        $incoming->update(['status' => 'disabled']);
        $this->assertFalse($this->service()->isProvisioned($incoming->fresh()));
    }

    public function test_unchanged_gateway_is_not_killed(): void
    {
        $trunk = $this->rgTrunk();
        $this->service()->provision($trunk);
        $this->esl->commands = [];

        // max_channels is not part of the gateway: saving it must not touch FreeSWITCH's gateway.
        $trunk->update(['max_channels' => 600]);
        $this->service()->provision($trunk);
        $this->service()->provisionAll();

        $this->assertEmpty(array_filter($this->esl->commands, fn ($c) => str_contains($c, 'killgw')));
    }

    public function test_provision_all_reloads_a_changed_gateway(): void
    {
        $trunk = $this->rgTrunk();
        $this->service()->provisionAll();                 // new gateway: rescan only
        $this->assertEmpty(array_filter($this->esl->commands, fn ($c) => str_contains($c, 'killgw')));
        $this->esl->commands = [];

        $trunk->update(['host' => '10.246.31.9']);
        $this->service()->provisionAll();

        $id = "trunk-both-{$trunk->id}";
        $kill = array_search("sofia profile external killgw {$id}", $this->esl->commands, true);
        $rescan = array_search('sofia profile external rescan', $this->esl->commands, true);
        $this->assertNotFalse($kill, 'changed gateway must be killed so rescan re-reads it');
        $this->assertGreaterThan($kill, $rescan);
        $this->assertStringContainsString('10.246.31.9:5060', File::get("{$this->dir}/{$id}.xml"));
    }
}
