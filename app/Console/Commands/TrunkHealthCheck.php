<?php

namespace App\Console\Commands;

use App\Models\Trunk;
use App\Services\FreeSwitch\EslClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class TrunkHealthCheck extends Command
{
    protected $signature = 'trunk:health-check';

    protected $description = 'Check health of trunks via AMI SIP OPTIONS and auto-disable failing trunks';

    public function handle(EslClient $esl): int
    {
        $trunks = Trunk::where('health_check', true)
            ->whereIn('status', ['active', 'auto_disabled'])
            ->get();

        if ($trunks->isEmpty()) {
            $this->info('No trunks with health checking enabled.');
            return self::SUCCESS;
        }

        $this->info("Checking {$trunks->count()} trunk(s)...");

        // Without FreeSWITCH there is nothing to measure: change nothing.
        try {
            $esl->api('status');
        } catch (\Throwable $e) {
            $this->error('Could not reach FreeSWITCH. Skipping health checks.');
            Log::error('Trunk health check: FreeSWITCH unreachable: '.$e->getMessage());
            return self::FAILURE;
        }

        foreach ($trunks as $trunk) {
            $this->checkTrunk($esl, $trunk);
        }

        $this->info('Trunk health check complete.');
        return self::SUCCESS;
    }

    private function checkTrunk(EslClient $esl, Trunk $trunk): void
    {
        $endpoint = "trunk-{$trunk->direction}-{$trunk->id}";

        $isUp = $this->gatewayIsUp($esl, $trunk, $endpoint);

        $previousStatus = $trunk->health_status;

        if ($isUp) {
            $trunk->health_status = 'up';
            $trunk->health_last_up_at = now();
            $trunk->health_fail_count = 0;

            // Auto-re-enable if it was auto-disabled
            if ($trunk->status === 'auto_disabled') {
                $trunk->status = 'active';
                $this->warn("  [{$trunk->name}] UP — auto-re-enabled");
                Log::info("Trunk auto-re-enabled", ['trunk' => $trunk->id, 'name' => $trunk->name]);
            } else {
                $this->line("  [{$trunk->name}] UP");
            }
        } else {
            $trunk->health_fail_count = ($trunk->health_fail_count ?? 0) + 1;
            $trunk->health_status = 'down';

            // Auto-disable if threshold exceeded
            $threshold = $trunk->health_auto_disable_threshold ?? 5;

            if ($threshold > 0 && $trunk->health_fail_count >= $threshold && $trunk->status === 'active') {
                $trunk->status = 'auto_disabled';
                $this->error("  [{$trunk->name}] DOWN (fail #{$trunk->health_fail_count}) — AUTO-DISABLED");
                Log::warning("Trunk auto-disabled", [
                    'trunk' => $trunk->id,
                    'name' => $trunk->name,
                    'fail_count' => $trunk->health_fail_count,
                ]);
            } else {
                $this->warn("  [{$trunk->name}] DOWN (fail #{$trunk->health_fail_count})");
            }
        }

        $trunk->health_last_checked_at = now();
        $trunk->save();
    }

    /**
     * Was AMI PJSIPQualify, which succeeded for any endpoint that existed. A trunk
     * that dials out is up while FreeSWITCH has its gateway and does not report it
     * DOWN; an incoming-only trunk has no gateway and is up while it exists.
     */
    private function gatewayIsUp(EslClient $esl, Trunk $trunk, string $endpoint): bool
    {
        if (! in_array($trunk->direction, ['outgoing', 'both'], true)) {
            return true;
        }
        try {
            $reply = $esl->api("sofia status gateway {$endpoint}");
        } catch (\Throwable $e) {
            Log::warning("Trunk health check: {$endpoint}: ".$e->getMessage());
            return false;
        }
        if (! preg_match('/^Status\s+(\S+)/m', $reply, $m)) {
            return false; // "Invalid Gateway!": not loaded in FreeSWITCH
        }

        return strtoupper($m[1]) !== 'DOWN';
    }
}
