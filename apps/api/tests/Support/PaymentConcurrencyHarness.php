<?php

namespace Tests\Support;

use App\Models\Delivery;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PosDeliveryDetail;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RbacMatrixSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PDO;
use RuntimeException;

/** Isolated PostgreSQL HTTP race fixture for payment integration tests. */
final class PaymentConcurrencyHarness
{
    public const CONNECTION = 'payment_race';

    private ?string $database = null;

    private ?PaymentConcurrencyHttp $http = null;

    /** @var array<string, mixed> */
    private array $connection = [];

    public function prepare(): void
    {
        if (! extension_loaded('pdo_pgsql')) {
            throw new RuntimeException('Payment PostgreSQL race requires the pdo_pgsql extension.');
        }

        $this->connection = Config::get('database.connections.pgsql');
        $this->database = 'ddp_payment_race_'.bin2hex(random_bytes(8));
        $admin = new PDO(
            $this->dsn('postgres'),
            $this->connection['username'],
            $this->connection['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $admin->exec('CREATE DATABASE '.$this->quoteIdentifier($this->database));

        Config::set('database.connections.'.self::CONNECTION, array_merge(
            $this->connection,
            ['database' => $this->database],
        ));
        DB::purge(self::CONNECTION);
        Artisan::call('migrate:fresh', ['--database' => self::CONNECTION, '--force' => true]);
        // Routes are RBAC-gated; a fresh race database has an empty matrix, so every request would 403
        // before reaching the race. Seed the default matrix like TestCase does.
        Artisan::call('db:seed', ['--class' => RbacMatrixSeeder::class, '--database' => self::CONNECTION, '--force' => true]);
        $this->http = new PaymentConcurrencyHttp($this->connection, $this->database);
    }

    public function createPaymentFixture(): Order
    {
        // Approved P1: Finance-recorded cash is applied immediately, which is what this race exercises.
        $admin = User::factory()->make([
            'email' => 'payment-race-admin@example.test',
            'password' => Hash::make('password123'),
            'role' => 'finance',
        ]);
        $this->save($admin);

        $outletUser = User::factory()->make([
            'email' => 'payment-race-outlet@example.test',
            'password' => Hash::make('password123'),
            'role' => 'outlet',
        ]);
        $this->save($outletUser);
        $outlet = Outlet::factory()->make([
            'user_id' => $outletUser->id,
            'is_active' => true,
        ]);
        $this->save($outlet);

        $order = new Order([
            'order_id' => 'ORD-RACE-PAYMENT',
            'outlet_id' => $outlet->id,
            'status' => 'Delivered',
            'total_amount' => 100000,
            'paid_amount' => 0,
            'commission_percentage' => 2.00,
            'idempotency_key' => 'race-payment-order',
        ]);
        $this->save($order);
        $this->save(new OrderStatusHistory([
            'order_id' => $order->id,
            'status' => 'Delivered',
            'notes' => 'Delivered for payment race test',
        ]));
        $this->save(new Invoice([
            'order_id' => $order->id,
            'outlet_id' => $outlet->id,
            'invoice_number' => 'INV-RACE-PAYMENT',
            'issue_date' => now()->subDays(7)->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'total_amount' => 100000,
            'paid_amount' => 0,
            'balance_amount' => 100000,
            'status' => Invoice::UNPAID,
        ]));

        return $order;
    }

    /**
     * Lifecycle race fixture: one delivered 100,000 order with an unpaid invoice and one user per role
     * needed by the verification/rejection/reversal races (all use password `password123`).
     *
     * @return array{order: Order, invoice: Invoice, users: array<string, User>}
     */
    public function createLifecycleFixture(): array
    {
        $users = [];
        foreach (['finance' => 'finance', 'admin_a' => 'admin', 'admin_b' => 'admin', 'admin_c' => 'admin', 'owner' => 'platform_owner', 'outlet' => 'outlet'] as $key => $role) {
            $user = User::factory()->make(['email' => 'lc-'.$key.'@example.test', 'password' => Hash::make('password123'), 'role' => $role]);
            $this->save($user);
            $users[$key] = $user;
        }
        $outlet = Outlet::factory()->make(['user_id' => $users['outlet']->id, 'is_active' => true]);
        $this->save($outlet);
        $order = new Order([
            'order_id' => 'ORD-RACE-LC', 'outlet_id' => $outlet->id, 'status' => 'Delivered', 'total_amount' => 100000,
            'paid_amount' => 0, 'commission_percentage' => 2.00, 'idempotency_key' => 'race-lc-order',
        ]);
        $this->save($order);
        $invoice = new Invoice([
            'order_id' => $order->id, 'outlet_id' => $outlet->id, 'invoice_number' => 'INV-RACE-LC',
            'issue_date' => now()->subDays(7)->toDateString(), 'due_date' => now()->addDays(7)->toDateString(),
            'total_amount' => 100000, 'paid_amount' => 0, 'balance_amount' => 100000, 'status' => Invoice::UNPAID,
        ]);
        $this->save($invoice);

        return ['order' => $order, 'invoice' => $invoice, 'users' => $users];
    }

    /**
     * A paid POS sale (3 x 30,000) with its item and completed cash payment, plus an admin holding kasir_refund.
     *
     * @return array{order: Order, item: OrderItem, product: Product, users: array<string, User>}
     */
    public function createPosSaleFixture(): array
    {
        $users = [];
        foreach (['refund_a' => 'admin', 'refund_b' => 'admin'] as $key => $role) {
            $user = User::factory()->make(['email' => 'pr-'.$key.'@example.test', 'password' => Hash::make('password123'), 'role' => $role]);
            $this->save($user);
            $users[$key] = $user;
        }
        $seller = Outlet::factory()->make(['is_active' => true]);
        $this->save($seller);
        DB::connection(self::CONNECTION)->table('outlets')->where('id', $seller->id)->update(['is_pos_seller' => true]);
        DB::connection(self::CONNECTION)->table('pos_seller_outlets')->insert(['outlet_id' => $seller->id, 'created_at' => now(), 'updated_at' => now()]);
        $product = Product::factory()->make(['stock_quantity' => 7, 'price' => 30000]);
        $this->save($product);
        $order = new Order(['order_id' => 'ORD-RACE-POS', 'outlet_id' => $seller->id, 'status' => 'Paid', 'total_amount' => 90000, 'paid_amount' => 90000, 'idempotency_key' => 'race-pos-order']);
        $this->save($order);
        DB::connection(self::CONNECTION)->table('orders')->where('id', $order->id)->update(['source' => 'pos']);
        $item = new OrderItem(['order_id' => $order->id, 'product_id' => $product->id, 'product_name_snapshot' => 'Race item', 'quantity' => 3, 'unit_price' => 30000, 'subtotal' => 90000]);
        $this->save($item);
        $this->save(new Payment(['order_id' => $order->id, 'outlet_id' => $seller->id, 'amount' => 90000, 'payment_method' => 'cash', 'status' => 'completed', 'idempotency_key' => 'race-pos-pay']));

        return ['order' => $order, 'item' => $item, 'product' => $product, 'users' => $users];
    }

    /**
     * BD-08 fixture: a NEW B2B order for 3 units whose stock was already deducted (10 -> 7, ledger row written exactly as
     * order creation does), plus two admins that cancel it and one that adjusts stock concurrently.
     *
     * @return array{order: Order, product: Product, original_movement_id: int, users: array<string, User>}
     */
    public function createB2bCancellationFixture(): array
    {
        $users = [];
        foreach (['cancel_a' => 'admin', 'cancel_b' => 'admin', 'stocker' => 'admin'] as $key => $role) {
            $user = User::factory()->make(['email' => 'bc-'.$key.'@example.test', 'password' => Hash::make('password123'), 'role' => $role]);
            $this->save($user);
            $users[$key] = $user;
        }
        $outlet = Outlet::factory()->make(['is_active' => true]);
        $this->save($outlet);
        $product = Product::factory()->make(['stock_quantity' => 7, 'price' => 30000, 'is_active' => true]);
        $this->save($product);
        $order = new Order(['order_id' => 'ORD-RACE-CANCEL', 'outlet_id' => $outlet->id, 'status' => 'New', 'total_amount' => 90000, 'paid_amount' => 0, 'idempotency_key' => 'race-cancel-order']);
        $this->save($order);
        $this->save(new OrderItem(['order_id' => $order->id, 'product_id' => $product->id, 'product_name_snapshot' => 'Race item', 'quantity' => 3, 'unit_price' => 30000, 'subtotal' => 90000]));
        $movementId = DB::connection(self::CONNECTION)->table('stock_movements')->insertGetId([
            'product_id' => $product->id, 'type' => 'order_deduction', 'quantity_change' => -3, 'balance_after' => 7,
            'reference_type' => 'order', 'reference_id' => $order->id, 'reason' => 'Pesanan ORD-RACE-CANCEL', 'created_at' => now(),
        ]);

        return ['order' => $order, 'product' => $product, 'original_movement_id' => (int) $movementId, 'users' => $users];
    }

    /**
     * Fixture for POS CHECKOUT races: a provisioned technical seller, one purchasable product and two admin cashiers.
     * Payment methods and the POS sales channel come from the migrations, exactly as in production.
     *
     * @return array{product: Product, seller: Outlet, users: array<string, User>}
     */
    public function createPosCheckoutFixture(int $stock, string $price = '5000.00'): array
    {
        $users = [];
        foreach (['cashier_a', 'cashier_b'] as $key) {
            $user = User::factory()->make(['email' => 'pc-'.$key.'@example.test', 'password' => Hash::make('password123'), 'role' => 'admin']);
            $this->save($user);
            $users[$key] = $user;
        }
        $seller = Outlet::factory()->make(['is_active' => true]);
        $this->save($seller);
        DB::connection(self::CONNECTION)->table('outlets')->where('id', $seller->id)->update(['is_pos_seller' => true]);
        DB::connection(self::CONNECTION)->table('pos_seller_outlets')->insert(['outlet_id' => $seller->id, 'created_at' => now(), 'updated_at' => now()]);
        $product = Product::factory()->make(['stock_quantity' => $stock, 'price' => $price, 'is_active' => true]);
        $this->save($product);

        return ['product' => $product, 'seller' => $seller, 'users' => $users];
    }

    /**
     * A paid POS delivery sale (see createPosSaleFixture) with its delivery details and an assigned delivery.
     *
     * @return array{order: Order, item: OrderItem, product: Product, users: array<string, User>, delivery: Delivery}
     */
    public function createPosDeliveryFixture(): array
    {
        $fixture = $this->createPosSaleFixture();
        DB::connection(self::CONNECTION)->table('orders')->where('id', $fixture['order']->id)->update(['fulfillment_method' => 'delivery']);
        $this->save(new PosDeliveryDetail(['order_id' => $fixture['order']->id, 'recipient_name' => 'Ibu Sari', 'phone' => '081234567', 'address' => 'Jl. Melati 5', 'delivery_fee' => 0, 'fee_mode' => 'free']));
        $driver = User::factory()->make(['email' => 'pr-driver@example.test', 'password' => Hash::make('password123'), 'role' => 'driver']);
        $this->save($driver);
        $fixture['users']['driver'] = $driver;
        $delivery = new Delivery(['order_id' => $fixture['order']->id, 'driver_id' => $driver->id, 'assigned_by_id' => $fixture['users']['refund_a']->id, 'status' => 'assigned', 'assigned_at' => now()]);
        $this->save($delivery);
        $fixture['delivery'] = $delivery;

        return $fixture;
    }

    /** Insert a payment row in the given lifecycle state, then keep order/invoice consistent with it. */
    public function insertPayment(Order $order, string $key, string $amount, string $status, ?User $recordedBy): Payment
    {
        $payment = new Payment([
            'order_id' => $order->id, 'outlet_id' => $order->outlet_id, 'amount' => $amount, 'payment_method' => 'bank_transfer',
            'status' => $status, 'idempotency_key' => $key, 'recorded_by' => $recordedBy?->id,
            'verification_source' => $status === 'completed' ? 'reviewer' : null,
        ]);
        $this->save($payment);
        if ($status === 'completed') {
            $paid = (float) Payment::on(self::CONNECTION)->where('order_id', $order->id)->where('status', 'completed')->sum('amount');
            DB::connection(self::CONNECTION)->table('orders')->where('id', $order->id)->update(['paid_amount' => $paid, 'status' => 'Partially Paid']);
            DB::connection(self::CONNECTION)->table('invoices')->where('order_id', $order->id)->update(['paid_amount' => $paid, 'balance_amount' => 100000 - $paid, 'status' => Invoice::PARTIALLY_PAID]);
        }

        return $payment;
    }

    public function loginAs(string $email): string
    {
        return $this->http->loginAs($email);
    }

    /**
     * @param  array<int, array{method: string, path: string, token: string, body: array<string, mixed>}>  $requests
     * @return array<int, array{status: int, body: string, json: array<string, mixed>|null}>
     */
    public function runConcurrentRequests(array $requests): array
    {
        return $this->http->runConcurrentRequests($requests);
    }

    public function startServers(): void
    {
        $this->http?->start();
    }

    /** @return array<int, array{status: int, body: string, json: array<string, mixed>|null}> */
    public function runConcurrentPayment(int $orderId, array $payload): array
    {
        if ($this->http === null) {
            throw new RuntimeException('Payment PostgreSQL race servers are not prepared.');
        }

        return $this->http->runConcurrentPayment($orderId, $payload);
    }

    /**
     * Best-effort teardown. This runs from the test's tearDown(), so it must
     * never throw: an exception here would abort tearDown() before
     * RefreshDatabase rolls back, leaking the transaction into every later
     * test. Cleanup failures are therefore swallowed.
     */
    public function close(): void
    {
        try {
            $this->http?->close();
            $this->http = null;

            if ($this->database === null) {
                return;
            }

            DB::purge(self::CONNECTION);
            $admin = new PDO(
                $this->dsn('postgres'),
                $this->connection['username'],
                $this->connection['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $admin->exec('DROP DATABASE IF EXISTS '.$this->quoteIdentifier($this->database));
        } catch (\Throwable) {
            // Intentionally ignored: teardown safety outweighs cleanup fidelity.
        } finally {
            // Always clear so a second close() is a no-op even if DROP failed.
            $this->database = null;
        }
    }

    private function save(object $model): object
    {
        $model->setConnection(self::CONNECTION);
        $model->save();

        return $model;
    }

    private function dsn(string $database): string
    {
        return 'pgsql:host='.$this->connection['host'].';port='.$this->connection['port'].';dbname='.$database;
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
