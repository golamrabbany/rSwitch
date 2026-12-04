<?php

namespace Tests\Feature\Admin;

use App\Models\CallRecord;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Hourly Summary: filters that must actually narrow the numbers, the JSON feed the
 * page polls for live refresh, and the per-hour drill-down into the CDR list.
 */
class HourlySummaryReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Carbon $day;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        $this->day = Carbon::yesterday();
    }

    private function summaryRow(User $client, int $hour, int $total, int $answered, int $duration): void
    {
        DB::table('cdr_summary_hourly')->insert([
            'user_id' => $client->id,
            'reseller_id' => $client->parent_id,
            'hour_start' => $this->day->copy()->setTime($hour, 0),
            'total_calls' => $total,
            'answered_calls' => $answered,
            'failed_calls' => $total - $answered,
            'total_duration' => $duration,
            'total_billable' => 0,
            'total_cost' => 0,
            'total_reseller_cost' => 0,
            'total_trunk_cost' => 0,
            'updated_at' => now(),
        ]);
    }

    private function report(array $query = [])
    {
        $day = $this->day->toDateString();

        return $this->actingAs($this->admin)->getJson(route(
            'admin.operational-reports.hourly',
            array_merge(['date_from' => $day, 'date_to' => $day], $query),
        ));
    }

    public function test_the_client_filter_narrows_the_summary(): void
    {
        $a = User::factory()->create(['role' => 'client']);
        $b = User::factory()->create(['role' => 'client']);
        $this->summaryRow($a, 9, 10, 4, 400);
        $this->summaryRow($b, 9, 7, 7, 700);

        $this->report(['user_id' => $a->id])
            ->assertOk()
            ->assertJsonPath('totals.total_calls', 10)
            ->assertJsonPath('totals.answered_calls', 4);
    }

    public function test_a_call_flow_filter_counts_only_that_flow(): void
    {
        $at = fn (string $flow) => CallRecord::factory()->create([
            'call_flow' => $flow,
            'call_start' => $this->day->copy()->setTime(9, 15),
            'disposition' => 'ANSWERED',
            'duration' => 60,
            'status' => 'charged',
        ]);
        $at('trunk_to_sip');
        $at('sip_to_trunk');
        $at('sip_to_trunk');

        $this->report(['call_flow' => 'trunk_to_sip'])
            ->assertOk()
            ->assertJsonPath('totals.total_calls', 1);
    }

    public function test_the_json_feed_lists_hours_in_time_order_with_totals(): void
    {
        $c = User::factory()->create(['role' => 'client']);
        $this->summaryRow($c, 9, 10, 5, 600);
        $this->summaryRow($c, 14, 4, 2, 240);

        $json = $this->report()->assertOk()->json();

        $this->assertCount(24, $json['rows']);
        $this->assertSame(range(0, 23), array_column($json['rows'], 'hour'));
        $this->assertSame(10, $json['rows'][9]['total_calls']);
        $this->assertEquals(50.0, $json['rows'][9]['asr']);
        $this->assertSame(120, $json['rows'][9]['acd']);
        $this->assertSame(14, $json['totals']['total_calls']);
        $this->assertFalse($json['live']);
    }

    public function test_each_hour_of_a_single_day_links_to_its_calls(): void
    {
        $c = User::factory()->create(['role' => 'client']);
        // call_type is not in the summary table, so this report reads call_records.
        CallRecord::factory()->create([
            'user_id' => $c->id,
            'call_type' => 'regular',
            'call_start' => $this->day->copy()->setTime(9, 15),
            'status' => 'charged',
        ]);
        $day = $this->day->toDateString();

        $url = $this->report(['user_id' => $c->id, 'call_type' => 'regular'])->json('rows.9.drill_url');

        $this->assertSame(route('admin.cdr.index', [
            'date_from' => $day, 'date_to' => $day, 'hour' => 9,
            'user_id' => $c->id, 'call_type' => 'regular',
        ]), $url);
    }

    public function test_a_multi_day_range_has_no_per_hour_link(): void
    {
        $this->actingAs($this->admin)->getJson(route('admin.operational-reports.hourly', [
            'date_from' => $this->day->copy()->subDays(2)->toDateString(),
            'date_to' => $this->day->toDateString(),
        ]))->assertOk()->assertJsonPath('rows.9.drill_url', null);
    }

    public function test_the_page_renders_the_chart_and_presets(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.operational-reports.hourly'))
            ->assertOk()
            ->assertSee('id="hourlyChart"', false)
            ->assertSee('Yesterday')
            ->assertSee('Last 7 days');
    }

    public function test_the_cdr_list_narrows_to_one_hour(): void
    {
        foreach ([[9, '8801711000009'], [10, '8801711000010']] as [$hour, $callee]) {
            CallRecord::factory()->create([
                'callee' => $callee,
                'call_start' => $this->day->copy()->setTime($hour, 30),
                'status' => 'charged',
            ]);
        }
        $day = $this->day->toDateString();

        $this->actingAs($this->admin)
            ->get(route('admin.cdr.index', ['date_from' => $day, 'date_to' => $day, 'hour' => 9]))
            ->assertOk()
            ->assertSee('8801711000009')
            ->assertDontSee('8801711000010');
    }

    public function test_the_cdr_list_narrows_to_a_resellers_clients(): void
    {
        $reseller = User::factory()->create(['role' => 'reseller']);
        $mine = User::factory()->create(['role' => 'client', 'parent_id' => $reseller->id]);
        $other = User::factory()->create(['role' => 'client']);
        $at = $this->day->copy()->setTime(9, 30);
        CallRecord::factory()->create(['user_id' => $mine->id, 'callee' => '8801711000111', 'call_start' => $at, 'status' => 'charged']);
        CallRecord::factory()->create(['user_id' => $other->id, 'callee' => '8801711000222', 'call_start' => $at, 'status' => 'charged']);
        $day = $this->day->toDateString();

        $this->actingAs($this->admin)
            ->get(route('admin.cdr.index', ['date_from' => $day, 'date_to' => $day, 'reseller_id' => $reseller->id]))
            ->assertOk()
            ->assertSee('8801711000111')
            ->assertDontSee('8801711000222');
    }
}
