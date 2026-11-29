<?php

namespace App\Services;

use App\Contracts\WhatsAppClient;
use App\Exceptions\PosOrderNotB2bException;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\WhatsAppMessage;
use App\Support\ConcurrencyTestBarrier;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class WhatsAppOutboundService
{
    public function __construct(
        private readonly WhatsAppClient $client,
        private readonly WhatsAppPromotionBroadcastService $promotionBroadcast,
    ) {}

    public function notifyConfirmedOrder(Order $order): ?WhatsAppMessage
    {
        PosOrderNotB2bException::assertB2b($order);

        if ($order->status !== 'Confirmed') {
            throw new ConflictHttpException("Cannot notify order with status '{$order->status}'. Only Confirmed orders can be notified.");
        }
        if (! $order->outlet || $order->outlet->isTechnicalSeller() || ! config('whatsapp.enabled')) {
            return null;
        }

        $logicalKey = "order-confirmation:{$order->id}";
        $message = DB::transaction(function () use ($order, $logicalKey): WhatsAppMessage {
            // Test-only race point: both notification workers reach the
            // conflict-safe insert together when the PG suite opts in.
            if (config('whatsapp.concurrency_barrier_enabled', false)) {
                ConcurrencyTestBarrier::await('whatsapp-outbound');
            }

            // ON CONFLICT DO NOTHING keeps the transaction usable on
            // PostgreSQL when another request creates this logical message.
            DB::table('whatsapp_messages')->insertOrIgnore([
                'logical_key' => $logicalKey,
                'provider_idempotency_key' => hash('sha256', $logicalKey),
                'direction' => 'outbound',
                'phone' => $order->outlet->phone,
                'message_type' => 'order_confirmation',
                'body' => "Order {$order->order_id} is confirmed.",
                'status' => 'pending',
                'outlet_id' => $order->outlet_id,
                'order_id' => $order->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return WhatsAppMessage::where('logical_key', $logicalKey)
                ->lockForUpdate()
                ->firstOrFail();
        });

        if ($message->status === 'sent') {
            return $message->fresh();
        }

        return $this->deliver($message);
    }

    /** @return array{created: int, already_sent: bool, sent: int, failed: int} */
    public function broadcastPromotion(Promotion $promo): array
    {
        return $this->promotionBroadcast->broadcast($promo, $this->retryMessage(...));
    }

    public function retryMessage(WhatsAppMessage $message): WhatsAppMessage
    {
        if (! config('whatsapp.enabled') || $message->direction !== 'outbound' || $message->status === 'sent') {
            return $message;
        }

        return $this->deliver($message);
    }

    /**
     * Send an invoice reminder text through the provider, reusing the
     * reminder's stable idempotency key so retries never double-send.
     *
     * @return array<string, mixed>
     */
    public function sendInvoiceReminder(string $phone, string $body, string $idempotencyKey): array
    {
        // Reminder delivery has no unkeyed fallback: the contract requires the
        // provider identity so every retry is deduplicated at the boundary.
        return $this->client->sendTextWithIdempotency($phone, $body, $idempotencyKey);
    }

    /** @return array{message: WhatsAppMessage, status: string} */
    public function shareCatalog(Outlet $outlet): array
    {
        if (! config('whatsapp.enabled')) {
            $message = WhatsAppMessage::create([
                'direction' => 'outbound',
                'phone' => $outlet->phone,
                'message_type' => 'catalog',
                'status' => 'disabled',
                'outlet_id' => $outlet->id,
            ]);

            return ['message' => $message, 'status' => 'disabled'];
        }

        $products = Product::query()
            ->where('is_active', true)
            ->where('stock_quantity', '>', 0)
            ->orderBy('name')
            ->limit(max(1, (int) config('whatsapp.catalog_limit', 20)))
            ->get(['name', 'sku', 'price', 'stock_quantity'])
            ->map(fn (Product $product) => [
                'name' => $product->name,
                'sku' => $product->sku,
                'price' => (float) $product->price,
                'stock_quantity' => $product->stock_quantity,
            ])->values()->all();

        $message = WhatsAppMessage::create([
            'direction' => 'outbound',
            'phone' => $outlet->phone,
            'message_type' => 'catalog',
            'body' => json_encode($products, JSON_THROW_ON_ERROR),
            'payload' => ['catalog' => $products],
            'status' => 'pending',
            'outlet_id' => $outlet->id,
        ]);

        return $this->deliver($message, $products);
    }

    /** @param array<int, array<string, mixed>>|null $catalog @return array{message: WhatsAppMessage, status: string} */
    private function deliver(WhatsAppMessage $message, ?array $catalog = null): array|WhatsAppMessage
    {
        // The technical POS seller is never a message recipient. Refuse before
        // claiming so no provider request can reach its reserved placeholder phone.
        if ($message->outlet_id !== null && Outlet::query()->posSeller()->whereKey($message->outlet_id)->exists()) {
            $message->update(['status' => 'failed', 'error' => 'The technical POS seller outlet is not a message recipient.']);

            return $this->deliveryResult($message, $catalog);
        }

        $claimed = $this->claimForDelivery($message);
        if (! $claimed) {
            return $this->deliveryResult($message, $catalog);
        }

        try {
            $response = $this->dispatchDelivery($claimed, $catalog);
            $this->completeDelivery($claimed, $response);
        } catch (Throwable $exception) {
            $this->failDelivery($claimed, $exception);
        }

        return $this->deliveryResult($claimed, $catalog);
    }

    private function claimForDelivery(WhatsAppMessage $message): ?WhatsAppMessage
    {
        return DB::transaction(function () use ($message): ?WhatsAppMessage {
            $locked = WhatsAppMessage::lockForUpdate()->findOrFail($message->id);
            if ($locked->status === 'sent') {
                return null;
            }
            if ($locked->status === 'sending'
                && $locked->claimed_at !== null
                && $locked->claimed_at->gt(now()->subSeconds($this->sendLeaseSeconds()))) {
                // A live worker still owns this lease. Do not issue a second
                // provider request merely because another request arrived.
                return null;
            }
            $locked->update(['status' => 'sending', 'claimed_at' => now()]);

            return $locked;
        });
    }

    /** @param array<int, array<string, mixed>>|null $catalog @return array<string, mixed> */
    private function dispatchDelivery(WhatsAppMessage $message, ?array $catalog): array
    {
        return $message->message_type === 'catalog'
            ? $this->client->sendCatalog($message->phone, $catalog ?? ($message->payload['catalog'] ?? []))
            : $this->sendText($message->phone, (string) $message->body, (string) $message->provider_idempotency_key);
    }

    /** @param array<string, mixed> $response */
    private function completeDelivery(WhatsAppMessage $message, array $response): void
    {
        $message->update([
            'provider_message_id' => $this->providerIdFromResponse($response),
            'status' => 'sent',
            'attempts' => $message->attempts + 1,
            'error' => null,
            'claimed_at' => null,
            'sent_at' => now(),
        ]);
    }

    private function failDelivery(WhatsAppMessage $message, Throwable $exception): void
    {
        $message->update([
            'status' => 'failed',
            'attempts' => $message->attempts + 1,
            'claimed_at' => null,
            'error' => $exception->getMessage(),
        ]);
    }

    /** @param array<int, array<string, mixed>>|null $catalog */
    private function deliveryResult(WhatsAppMessage $message, ?array $catalog): array|WhatsAppMessage
    {
        $fresh = $message->fresh();

        return is_array($catalog) ? ['message' => $fresh, 'status' => $fresh->status] : $fresh;
    }

    private function sendLeaseSeconds(): int
    {
        return max(1, (int) config('whatsapp.send_lease_seconds', 300));
    }

    /** @return array<string, mixed> */
    private function sendText(string $phone, string $body, string $idempotencyKey): array
    {
        return $this->client->sendTextWithIdempotency($phone, $body, $idempotencyKey);
    }

    /** @param array<string, mixed> $response */
    private function providerIdFromResponse(array $response): ?string
    {
        foreach (['provider_message_id', 'message_id', 'id'] as $key) {
            if (is_scalar($response[$key] ?? null) && trim((string) $response[$key]) !== '') {
                return trim((string) $response[$key]);
            }
        }

        return data_get($response, 'messages.0.id');
    }
}
