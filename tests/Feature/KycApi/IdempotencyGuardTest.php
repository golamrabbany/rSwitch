<?php

namespace Tests\Feature\KycApi;

use App\Models\KycApiIdempotency;
use App\Models\Transaction;
use App\Models\User;
use App\Services\KycApi\IdempotencyGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IdempotencyGuardTest extends TestCase
{
    use RefreshDatabase;

    private function guard(): IdempotencyGuard
    {
        return app(IdempotencyGuard::class);
    }

    public function test_first_call_proceeds(): void
    {
        $r = $this->guard()->begin('kyc-registration-1', str_repeat('a', 64));
        $this->assertSame('proceed', $r->action);
        $this->assertDatabaseHas('kyc_api_idempotency', ['key' => 'kyc-registration-1', 'completed_at' => null]);
    }

    public function test_completed_key_replays_identical_body(): void
    {
        $body = ['account' => ['code' => '7', 'login' => '09603000001', 'password' => 'Secret123'], 'sip_accounts' => []];
        $this->guard()->begin('k', 'h');
        $this->guard()->complete('k', 201, $body);

        $r = $this->guard()->begin('k', 'h');
        $this->assertSame('replay', $r->action);
        $this->assertSame(201, $r->status);
        $this->assertSame($body, $r->body);
    }

    public function test_stored_response_is_encrypted(): void
    {
        $this->guard()->begin('k', 'h');
        $this->guard()->complete('k', 201, ['account' => ['password' => 'Pl41nTextPw']]);

        $raw = DB::table('kyc_api_idempotency')->where('key', 'k')->value('response');
        $this->assertStringNotContainsString('Pl41nTextPw', $raw);
    }

    public function test_same_key_different_hash_conflicts(): void
    {
        $this->guard()->begin('k', 'h1');
        $this->guard()->complete('k', 201, ['x' => 1]);

        $r = $this->guard()->begin('k', 'h2');
        $this->assertSame('conflict', $r->action);
        $this->assertSame('Idempotency-Key reused with a different request.', $r->message);
    }

    public function test_in_progress_conflicts(): void
    {
        $this->guard()->begin('k', 'h');

        $r = $this->guard()->begin('k', 'h');
        $this->assertSame('conflict', $r->action);
        $this->assertSame('Already in progress, try again shortly.', $r->message);
    }

    public function test_stale_in_progress_proceeds(): void
    {
        $this->guard()->begin('k', 'h');
        $this->travel(11)->minutes();

        $this->assertSame('proceed', $this->guard()->begin('k', 'h')->action);
    }

    public function test_expired_completed_proceeds(): void
    {
        $this->guard()->begin('k', 'h');
        $this->guard()->complete('k', 201, ['x' => 1]);
        $this->travel(25)->hours();

        $this->assertSame('proceed', $this->guard()->begin('k', 'h')->action);
    }

    public function test_abandon_allows_retry(): void
    {
        $this->guard()->begin('k', 'h');
        $this->guard()->abandon('k');

        $this->assertSame('proceed', $this->guard()->begin('k', 'h')->action);
    }

    public function test_prune_removes_rows_older_than_a_day(): void
    {
        $this->guard()->begin('old', 'h');
        $this->travel(25)->hours();
        $this->guard()->begin('new', 'h');

        Artisan::call('model:prune', ['--model' => [KycApiIdempotency::class]]);

        $this->assertDatabaseMissing('kyc_api_idempotency', ['key' => 'old']);
        $this->assertDatabaseHas('kyc_api_idempotency', ['key' => 'new']);
    }

    public function test_signup_credit_type_accepted(): void
    {
        $t = Transaction::create([
            'user_id' => User::factory()->client()->create()->id,
            'type' => 'signup_credit',
            'amount' => '10.0000',
            'balance_after' => '10.0000',
            'description' => 'KYC signup balance (kyc-1)',
            'created_at' => now(),
        ]);
        $this->assertSame('signup_credit', $t->fresh()->type);
    }

    public function test_kyc_api_accounts_table_exists(): void
    {
        $user = User::factory()->client()->create();
        \App\Models\KycApiAccount::create(['reference' => 'kyc-1', 'user_id' => $user->id, 'nid' => '1234567890', 'source' => 'Self sign-up']);
        $this->assertSame($user->id, \App\Models\KycApiAccount::first()->user->id);
    }
}
