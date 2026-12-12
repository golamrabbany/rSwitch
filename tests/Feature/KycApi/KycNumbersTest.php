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
            ->assertOk()->assertExactJson(['number' => '09603000001', 'free' => true, 'reason' => null]);
    }

    public function test_taken_number(): void
    {
        $this->configureKycApi();
        $this->take('09603000001');
        $this->kycCall('GET', '/api/kyc/numbers/09603000001')
            ->assertOk()->assertExactJson(['number' => '09603000001', 'free' => false, 'reason' => 'sip_account']);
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

    private function rangedReseller(): void
    {
        $this->configureKycApi(['parent' => \App\Models\User::factory()->reseller()->create([
            'status' => 'active', 'sip_ranges' => [['start' => '09603000001', 'end' => '09603000099']],
        ])]);
    }

    private function did(string $number): void
    {
        \App\Models\Did::factory()->create(['number' => $number]);
    }

    public function test_single_check_says_did(): void
    {
        $this->configureKycApi();
        $this->did('8809603000005');
        $this->kycCall('GET', '/api/kyc/numbers/09603000005')
            ->assertOk()->assertExactJson(['number' => '09603000005', 'free' => false, 'reason' => 'did']);
    }

    public function test_single_check_outside_range_is_not_free(): void
    {
        $this->rangedReseller();
        $this->kycCall('GET', '/api/kyc/numbers/09604000001')
            ->assertOk()->assertExactJson(['number' => '09604000001', 'free' => false, 'reason' => 'outside_range']);
    }

    public function test_bulk_check_keeps_order_and_gives_reasons(): void
    {
        $this->rangedReseller();
        $this->take('09603000002');
        $this->did('09603000003');

        $this->kycCall('POST', '/api/kyc/numbers/check', ['numbers' => ['09603000003', '09603000001', '09604000001', '09603000002']])
            ->assertOk()
            ->assertExactJson(['data' => [
                ['number' => '09603000003', 'free' => false, 'reason' => 'did'],
                ['number' => '09603000001', 'free' => true, 'reason' => null],
                ['number' => '09604000001', 'free' => false, 'reason' => 'outside_range'],
                ['number' => '09603000002', 'free' => false, 'reason' => 'sip_account'],
            ]]);
    }

    public function test_bulk_check_validation(): void
    {
        $this->configureKycApi();
        $tooMany = array_map(fn ($i) => sprintf('096030%05d', $i), range(1, 51));
        foreach ([
            [],                                          // missing
            ['numbers' => []],                           // empty
            ['numbers' => $tooMany],                     // over 50
            ['numbers' => [9603000001]],                 // integer loses the leading zero
            ['numbers' => ['0960300000A']],              // not digits
            ['numbers' => ['09603000001', '09603000001']], // duplicate
        ] as $body) {
            $this->kycCall('POST', '/api/kyc/numbers/check', $body)->assertStatus(422);
        }
        $this->kycCall('POST', '/api/kyc/numbers/check', ['numbers' => array_slice($tooMany, 0, 50)])->assertOk()->assertJsonCount(50, 'data');
    }

    public function test_available_lists_next_free_numbers(): void
    {
        $this->configureKycApi();
        $this->take('09603000002', '09603000004');
        $this->did('+8809603000005');

        $this->kycCall('GET', '/api/kyc/numbers/available?from=09603000001&count=4')
            ->assertOk()
            ->assertExactJson(['data' => ['09603000001', '09603000003', '09603000006', '09603000007']]);
    }

    public function test_available_defaults_to_ten_and_caps_at_fifty(): void
    {
        $this->configureKycApi();
        $this->kycCall('GET', '/api/kyc/numbers/available?from=09603000001')->assertOk()->assertJsonCount(10, 'data');
        $this->kycCall('GET', '/api/kyc/numbers/available?from=09603000001&count=50')->assertOk()->assertJsonCount(50, 'data');
        $this->kycCall('GET', '/api/kyc/numbers/available?from=09603000001&count=51')->assertStatus(422);
        $this->kycCall('GET', '/api/kyc/numbers/available?from=09603000001&count=0')->assertStatus(422);
        $this->kycCall('GET', '/api/kyc/numbers/available')->assertStatus(422);
    }

    public function test_available_stops_at_range_end(): void
    {
        $this->rangedReseller();
        $this->take('09603000098');
        $this->kycCall('GET', '/api/kyc/numbers/available?from=09603000097&count=10')
            ->assertOk()->assertExactJson(['data' => ['09603000097', '09603000099']]);
    }

    public function test_available_from_outside_range_422(): void
    {
        $this->rangedReseller();
        $this->kycCall('GET', '/api/kyc/numbers/available?from=09604000001')
            ->assertStatus(422)->assertExactJson(['message' => 'Number 09604000001 is outside the allowed range.']);
    }

    public function test_available_keeps_width_and_leading_zero(): void
    {
        $this->configureKycApi();
        $this->kycCall('GET', '/api/kyc/numbers/available?from=0999998&count=5')
            ->assertOk()->assertExactJson(['data' => ['0999998', '0999999']]);
    }

    public function test_ranges_of_reseller(): void
    {
        $this->rangedReseller();
        $this->kycCall('GET', '/api/kyc/numbers/ranges')
            ->assertOk()->assertExactJson(['limited' => true, 'ranges' => [['start' => '09603000001', 'end' => '09603000099']]]);
    }

    public function test_ranges_for_direct_clients_are_unlimited(): void
    {
        $this->configureKycApi();
        \App\Models\User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        \App\Models\SystemSetting::set('kyc_api_parent_id', '');
        $this->kycCall('GET', '/api/kyc/numbers/ranges')->assertOk()->assertExactJson(['limited' => false, 'ranges' => []]);
    }

    public function test_new_number_endpoints_need_a_token(): void
    {
        $this->configureKycApi();
        foreach ([['GET', '/api/kyc/numbers/available?from=09603000001'], ['GET', '/api/kyc/numbers/ranges'], ['POST', '/api/kyc/numbers/check']] as [$m, $u]) {
            $this->kycCall($m, $u, $m === 'POST' ? ['numbers' => ['09603000001']] : null, ['Authorization' => null])->assertStatus(401);
        }
    }

    public function test_lookup_binds_numbers_as_strings_so_the_index_is_used(): void
    {
        // PHP turns numeric array keys like "8809603000001" into ints; MySQL then casts every
        // varchar username to a number and cannot use the unique index (3 s on 15k SIPs).
        $bindings = [];
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$bindings) { $bindings = array_merge($bindings, $q->bindings); });

        app(NumberAllocator::class)->taken(['09603000001', '8809603000002']);

        $this->assertNotEmpty($bindings);
        foreach ($bindings as $b) {
            $this->assertIsString($b, 'non-string binding: ' . var_export($b, true));
        }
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

    /** Review 12 Dec: with no ranges (direct clients) an 880X number must not slip past a taken 0X. */
    public function test_international_form_is_taken_when_national_form_is(): void
    {
        $this->configureKycApi();
        \App\Models\User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        \App\Models\SystemSetting::set('kyc_api_parent_id', '');
        $this->did('09612345678');
        $this->take('01711000001');

        $this->kycCall('GET', '/api/kyc/numbers/8809612345678')
            ->assertOk()->assertExactJson(['number' => '8809612345678', 'free' => false, 'reason' => 'did']);
        $this->kycCall('GET', '/api/kyc/numbers/8801711000001')
            ->assertOk()->assertExactJson(['number' => '8801711000001', 'free' => false, 'reason' => 'sip_account']);
        $this->assertFalse(app(NumberAllocator::class)->isFree('8801711000001'));
    }

    /** Two forms of one number in the same check must both be answered from the same rows. */
    public function test_bulk_check_with_two_forms_of_one_taken_number(): void
    {
        $this->take('8801711000001');

        $status = app(NumberAllocator::class)->status(['01711000001', '8801711000001'], null);
        $this->assertSame(['01711000001' => 'sip_account', '8801711000001' => 'sip_account'], $status);
    }
}
