<?php

namespace Tests\Feature\Admin;

use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Adjust Balance (credit) for payments made outside the system: payment date/time
 * and transaction reference are stored on the payment; a reference already used
 * is refused; any Source works (payments.payment_method is an ENUM) and the
 * credit and its payment record are written together.
 */
class AdjustBalancePaymentDetailsTest extends TestCase
{
    use RefreshDatabase;

    private User $super;
    private User $reseller;
    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super_admin', 'admin', 'recharge_admin', 'reseller', 'client'] as $r) {
            Role::create(['name' => $r]);
        }
        $this->super = User::factory()->create(['role' => 'super_admin']);
        $this->super->assignRole('super_admin');
        $this->reseller = User::factory()->reseller()->create(['balance' => 0]);
        $this->client = User::factory()->create(['role' => 'client', 'parent_id' => $this->reseller->id, 'balance' => 0]);
    }

    private function adjust(array $body, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->super)->post(route('admin.users.adjust-balance', $this->client), $body + [
            'operation' => 'credit', 'amount' => 100, 'source' => 'bkash',
        ]);
    }

    public function test_bkash_credit_stores_paid_time_and_reference(): void
    {
        $this->adjust(['paid_at' => '2026-12-14T10:30', 'payment_reference' => '9KF3A2B7XQ'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame('100.0000', (string) $this->client->fresh()->balance);
        $p = Payment::sole();
        $this->assertSame('manual_admin', $p->payment_method);           // ENUM-safe
        $this->assertSame('bkash', Transaction::find($p->transaction_id)->source); // exact source kept
        $this->assertSame('2026-12-14 10:30:00', $p->paid_at->format('Y-m-d H:i:s'));
        $this->assertSame('9KF3A2B7XQ', $p->payment_reference);
    }

    public function test_every_modal_source_works(): void
    {
        foreach (['cash', 'cheque', 'nagad', 'stripe', 'bank_transfer', 'other'] as $i => $source) {
            $this->adjust(['source' => $source, 'amount' => 1])->assertSessionHasNoErrors();
        }
        $this->assertSame(6, Payment::count());
        $this->assertSame('bank_transfer', Payment::where('id', Payment::max('id') - 1)->value('payment_method'));
    }

    public function test_reused_reference_is_refused_and_nothing_is_credited(): void
    {
        $this->adjust(['payment_reference' => 'TX-1']);
        $this->adjust(['payment_reference' => 'TX-1'])->assertSessionHasErrors('payment_reference');

        $this->assertSame('100.0000', (string) $this->client->fresh()->balance);
        $this->assertSame(1, Payment::count());
    }

    public function test_future_payment_time_is_refused(): void
    {
        $this->adjust(['paid_at' => now()->addDay()->format('Y-m-d\TH:i')])->assertSessionHasErrors('paid_at');
        $this->assertSame('0.0000', (string) $this->client->fresh()->balance);
    }

    public function test_fields_are_optional(): void
    {
        $this->adjust([])->assertSessionHasNoErrors();
        $p = Payment::sole();
        $this->assertNull($p->paid_at);
        $this->assertNull($p->payment_reference);
    }

    public function test_credit_and_payment_are_one_unit(): void
    {
        // Make the payment insert fail: the credit must be rolled back with it.
        Payment::creating(function () {
            throw new \RuntimeException('payment insert failed');
        });
        $this->adjust(['payment_reference' => 'TX-9']);

        $this->assertSame('0.0000', (string) $this->client->fresh()->balance);
        $this->assertSame(0, Transaction::count());
    }

    public function test_balance_page_stores_the_same_fields(): void
    {
        $this->actingAs($this->super)->post(route('admin.balance.store'), [
            'user_id' => $this->client->id, 'operation' => 'credit', 'amount' => 50, 'source' => 'nagad',
            'paid_at' => '2026-12-13T09:00', 'payment_reference' => 'NG-77',
        ])->assertSessionHasNoErrors();
        $p = Payment::sole();
        $this->assertSame('NG-77', $p->payment_reference);
        $this->assertSame('2026-12-13 09:00:00', $p->paid_at->format('Y-m-d H:i:s'));
    }

    public function test_balance_page_refuses_accounts_outside_a_regular_admins_resellers(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->assignRole('admin');
        $outside = User::factory()->create(['role' => 'client', 'parent_id' => User::factory()->reseller()->create()->id, 'balance' => 0]);

        $this->actingAs($admin)->post(route('admin.balance.store'), [
            'user_id' => $outside->id, 'operation' => 'credit', 'amount' => 50,
        ])->assertForbidden();
        $this->assertSame('0.0000', (string) $outside->fresh()->balance);

        DB::table('admin_resellers')->insert(['admin_id' => $admin->id, 'reseller_id' => $this->reseller->id, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\Cache::flush(); // reseller list is cached 5 min
        $this->actingAs($admin)->post(route('admin.balance.store'), [
            'user_id' => $this->client->id, 'operation' => 'credit', 'amount' => 50,
        ])->assertSessionHasNoErrors();
        $this->assertSame('50.0000', (string) $this->client->fresh()->balance);

        $html = $this->actingAs($admin)->get(route('admin.balance.create'))->assertOk()->getContent();
        $this->assertStringNotContainsString('"id":' . $outside->id . ',', $html);
    }

    public function test_payments_list_shows_and_finds_the_reference(): void
    {
        $this->adjust(['paid_at' => '2026-12-14T10:30', 'payment_reference' => 'ABC123']);
        $this->actingAs($this->super)->get(route('admin.payments.index', ['reference' => 'ABC']))
            ->assertOk()->assertSee('ABC123')->assertSee('Paid Dec 14, 10:30')->assertSee('Bkash');
        $this->actingAs($this->super)->get(route('admin.payments.index', ['reference' => 'ZZZ']))
            ->assertOk()->assertDontSee('ABC123');
    }

    public function test_modal_has_the_fields(): void
    {
        $html = $this->actingAs($this->super)->get(route('admin.users.show', $this->client))->assertOk()->getContent();
        $this->assertStringContainsString('name="paid_at"', $html);
        $this->assertStringContainsString('name="payment_reference"', $html);
    }

    // --- recharge admin -----------------------------------------------------------

    private function rechargeAdmin(): User
    {
        $ra = User::factory()->create(['role' => 'recharge_admin']);
        $ra->assignRole('recharge_admin');
        DB::table('admin_resellers')->insert(['admin_id' => $ra->id, 'reseller_id' => $this->reseller->id, 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\Cache::flush();

        return $ra;
    }

    public function test_recharge_admin_credit_stores_paid_time_and_reference(): void
    {
        $this->actingAs($this->rechargeAdmin())->post(route('recharge-admin.balance.store'), [
            'user_id' => $this->client->id, 'operation' => 'credit', 'amount' => 20, 'reason' => 'bKash payment',
            'paid_at' => '2026-12-14T09:15', 'payment_reference' => 'RA-55',
        ])->assertSessionHasNoErrors();

        $p = Payment::sole();
        $this->assertSame('recharge_admin', $p->payment_method);
        $this->assertSame('RA-55', $p->payment_reference);
        $this->assertSame('2026-12-14 09:15:00', $p->paid_at->format('Y-m-d H:i:s'));
        $this->assertSame('20.0000', (string) $this->client->fresh()->balance);
    }

    public function test_recharge_admin_credit_and_payment_are_one_unit(): void
    {
        $ra = $this->rechargeAdmin();
        Payment::creating(function () {
            throw new \RuntimeException('payment insert failed');
        });
        $this->actingAs($ra)->post(route('recharge-admin.balance.store'), [
            'user_id' => $this->client->id, 'operation' => 'credit', 'amount' => 20, 'reason' => 'bKash payment',
        ]);
        $this->assertSame('0.0000', (string) $this->client->fresh()->balance);
        $this->assertSame(0, Transaction::count());
    }

    public function test_recharge_admin_page_has_the_fields(): void
    {
        $html = $this->actingAs($this->rechargeAdmin())->get(route('recharge-admin.balance.create'))->assertOk()->getContent();
        $this->assertStringContainsString('name="paid_at"', $html);
        $this->assertStringContainsString('name="payment_reference"', $html);
        $this->assertStringContainsString('x-model="operation"', $html);
    }

    // --- reseller transfer ----------------------------------------------------------

    private function transfer(array $body)
    {
        $this->reseller->forceFill(['balance' => 500])->save();

        return $this->actingAs($this->reseller)->post(route('reseller.balance.store'), $body + [
            'user_id' => $this->client->id, 'amount' => 40, 'source' => 'bkash',
        ]);
    }

    public function test_reseller_transfer_stores_paid_time_and_reference(): void
    {
        $this->transfer(['paid_at' => '2026-12-14T08:00', 'payment_reference' => 'RS-1'])
            ->assertSessionHasNoErrors()->assertRedirect(route('reseller.clients.show', $this->client));

        $p = Payment::sole();
        $this->assertSame('RS-1', $p->payment_reference);
        $this->assertSame('2026-12-14 08:00:00', $p->paid_at->format('Y-m-d H:i:s'));
        $this->assertSame('40.0000', (string) $this->client->fresh()->balance);
        $this->assertSame('460.0000', (string) $this->reseller->fresh()->balance);
        $this->assertSame(1, Transaction::where('type', 'transfer_out')->where('user_id', $this->reseller->id)->count());
    }

    public function test_reseller_transfer_is_all_or_nothing(): void
    {
        Payment::creating(function () {
            throw new \RuntimeException('payment insert failed');
        });
        $this->transfer([]);
        $this->assertSame('500.0000', (string) $this->reseller->fresh()->balance); // not debited
        $this->assertSame('0.0000', (string) $this->client->fresh()->balance);
        $this->assertSame(0, Transaction::count());
    }

    public function test_reseller_cannot_probe_another_resellers_references(): void
    {
        $otherReseller = User::factory()->reseller()->create();
        $otherClient = User::factory()->create(['role' => 'client', 'parent_id' => $otherReseller->id]);
        Payment::create(['user_id' => $otherClient->id, 'amount' => 1, 'currency' => 'USD', 'payment_method' => 'manual_admin',
            'status' => 'completed', 'completed_at' => now(), 'payment_reference' => 'SHARED-9']);

        // Another reseller's reference is invisible: no refusal, so nothing leaks.
        $this->transfer(['payment_reference' => 'SHARED-9'])->assertSessionHasNoErrors();
        $this->assertSame('460.0000', (string) $this->reseller->fresh()->balance);

        // Its own earlier reference is still refused.
        $this->actingAs($this->reseller)->post(route('reseller.balance.store'), [
            'user_id' => $this->client->id, 'amount' => 1, 'payment_reference' => 'SHARED-9',
        ])->assertSessionHasErrors('payment_reference');
        $this->assertSame('460.0000', (string) $this->reseller->fresh()->balance);
    }

    public function test_reseller_pages_have_the_fields(): void
    {
        foreach ([route('reseller.balance.create'), route('reseller.clients.show', $this->client)] as $url) {
            $html = $this->actingAs($this->reseller)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('name="paid_at"', $html, $url);
            $this->assertStringContainsString('name="payment_reference"', $html, $url);
        }
    }
}
