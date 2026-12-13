<?php

namespace Tests\Feature\FreeSwitch;

use App\Models\Trunk;
use App\Services\FreeSwitch\EslClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * trunk:health-check probes FreeSWITCH gateways (was AMI PJSIPQualify). The
 * up/down/auto-disable bookkeeping is unchanged.
 */
class TrunkHealthCheckTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string,string> $gateways gateway name => Status value */
    private function esl(array $gateways, bool $down = false): void
    {
        $this->app->instance(EslClient::class, new class($gateways, $down) extends EslClient {
            public function __construct(private array $gateways, private bool $down)
            {
                parent::__construct('fake', 0, 'fake');
            }

            public function api(string $command): string
            {
                if ($this->down) {
                    throw new \RuntimeException('down');
                }
                if ($command === 'status') {
                    return "UP 0 years, 0 days\n";
                }
                if (preg_match('/^sofia status gateway (\S+)$/', $command, $m)) {
                    return isset($this->gateways[$m[1]])
                        ? "Name    \t{$m[1]}\nState   \tNOREG\nStatus  \t{$this->gateways[$m[1]]}\n"
                        : "Invalid Gateway!\n";
                }

                return '';
            }
        });
    }

    private function trunk(array $attrs = []): Trunk
    {
        return Trunk::factory()->create(array_merge(
            ['direction' => 'both', 'health_check' => true, 'status' => 'active',
                'health_status' => 'unknown', 'health_fail_count' => 0, 'health_auto_disable_threshold' => 2],
            $attrs
        ));
    }

    private function run_check(): int
    {
        return $this->artisan('trunk:health-check')->run();
    }

    public function test_gateway_up_marks_trunk_up(): void
    {
        $t = $this->trunk();
        $this->esl(["trunk-both-{$t->id}" => 'UP']);
        $this->run_check();
        $t->refresh();
        $this->assertSame('up', $t->health_status);
        $this->assertSame(0, $t->health_fail_count);
        $this->assertNotNull($t->health_last_up_at);
    }

    public function test_gateway_down_counts_a_failure_then_auto_disables(): void
    {
        $t = $this->trunk();
        $this->esl(["trunk-both-{$t->id}" => 'DOWN']);
        $this->run_check();
        $this->assertSame(['down', 1, 'active'], [$t->fresh()->health_status, $t->fresh()->health_fail_count, $t->fresh()->status]);
        $this->run_check();
        $this->assertSame('auto_disabled', $t->fresh()->status);
    }

    public function test_missing_gateway_is_down(): void
    {
        $t = $this->trunk();
        $this->esl([]);
        $this->run_check();
        $this->assertSame('down', $t->fresh()->health_status);
    }

    public function test_incoming_only_trunk_is_up_without_a_gateway(): void
    {
        $t = $this->trunk(['direction' => 'incoming']);
        $this->esl([]);
        $this->run_check();
        $this->assertSame('up', $t->fresh()->health_status);
    }

    public function test_auto_disabled_trunk_recovers(): void
    {
        $t = $this->trunk(['status' => 'auto_disabled', 'health_fail_count' => 5]);
        $this->esl(["trunk-both-{$t->id}" => 'UP']);
        $this->run_check();
        $this->assertSame(['active', 'up'], [$t->fresh()->status, $t->fresh()->health_status]);
    }

    public function test_freeswitch_unreachable_changes_nothing(): void
    {
        $t = $this->trunk(['health_status' => 'up']);
        $this->esl([], down: true);
        $this->assertSame(1, $this->run_check());
        $this->assertSame(['up', 0], [$t->fresh()->health_status, $t->fresh()->health_fail_count]);
    }
}
