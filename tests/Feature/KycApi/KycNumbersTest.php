<?php

namespace Tests\Feature\KycApi;

use App\Models\SipAccount;
use App\Services\KycApi\NumberAllocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SignsKycApiRequests;
use Tests\TestCase;

class KycNumbersTest extends TestCase
{
    use RefreshDatabase, SignsKycApiRequests;

    private function take(string ...$numbers): void
    {
        foreach ($numbers as $n) {
            SipAccount::factory()->create(['username' => $n]);
        }
    }

    public function test_free_number(): void
    {
        $this->configureKycApi();
        $this->kycCall('GET', '/api/kyc/numbers/09603000001')
            ->assertOk()->assertExactJson(['number' => '09603000001', 'free' => true]);
    }

    public function test_taken_number(): void
    {
        $this->configureKycApi();
        $this->take('09603000001');
        $this->kycCall('GET', '/api/kyc/numbers/09603000001')
            ->assertOk()->assertExactJson(['number' => '09603000001', 'free' => false]);
    }

    public function test_next_skips_taken_and_keeps_leading_zero(): void
    {
        $this->configureKycApi();
        $this->take('09603000001', '09603000002');
        $this->kycCall('GET', '/api/kyc/numbers/next?from=09603000001')
            ->assertOk()->assertExactJson(['number' => '09603000003']);
    }

    public function test_next_returns_from_itself_when_free(): void
    {
        $this->configureKycApi();
        $this->kycCall('GET', '/api/kyc/numbers/next?from=09603000009')
            ->assertOk()->assertExactJson(['number' => '09603000009']);
    }

    public function test_next_respects_reseller_range(): void
    {
        $parent = $this->configureKycApi();
        $parent->update(['sip_ranges' => [['start' => '09603000001', 'end' => '09603000002']]]);
        $this->take('09603000001', '09603000002');

        $this->kycCall('GET', '/api/kyc/numbers/next?from=09603000001')
            ->assertNotFound()->assertExactJson(['message' => 'No free number found after 09603000001.']);
    }

    public function test_next_without_reseller_has_no_range_limit(): void
    {
        $this->configureKycApi(['parent' => \App\Models\User::factory()->reseller()->create(['sip_ranges' => [['start' => '09603000001', 'end' => '09603000099']]])]);
        \App\Models\User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        \App\Models\SystemSetting::set('kyc_api_parent_id', '');

        $this->kycCall('GET', '/api/kyc/numbers/next?from=09699000001')->assertOk()->assertJson(['number' => '09699000001']);
    }

    public function test_next_requires_from(): void
    {
        $this->configureKycApi();
        $this->kycCall('GET', '/api/kyc/numbers/next')->assertStatus(422);
        $this->kycCall('GET', '/api/kyc/numbers/next?from=12ab')->assertStatus(422);
    }

    public function test_number_route_rejects_letters(): void
    {
        $this->configureKycApi();
        $this->kycCall('GET', '/api/kyc/numbers/abc123')->assertNotFound();
    }

    public function test_allocator_gives_up_after_cap(): void
    {
        config(['kyc_api.next_number_search_cap' => 5]);
        $this->take('0960300001', '0960300002', '0960300003', '0960300004', '0960300005');

        $this->assertNull(app(NumberAllocator::class)->nextFree('0960300001'));
        $this->assertSame('0960300006', app(NumberAllocator::class)->nextFree('0960300002'));
    }

    public function test_allocator_skips_excluded_numbers(): void
    {
        $this->assertSame('0960300003', app(NumberAllocator::class)->nextFree('0960300001', null, ['0960300001', '0960300002']));
    }

    public function test_allocator_in_ranges(): void
    {
        $a = app(NumberAllocator::class);
        $ranges = [['start' => '09603000001', 'end' => '09603000099']];
        $this->assertTrue($a->inRanges('09603000050', $ranges));
        $this->assertFalse($a->inRanges('09603000100', $ranges));
        $this->assertTrue($a->inRanges('anything', null));
        $this->assertTrue($a->inRanges('anything', []));
    }

    /** Inbound calls match SIP usernames before DIDs: a SIP named like a DID would take that DID's calls. */
    public function test_number_used_as_a_did_is_taken_in_any_bd_format(): void
    {
        $this->configureKycApi();
        \App\Models\Did::factory()->create(['number' => '09603000001']);
        \App\Models\Did::factory()->create(['number' => '8809603000002']);
        \App\Models\Did::factory()->create(['number' => '+8809603000003']);

        foreach (['09603000001', '09603000002', '09603000003'] as $n) {
            $this->kycCall('GET', "/api/kyc/numbers/{$n}")
                ->assertOk()->assertJson(['free' => false]);
        }
        $this->assertSame('09603000004', app(NumberAllocator::class)->nextFree('09603000001'));
    }

    /** Final review minor #2 (upgraded): an old SIP stored as 880X takes the 0X number's inbound calls. */
    public function test_sip_username_in_another_bd_format_counts_as_taken(): void
    {
        $this->take('8809603000001', '+8809603000002');

        $a = app(NumberAllocator::class);
        $this->assertFalse($a->isFree('09603000001'));
        $this->assertFalse($a->isFree('09603000002'));
        $this->assertSame('09603000003', $a->nextFree('09603000001'));
    }
}
