<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\Rate;
use App\Models\RateGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Client Accounts → "Move to Reseller": single / several / all-matching-filter,
 * with the engine's call-admission rules checked before anything moves.
 */
class ClientMoveTest extends TestCase
{
    use RefreshDatabase;

    private User $super;
    private RateGroup $sellRates;   // client rate group
    private RateGroup $costRates;   // reseller rate group
    private User $oldReseller;
    private User $newReseller;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super_admin', 'admin', 'recharge_admin', 'reseller', 'client'] as $r) {
            Role::create(['name' => $r]);
        }
        $this->super = User::factory()->create(['role' => 'super_admin']);
        $this->super->assignRole('super_admin');

        $this->sellRates = RateGroup::factory()->create(['name' => 'Sell', 'created_by' => $this->super->id]);
        $this->costRates = RateGroup::factory()->create(['name' => 'Cost', 'created_by' => $this->super->id]);
        Rate::factory()->create(['rate_group_id' => $this->sellRates->id, 'prefix' => '88017']);
        Rate::factory()->create(['rate_group_id' => $this->sellRates->id, 'prefix' => '88018']);
        Rate::factory()->create(['rate_group_id' => $this->costRates->id, 'prefix' => '880']);

        $this->oldReseller = $this->reseller('Old Reseller');
        $this->newReseller = $this->reseller('New Reseller');
    }

    private function reseller(string $name, array $attrs = []): User
    {
        $u = User::factory()->reseller()->create($attrs + ['name' => $name, 'rate_group_id' => $this->costRates->id]);
        $u->assignRole('reseller');

        return $u;
    }

    private function client(User $parent, array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['role' => 'client', 'parent_id' => $parent->id, 'rate_group_id' => $this->sellRates->id]);
        $u->assignRole('client');

        return $u;
    }

    private function preview(array $body, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->super)->postJson(route('admin.users.move.preview'), $body);
    }

    private function move(array $body, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->super)->post(route('admin.users.move'), $body);
    }

    public function test_moves_selected_clients_and_rebuilds_hierarchy_path(): void
    {
        $a = $this->client($this->oldReseller);
        $b = $this->client($this->oldReseller);
        $untouched = $this->client($this->oldReseller);

        $this->move(['mode' => 'selected', 'user_ids' => [$a->id, $b->id], 'target' => $this->newReseller->id])
            ->assertSessionHas('success', 'Moved 2 client(s) to New Reseller.');

        foreach ([$a, $b] as $c) {
            $c->refresh();
            $this->assertSame($this->newReseller->id, $c->parent_id);
            $this->assertSame($this->newReseller->hierarchy_path . $c->id . '/', $c->hierarchy_path);
            $this->assertSame($this->sellRates->id, $c->rate_group_id, 'rate group kept');
        }
        $this->assertSame($this->oldReseller->id, $untouched->fresh()->parent_id);
        $this->assertContains($a->id, $this->newReseller->fresh()->descendantIds());
    }

    public function test_balance_is_not_touched(): void
    {
        $a = $this->client($this->oldReseller, ['balance' => '42.5000']);
        $resellerBalance = $this->oldReseller->balance;

        $this->move(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => $this->newReseller->id]);

        $this->assertEquals('42.5000', $a->fresh()->balance);
        $this->assertEquals($resellerBalance, $this->oldReseller->fresh()->balance);
        $this->assertSame(0, DB::table('transactions')->count());
    }

    public function test_can_change_rate_group_while_moving(): void
    {
        $other = RateGroup::factory()->create(['created_by' => $this->super->id]);
        Rate::factory()->create(['rate_group_id' => $other->id, 'prefix' => '88019']);
        $a = $this->client($this->oldReseller);

        $this->move(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => $this->newReseller->id, 'rate_group_id' => $other->id])
            ->assertSessionHas('success');

        $this->assertSame($other->id, $a->fresh()->rate_group_id);
    }

    public function test_cannot_assign_another_resellers_private_rate_group(): void
    {
        $private = RateGroup::factory()->reseller()->create(['created_by' => $this->oldReseller->id]);
        $a = $this->client($this->oldReseller);

        $this->preview(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => $this->newReseller->id, 'rate_group_id' => $private->id])
            ->assertOk()->assertJsonFragment(['blockers' => ['That rate group cannot be used under New Reseller.']]);

        $this->move(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => $this->newReseller->id, 'rate_group_id' => $private->id])
            ->assertSessionHas('error');
        $this->assertSame($this->oldReseller->id, $a->fresh()->parent_id);
    }

    public function test_moves_all_clients_matching_the_filter(): void
    {
        $a = $this->client($this->oldReseller);
        $b = $this->client($this->oldReseller);
        $elsewhere = $this->client($this->newReseller);
        $third = $this->reseller('Third');
        $other = $this->client($third);

        $this->preview(['mode' => 'filter', 'filters' => ['parent_id' => $this->oldReseller->id], 'target' => $this->newReseller->id])
            ->assertOk()->assertJson(['total' => 2, 'count' => 2, 'blockers' => []]);

        $this->move(['mode' => 'filter', 'filters' => ['parent_id' => $this->oldReseller->id], 'target' => $this->newReseller->id])
            ->assertSessionHas('success', 'Moved 2 client(s) to New Reseller.');

        $this->assertSame($this->newReseller->id, $a->fresh()->parent_id);
        $this->assertSame($this->newReseller->id, $b->fresh()->parent_id);
        $this->assertSame($third->id, $other->fresh()->parent_id);
        $this->assertSame($this->newReseller->id, $elsewhere->fresh()->parent_id);
    }

    public function test_filter_mode_never_moves_resellers(): void
    {
        $this->client($this->oldReseller);
        $this->move(['mode' => 'filter', 'filters' => ['role' => 'reseller'], 'target' => $this->newReseller->id]);

        $this->assertNull($this->oldReseller->fresh()->parent_id);
    }

    public function test_reseller_without_rate_group_blocks_the_move(): void
    {
        $bare = $this->reseller('Bare', ['rate_group_id' => null]);
        $a = $this->client($this->oldReseller);

        $this->preview(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => $bare->id])
            ->assertOk()->assertJsonPath('blockers.0', 'Bare has no rate group — the switch would reject every call of the moved clients.');

        $this->move(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => $bare->id, 'accept_warnings' => 1])
            ->assertSessionHas('error');
        $this->assertSame($this->oldReseller->id, $a->fresh()->parent_id);
    }

    public function test_uncovered_prefixes_warn_and_need_confirmation(): void
    {
        $narrow = RateGroup::factory()->create(['created_by' => $this->super->id]);
        Rate::factory()->create(['rate_group_id' => $narrow->id, 'prefix' => '88017']);
        $target = $this->reseller('Narrow', ['rate_group_id' => $narrow->id]);
        $a = $this->client($this->oldReseller);

        $res = $this->preview(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => $target->id])->assertOk();
        $this->assertSame([], $res->json('blockers'));
        $this->assertStringContainsString('1 prefix(es) have no rate', $res->json('warnings.0'));
        $this->assertStringContainsString('88018', $res->json('warnings.0'));

        $this->move(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => $target->id])->assertSessionHas('error');
        $this->assertSame($this->oldReseller->id, $a->fresh()->parent_id);

        $this->move(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => $target->id, 'accept_warnings' => 1])->assertSessionHas('success');
        $this->assertSame($target->id, $a->fresh()->parent_id);
    }

    public function test_empty_prepaid_reseller_warns(): void
    {
        $broke = $this->reseller('Broke', ['balance' => '0.0000', 'credit_limit' => '0.0000']);
        $a = $this->client($this->oldReseller);

        $res = $this->preview(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => $broke->id])->assertOk();
        $this->assertStringContainsString('has no balance', $res->json('warnings.0'));
    }

    public function test_live_calls_are_reported(): void
    {
        $a = $this->client($this->oldReseller);
        DB::table('call_records')->insert([
            'uuid' => 'live-1', 'user_id' => $a->id, 'reseller_id' => $this->oldReseller->id,
            'caller' => '1', 'callee' => '8801711000000', 'call_start' => now(), 'status' => 'in_progress',
            'disposition' => 'ANSWERED', 'created_at' => now(),
        ]);

        $res = $this->preview(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => $this->newReseller->id])->assertOk();
        $this->assertContains('1 call(s) in progress — they continue and are billed to the current reseller.', $res->json('info'));
    }

    public function test_direct_is_super_admin_only_and_works(): void
    {
        $a = $this->client($this->oldReseller);
        $this->move(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => 'direct'])
            ->assertSessionHas('success');
        $this->assertSame($this->super->id, $a->fresh()->parent_id);
    }

    public function test_regular_admin_is_scoped_to_assigned_resellers(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->assignRole('admin');
        DB::table('admin_resellers')->insert(['admin_id' => $admin->id, 'reseller_id' => $this->oldReseller->id, 'created_at' => now(), 'updated_at' => now()]);
        $mine = $this->client($this->oldReseller);

        // Target outside scope → refused.
        $this->move(['mode' => 'selected', 'user_ids' => [$mine->id], 'target' => $this->newReseller->id], $admin)
            ->assertSessionHasErrors('target');
        // Direct → refused for a regular admin.
        $this->move(['mode' => 'selected', 'user_ids' => [$mine->id], 'target' => 'direct'], $admin)
            ->assertSessionHasErrors('target');

        // Client outside scope is silently not part of the selection.
        DB::table('admin_resellers')->insert(['admin_id' => $admin->id, 'reseller_id' => $this->newReseller->id, 'created_at' => now(), 'updated_at' => now()]);
        $third = $this->reseller('Third');
        $foreign = $this->client($third);
        \Illuminate\Support\Facades\Cache::flush();

        $this->move(['mode' => 'selected', 'user_ids' => [$mine->id, $foreign->id], 'target' => $this->newReseller->id], $admin)
            ->assertSessionHas('success', 'Moved 1 client(s) to New Reseller.');
        $this->assertSame($third->id, $foreign->fresh()->parent_id);
    }

    public function test_audit_log_keeps_enough_to_undo(): void
    {
        $other = RateGroup::factory()->create(['created_by' => $this->super->id]);
        $a = $this->client($this->oldReseller);

        $this->move(['mode' => 'selected', 'user_ids' => [$a->id], 'target' => $this->newReseller->id, 'rate_group_id' => $other->id, 'accept_warnings' => 1]);

        $log = AuditLog::where('action', 'client.moved_to_reseller')->firstOrFail();
        $data = json_encode([$log->old_values, $log->new_values]);
        $this->assertStringContainsString('"' . $this->oldReseller->id . '":[' . $a->id . ']', $data);
        $this->assertStringContainsString('"' . $this->sellRates->id . '":[' . $a->id . ']', $data);
    }

    public function test_client_list_shows_checkboxes_and_move_modal(): void
    {
        $a = $this->client($this->oldReseller);
        $html = $this->actingAs($this->super)->get(route('admin.users.index', ['role' => 'client']))->assertOk()->getContent();

        $this->assertStringContainsString('value="' . $a->id . '" x-model.number="ids"', $html);
        $this->assertStringContainsString('Move to Reseller', $html);
        $this->assertStringContainsString(route('admin.users.move'), $html);
    }
}
