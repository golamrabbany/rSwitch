<?php

namespace Tests\Feature\Admin;

use App\Models\CallRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Inbound and Outbound Calls reports list disconnected calls only. A call still
 * in progress (status in_progress) belongs on the Active Calls page: it has no end,
 * no final duration and no charge yet, and would skew the report's totals.
 */
class CallReportsFinishedOnlyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
    }

    private function cdr(string $flow, string $callee, string $status): CallRecord
    {
        return CallRecord::factory()->create([
            'call_flow' => $flow,
            'callee' => $callee,
            'status' => $status,
            'call_start' => now()->subMinutes(5),
            'call_end' => $status === 'in_progress' ? null : now()->subMinutes(4),
            'disposition' => 'ANSWERED',
            'duration' => 60,
            'billsec' => 55,
        ]);
    }

    public static function reports(): array
    {
        return [
            'outbound' => ['admin.operational-reports.outbound', 'sip_to_trunk'],
            'inbound' => ['admin.operational-reports.inbound', 'trunk_to_sip'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reports')]
    public function test_the_report_lists_only_disconnected_calls(string $route, string $flow): void
    {
        $this->cdr($flow, '8801711000001', 'charged');
        $this->cdr($flow, '8801711000002', 'completed');
        $this->cdr($flow, '8801711999999', 'in_progress');

        $response = $this->actingAs($this->admin)->get(route($route));

        $response->assertOk();
        $response->assertSee('8801711000001');
        $response->assertSee('8801711000002');
        $response->assertDontSee('8801711999999');
        $this->assertSame(2, $response->viewData('totalCalls'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reports')]
    public function test_the_export_leaves_out_calls_in_progress(string $route, string $flow): void
    {
        $this->cdr($flow, '8801711000001', 'charged');
        $this->cdr($flow, '8801711999999', 'in_progress');

        $response = $this->actingAs($this->admin)->get(route($route . '.export'));

        $response->assertOk();
        $xlsx = tempnam(sys_get_temp_dir(), 'rep');
        file_put_contents($xlsx, $response->streamedContent());
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($xlsx)->getActiveSheet()->toArray();
        unlink($xlsx);
        $cells = collect($sheet)->flatten()->map(fn ($v) => (string) $v);
        $this->assertTrue($cells->contains('8801711000001'));
        $this->assertFalse($cells->contains('8801711999999'));
    }
}
