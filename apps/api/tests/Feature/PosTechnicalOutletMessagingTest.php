<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\InvoiceReminderService;
use App\Services\WhatsAppOutboundService;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Support\PosTechnicalOutletFixtures;
use Tests\TestCase;

class PosTechnicalOutletMessagingTest extends TestCase
{
    use PosTechnicalOutletFixtures;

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
}
