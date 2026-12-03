<?php

namespace Tests\Feature\Commands;

use App\Models\CallRecord;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The every-minute "cleanup-stale-calls" job closes CDRs the engine never
 * finalised. The engine finalises a CDR only while call_end is NULL (b10edad),
 * so if the cleanup closes a call that is still talking, the real end is
 * dropped and the call is never billed (RG, 4 Dec 2026: every call longer than
 * 5 minutes was free). Calls may last up to 4 hours (ABSOLUTE_TIMEOUT 14400 s).
 */
class CleanupStaleCallsTest extends TestCase
{
    use RefreshDatabase;

    private function runCleanup(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($e) => $e->description === 'cleanup-stale-calls');
        $this->assertNotNull($event, 'cleanup-stale-calls is scheduled');
        $event->run($this->app);
    }

    private function liveCall(int $minutesAgo): CallRecord
    {
        return CallRecord::factory()->create([
            'user_id' => User::factory()->create()->id,
            'call_start' => now()->subMinutes($minutesAgo),
            'call_end' => null,
            'status' => 'in_progress',
            'disposition' => 'ANSWERED',
            'billsec' => 0,
            'duration' => 0,
        ]);
    }

    public function test_a_call_still_talking_after_ten_minutes_is_left_open(): void
    {
        $cdr = $this->liveCall(10);

        $this->runCleanup();

        $cdr->refresh();
        $this->assertSame('in_progress', $cdr->status);
        $this->assertNull($cdr->call_end);
    }

    public function test_a_call_open_past_the_four_hour_limit_is_closed(): void
    {
        $cdr = $this->liveCall(5 * 60);

        $this->runCleanup();

        $cdr->refresh();
        $this->assertSame('unbillable', $cdr->status);
        $this->assertNotNull($cdr->call_end);
    }
}
