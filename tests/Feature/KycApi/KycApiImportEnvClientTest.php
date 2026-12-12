<?php

namespace Tests\Feature\KycApi;

use App\Models\KycApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\SignsKycApiRequests;
use Tests\TestCase;

class KycApiImportEnvClientTest extends TestCase
{
    use RefreshDatabase, SignsKycApiRequests;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['kyc.api'])->get('/api/kyc/_probe', fn () => response()->json(['ok' => true]));
        $this->configureKycApi();
        // Start from "only .env credentials": the helper's API user goes away.
        KycApiClient::query()->delete();
        $this->legacy();
    }

    private function legacy(?string $hash = null, ?string $secret = null, ?array $ips = null): void
    {
        config([
            'kyc_api.legacy.token_sha256'   => $hash ?? hash('sha256', $this->kycToken),
            'kyc_api.legacy.signing_secret' => $secret ?? $this->kycSecret,
            'kyc_api.legacy.allowed_ips'    => $ips ?? [$this->kycIp],
        ]);
    }

    public function test_import_creates_client_that_passes_the_gate(): void
    {
        $this->kycCall('GET', '/api/kyc/_probe')->assertStatus(503);

        $this->assertSame(0, Artisan::call('kyc-api:import-env-client', ['name' => 'KYC portal']));

        $client = KycApiClient::sole();
        $this->assertSame('KYC portal', $client->name);
        $this->assertSame([$this->kycIp], $client->allowed_ips);
        $this->kycCall('GET', '/api/kyc/_probe')->assertOk();
    }

    public function test_import_refuses_duplicate_token(): void
    {
        Artisan::call('kyc-api:import-env-client', ['name' => 'KYC portal']);
        $this->assertSame(1, Artisan::call('kyc-api:import-env-client', ['name' => 'Another']));
        $this->assertSame(1, KycApiClient::count());
    }

    public function test_import_refuses_taken_name(): void
    {
        KycApiClient::create(['name' => 'KYC portal', 'token_sha256' => hash('sha256', 'x'), 'signing_secret' => 's', 'allowed_ips' => []]);
        $this->assertSame(1, Artisan::call('kyc-api:import-env-client', ['name' => 'KYC portal']));
        $this->assertSame(1, KycApiClient::count());
    }

    public function test_import_refuses_missing_env(): void
    {
        config(['kyc_api.legacy.token_sha256' => null]);
        $this->assertSame(1, Artisan::call('kyc-api:import-env-client', ['name' => 'KYC portal']));

        $this->legacy();
        config(['kyc_api.legacy.signing_secret' => '']);
        $this->assertSame(1, Artisan::call('kyc-api:import-env-client', ['name' => 'KYC portal']));

        $this->assertSame(0, KycApiClient::count());
    }

    public function test_import_refuses_malformed_hash(): void
    {
        $this->legacy(hash: 'not-a-sha256');
        $this->assertSame(1, Artisan::call('kyc-api:import-env-client', ['name' => 'KYC portal']));
        $this->assertSame(0, KycApiClient::count());
    }

    public function test_import_without_ips_warns_and_client_has_none(): void
    {
        $this->legacy(ips: []);
        $this->assertSame(0, Artisan::call('kyc-api:import-env-client', ['name' => 'KYC portal']));
        $this->assertStringContainsString('no allowed IP', Artisan::output());
        $this->assertSame([], KycApiClient::sole()->allowed_ips);
    }

    public function test_import_output_has_no_secret(): void
    {
        Artisan::call('kyc-api:import-env-client', ['name' => 'KYC portal']);
        $out = Artisan::output();

        $this->assertStringNotContainsString($this->kycSecret, $out);
        $this->assertStringNotContainsString(hash('sha256', $this->kycToken), $out);
    }
}
