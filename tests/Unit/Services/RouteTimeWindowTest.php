<?php

namespace Tests\Unit\Services;

use App\Models\TrunkRoute;
use App\Services\RouteSelectionService;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * Route time restrictions as the admin "test route" preview applies them. They
 * must match the engine (python-services call_control.outbound_handler
 * .route_active_at): the admin form has a separate day restriction, so days
 * apply even when no time window is set.
 */
class RouteTimeWindowTest extends TestCase
{
    private function active(array $attrs, string $atUtc): bool
    {
        $route = new TrunkRoute(array_merge(['timezone' => 'UTC'], $attrs));
        $m = new \ReflectionMethod(RouteSelectionService::class, 'matchesTimeWindow');

        return $m->invoke(app(RouteSelectionService::class), $route, Carbon::parse($atUtc, 'UTC'));
    }

    public function test_no_restriction_is_always_active(): void
    {
        $this->assertTrue($this->active([], '2026-12-07 10:00:00'));
    }

    public function test_days_apply_without_a_time_window(): void
    {
        $weekdays = ['days_of_week' => 'mon,tue,wed,thu,fri'];
        $this->assertTrue($this->active($weekdays, '2026-12-07 10:00:00'));   // Monday
        $this->assertFalse($this->active($weekdays, '2026-12-05 10:00:00'));  // Saturday
    }

    public function test_daytime_window_end_is_exclusive(): void
    {
        $r = ['time_start' => '09:00:00', 'time_end' => '17:00:00'];
        $this->assertTrue($this->active($r, '2026-12-07 09:00:00'));
        $this->assertFalse($this->active($r, '2026-12-07 17:00:00'));
    }

    public function test_overnight_window(): void
    {
        $r = ['time_start' => '22:00:00', 'time_end' => '06:00:00'];
        $this->assertTrue($this->active($r, '2026-12-07 23:00:00'));
        $this->assertTrue($this->active($r, '2026-12-07 05:59:00'));
        $this->assertFalse($this->active($r, '2026-12-07 12:00:00'));
    }

    public function test_window_and_day_are_in_the_route_timezone(): void
    {
        // Sunday 20:00 UTC is Monday 02:00 in Dhaka.
        $this->assertTrue($this->active(['days_of_week' => 'mon', 'timezone' => 'Asia/Dhaka'], '2026-12-06 20:00:00'));
    }
}
