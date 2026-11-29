<?php

namespace Tests\Feature\Support;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait PosTechnicalOutletFixtures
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
}
