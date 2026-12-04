<?php

namespace Tests\Feature\Admin;

use App\Models\CallRecord;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CDR list filters used by the Operational Reports dashboard drill-downs
 * (a chart bar opens one hour of one day; reseller narrows to its clients).
 */
class CdrDrillDownFiltersTest extends TestCase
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
