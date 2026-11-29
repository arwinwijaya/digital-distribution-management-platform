<?php

namespace Tests\Feature;

use App\Http\Middleware\RequirePosWrites;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Outlet;
use App\Services\InvoiceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PosFoundationTest extends TestCase
{
    private const FOUNDATION_MIGRATION = '2026_11_29_000001_add_pos_foundation.php';

    public function test_pos_t01_boundary_1_legacy_rows_keep_b2b_semantics_after_migration(): void
    {
        $connection = DB::connection();
        // Only migrate:fresh on the dedicated test DBs from the PHPUnit configs.
        $this->assertContains($connection->getDriverName(), ['sqlite', 'pgsql']);
        $this->assertSame(
            $connection->getDriverName() === 'pgsql' ? 'ddp_test' : ':memory:',
            $connection->getDatabaseName(),
        );
        // Roll back schema changes and fixtures on PostgreSQL so the suite's
        // existing RefreshDatabase state is not invalidated by this test.
        $connection->beginTransaction();
        try {
            $this->assertLegacyRowsSurviveMigration();
        } finally {
            $connection->rollBack();
        }
    }

    private function assertLegacyRowsSurviveMigration(): void
    {
        $legacyMigrations = array_filter(
            glob(database_path('migrations/*.php')),
            static fn (string $file): bool => strcmp(basename($file), self::FOUNDATION_MIGRATION) < 0,
        );
        $this->artisan('migrate:fresh', ['--realpath' => true, '--path' => array_values($legacyMigrations)])->assertSuccessful();

        $outlet = Outlet::factory()->create(['payment_term_days' => 14]);
        $order = Order::create([
            'outlet_id' => $outlet->id,
            'order_id' => 'ORD-LEGACY',
            'idempotency_key' => 'legacy-order-key',
            'status' => 'Delivered',
            'total_amount' => '27000.00',
        ]);
        $invoiceService = app(InvoiceService::class);
        $invoice = DB::transaction(static fn () => $invoiceService->createForApprovedOrder(Order::lockForUpdate()->findOrFail($order->id)));
        $outletBefore = $outlet->fresh()->toArray();
        $orderBefore = $order->fresh()->toArray();
        $invoiceBefore = $invoiceService->format($invoice->fresh());

        $this->artisan('migrate', [
            '--realpath' => true,
            '--path' => [database_path('migrations/'.self::FOUNDATION_MIGRATION)],
        ])->assertSuccessful();

        $this->assertTrue(Schema::hasColumn('orders', 'source'), 'Expected source to classify existing B2B orders.');
        $this->assertTrue(Schema::hasColumn('invoices', 'source'));
        $this->assertTrue(Schema::hasColumn('outlets', 'is_pos_seller'));
        $this->assertSame(Order::SOURCE_B2B, $order->refresh()->source);
        $this->assertSame(Order::SOURCE_B2B, $invoice->refresh()->source);
        $this->assertFalse($outlet->refresh()->is_pos_seller);
        $this->assertSame($orderBefore, $order->toArray());
        $this->assertSame($outletBefore, $outlet->toArray());
        $this->assertEquals($invoiceBefore, $invoiceService->format($invoice));

        $newOrder = Order::create([
            'outlet_id' => $outlet->id,
            'order_id' => 'ORD-NEW',
            'idempotency_key' => 'new-order-key',
        ])->refresh();
        $this->assertSame(Order::SOURCE_B2B, $newOrder->source);
        $this->assertSame('New', $newOrder->status);
        $newInvoice = DB::transaction(static fn () => $invoiceService->createForApprovedOrder(Order::lockForUpdate()->findOrFail($newOrder->id)))->refresh();
        $this->assertSame(Order::SOURCE_B2B, $newInvoice->source);
        $this->assertSame(Invoice::UNPAID, $newInvoice->status);
        $this->assertSame($newInvoice->issue_date->copy()->addDays(14)->toDateString(), $newInvoice->due_date->toDateString());

        $seller = Outlet::factory()->create();
        $seller->is_pos_seller = true;
        $seller->save();
        $this->assertSame([$outlet->id], Outlet::nonTechnical()->pluck('id')->all());
        $this->assertSame([$seller->id], Outlet::posSeller()->pluck('id')->all());
        $this->assertSame(2, Outlet::count(), 'The named outlet scopes must not change unscoped queries.');
    }

    public function test_pos_t01_boundary_2_default_off_write_gate_returns_503_without_mutation(): void
    {
        $this->assertFalse(config('pos.writes_enabled'), 'POS writes must remain disabled by default.');
        $table = 'pos_t1_write_probe';
        Schema::create($table, static fn (Blueprint $blueprint) => $blueprint->id());

        try {
            $request = Request::create('/api/kasir/checkout', 'POST');
            $writes = 0;
            $response = app(RequirePosWrites::class)->handle(
                $request,
                static function () use ($table, &$writes) {
                    $writes++;
                    DB::table($table)->insert(['id' => 1]);

                    return response()->json(['status' => 'success']);
                },
            );

            $this->assertSame(503, $response->getStatusCode());
            $this->assertSame('pos_writes_disabled', $response->getData(true)['code']);
            $this->assertSame(0, $writes, 'Rejected requests must not enter the write handler.');
            $this->assertDatabaseCount($table, 0);
        } finally {
            Schema::dropIfExists($table);
        }
    }
}
