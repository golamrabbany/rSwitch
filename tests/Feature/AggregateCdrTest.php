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

        $this->assertSame(['cdr_summary_daily' => 1, 'cdr_summary_hourly' => 1, 'cdr_summary_destination' => 1], array_count_values($writes));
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

    public function test_a_client_moved_to_another_reseller_mid_day_keeps_every_call(): void
    {
        // 14 Dec: 15,002 clients moved to a new reseller at 15:37. One row per
        // client-day let the second reseller's figures overwrite the first's:
        // 75,119 of 130,596 calls vanished from the daily report.
        $day = Carbon::yesterday();
        [$client] = $this->clients(1);
        $old = $client->parent_id;
        $this->cdr($client, $day->copy()->setTime(15, 10), 30, 0.15);
        $this->cdr($client, $day->copy()->setTime(15, 20), 30, 0.15);
        $new = User::factory()->create(['role' => 'reseller'])->id;
        $client->update(['parent_id' => $new]);
        $this->cdr($client, $day->copy()->setTime(15, 50), 60, 0.30);

        $this->artisan('cdr:aggregate', ['--date' => $day->toDateString()])->assertSuccessful();
        $this->artisan('cdr:aggregate', ['--date' => $day->toDateString()])->assertSuccessful();

        foreach (['cdr_summary_daily', 'cdr_summary_hourly'] as $table) {
            $this->assertSame(3, (int) DB::table($table)->sum('total_calls'), $table);
            $this->assertSame(2, (int) DB::table($table)->where('reseller_id', $old)->sum('total_calls'), $table);
            $this->assertSame(1, (int) DB::table($table)->where('reseller_id', $new)->sum('total_calls'), $table);
            $this->assertEquals(120, DB::table($table)->sum('total_duration'), $table);
        }
    }

    public function test_calls_without_a_reseller_are_not_duplicated_by_a_rerun(): void
    {
        $day = Carbon::yesterday();
        $client = User::factory()->create(['role' => 'client', 'parent_id' => null]);
        $this->cdr($client, $day->copy()->setTime(9, 5), 30, 0.15);

        $this->artisan('cdr:aggregate', ['--date' => $day->toDateString()])->assertSuccessful();
        $this->artisan('cdr:aggregate', ['--date' => $day->toDateString()])->assertSuccessful();

        $this->assertSame(1, DB::table('cdr_summary_daily')->count());
        $this->assertSame(1, DB::table('cdr_summary_hourly')->count());
    }

    public function test_destination_summary_counts_outgoing_calls_per_prefix_and_trunk(): void
    {
        // It filtered call_flow = 'outbound', a value no call has (outgoing calls are
        // sip_to_trunk), so the dashboard's Top Destinations was always empty.
        $day = Carbon::yesterday();
        [$client] = $this->clients(1);
        foreach (['8801711111111', '8801722222222', '8801733333333'] as $i => $callee) {
            CallRecord::factory()->create([
                'user_id' => $client->id, 'reseller_id' => $client->parent_id, 'call_flow' => 'sip_to_trunk',
                'call_start' => $day->copy()->setTime(9, $i), 'call_end' => $day->copy()->setTime(9, $i, 40),
                'disposition' => $i < 2 ? 'ANSWERED' : 'NO ANSWER', 'duration' => 40, 'billsec' => $i < 2 ? 30 : 0,
                'status' => 'charged', 'callee' => $callee, 'destination' => $callee, 'matched_prefix' => '88017',
                'outgoing_trunk_id' => null, 'total_cost' => 0.15,
            ]);
        }

        $this->artisan('cdr:aggregate', ['--date' => $day->toDateString()])->assertSuccessful();
        $this->artisan('cdr:aggregate', ['--date' => $day->toDateString()])->assertSuccessful();

        $rows = DB::table('cdr_summary_destination')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('88017', $rows[0]->matched_prefix);
        $this->assertSame(3, (int) $rows[0]->total_calls);
        $this->assertSame(2, (int) $rows[0]->answered_calls);
        $this->assertEquals(60, $rows[0]->total_duration);
    }
}
