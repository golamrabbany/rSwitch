<?php

namespace Tests\Feature\Admin;

use App\Models\CallRecord;
use App\Models\SipAccount;
use App\Models\Trunk;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Operational Reports → Dashboard: period figures that agree with each other, a
 * trend series, top lists that open their calls, and a JSON feed for live refresh.
 */
class OperationalDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
    }

    private function cdr(array $attrs): CallRecord
    {
        return CallRecord::factory()->create(array_merge([
            'call_start' => Carbon::yesterday()->setTime(9, 15),
            'status' => 'charged',
            'disposition' => 'ANSWERED',
            'duration' => 60,
            'billsec' => 55,
        ], $attrs));
    }

    private function dashboard(string $period)
    {
        return $this->actingAs($this->admin)
            ->getJson(route('admin.operational-reports.index', ['period' => $period]));
    }

    public function test_asr_counts_every_call_flow_on_both_sides_of_the_ratio(): void
    {
        $this->cdr(['call_flow' => 'sip_to_trunk']);
        $this->cdr(['call_flow' => 'sip_to_trunk', 'disposition' => 'NO ANSWER', 'duration' => 0]);
        $this->cdr(['call_flow' => 'sip_to_sip']);
        $this->cdr(['call_flow' => 'sip_to_sip', 'disposition' => 'BUSY', 'duration' => 0]);

        $totals = $this->dashboard('yesterday')->assertOk()->json('totals');

        $this->assertSame(4, $totals['total_calls']);
        $this->assertSame(2, $totals['answered_calls']);
        $this->assertSame(2, $totals['failed_calls']);
        $this->assertEquals(50, $totals['asr']);
    }

    public function test_calls_still_in_progress_are_not_counted(): void
    {
        $this->cdr(['call_start' => now()->subMinutes(2)]);
        $this->cdr(['call_start' => now()->subMinute(), 'status' => 'in_progress', 'call_end' => null]);

        $this->dashboard('today')->assertOk()->assertJsonPath('totals.total_calls', 1);
    }

    public function test_one_day_trends_by_hour_and_a_week_by_day(): void
    {
        $this->cdr(['call_start' => Carbon::yesterday()->setTime(9, 15)]);
        $this->cdr(['call_start' => Carbon::yesterday()->setTime(9, 40), 'disposition' => 'FAILED', 'duration' => 0]);

        $day = $this->dashboard('yesterday')->assertOk()->json('series');
        $this->assertCount(24, $day);
        $this->assertSame(['label' => '09:00', 'answered' => 1, 'failed' => 1], array_intersect_key($day[9], array_flip(['label', 'answered', 'failed'])));

        $week = $this->dashboard('7d')->assertOk()->json('series');
        $this->assertCount(7, $week);
        $this->assertSame(Carbon::today()->toDateString(), $week[6]['date']);
    }

    public function test_top_lists_link_to_their_calls(): void
    {
        $sip = SipAccount::factory()->create();
        $trunk = Trunk::factory()->create(['name' => 'Carrier-A']);
        $this->cdr(['sip_account_id' => $sip->id, 'user_id' => $sip->user_id, 'outgoing_trunk_id' => $trunk->id]);
        $day = Carbon::yesterday()->toDateString();

        $json = $this->dashboard('yesterday')->assertOk()->json();

        $this->assertSame($sip->username, $json['top_sip_accounts'][0]['name']);
        $this->assertSame(route('admin.cdr.index', ['date_from' => $day, 'date_to' => $day, 'sip_account_id' => $sip->id]), $json['top_sip_accounts'][0]['url']);
        $this->assertSame('Carrier-A', $json['top_trunks'][0]['name']);
        $this->assertEquals(100, $json['top_trunks'][0]['asr']);
        $this->assertSame(route('admin.cdr.index', ['date_from' => $day, 'date_to' => $day, 'trunk_id' => $trunk->id]), $json['top_trunks'][0]['url']);
    }

    public function test_the_page_renders_the_period_switch_chart_and_live_table(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.operational-reports.index'))
            ->assertOk()
            ->assertSee('Last 7 days')
            ->assertSee('id="dashChart"', false)
            ->assertSee('/ws/live-calls', false);
    }

    public function test_the_call_summary_page_is_removed(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('admin.operational-reports.summary'));
        $this->actingAs($this->admin)->get('/admin/operational-reports/summary')->assertNotFound();
        $this->actingAs($this->admin)->get(route('admin.operational-reports.index'))
            ->assertOk()->assertDontSee('Call Summary');
    }

    public function test_the_cdr_list_narrows_to_one_sip_account(): void
    {
        $a = SipAccount::factory()->create();
        $b = SipAccount::factory()->create();
        $this->cdr(['sip_account_id' => $a->id, 'callee' => '8801711000333']);
        $this->cdr(['sip_account_id' => $b->id, 'callee' => '8801711000444']);
        $day = Carbon::yesterday()->toDateString();

        $this->actingAs($this->admin)
            ->get(route('admin.cdr.index', ['date_from' => $day, 'date_to' => $day, 'sip_account_id' => $a->id]))
            ->assertOk()
            ->assertSee('8801711000333')
            ->assertDontSee('8801711000444');
    }
}
