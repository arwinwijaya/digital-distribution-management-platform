<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppClient;
use App\Exceptions\PosOrderNotB2bException;
use App\Models\Delivery;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\Product;
use App\Models\RecommendationAction;
use App\Models\RoleMenuAccess;
use App\Models\User;
use App\Services\AuthService;
use App\Services\InvoiceBackfillService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\WhatsAppOutboundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * S10: a POS order never enters or mutates through the B2B lifecycle.
 * Rejections use HTTP 409 with the stable machine code `b2b_order_required`
 * and happen before any lock or write.
 */
class PosB2bIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'b2b_order_required';

    private User $admin;
    private Outlet $outlet;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->outlet = Outlet::factory()->create(['phone' => '+628123450000']);
        $this->product = Product::factory()->create(['stock_quantity' => 50, 'price' => 100]);
    }

    private function actingAsUser(User $user): static
    {
        return $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($user)['token']);
    }

    /** @return array{0: Order, 1: Invoice|null} */
    private function order(string $source, string $status, bool $withInvoice = true, ?string $invoiceStatus = null): array
    {
        $order = Order::create([
            'order_id' => strtoupper($source).'-'.uniqid(), 'outlet_id' => $this->outlet->id,
            'status' => $status, 'total_amount' => 100, 'paid_amount' => 0,
            'commission_percentage' => 2, 'idempotency_key' => uniqid('key-'),
        ]);
        DB::table('orders')->where('id', $order->id)->update(['source' => $source]);
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $this->product->id, 'product_name_snapshot' => 'x',
            'quantity' => 1, 'unit_price' => 100, 'subtotal' => 100,
        ]);
        $order->recordStatus($status, 'seed');
        $invoice = null;
        if ($withInvoice) {
            $invoice = Invoice::create([
                'order_id' => $order->id, 'outlet_id' => $this->outlet->id, 'invoice_number' => 'INV-'.uniqid(),
                'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(7)->toDateString(),
                'total_amount' => 100, 'paid_amount' => 0, 'balance_amount' => 100,
                'status' => $invoiceStatus ?? Invoice::UNPAID,
            ]);
        }

        return [$order->fresh(), $invoice];
    }

    /** Whole-ledger snapshot: orders, invoices, payments, history, deliveries and stock. */
    private function ledger(): string
    {
        return json_encode([
            'orders' => DB::table('orders')->orderBy('id')->get()->toArray(),
            'invoices' => DB::table('invoices')->orderBy('id')->get()->toArray(),
            'payments' => DB::table('payments')->orderBy('id')->get()->toArray(),
            'history' => DB::table('order_status_history')->orderBy('id')->get()->toArray(),
            'deliveries' => DB::table('deliveries')->orderBy('id')->get()->toArray(),
            'stock' => DB::table('products')->orderBy('id')->pluck('stock_quantity', 'id')->toArray(),
            'messages' => DB::table('whatsapp_messages')->count(),
        ], JSON_THROW_ON_ERROR);
    }

    private function assertRejected($response): void
    {
        $response->assertStatus(409)->assertJsonPath('code', self::CODE)->assertJsonPath('status', 'error');
    }

    private function fakeWhatsApp(): object
    {
        $client = new class implements WhatsAppClient
        {
            public array $calls = [];

            public function sendText(string $to, string $text): array
            {
                $this->calls[] = $text;

                return ['id' => 't'];
            }

            public function sendTextWithIdempotency(string $to, string $text, string $key): array
            {
                $this->calls[] = $text;

                return ['id' => 'k'];
            }

            public function sendCatalog(string $to, array $catalog): array
            {
                $this->calls[] = 'catalog';

                return ['id' => 'c'];
            }
        };
        $this->app->instance(WhatsAppClient::class, $client);

        return $client;
    }

    private function pay(Order|string $order, string $key = 'pay-1', int $amount = 10)
    {
        // Finance cash is the immediately-applied path (approved P1); POS rejection happens before any of it.
        return $this->actingAsUser(User::factory()->finance()->create())->postJson('/api/payments', [
            'order_id' => $order instanceof Order ? $order->id : $order, 'amount' => $amount,
            'payment_method' => 'cash', 'idempotency_key' => $key,
        ]);
    }

    public function test_pos_spec_55_approve_rejects_pos_and_keeps_b2b_working(): void
    {
        $client = $this->fakeWhatsApp();
        [$pos] = $this->order('pos', 'New', false);
        $before = $this->ledger();

        $this->assertRejected($this->actingAsUser($this->admin)->putJson("/api/orders/{$pos->id}/approve"));
        $this->assertSame($before, $this->ledger());
        $this->assertSame([], $client->calls);

        [$b2b] = $this->order('b2b', 'New', false);
        $this->actingAsUser($this->admin)->putJson("/api/orders/{$b2b->id}/approve")->assertOk();
        $this->assertSame('Confirmed', $b2b->fresh()->status);
        $this->assertNotNull(Invoice::where('order_id', $b2b->id)->first());
    }

    public function test_pos_spec_55_cancel_rejects_pos_and_keeps_b2b_working(): void
    {
        [$pos] = $this->order('pos', 'New', false);
        $before = $this->ledger();

        $this->assertRejected($this->actingAsUser($this->admin)->putJson("/api/orders/{$pos->id}/cancel"));
        $this->assertSame($before, $this->ledger());

        [$b2b] = $this->order('b2b', 'New', false);
        $this->actingAsUser($this->admin)->putJson("/api/orders/{$b2b->id}/cancel")->assertOk();
        $this->assertSame('Cancelled', $b2b->fresh()->status);
    }

    public function test_pos_spec_55_payment_endpoint_rejects_pos_before_writes_and_keeps_b2b_gate(): void
    {
        [$pos] = $this->order('pos', 'Delivered');
        [$posNew] = $this->order('pos', 'New');
        $before = $this->ledger();

        $this->assertRejected($this->pay($pos));
        // POS is rejected even where the status would otherwise fail the B2B gate.
        $this->assertRejected($this->pay($posNew, 'pay-new'));
        // The public order reference resolves to the same rejection.
        $this->assertRejected($this->pay($pos->order_id, 'pay-ref'));
        $this->assertSame($before, $this->ledger());

        // The B2B Delivered / Partially Paid gate and happy path are preserved.
        [$b2bNew] = $this->order('b2b', 'New');
        $this->pay($b2bNew, 'b2b-new')->assertStatus(422)->assertJsonValidationErrors('order_id');
        [$b2b] = $this->order('b2b', 'Delivered');
        $this->pay($b2b, 'b2b-ok')->assertCreated();
        $this->assertSame('Partially Paid', $b2b->fresh()->status);
    }

    public function test_pos_spec_55_payment_replay_of_existing_pos_payment_is_rejected(): void
    {
        [$pos] = $this->order('pos', 'Paid', true, Invoice::PAID);
        Payment::create(['order_id' => $pos->id, 'outlet_id' => $this->outlet->id, 'amount' => 100, 'payment_method' => 'cash', 'status' => 'completed', 'idempotency_key' => 'pos-existing']);
        $before = $this->ledger();

        $this->assertRejected($this->pay($pos, 'pos-existing', 100));
        $this->assertSame($before, $this->ledger());
    }

    public function test_pos_spec_55_delivery_store_and_status_reject_pos(): void
    {
        [$pos] = $this->order('pos', 'Confirmed');
        $driver = User::factory()->driver()->create();
        $before = $this->ledger();

        $this->assertRejected($this->actingAsUser($this->admin)->postJson('/api/deliveries', ['order_id' => $pos->id, 'driver_id' => $driver->id]));
        $this->assertSame($before, $this->ledger());

        // A pre-existing delivery on a POS order cannot complete it either.
        Delivery::create(['order_id' => $pos->id, 'driver_id' => $driver->id, 'assigned_by_id' => $this->admin->id, 'status' => Delivery::IN_PROGRESS, 'assigned_at' => now()]);
        $delivery = Delivery::where('order_id', $pos->id)->firstOrFail();
        $before = $this->ledger();
        $this->assertRejected($this->actingAsUser($this->admin)->patchJson("/api/deliveries/{$delivery->id}/status", [
            'status' => 'delivered', 'recipient_name' => 'A', 'proof_of_delivery_url' => 'https://example.com/p.jpg',
        ]));
        $this->assertSame($before, $this->ledger());

        [$b2b] = $this->order('b2b', 'Confirmed');
        $this->actingAsUser($this->admin)->postJson('/api/deliveries', ['order_id' => $b2b->id, 'driver_id' => $driver->id])->assertCreated();
    }

    public function test_pos_spec_55_whatsapp_notify_rejects_pos_without_sending(): void
    {
        $client = $this->fakeWhatsApp();
        [$pos] = $this->order('pos', 'Confirmed');
        $before = $this->ledger();

        $this->assertRejected($this->actingAsUser($this->admin)->postJson("/api/whatsapp/orders/{$pos->id}/notification"));
        $this->assertSame($before, $this->ledger());
        $this->assertSame([], $client->calls);

        [$b2b] = $this->order('b2b', 'Confirmed');
        $this->actingAsUser($this->admin)->postJson("/api/whatsapp/orders/{$b2b->id}/notification")->assertOk();
        $this->assertCount(1, $client->calls);
    }

    public function test_pos_spec_55_recommendation_execute_draft_order_rejects_pos_identity(): void
    {
        [$pos] = $this->order('pos', 'Paid', true, Invoice::PAID);
        $payload = ['items' => [['product_id' => $this->product->id, 'quantity' => 1]]];
        $action = RecommendationAction::factory()->create([
            'type' => 'draft_order', 'status' => 'approved', 'outlet_id' => $this->outlet->id, 'payload' => $payload,
        ]);
        DB::table('orders')->where('id', $pos->id)->update(['idempotency_key' => 'recommendation-action:'.$action->id]);
        $before = $this->ledger();

        $this->assertRejected($this->actingAsUser($this->admin)->postJson("/api/admin/recommendation-actions/{$action->id}/execute"));
        $this->assertSame($before, $this->ledger());
        $this->assertSame('approved', $action->fresh()->status);

        // An equivalent B2B action still executes and deducts stock.
        $b2bAction = RecommendationAction::factory()->create([
            'type' => 'draft_order', 'status' => 'approved', 'outlet_id' => $this->outlet->id, 'payload' => $payload,
        ]);
        $this->actingAsUser($this->admin)->postJson("/api/admin/recommendation-actions/{$b2bAction->id}/execute")
            ->assertOk()->assertJsonPath('data.status', 'executed');
        $this->assertSame(49, $this->product->fresh()->stock_quantity);
    }

    public function test_pos_spec_55_direct_invoice_creation_rejects_pos_and_preserves_b2b_behavior(): void
    {
        $service = app(InvoiceService::class);
        [$posWithoutInvoice] = $this->order('pos', 'Confirmed', false);
        [$posWithInvoice] = $this->order('pos', 'Confirmed');
        $before = $this->ledger();

        foreach ([$posWithoutInvoice, $posWithInvoice] as $pos) {
            try {
                $service->createForApprovedOrder($pos);
                $this->fail('Invoice service accepted a POS order.');
            } catch (PosOrderNotB2bException $e) {
                $response = $e->render();
                $this->assertSame(409, $response->getStatusCode());
                $this->assertSame(self::CODE, $response->getData()->code);
            }
            $this->assertSame($before, $this->ledger());
        }

        [$b2b] = $this->order('b2b', 'Confirmed', false);
        $invoice = $service->createForApprovedOrder($b2b);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'order_id' => $b2b->id, 'status' => Invoice::UNPAID]);
        $this->assertSame($invoice->id, $service->createForApprovedOrder($b2b)->id);
    }

    public function test_pos_spec_55_direct_whatsapp_notification_rejects_pos_without_mutation(): void
    {
        config(['whatsapp.enabled' => true]);
        $client = $this->fakeWhatsApp();
        $service = app(WhatsAppOutboundService::class);
        [$pos] = $this->order('pos', 'Confirmed');
        $before = $this->ledger();

        try {
            $service->notifyConfirmedOrder($pos);
            $this->fail('WhatsApp outbound service accepted a POS order.');
        } catch (PosOrderNotB2bException $e) {
            $response = $e->render();
            $this->assertSame(409, $response->getStatusCode());
            $this->assertSame(self::CODE, $response->getData()->code);
        }
        $this->assertSame($before, $this->ledger());
        $this->assertSame([], $client->calls);

        [$b2b] = $this->order('b2b', 'Confirmed');
        $message = $service->notifyConfirmedOrder($b2b);
        $this->assertDatabaseHas('whatsapp_messages', ['id' => $message->id, 'order_id' => $b2b->id, 'status' => 'sent']);
        $this->assertSame(["Order {$b2b->order_id} is confirmed."], $client->calls);
    }

    public function test_pos_spec_55_services_reject_pos_directly_before_mutation(): void
    {
        [$pos] = $this->order('pos', 'Delivered');
        $before = $this->ledger();

        foreach ([
            fn () => app(PaymentService::class)->record(['order_id' => $pos->id, 'amount' => 10, 'payment_method' => 'cash', 'idempotency_key' => 'direct'], $this->admin),
            fn () => app(InvoiceService::class)->cancelOrder($pos->id),
        ] as $call) {
            try {
                $call();
                $this->fail('A B2B service accepted a POS order.');
            } catch (PosOrderNotB2bException $e) {
                $this->assertSame(self::CODE, PosOrderNotB2bException::CODE);
            }
        }
        $this->assertSame($before, $this->ledger());
    }

    public function test_pos_spec_55_invoice_backfill_skips_pos_before_synchronizing_amounts(): void
    {
        // A drifted POS invoice (completed payment, unpaid invoice) would be
        // rewritten by synchronizeAmounts; an invoice-less Paid POS order would
        // receive a new invoice. Both must be skipped.
        [$posDrift, $invoice] = $this->order('pos', 'Paid');
        Payment::create(['order_id' => $posDrift->id, 'outlet_id' => $this->outlet->id, 'amount' => 100, 'payment_method' => 'cash', 'status' => 'completed', 'idempotency_key' => 'drift']);
        $this->order('pos', 'Paid', false);
        $before = $this->ledger();

        $summary = app(InvoiceBackfillService::class)->backfill();

        $this->assertSame(['created' => 0, 'reused' => 0, 'skipped' => 2, 'failed' => 0], $summary);
        $this->assertSame($before, $this->ledger());
        $this->assertSame(Invoice::UNPAID, $invoice->fresh()->status);

        // Legitimate B2B backfill is untouched.
        [$b2b] = $this->order('b2b', 'Delivered', false);
        $summary = app(InvoiceBackfillService::class)->backfill();
        $this->assertSame(1, $summary['created']);
        $this->assertNotNull(Invoice::where('order_id', $b2b->id)->first());
    }

    public function test_pos_spec_55_show_keeps_b2b_and_serves_pos_only_to_kasir_readers(): void
    {
        [$pos] = $this->order('pos', 'Paid', false);
        [$b2b] = $this->order('b2b', 'New', false);
        $finance = User::factory()->finance()->create();

        $this->actingAsUser($this->admin)->getJson("/api/orders/{$b2b->id}")->assertOk()->assertJsonPath('data.id', $b2b->id);
        $this->actingAsUser($this->admin)->getJson("/api/orders/{$pos->id}")->assertOk()->assertJsonPath('data.id', $pos->id);
        $this->actingAsUser($finance)->getJson("/api/orders/{$pos->id}")->assertOk()->assertJsonPath('data.id', $pos->id);

        // Without kasir:read the POS record stays hidden.
        RoleMenuAccess::where('role', 'finance')->where('menu_key', 'kasir')->delete();
        $this->actingAsUser($finance)->getJson("/api/orders/{$pos->id}")->assertNotFound();
    }

    public function test_pos_generic_lists_exclude_pos_before_pagination_and_counts(): void
    {
        [$b2bA] = $this->order('b2b', 'Delivered');
        [$b2bB] = $this->order('b2b', 'Delivered');
        [$posOrder] = $this->order('pos', 'Paid');
        foreach ([[$b2bA, 'b2b-a'], [$b2bB, 'b2b-b'], [$posOrder, 'pos-a']] as [$order, $key]) {
            Payment::create(['order_id' => $order->id, 'outlet_id' => $this->outlet->id, 'amount' => 10, 'payment_method' => 'cash', 'status' => 'completed', 'idempotency_key' => $key]);
        }
        // Newest row is POS so an unscoped first page would be consumed by it.
        DB::table('orders')->where('id', $posOrder->id)->update(['created_at' => now()->addMinute()]);
        DB::table('payments')->where('order_id', $posOrder->id)->update(['created_at' => now()->addMinute()]);

        $orders = $this->actingAsUser($this->admin)->getJson('/api/orders?limit=1')->assertOk();
        $orders->assertJsonPath('meta.total', 2)->assertJsonCount(1, 'data');
        $this->assertNotSame($posOrder->id, $orders->json('data.0.id'));
        $this->actingAsUser($this->admin)->getJson('/api/orders?limit=100')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonMissing(['id' => $posOrder->id]);
        $this->actingAsUser($this->admin)->getJson('/api/admin/orders')->assertOk()->assertJsonPath('meta.total', 2);

        $payments = $this->actingAsUser($this->admin)->getJson('/api/payments?page=1&limit=1')->assertOk();
        $payments->assertJsonPath('meta.total', 2)->assertJsonCount(1, 'data');
        $this->assertNotSame($posOrder->id, $payments->json('data.0.order_id'));
        $this->actingAsUser($this->admin)->getJson('/api/payments?page=2&limit=1')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAsUser($this->admin)->getJson('/api/payments?page=3&limit=1')->assertOk()->assertJsonCount(0, 'data');
    }
}
