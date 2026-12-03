<?php

namespace Tests\Feature\FreeSwitch;

use App\Services\FreeSwitch\EslClient;
use App\Services\FreeSwitch\Registrations;
use Tests\TestCase;

/**
 * Fallback registration status for the SIP account pages, used when the engine's
 * /api/contacts/status is unreachable. Replaces `sudo rswitch-asterisk-status contacts`.
 */
class RegistrationsTest extends TestCase
{
    private function withEsl(string $reply, bool $down = false): Registrations
    {
        $esl = new class($reply, $down) extends EslClient {
            public array $commands = [];

            public function __construct(private string $reply, private bool $down)
            {
                parent::__construct('fake', 0, 'fake');
            }

            public function api(string $command): string
            {
                if ($this->down) {
                    throw new \RuntimeException('down');
                }
                $this->commands[] = $command;

                return $this->reply;
            }
        };
        $this->app->instance(EslClient::class, $esl);

        return $this->app->make(Registrations::class);
    }

    public function test_returns_registered_usernames_with_ip(): void
    {
        $regs = $this->withEsl(file_get_contents(__DIR__.'/fixtures/sofia_reg_one.xml'));

        $this->assertSame(
            ['7770001' => ['ip' => '172.18.0.9', 'status' => 'Avail']],
            $regs->forUsernames(['7770001', '7770002'])
        );
    }

    public function test_reads_sofias_table_not_the_core_one(): void
    {
        // `show registrations` keeps a phone after flush_inbound_reg; Sofia's table does not.
        $regs = $this->withEsl(file_get_contents(__DIR__.'/fixtures/sofia_reg_one.xml'));
        $regs->forUsernames(['7770001']);
        $this->assertSame(['sofia xmlstatus profile internal reg'], $this->app->make(EslClient::class)->commands);
    }

    public function test_hostile_user_agent_adds_nothing(): void
    {
        $regs = $this->withEsl(file_get_contents(__DIR__.'/fixtures/sofia_reg_hostile_agent.xml'));
        $this->assertSame(['7770001' => ['ip' => '172.18.0.9', 'status' => 'Avail']],
            $regs->forUsernames(['7770001', '9999']));
    }

    public function test_malformed_username_or_ip_is_dropped(): void
    {
        $regs = $this->withEsl(file_get_contents(__DIR__.'/fixtures/sofia_reg_malformed.xml'));
        $this->assertSame([], $regs->forUsernames(['7770001', '77 70001;x']));
    }

    public function test_freeswitch_down_gives_empty_not_exception(): void
    {
        $this->assertSame([], $this->withEsl('', true)->forUsernames(['7770001']));
    }

    public function test_unreadable_reply_gives_empty(): void
    {
        $this->assertSame([], $this->withEsl('-ERR no reply')->forUsernames(['7770001']));
    }

    public function test_no_usernames_asks_nothing(): void
    {
        $regs = $this->withEsl('{}');
        $this->assertSame([], $regs->forUsernames([]));
    }
}
