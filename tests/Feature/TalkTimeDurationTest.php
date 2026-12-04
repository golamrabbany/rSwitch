<?php

namespace Tests\Feature;

use App\Models\CallRecord;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Durations shown as ACD, Minutes or a call's Duration count from the moment the
 * call connects: talk time (billsec), never ring time. `duration` is ring + talk
 * and stays stored only so the Ring column can be derived (duration - billsec).
 *
 * Every call here rang 15 s and talked 55 s: with ring the figure would be 70.
 */
class TalkTimeDurationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
    }

    private function answered(Carbon $at, string $flow = 'sip_to_trunk'): CallRecord
    {
        return CallRecord::factory()->create([
            'call_flow' => $flow,
            'call_start' => $at,
            'call_end' => $at->copy()->addSeconds(70),
            'status' => 'charged',
            'disposition' => 'ANSWERED',
            'duration' => 70,
            'billsec' => 55,
            'billable_duration' => 55,
        ]);
    }

    public function test_the_summary_tables_store_talk_time(): void
    {
        $day = Carbon::yesterday();
        $this->answered($day->copy()->setTime(9, 10));
        $this->answered($day->copy()->setTime(9, 20));

        $this->artisan('cdr:aggregate', ['--date' => $day->toDateString()])->assertSuccessful();

        // The factory gives each call its own client, so one summary row per call.
        foreach (['cdr_summary_daily', 'cdr_summary_hourly'] as $table) {
            $this->assertEquals(110, DB::table($table)->sum('total_duration'), $table);
            $this->assertEquals([55, 55], DB::table($table)->pluck('acd')->map(fn ($v) => (float) $v)->all(), $table);
        }
    }

    public function test_the_dashboard_acd_and_minutes_are_talk_time(): void
    {
        $this->answered(Carbon::yesterday()->setTime(9, 10));

        $totals = $this->actingAs($this->admin)
            ->getJson(route('admin.operational-reports.index', ['period' => 'yesterday']))
            ->assertOk()->json('totals');

        $this->assertSame(55, $totals['acd']);
        $this->assertEquals(round(55 / 60, 1), $totals['minutes']);
    }

    public function test_the_outbound_report_minutes_are_talk_time(): void
    {
        $this->answered(now()->subMinutes(10));
        $this->answered(now()->subMinutes(5));

        $response = $this->actingAs($this->admin)->get(route('admin.operational-reports.outbound'))->assertOk();

        $this->assertEquals(round(110 / 60, 1), $response->viewData('totalMinutes'));
    }

    public function test_the_cdr_list_total_is_talk_time(): void
    {
        $this->answered(now()->subMinutes(10));
        $this->answered(now()->subMinutes(5));

        // A disposition filter makes the list total its own rows (no summary table).
        $stats = $this->actingAs($this->admin)
            ->get(route('admin.cdr.index', ['disposition' => 'ANSWERED']))
            ->assertOk()->viewData('stats');

        $this->assertEquals(110, $stats['total_duration']);
    }

    /**
     * One rule everywhere: ACD = exact talk seconds / finished answered calls.
     * A single 55 s call must read 55 s, not 54 s from 0.9 rounded minutes.
     */
    public function test_inbound_outbound_and_transit_acd_use_exact_seconds(): void
    {
        $this->answered(now()->subMinutes(10), 'sip_to_trunk');
        $this->answered(now()->subMinutes(10), 'trunk_to_sip');
        $this->answered(now()->subMinutes(10), 'trunk_to_trunk');

        foreach (['outbound', 'inbound', 'transit'] as $page) {
            $response = $this->actingAs($this->admin)->get(route("admin.operational-reports.$page"))->assertOk();
            $this->assertSame(55, $response->viewData('acd'), $page);
        }
    }

    public function test_the_cdr_list_does_not_count_live_calls_as_answered(): void
    {
        $this->answered(now()->subMinutes(10));
        CallRecord::factory()->create([
            'call_start' => now()->subMinute(), 'call_end' => null, 'status' => 'in_progress',
            'disposition' => 'ANSWERED', 'duration' => 0, 'billsec' => 0,
        ]);

        $stats = $this->actingAs($this->admin)
            ->get(route('admin.cdr.index', ['disposition' => 'ANSWERED']))
            ->assertOk()->viewData('stats');

        $this->assertEquals(1, $stats['answered_calls']);
    }

    public function test_reseller_success_calls_average_is_talk_per_finished_answered_call(): void
    {
        $reseller = User::factory()->create(['role' => 'reseller', 'status' => 'active', 'kyc_status' => 'approved']);
        $client = User::factory()->create(['role' => 'client', 'parent_id' => $reseller->id, 'status' => 'active']);
        foreach ([55, 65] as $talk) {
            CallRecord::factory()->create([
                'user_id' => $client->id, 'reseller_id' => $reseller->id, 'call_flow' => 'sip_to_trunk',
                'call_start' => now()->subMinutes(10), 'status' => 'charged',
                'disposition' => 'ANSWERED', 'duration' => $talk + 15, 'billsec' => $talk,
            ]);
        }
        CallRecord::factory()->create([
            'user_id' => $client->id, 'reseller_id' => $reseller->id, 'call_start' => now()->subMinute(),
            'call_end' => null, 'status' => 'in_progress', 'disposition' => 'ANSWERED', 'duration' => 0, 'billsec' => 0,
        ]);

        $stats = $this->actingAs($reseller)->get(route('reseller.reports.success-calls'))->assertOk()->viewData('stats');

        $this->assertSame(60, $stats['acd']);
    }
}
