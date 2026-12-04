<?php

namespace Tests\Feature;

use App\Models\CallRecord;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * cdr:aggregate rebuilds the report summary tables every 5 minutes. On RG one
 * day is ~36,000 client-hour rows; writing them one statement at a time took
 * 34 s, so rows are written in batches. The run must also be repeatable and
 * yesterday must be finalised after midnight, or late calls never reach it.
 */
class AggregateCdrTest extends TestCase
{
    use RefreshDatabase;

    private function cdr(User $client, Carbon $at, int $talk, float $cost): void
    {
        CallRecord::factory()->create([
            'user_id' => $client->id, 'reseller_id' => $client->parent_id, 'call_flow' => 'sip_to_trunk',
            'call_start' => $at, 'call_end' => $at->copy()->addSeconds($talk + 10), 'status' => 'charged',
            'disposition' => 'ANSWERED', 'duration' => $talk + 10, 'billsec' => $talk,
            'billable_duration' => $talk, 'total_cost' => $cost,
        ]);
    }

    private function clients(int $n): array
    {
        $reseller = User::factory()->create(['role' => 'reseller']);

        return User::factory()->count($n)->create(['role' => 'client', 'parent_id' => $reseller->id])->all();
    }

    public function test_every_client_hour_is_written_in_one_batch(): void
    {
        $day = Carbon::yesterday();
        foreach ($this->clients(3) as $client) {
            $this->cdr($client, $day->copy()->setTime(9, 5), 30, 0.15);
            $this->cdr($client, $day->copy()->setTime(10, 5), 60, 0.30);
        }

        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/insert into `?(cdr_summary_\w+)/i', $q->sql, $m)) {
                $writes[] = $m[1];
            }
        });

        $this->artisan('cdr:aggregate', ['--date' => $day->toDateString()])->assertSuccessful();

        $this->assertSame(['cdr_summary_daily' => 1, 'cdr_summary_hourly' => 1], array_count_values($writes));
        $this->assertSame(3, DB::table('cdr_summary_daily')->count());
        $this->assertSame(6, DB::table('cdr_summary_hourly')->count());
        $this->assertEquals(270, DB::table('cdr_summary_daily')->sum('total_duration'));
        $this->assertEquals(1.35, round((float) DB::table('cdr_summary_daily')->sum('total_cost'), 2));
    }

    public function test_a_rerun_replaces_the_figures_instead_of_adding_to_them(): void
    {
        $day = Carbon::yesterday();
        [$client] = $this->clients(1);
        $this->cdr($client, $day->copy()->setTime(9, 5), 30, 0.15);
        $this->artisan('cdr:aggregate', ['--date' => $day->toDateString()])->assertSuccessful();

        $this->cdr($client, $day->copy()->setTime(9, 40), 90, 0.45);
        $this->artisan('cdr:aggregate', ['--date' => $day->toDateString()])->assertSuccessful();

        $daily = DB::table('cdr_summary_daily')->sole();
        $this->assertSame(2, (int) $daily->total_calls);
        $this->assertEquals(120, $daily->total_duration);
        $this->assertEquals(60, $daily->acd);
        $hourly = DB::table('cdr_summary_hourly')->sole();
        $this->assertSame(2, (int) $hourly->total_calls);
    }

    public function test_yesterday_is_finalised_after_midnight(): void
    {
        // schedule:run starts a fresh process every minute, so "yesterday" is
        // worked out at that moment.
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'cdr:aggregate --date='));

        $this->assertNotNull($event, 'no scheduled run for a past date');
        $this->assertStringContainsString(Carbon::yesterday()->toDateString(), $event->command);
        $this->assertSame('30 0 * * *', $event->expression);
    }
}
