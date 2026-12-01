<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\SalesChannel;
use App\Models\Territory;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Approved CH-1: the server assigns the B2B sales channel; the client never chooses it. */
class B2bSalesChannelTest extends TestCase
{
    use RefreshDatabase;

    private function auth(User $user): array
    {
        return ['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']];
    }

    /** @return array{0: User, 1: Outlet, 2: Product} */
    private function buyer(): array
    {
        $user = User::factory()->outlet()->create();
        $outlet = Outlet::factory()->create(['user_id' => $user->id]);

        return [$user, $outlet, Product::factory()->create(['price' => 1000, 'stock_quantity' => 50])];
    }

    private function place(User $user, Product $product, string $key, array $extra = []): TestResponse
    {
        return $this->withHeaders($this->auth($user))->postJson('/api/orders', array_merge([
            'items' => [['product_id' => $product->id, 'quantity' => 1]], 'idempotency_key' => $key,
        ], $extra));
    }

    private function code(Order $order): ?string
    {
        return $order->sales_channel_id ? SalesChannel::find($order->sales_channel_id)->code : null;
    }

    public function test_an_outlet_order_without_a_configured_default_gets_the_outlet_source_channel(): void
    {
        [$user, , $product] = $this->buyer();

        $response = $this->place($user, $product, 'ch-1')->assertCreated();

        $order = Order::findOrFail($response->json('data.id'));
        $this->assertSame('B2B-OUTLET', $this->code($order));
        $this->assertArrayNotHasKey('sales_channel_id', $response->json('data'), 'the default order contract is unchanged');
    }

    public function test_a_sales_rep_order_gets_the_sales_source_channel(): void
    {
        $territory = Territory::create(['name' => 'T', 'code' => 'T1']);
        $sales = User::factory()->sales()->create(['is_active' => true, 'territory_id' => $territory->id]);
        $outlet = Outlet::factory()->create(['territory_id' => $territory->id]);
        $product = Product::factory()->create(['price' => 1000, 'stock_quantity' => 50]);

        $response = $this->withHeaders($this->auth($sales))->postJson('/api/sales/orders', [
            'outlet_id' => $outlet->id, 'items' => [['product_id' => $product->id, 'quantity' => 1]], 'idempotency_key' => 'ch-sales-1',
        ])->assertCreated();

        $this->assertSame('B2B-SALES', $this->code(Order::findOrFail($response->json('data.id'))));
    }

    public function test_a_channel_supplied_by_the_client_is_ignored(): void
    {
        [$user, , $product] = $this->buyer();
        $other = SalesChannel::create(['code' => 'WILD', 'name' => 'Wild', 'type' => 'other']);

        $response = $this->place($user, $product, 'ch-evil', ['sales_channel_id' => $other->id])->assertCreated();

        $this->assertSame('B2B-OUTLET', $this->code(Order::findOrFail($response->json('data.id'))));
    }

    public function test_the_outlet_default_wins_when_active_and_falls_back_when_it_is_not(): void
    {
        [$user, $outlet, $product] = $this->buyer();
        $admin = User::factory()->admin()->create();
        $channel = SalesChannel::create(['code' => 'DIST-A', 'name' => 'Distributor A', 'type' => 'distributor']);

        $this->withHeaders($this->auth($admin))->patchJson("/api/admin/outlets/{$outlet->id}", ['default_sales_channel_id' => $channel->id])->assertOk();
        $this->assertSame('DIST-A', $this->code(Order::findOrFail($this->place($user, $product, 'ch-def')->json('data.id'))));
        $this->assertDatabaseHas('audit_logs', ['action' => 'outlet.updated', 'entity_id' => (string) $outlet->id]);

        $channel->update(['is_active' => false]);
        $this->assertSame('B2B-OUTLET', $this->code(Order::findOrFail($this->place($user, $product, 'ch-fallback')->json('data.id'))), 'an inactive default must not be used');
    }

    public function test_the_stored_channel_is_stable_on_replay_and_when_configuration_changes_later(): void
    {
        [$user, $outlet, $product] = $this->buyer();
        $first = $this->place($user, $product, 'ch-stable')->assertCreated();
        $channelAtAcceptance = Order::findOrFail($first->json('data.id'))->sales_channel_id;

        $newDefault = SalesChannel::create(['code' => 'LATER', 'name' => 'Later', 'type' => 'other']);
        $outlet->update(['default_sales_channel_id' => $newDefault->id]);

        $replay = $this->place($user, $product, 'ch-stable')->assertOk();
        $this->assertSame($first->json('data.id'), $replay->json('data.id'));
        $this->assertSame(1, Order::count());
        $this->assertSame($channelAtAcceptance, Order::first()->sales_channel_id, 'history is never re-attributed');
        $this->assertSame('LATER', $this->code(Order::findOrFail($this->place($user, $product, 'ch-new')->json('data.id'))));
    }

    public function test_an_unresolvable_channel_never_discards_the_order_and_is_audited_not_invented(): void
    {
        [$user, , $product] = $this->buyer();
        SalesChannel::where('code', 'B2B-OUTLET')->update(['is_active' => false]);

        $response = $this->place($user, $product, 'ch-none')->assertCreated();

        $order = Order::findOrFail($response->json('data.id'));
        $this->assertNull($order->sales_channel_id);
        $event = AuditLog::where('action', 'order.channel_unresolved')->firstOrFail();
        $this->assertSame('failure', $event->result);
        $this->assertSame((string) $order->id, $event->entity_id);
        $this->assertSame('outlet', $event->summary['source']);
    }

    public function test_default_channel_configuration_validates_the_channel_and_is_admin_only(): void
    {
        [, $outlet] = $this->buyer();
        $admin = User::factory()->admin()->create();
        $inactive = SalesChannel::create(['code' => 'OFF', 'name' => 'Off', 'type' => 'other', 'is_active' => false]);

        $this->withHeaders($this->auth($admin))->patchJson("/api/admin/outlets/{$outlet->id}", ['default_sales_channel_id' => $inactive->id])->assertUnprocessable();
        $this->withHeaders($this->auth($admin))->patchJson("/api/admin/outlets/{$outlet->id}", ['default_sales_channel_id' => 999999])->assertUnprocessable();
        $this->withHeaders($this->auth($admin))->patchJson("/api/admin/outlets/{$outlet->id}", ['default_sales_channel_id' => null])->assertOk();
        foreach (['outlet', 'sales', 'driver', 'supplier'] as $role) {
            $this->withHeaders($this->auth(User::factory()->{$role}()->create()))->patchJson("/api/admin/outlets/{$outlet->id}", ['default_sales_channel_id' => SalesChannel::first()->id])->assertForbidden();
        }
    }

    public function test_a_channel_in_use_as_an_outlet_default_is_deactivated_not_deleted(): void
    {
        [, $outlet] = $this->buyer();
        $channel = SalesChannel::create(['code' => 'USED', 'name' => 'Used', 'type' => 'other']);
        $outlet->update(['default_sales_channel_id' => $channel->id]);

        $this->withHeaders($this->auth(User::factory()->admin()->create()))->deleteJson("/api/admin/sales-channels/{$channel->id}")->assertOk();

        $this->assertDatabaseHas('sales_channels', ['id' => $channel->id, 'is_active' => false]);
        $this->assertSame($channel->id, (int) $outlet->fresh()->default_sales_channel_id);
    }

    public function test_an_admin_override_needs_a_reason_records_previous_and_new_and_is_restricted(): void
    {
        [$user, , $product] = $this->buyer();
        $order = Order::findOrFail($this->place($user, $product, 'ch-ovr')->json('data.id'));
        $target = SalesChannel::create(['code' => 'WA', 'name' => 'WhatsApp', 'type' => 'whatsapp']);
        $admin = User::factory()->admin()->create();
        $url = "/api/admin/orders/{$order->id}/sales-channel";
        $previous = $order->sales_channel_id;

        $this->withHeaders($this->auth($admin))->patchJson($url, ['sales_channel_id' => $target->id])->assertUnprocessable();
        $this->withHeaders($this->auth($admin))->patchJson($url, ['sales_channel_id' => $target->id, 'reason' => 'abc'])->assertUnprocessable();
        $this->withHeaders($this->auth($admin))->patchJson($url, ['sales_channel_id' => 999999, 'reason' => 'Dipesan lewat WhatsApp'])->assertUnprocessable();

        $this->withHeaders($this->auth($admin))->patchJson($url, ['sales_channel_id' => $target->id, 'reason' => 'Dipesan lewat WhatsApp'])
            ->assertOk()->assertJsonPath('data.changed', true);
        $this->assertSame($target->id, (int) $order->fresh()->sales_channel_id);
        $event = AuditLog::where('action', 'order.channel_overridden')->firstOrFail();
        $this->assertSame($previous, $event->summary['previous_channel_id']);
        $this->assertSame($target->id, $event->summary['new_channel_id']);
        $this->assertSame('Dipesan lewat WhatsApp', $event->summary['reason']);
        $this->assertSame($admin->id, $event->user_id);

        // Re-applying the same channel is a no-op and writes no second event.
        $this->withHeaders($this->auth($admin))->patchJson($url, ['sales_channel_id' => $target->id, 'reason' => 'Dipesan lewat WhatsApp'])->assertOk()->assertJsonPath('data.changed', false);
        $this->assertSame(1, AuditLog::where('action', 'order.channel_overridden')->count());

        foreach (['outlet', 'sales', 'driver', 'supplier', 'finance'] as $role) {
            $this->withHeaders($this->auth(User::factory()->{$role}()->create()))->patchJson($url, ['sales_channel_id' => $target->id, 'reason' => 'Not allowed'])->assertForbidden();
        }

        $order->update(['status' => 'Cancelled']);
        $other = SalesChannel::create(['code' => 'OTH', 'name' => 'Other', 'type' => 'other']);
        $this->withHeaders($this->auth($admin))->patchJson($url, ['sales_channel_id' => $other->id, 'reason' => 'Cancelled order change'])->assertStatus(409);
    }

    public function test_the_override_refuses_pos_orders(): void
    {
        $seller = Outlet::factory()->create();
        $seller->is_pos_seller = true;
        $seller->save();
        $pos = Order::create(['order_id' => 'ORD-POS-1', 'outlet_id' => $seller->id, 'status' => 'Paid', 'total_amount' => 1000, 'idempotency_key' => 'pos-ovr']);
        $pos->forceFill(['source' => 'pos'])->save();
        $target = SalesChannel::create(['code' => 'X', 'name' => 'X', 'type' => 'other']);

        $this->withHeaders($this->auth(User::factory()->admin()->create()))
            ->patchJson("/api/admin/orders/{$pos->id}/sales-channel", ['sales_channel_id' => $target->id, 'reason' => 'Trying a POS order'])
            ->assertStatus(409);
        $this->assertNull($pos->fresh()->sales_channel_id);
    }

    public function test_legacy_orders_stay_unattributed(): void
    {
        [, $outlet] = $this->buyer();
        $legacy = Order::create(['order_id' => 'ORD-OLD', 'outlet_id' => $outlet->id, 'status' => 'Delivered', 'total_amount' => 1000, 'idempotency_key' => 'legacy-ch']);

        $this->assertNull($legacy->fresh()->sales_channel_id, 'no backfill or fabricated attribution');
    }

    public function test_the_channel_is_visible_only_when_the_list_opts_in_and_without_per_row_queries(): void
    {
        [$user, , $product] = $this->buyer();
        $this->place($user, $product, 'ch-list-1')->assertCreated();
        $this->place($user, $product, 'ch-list-2')->assertCreated();
        $admin = User::factory()->admin()->create();

        $plain = $this->withHeaders($this->auth($admin))->getJson('/api/orders')->assertOk()->json('data');
        $this->assertArrayNotHasKey('sales_channel', $plain[0]);

        DB::enableQueryLog();
        $rows = $this->withHeaders($this->auth($admin))->getJson('/api/orders?include_channel=1')->assertOk()->json('data');
        $channelQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'sales_channels'))->count();
        DB::disableQueryLog();

        $this->assertSame('B2B-OUTLET', $rows[0]['sales_channel']['code']);
        $this->assertSame(1, $channelQueries, 'channels are loaded with one query, not per row');
    }

    public function test_the_admin_list_filters_by_sales_channel_and_rejects_bad_ids(): void
    {
        [$user, , $product] = $this->buyer();
        $first = $this->place($user, $product, 'ch-flt-1')->assertCreated()->json('data.id');
        $second = $this->place($user, $product, 'ch-flt-2')->assertCreated()->json('data.id');
        $other = SalesChannel::create(['code' => 'ALT', 'name' => 'Alt', 'type' => 'other', 'is_active' => true]);
        Order::whereKey($second)->update(['sales_channel_id' => $other->id]);
        $admin = User::factory()->admin()->create();

        $ids = collect($this->withHeaders($this->auth($admin))->getJson('/api/orders?sales_channel_id='.$other->id)->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$second], $ids);
        $this->assertNotContains($first, $ids);
        $this->withHeaders($this->auth($admin))->getJson('/api/orders?sales_channel_id=abc')->assertStatus(422);
    }
}
