<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Territory;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\AuthService;
use App\Services\InvoiceReminderService;
use App\Services\WhatsAppOutboundService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class PosTechnicalOutletTest extends TestCase
{
    use RefreshDatabase;

    private function outlet(string $name): Outlet
    {
        static $next = 8000000000;
        return Outlet::factory()->create(['name' => $name, 'phone' => '+'.$next++]);
    }

    private function adminRequest(User $admin): static
    {
        return $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($admin)['token']);
    }

    private function sellerWithLedger(): array
    {
        $seller = $this->outlet('Technical POS seller');
        $seller->is_pos_seller = true;
        $seller->save();
        if (Schema::hasTable('pos_seller_outlets')) {
            DB::table('pos_seller_outlets')->insert(['outlet_id' => $seller->id]);
        }
        $order = Order::create(['order_id' => 'POS-56-'.uniqid(), 'outlet_id' => $seller->id, 'status' => 'Delivered', 'total_amount' => 500, 'paid_amount' => 500, 'idempotency_key' => uniqid('pos-')]);
        DB::table('orders')->where('id', $order->id)->update(['source' => 'pos']);
        $invoice = Invoice::create(['order_id' => $order->id, 'outlet_id' => $seller->id, 'invoice_number' => 'POS-INV-'.uniqid(), 'issue_date' => now()->toDateString(), 'due_date' => now()->toDateString(), 'total_amount' => 500, 'paid_amount' => 500, 'balance_amount' => 0, 'status' => Invoice::PAID]);
        DB::table('invoices')->where('id', $invoice->id)->update(['source' => 'pos']);
        $payment = Payment::create(['order_id' => $order->id, 'outlet_id' => $seller->id, 'amount' => 500, 'payment_method' => 'cash', 'status' => 'completed', 'idempotency_key' => uniqid('pay-')]);
        return [$seller, $order, $invoice, $payment];
    }

    private function snapshot(Outlet $seller): string
    {
        return json_encode([
            'seller' => DB::table('outlets')->where('id', $seller->id)->first(),
            'orders' => DB::table('orders')->where('outlet_id', $seller->id)->orderBy('id')->get()->toArray(),
            'invoices' => DB::table('invoices')->where('outlet_id', $seller->id)->orderBy('id')->get()->toArray(),
            'payments' => DB::table('payments')->where('outlet_id', $seller->id)->orderBy('id')->get()->toArray(),
        ], JSON_THROW_ON_ERROR);
    }

    public function test_pos_spec_56_selector_excludes_technical_seller_but_keeps_ordinary_outlet(): void
    {
        [$seller] = $this->sellerWithLedger();
        $ordinary = $this->outlet('Ordinary B2B outlet');
        $admin = User::factory()->admin()->create();
        $response = $this->adminRequest($admin)->getJson('/api/admin/outlets');
        $response->assertOk();
        $this->assertContains($ordinary->id, collect($response->json('data'))->pluck('id')->all());
        $this->assertNotContains($seller->id, collect($response->json('data'))->pluck('id')->all());
        $this->assertSame([$ordinary->id], Outlet::nonTechnical()->pluck('id')->all());
    }

    public function test_pos_spec_56_sales_selectors_and_order_validation_reject_the_seller(): void
    {
        [$seller] = $this->sellerWithLedger();
        $territory = Territory::create(['name' => 'POS isolation', 'code' => 'POS-ISOLATION']);
        // Make the seller otherwise eligible, so the named scope is exercised.
        $seller->update(['territory_id' => $territory->id]);
        $ordinary = $this->outlet('Ordinary');
        $ordinary->update(['territory_id' => $territory->id]);
        $sales = User::factory()->sales()->create(['territory_id' => $territory->id]);
        $product = Product::factory()->create();

        $this->withToken(app(AuthService::class)->createToken($sales)['token']);
        $this->getJson('/api/sales/outlets')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ordinary->id);
        $items = [['product_id' => $product->id, 'quantity' => 1]];
        $this->postJson('/api/sales/orders', ['outlet_id' => $seller->id, 'items' => $items])
            ->assertUnprocessable()->assertJsonValidationErrors('outlet_id');
        $this->postJson('/api/sales/orders', ['outlet_id' => $ordinary->id, 'items' => $items])
            ->assertCreated()->assertJsonPath('data.outlet_id', $ordinary->id);
    }

    public function test_pos_spec_56_admin_outlet_logic_rejects_the_seller(): void
    {
        [$seller] = $this->sellerWithLedger();
        $before = $this->snapshot($seller);
        $ordinary = $this->outlet('Ordinary');
        $territory = Territory::create(['name' => 'POS isolation', 'code' => 'POS-ISOLATION']);
        $product = Product::factory()->create();
        $this->adminRequest(User::factory()->admin()->create());

        foreach (['orders', 'summary', 'credit-limit'] as $path) {
            $this->getJson("/api/admin/outlets/{$seller->id}/{$path}")->assertNotFound();
            $this->getJson("/api/admin/outlets/{$ordinary->id}/{$path}")->assertOk();
        }
        $this->patchJson("/api/admin/outlets/{$seller->id}", ['name' => 'Changed'])->assertNotFound();
        $this->putJson("/api/admin/outlets/{$seller->id}/credit-limit", ['limit_amount' => 100])->assertNotFound();
        $this->putJson("/api/admin/outlets/{$ordinary->id}/credit-limit", ['limit_amount' => 100])->assertOk();
        $this->postJson("/api/admin/territories/{$territory->id}/assign", ['outlet_id' => $seller->id])->assertUnprocessable()->assertJsonValidationErrors('outlet_id');
        $this->postJson("/api/admin/territories/{$territory->id}/assign", ['outlet_id' => $ordinary->id])->assertOk();
        $this->getJson("/api/ai/recommendations?outlet_id={$seller->id}")
            ->assertUnprocessable()->assertJsonValidationErrors('outlet_id');
        $this->getJson("/api/ai/recommendations?outlet_id={$ordinary->id}")->assertOk();

        $requests = [
            '/api/admin/recommendation-actions' => [
                'type' => 'draft_order',
                'idempotency_key' => 'pos-seller-action',
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ],
            '/api/admin/measurement/events' => [
                'event_uuid' => 'pos-seller-measurement',
                'event_type' => 'displayed',
                'product_id' => $product->id,
                'occurred_at' => now()->toDateTimeString(),
            ],
        ];
        foreach ($requests as $path => $payload) {
            $this->postJson($path, $payload + ['outlet_id' => $seller->id])
                ->assertUnprocessable()->assertJsonValidationErrors('outlet_id');
            $this->postJson($path, $payload + ['outlet_id' => $ordinary->id])->assertCreated();
        }
        $this->assertSame($before, $this->snapshot($seller));
    }

    public function test_pos_spec_56_whatsapp_webhook_does_not_resolve_technical_outlet(): void
    {
        [$seller] = $this->sellerWithLedger();
        $ordinary = $this->outlet('Ordinary');
        $product = Product::factory()->create();
        config(['whatsapp.enabled' => true, 'whatsapp.webhook_secret' => 'pos-test-webhook']);

        foreach ([$seller, $ordinary] as $outlet) {
            $body = json_encode([
                'message_id' => "inbound-{$outlet->id}",
                'from' => $outlet->phone,
                'text' => "ORDER {$product->sku} 1",
            ], JSON_THROW_ON_ERROR);
            $response = $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'pos-test-webhook'),
            ], $body);

            if ($outlet->is_pos_seller) {
                $response->assertUnprocessable()->assertJsonPath('message', 'Sender is not mapped to an active outlet.');
                $this->assertDatabaseHas('whatsapp_messages', [
                    'provider_message_id' => "inbound-{$outlet->id}",
                    'outlet_id' => null,
                    'status' => 'rejected',
                ]);
            } else {
                $response->assertCreated()->assertJsonPath('data.outlet_id', $outlet->id);
            }
        }
    }

    public function test_pos_spec_56_whatsapp_catalog_does_not_resolve_technical_outlet(): void
    {
        [$seller] = $this->sellerWithLedger();
        $ordinary = $this->outlet('Ordinary');
        $this->fakeWhatsAppProvider();
        $this->adminRequest(User::factory()->admin()->create());

        $this->postJson('/api/whatsapp/catalog', ['phone' => $seller->phone])->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson('/api/whatsapp/catalog', ['phone' => $ordinary->phone])->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === $ordinary->phone);
    }

    public function test_pos_spec_56_confirmed_order_notification_skips_technical_seller_and_preserves_b2b_delivery(): void
    {
        [$seller] = $this->sellerWithLedger();
        $sellerOrder = $this->orderFor($seller, 'B2B-SELLER-NOTIFICATION');
        $sellerOrder->update(['status' => 'Confirmed']);
        $ordinary = $this->outlet('Ordinary notification recipient');
        $ordinaryOrder = $this->orderFor($ordinary, 'B2B-ORDINARY-NOTIFICATION');
        $ordinaryOrder->update(['status' => 'Confirmed']);
        $this->fakeWhatsAppProvider();

        $service = app(WhatsAppOutboundService::class);
        $this->assertNull($service->notifyConfirmedOrder($sellerOrder));
        $this->assertDatabaseMissing('whatsapp_messages', ['order_id' => $sellerOrder->id]);
        Http::assertNothingSent();

        $message = $service->notifyConfirmedOrder($ordinaryOrder);
        $this->assertSame('sent', $message->status);
        $this->assertDatabaseHas('whatsapp_messages', ['order_id' => $ordinaryOrder->id, 'status' => 'sent']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === $ordinary->phone);
    }

    public function test_pos_spec_56_outbound_does_not_send_queued_messages_to_technical_outlet(): void
    {
        [$seller] = $this->sellerWithLedger();
        $ordinary = $this->outlet('Ordinary');
        $this->fakeWhatsAppProvider();
        $outbound = app(WhatsAppOutboundService::class);

        foreach ([$seller, $ordinary] as $outlet) {
            $message = WhatsAppMessage::create([
                'direction' => 'outbound',
                'outlet_id' => $outlet->id,
                'phone' => $outlet->phone,
                'message_type' => WhatsAppMessage::MESSAGE_TYPE_TEXT,
                'status' => 'failed',
            ]);
            $result = $outbound->retryMessage($message);
            $this->assertSame($outlet->is_pos_seller ? 'failed' : 'sent', $result->status);
        }
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === $ordinary->phone);
    }

    public function test_pos_spec_56_broadcast_does_not_select_the_seller_as_a_recipient(): void
    {
        [$seller] = $this->sellerWithLedger();
        $ordinary = $this->outlet('Ordinary');
        $this->orderFor($ordinary, 'B2B-BROADCAST');
        $this->fakeWhatsAppProvider();

        app(WhatsAppOutboundService::class)->broadcastPromotion(Promotion::factory()->active()->create());

        $this->assertDatabaseMissing('whatsapp_messages', ['outlet_id' => $seller->id]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === $ordinary->phone);
    }

    public function test_pos_spec_56_invoice_reminders_do_not_select_the_seller_as_a_recipient(): void
    {
        [$seller, , $sellerInvoice] = $this->sellerWithLedger();
        $ordinary = $this->outlet('Ordinary');
        $order = $this->orderFor($ordinary, 'B2B-REMINDER');
        $due = now('Asia/Jakarta')->addDay()->toDateString();
        // Isolate the recipient check from POS's paid-at-sale invariant.
        $sellerInvoice->update(['status' => Invoice::UNPAID, 'due_date' => $due]);
        $ordinaryInvoice = Invoice::create([
            'order_id' => $order->id,
            'outlet_id' => $ordinary->id,
            'invoice_number' => 'B2B-INV-'.uniqid(),
            'issue_date' => now()->toDateString(),
            'due_date' => $due,
            'total_amount' => 500,
            'paid_amount' => 0,
            'balance_amount' => 500,
            'status' => Invoice::UNPAID,
        ]);
        $this->fakeWhatsAppProvider();

        app(InvoiceReminderService::class)->process();

        $this->assertDatabaseMissing('invoice_reminders', ['invoice_id' => $sellerInvoice->id]);
        $this->assertDatabaseHas('invoice_reminders', ['invoice_id' => $ordinaryInvoice->id, 'status' => 'sent']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === $ordinary->phone);
    }

    public function test_pos_spec_56_provisioner_is_idempotent_and_creates_an_inert_registered_seller(): void
    {
        $this->artisan('pos:provision-seller')->assertSuccessful();
        $this->artisan('pos:provision-seller')->assertSuccessful();

        $seller = Outlet::query()->posSeller()->sole();
        $this->assertFalse($seller->is_active);
        $this->assertNull($seller->territory_id);
        $this->assertSame(Outlet::POS_SELLER_PLACEHOLDER_PHONE, $seller->phone);
        $this->assertSame(1, DB::table('pos_seller_outlets')->where('outlet_id', $seller->id)->count());
        $this->assertSame(['outlet_id' => $seller->id], ['outlet_id' => DB::table('pos_seller_outlets')->value('outlet_id')]);
        $this->assertNotContains($seller->id, Outlet::nonTechnical()->pluck('id')->all());
        $this->assertSame(['outlet' => null, 'ambiguous' => false], app(\App\Services\WhatsAppSenderResolver::class)->resolve($seller->phone));
    }

    private function fakeWhatsAppProvider(): void
    {
        config(['whatsapp.enabled' => true, 'whatsapp.access_token' => 'pos-test', 'whatsapp.phone_number_id' => 'test-number']);
        Http::fake(fn () => Http::response(['id' => uniqid('provider-')]));
    }

    private function orderFor(Outlet $outlet, string $reference): Order
    {
        return Order::create([
            'order_id' => $reference,
            'outlet_id' => $outlet->id,
            'status' => 'Delivered',
            'total_amount' => 500,
            'idempotency_key' => $reference,
        ]);
    }

    public function test_pos_spec_56_model_delete_rejects_registered_seller_without_changing_ledger(): void
    {
        [$seller] = $this->sellerWithLedger();
        $before = $this->snapshot($seller);
        $rejection = null;
        try {
            DB::transaction(fn () => $seller->delete());
        } catch (LogicException $exception) {
            $rejection = $exception;
        }
        $this->assertSame($before, $this->snapshot($seller), 'Eloquent deletion changed the seller ledger.');
        $this->assertInstanceOf(LogicException::class, $rejection);
    }

    public function test_pos_spec_56_raw_delete_restricts_registered_seller_and_preserves_ledger(): void
    {
        [$seller] = $this->sellerWithLedger();
        $before = $this->snapshot($seller);
        // A savepoint is required after a rejected statement on PostgreSQL.
        $rejection = null;
        try {
            DB::transaction(fn () => DB::table('outlets')->where('id', $seller->id)->delete());
        } catch (QueryException $exception) {
            $rejection = $exception;
        }
        $this->assertSame($before, $this->snapshot($seller), 'SQL deletion changed the seller ledger.');
        $this->assertInstanceOf(QueryException::class, $rejection);
        $this->assertContains($rejection->errorInfo[0], ['23000', '23503']);
    }

    public function test_pos_spec_56_ordinary_b2b_outlet_delete_keeps_existing_cascade_behavior(): void
    {
        $ordinary = $this->outlet('Ordinary');
        $order = Order::create(['order_id' => 'B2B-56-'.uniqid(), 'outlet_id' => $ordinary->id, 'status' => 'New', 'total_amount' => 1, 'idempotency_key' => uniqid('b2b-')]);
        $ordinary->delete();
        $this->assertDatabaseMissing('outlets', ['id' => $ordinary->id]);
        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
    }
}
