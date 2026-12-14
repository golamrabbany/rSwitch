<?php

namespace Tests\Feature\FreeSwitch;

use App\Services\FreeSwitch\EslClient;
use RuntimeException;

/**
 * Records the API commands a service sends instead of talking to FreeSWITCH.
 */
class FakeEslClient extends EslClient
{
    /** @var list<string> */
    public array $commands = [];

    public bool $down = false;

    /** @var array<string,string> reply for a command (exact match), default "+OK" */
    public array $replies = [];

    public function __construct()
    {
        parent::__construct('fake', 0, 'fake');
    }

    public function api(string $command): string
    {
        if ($this->down) {
            throw new RuntimeException('FreeSWITCH unreachable');
        }
        $this->commands[] = $command;

        return $this->replies[$command] ?? '+OK';
    }
}
