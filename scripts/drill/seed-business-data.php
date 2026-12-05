<?php

declare(strict_types=1);

/**
 * Representative SYNTHETIC business-data seeder for the backup/restore drill.
 *
 * Run (from anywhere) against an ISOLATED, already migrated database, with DB_* in the process environment:
 *
 *   DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=.. DB_DATABASE=ddp_bizdrill_<hex> DB_USERNAME=.. DB_PASSWORD=.. \
 *   php scripts/drill/seed-business-data.php [--scale=1.0] [--rerun]
 *
 * HOW IT WORKS (no raw business inserts)
 *   The script boots apps/api and dispatches every write as an in-process HTTP request through the REAL kernel
 *   (`Illuminate\Contracts\Http\Kernel::handle`): the real routes, middleware (auth:api JWT, stale-JWT check, the RBAC
 *   matrix `rbac:<menu>:<level>`, the `pos.writes` gate), FormRequests, controllers and services (OrderCreationService,
 *   InvoiceService, PaymentService with maker-checker, PosCheckoutService, PosRefundService, PosDeliveryService,
 *   StockLedgerService, AuditLogService). No server socket is involved, so the run is fast and never reaches the dev
 *   stack. Only two things are written outside the HTTP contract, both documented where they happen:
 *     1. `users.territory_id` of the sales reps (the application has no endpoint that assigns it), and
 *     2. JWTs for already-registered users are minted with AuthService::createToken (what login does) in `--rerun` and in
 *        worker processes, because the login rate limiter would (correctly) throttle 110 logins from one IP and a login is audited.
 *
 * PARALLELISM
 *   Phases A-D (reference data) run in this process. Phases E (B2B orders, split into shards by order index) and F (POS) are then
 *   run by concurrent worker processes (`DRILL_WORKERS`, default 4 = 3 order shards + 1 POS worker; `--inline` runs them in this
 *   process instead). The business services take the documented row locks (outlet, order, invoice, payment; products in ascending id),
 *   so the workers also exercise the real concurrency contract. Row ids therefore depend on interleaving; counts, business totals and
 *   every per-order outcome are deterministic.
 *
 * SAFETY
 *   Refuses to run unless the database is named ddp_bizdrill_<hex> on 127.0.0.1/localhost (SQLite only with
 *   DRILL_ALLOW_SQLITE=1 and a path containing "drill", for script development). POS writes are enabled with
 *   config(['pos.writes_enabled' => true]) inside this process only. Credentials are never printed.
 *
 * DETERMINISM / IDEMPOTENCY
 *   Every random choice is a hash of (seed, label, index), idempotency keys are derived from the index and every step
 *   checks current state first, so running the script again over the same database (`--rerun`) changes nothing: no row
 *   is added to any table (the drill verifies this with the reconciliation output).
 *
 * PHASES (what each part produces)
 *   A users/RBAC     login of the seeded role users (platform_owner, 2 admin = cashier/verifier, 2 finance, 3 sales, 3 drivers)
 *   B master data    settings (POS delivery fee), payment method, sales channels, territories
 *   C catalogue      products with SKU + barcode (>=300) created through /admin/products; opening stock, stock_in/out/adjust through the ledger
 *   D outlets        outlet users registered through /auth/register, admin-created outlets, credit limits, payment terms
 *   E B2B orders     orders created by outlets and by sales reps in 16 lifecycle buckets: new, approved, delivery assigned / in progress /
 *                    failed, cancelled (before invoice / after invoice / after assignment, all with ledger compensation), delivered unpaid,
 *                    fully paid (finance trusted cash, verified transfer), partially paid, pending verification, rejected, reversed,
 *                    maker-checker denied
 *   F POS            cash / non-cash verified / walk-in / buyer-outlet / delivery sales, deliveries (assigned, in progress, delivered, failed
 *                    with recorded returns), full refunds with and without restock
 *   G negative tests expected refusals (credit limit, stock, maker-checker, duplicates, RBAC) which also produce audit rows
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\Facades\JWTAuth;

$options = getopt('', ['scale::', 'rerun', 'summary::', 'worker::', 'stats::', 'inline']);
$scale = isset($options['scale']) ? max(0.02, (float) $options['scale']) : 1.0;
$rerun = array_key_exists('rerun', $options);
$summaryPath = $options['summary'] ?? null;
$worker = $options['worker'] ?? null;            // internal: "E:<shard>:<shards>" or "F:0:1"
$statsPath = $options['stats'] ?? null;
$inline = array_key_exists('inline', $options);
$jobSpec = $worker !== null ? explode(':', $worker) : [$inline ? 'EF' : '', '0', '1'];
[$workerPhase, $shardI, $shardN] = [$jobSpec[0], (int) $jobSpec[1], (int) $jobSpec[2]];
$tag = $worker !== null ? $worker : 'main';
const SEED = 20261205;
const PASSWORD = 'password123';          // public synthetic fixture password of DatabaseSeeder; not a secret

$root = dirname(__DIR__, 2);
$api = $root.'/apps/api';

// ---- safety guard (before the application boots) --------------------------------------------------------------
$connection = getenv('DB_CONNECTION') ?: 'pgsql';
$dbName = (string) getenv('DB_DATABASE');
$dbHost = (string) getenv('DB_HOST');
if ($connection === 'pgsql') {
    if (! in_array($dbHost, ['127.0.0.1', 'localhost'], true)) {
        fwrite(STDERR, "ABORT: DB_HOST must be 127.0.0.1 or localhost.\n");
        exit(2);
    }
    if (preg_match('/^ddp_bizdrill_[0-9a-f]{8,}$/', $dbName) !== 1) {
        fwrite(STDERR, "ABORT: DB_DATABASE must be a ddp_bizdrill_<hex> database.\n");
        exit(2);
    }
} elseif ($connection === 'sqlite') {
    if (getenv('DRILL_ALLOW_SQLITE') !== '1' || ! str_contains(strtolower($dbName), 'drill')) {
        fwrite(STDERR, "ABORT: SQLite is only allowed for script development (DRILL_ALLOW_SQLITE=1, path containing 'drill').\n");
        exit(2);
    }
} else {
    fwrite(STDERR, "ABORT: unsupported DB_CONNECTION.\n");
    exit(2);
}
// Never read a cached config that could point at another database.
putenv('APP_CONFIG_CACHE='.sys_get_temp_dir().'/drill-no-config-cache.php');
$_ENV['APP_CONFIG_CACHE'] = $_SERVER['APP_CONFIG_CACHE'] = sys_get_temp_dir().'/drill-no-config-cache.php';

require $api.'/vendor/autoload.php';
$app = require $api.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->instance('request', Request::create('/'));   // providers (JWT) refresh against a bound request
$kernel->bootstrap();

if ($connection === 'pgsql' && DB::connection()->getDatabaseName() !== $dbName) {
    fwrite(STDERR, "ABORT: connected database does not match DB_DATABASE.\n");
    exit(2);
}
DB::connection()->disableQueryLog();
config([
    'pos.writes_enabled' => true,                       // this process only
    'api.rate_limit_per_minute' => 1_000_000,           // the 60 req/min production limit is not what is being measured
    'app.debug' => true,                                // 5xx bodies carry the exception message for diagnosis
    'whatsapp.enabled' => false,
]);

// ---- helpers ----------------------------------------------------------------------------------------------------
$S = ['calls' => 0, 'http' => [], 'negative_ok' => 0, 'replays_ok' => 0, 'phase_ms' => [], 'queries' => 0, 'db_ms' => 0.0];
DB::listen(function ($query) use (&$S): void {
    $S['queries']++;
    $S['db_ms'] += $query->time;
});
$t0 = microtime(true);

function h(string $label, int $i): int
{
    return crc32(SEED.'|'.$label.'|'.$i);
}

function rnd(string $label, int $i, int $min, int $max): int
{
    return $min + (h($label, $i) % ($max - $min + 1));
}

function cents(mixed $amount): int
{
    return (int) round(((float) $amount) * 100);
}

function money(int $cents): string
{
    return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
}

function say(string $line): void
{
    global $workerPhase, $shardI, $shardN;
    fwrite(STDOUT, '['.date('H:i:s').'] '.($workerPhase !== '' && $workerPhase !== 'EF' ? '['.$workerPhase.($shardN > 1 ? ($shardI + 1).'/'.$shardN : '').'] ' : '').$line."\n");
}

/**
 * Dispatch one request through the real HTTP kernel in-process.
 *
 * @param  array<int, int>  $ok  accepted status codes (anything else aborts the run)
 * @return array{status: int, json: array<string, mixed>|null}
 */
function call(string $method, string $uri, array $body = [], ?string $token = null, array $ok = [200, 201]): array
{
    global $kernel, $S;
    Auth::forgetGuards();
    JWTAuth::unsetToken();
    $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
    if ($token !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
    }
    $request = Request::create('/api'.$uri, $method, $method === 'GET' ? $body : [], [], [], $server, $method === 'GET' ? null : json_encode($body, JSON_THROW_ON_ERROR));
    $response = $kernel->handle($request);
    $status = $response->getStatusCode();
    $json = json_decode((string) $response->getContent(), true);
    $S['calls']++;
    $S['http'][$status] = ($S['http'][$status] ?? 0) + 1;
    if (! in_array($status, $ok, true)) {
        $detail = is_array($json) ? json_encode(array_intersect_key($json, array_flip(['status', 'message', 'code', 'errors', 'exception', 'file', 'line']))) : substr((string) $response->getContent(), 0, 400);
        throw new RuntimeException("$method $uri -> HTTP $status (expected ".implode('/', $ok).'): '.substr((string) $detail, 0, 900));
    }

    return ['status' => $status, 'json' => is_array($json) ? $json : null];
}

/** An expected refusal. The run aborts if the application does NOT refuse. */
function refuse(string $method, string $uri, array $body, ?string $token, int $status): void
{
    global $S, $rerun;
    if ($rerun) {
        return;                                          // refusals are audited; a re-run must not add audit rows
    }
    call($method, $uri, $body, $token, [$status]);
    $S['negative_ok']++;
}

function phase(string $name, callable $fn): void
{
    global $S;
    $start = microtime(true);
    say("== $name");
    $fn();
    $S['phase_ms'][$name] = (int) round((microtime(true) - $start) * 1000);
    say(sprintf('   done in %.1f s', $S['phase_ms'][$name] / 1000));
}

function userToken(string $email, bool $viaLogin): string
{
    global $rerun;
    if ($viaLogin && ! $rerun && $GLOBALS['worker'] === null) {
        $r = call('POST', '/auth/login', ['email' => $email, 'password' => PASSWORD]);

        return $r['json']['data']['token'];
    }
    $user = App\Models\User::where('email', $email)->firstOrFail();

    return app(App\Services\AuthService::class)->createToken($user)['token'];
}

/** Split $total into buckets (name => weight) scaled to $n items; returns the bucket name of item index 0..n-1, shuffled deterministically. */
function distribute(array $weights, int $n, string $label): array
{
    $sum = array_sum($weights);
    $counts = [];
    $assigned = 0;
    foreach ($weights as $name => $w) {
        $counts[$name] = (int) floor($w * $n / $sum);
        $assigned += $counts[$name];
    }
    foreach (array_keys($weights) as $name) {                         // distribute the remainder, at least one each
        if ($counts[$name] === 0 && $assigned < $n) {
            $counts[$name] = 1;
            $assigned++;
        }
    }
    arsort($counts);
    $first = array_key_first($counts);
    $counts[$first] += $n - $assigned;
    $list = [];
    foreach ($counts as $name => $c) {
        for ($j = 0; $j < $c; $j++) {
            $list[] = $name;
        }
    }
    $order = range(0, $n - 1);
    usort($order, fn (int $a, int $b): int => h($label, $a) <=> h($label, $b));
    $out = [];
    foreach ($order as $pos => $idx) {
        $out[$pos] = $list[$idx];
    }

    return $out;
}

$N = [
    'products' => max(24, (int) round(320 * $scale)),
    'outlets' => max(12, (int) round(110 * $scale)),
    'admin_outlets' => max(2, (int) round(10 * $scale)),
    'orders' => max(24, (int) round(335 * $scale)),
    'pos' => max(24, (int) round(170 * $scale)),
];

// ---- A. users and roles -----------------------------------------------------------------------------------------
$T = [];
$E = [
    'owner' => 'ahmad.wijaya@ddp.test', 'admin1' => 'ratna.sari@ddp.test', 'admin2' => 'dimas.pratama@ddp.test',
    'fin1' => 'dewi.lestari@ddp.test', 'fin2' => 'tono.sugiarto@ddp.test',
    'sales1' => 'riko.firmansyah@ddp.test', 'sales2' => 'anisa.putri@ddp.test', 'sales3' => 'ferry.gunawan@ddp.test',
    'drv1' => 'joko.widodo@ddp.test', 'drv2' => 'andi.saputra@ddp.test', 'drv3' => 'rudi.hermawan@ddp.test',
];
$driverIds = [];
if ($worker === null) phase('A. users and roles (login of seeded role users through /auth/login)', function () use (&$T, $E, &$driverIds) {
    foreach ($E as $key => $email) {
        $T[$key] = userToken($email, true);
    }
    foreach (['drv1', 'drv2', 'drv3'] as $key) {
        $driverIds[$key] = (int) App\Models\User::where('email', $E[$key])->value('id');
    }
    $me = call('GET', '/auth/me', [], $T['fin1']);                  // proves tokens of different roles do not leak between requests
    if (($me['json']['data']['role'] ?? null) !== 'finance') {
        throw new RuntimeException('in-process token isolation check failed');
    }
    $me = call('GET', '/auth/me', [], $T['admin1']);
    if (($me['json']['data']['role'] ?? null) !== 'admin') {
        throw new RuntimeException('in-process token isolation check failed (admin)');
    }
});

// ---- B. master data ---------------------------------------------------------------------------------------------
if ($worker === null) phase('B. master data (settings, payment method, sales channels, territories)', function () use ($T, $E) {
    $settings = app(App\Services\SettingsService::class)->all();
    if ($settings['pos_delivery_fee_mode'] !== 'fixed' || (float) $settings['pos_delivery_fee_amount'] !== 15000.0) {
        call('PATCH', '/admin/settings', ['company_name' => 'Distribusi Sintetis (Drill)', 'pos_delivery_fee_mode' => 'fixed', 'pos_delivery_fee_amount' => '15000.00'], $T['admin1']);
    }
    if (! DB::table('payment_methods')->where('code', 'qris')->exists()) {
        call('POST', '/admin/payment-methods', ['code' => 'qris', 'name' => 'QRIS', 'type' => 'transfer'], $T['admin1']);
    }
    foreach ([['WEB-DRILL', 'Toko Online (sintetis)', 'marketplace'], ['WA-DRILL', 'Pesanan WhatsApp (sintetis)', 'whatsapp'], ['DIST-DRILL', 'Distributor (sintetis)', 'distributor']] as [$code, $name, $type]) {
        if (! DB::table('sales_channels')->where('code', $code)->exists()) {
            call('POST', '/admin/sales-channels', ['code' => $code, 'name' => $name, 'type' => $type], $T['admin1']);
        }
    }
    foreach (['Wilayah Sintetis A', 'Wilayah Sintetis B', 'Wilayah Sintetis C'] as $name) {
        if (! DB::table('territories')->where('name', $name)->exists()) {
            call('POST', '/admin/territories', ['name' => $name], $T['owner']);
        }
    }
    // Documented exception to "writes only through the API": the app has no endpoint that assigns users.territory_id.
    foreach (['sales1', 'sales2', 'sales3'] as $i => $key) {
        $territoryId = (int) DB::table('territories')->where('name', ['Wilayah Sintetis A', 'Wilayah Sintetis B', 'Wilayah Sintetis C'][$i])->value('id');
        App\Models\User::where('email', $E[$key])->where(fn ($q) => $q->whereNull('territory_id')->orWhere('territory_id', '!=', $territoryId))->update(['territory_id' => $territoryId]);
    }
});

// ---- C. catalogue + ledger --------------------------------------------------------------------------------------
$P = [];            // index (1-based) => ['id','price_cents','sku']
if ($worker === null) phase('C. products with SKU/barcode and stock through the ledger', function () use ($N, $T, &$P) {
    $total = $N['products'];
    $lowStock = [$total - 8, $total - 7, $total - 6];     // stock 5: used only by the insufficient-stock refusal
    $bulk = $total - 5;                                   // huge stock + high price: used only by the credit-limit refusal
    $inactive = [$total - 4, $total - 3];                 // deactivated at the end of the run
    for ($i = 1; $i <= $total; $i++) {
        $sku = sprintf('DRL-SKU-%04d', $i);
        $existing = DB::table('products')->where('sku', $sku)->first();
        $price = $i === $bulk ? 150000 : 2000 + 500 * rnd('price', $i, 0, 290);
        $priceStr = ($i % 17 === 0) ? sprintf('%d.50', $price) : sprintf('%d.00', $price);
        $stock = in_array($i, $lowStock, true) ? 5 : ($i === $bulk ? 100000 : rnd('stock', $i, 400, 3000));
        if (! $existing) {
            $withOpening = $i % 2 === 0;                  // half are created with opening stock (ledger adjustment), half receive stock_in
            call('POST', '/admin/products', [
                'name' => 'Produk Sintetis '.sprintf('%04d', $i), 'sku' => $sku, 'barcode' => '89900'.sprintf('%08d', $i),
                'price' => $priceStr, 'stock_quantity' => $withOpening ? $stock : 0,
                'category' => ['Minuman', 'Makanan', 'Kebersihan', 'Perawatan', 'Rokok', 'Bumbu'][$i % 6],
                'description' => 'Produk fiktif untuk drill backup/restore',
            ], $T['admin1']);
        }
        $row = DB::table('products')->where('sku', $sku)->first();
        $P[$i] = ['id' => (int) $row->id, 'price_cents' => cents($row->price), 'sku' => $sku];
        // The inventory endpoint audits every call (also an idempotent replay), so a re-run skips keys that already exist.
        if ($i % 2 === 1 && ! DB::table('stock_movements')->where('idempotency_key', 'drill-in-'.$i)->exists()) {
            call('POST', '/admin/stock-movements', ['product_id' => $row->id, 'type' => 'stock_in', 'quantity' => $stock, 'reason' => 'Penerimaan awal (sintetis)', 'idempotency_key' => 'drill-in-'.$i], $T['admin1']);
        }
    }
    // Further ledger traffic: stock_in / stock_out / signed adjustments, keyed so a re-run replays them.
    $movements = (int) round(90 * $total / 320);
    for ($m = 1; $m <= $movements; $m++) {
        $i = rnd('mvproduct', $m, 1, $total - 9);        // never the special products
        $kind = ['stock_in', 'stock_out', 'adjustment', 'stock_in', 'stock_out'][$m % 5];
        $qty = rnd('mvqty', $m, 1, 25);
        if (DB::table('stock_movements')->where('idempotency_key', 'drill-mv-'.$m)->exists()) {
            continue;
        }
        call('POST', '/admin/stock-movements', [
            'product_id' => $P[$i]['id'], 'type' => $kind, 'quantity' => $kind === 'adjustment' ? ($m % 2 === 0 ? $qty : -$qty) : $qty,
            'reason' => ['Stok masuk pemasok (sintetis)', 'Barang rusak (sintetis)', 'Koreksi stok opname (sintetis)'][$m % 3], 'idempotency_key' => 'drill-mv-'.$m,
        ], $T['admin2']);
    }
});
$specialLow = [$N['products'] - 8, $N['products'] - 7, $N['products'] - 6];
$specialBulk = $N['products'] - 5;
$specialInactive = [$N['products'] - 4, $N['products'] - 3];
$poolIndexes = array_values(array_filter(range(1, $N['products']), fn (int $i): bool => ! in_array($i, array_merge($specialLow, [$specialBulk], $specialInactive), true)));

// ---- D. outlets, credit, terms ----------------------------------------------------------------------------------
$outlets = [];          // idx (1-based) => ['id','user_id','email','token','credit' => none|large|tight]
if ($worker === null) phase('D. outlets (self-registration, admin-created), credit limits, payment terms, territories', function () use ($N, $T, &$outlets, $rerun) {
    $cities = [['Jakarta Selatan', 'Kebayoran Baru'], ['Bogor', 'Bogor Tengah'], ['Depok', 'Beji'], ['Bekasi', 'Bekasi Barat'], ['Tangerang', 'Cipondoh'], ['Bandung', 'Coblong']];
    for ($i = 1; $i <= $N['outlets']; $i++) {
        $email = sprintf('drill.outlet%03d@ddp.test', $i);
        $user = App\Models\User::where('email', $email)->first();
        [$city, $district] = $cities[$i % count($cities)];
        if (! $user) {
            $r = call('POST', '/auth/register', [
                'name' => sprintf('Toko Sintetis %03d', $i), 'email' => $email, 'password' => PASSWORD, 'password_confirmation' => PASSWORD,
                'phone' => '0812'.sprintf('%08d', 10000000 + $i), 'address' => 'Jl. Fiktif No. '.$i, 'city' => $city, 'district' => $district,
                'latitude' => -6.2 - ($i % 40) / 100, 'longitude' => 106.8 + ($i % 40) / 100,
            ]);
            $token = $r['json']['data']['token'];
            $user = App\Models\User::where('email', $email)->firstOrFail();
        } else {
            $token = app(App\Services\AuthService::class)->createToken($user)['token'];
        }
        $outlet = App\Models\Outlet::where('user_id', $user->id)->firstOrFail();
        $outlets[$i] = ['id' => (int) $outlet->id, 'user_id' => (int) $user->id, 'email' => $email, 'token' => $token, 'credit' => ['none', 'large', 'tight'][$i % 3]];
    }
    // Admin-created outlets (no login user): usable as POS buyers and by sales reps.
    for ($a = 1; $a <= $N['admin_outlets']; $a++) {
        $name = sprintf('Toko Admin Sintetis %03d', $a);
        if (! DB::table('outlets')->where('name', $name)->exists()) {
            call('POST', '/admin/outlets', [
                'name' => $name, 'phone' => '0813'.sprintf('%08d', 20000000 + $a), 'address' => 'Jl. Admin Fiktif No. '.$a, 'city' => 'Jakarta Pusat', 'district' => 'Menteng',
                'category' => App\Models\Outlet::VALID_CATEGORIES[$a % count(App\Models\Outlet::VALID_CATEGORIES)],
            ], $T['admin1']);
        }
    }
    // Credit limits ('large' and 'tight' outlets), payment terms and territory assignment.
    foreach ($outlets as $i => $o) {
        if ($o['credit'] !== 'none') {
            $limit = $o['credit'] === 'large' ? 40_000_000 + 1_000_000 * rnd('limit', $i, 0, 40) : 15_000_000 + 500_000 * rnd('limit', $i, 0, 20);
            $current = DB::table('credit_limits')->where('outlet_id', $o['id'])->value('limit_amount');
            if ($current === null || cents($current) !== $limit * 100) {
                call('PUT', "/admin/outlets/{$o['id']}/credit-limit", ['limit_amount' => money($limit * 100)], $T['admin1']);
            }
            if ($i % 4 === 1) {
                $days = [14, 30, 45][$i % 3];
                if ((int) DB::table('outlets')->where('id', $o['id'])->value('payment_term_days') !== $days) {
                    call('PUT', "/admin/outlets/{$o['id']}/payment-terms", ['payment_term_days' => $days], $T['admin1']);
                }
            }
        }
        $territoryName = ['Wilayah Sintetis A', 'Wilayah Sintetis B', 'Wilayah Sintetis C'][$i % 4] ?? null;
        if ($i % 4 !== 3) {
            $territoryId = (int) DB::table('territories')->where('name', $territoryName)->value('id');
            if ((int) DB::table('outlets')->where('id', $o['id'])->value('territory_id') !== $territoryId) {
                call('POST', "/admin/territories/$territoryId/assign", ['outlet_id' => $o['id']], $T['owner']);
            }
        }
    }
});

// ---- worker context: read-only reload of what phases A-D produced ----------------------------------------------------
if ($worker !== null) {
    foreach ($E as $key => $email) {
        $T[$key] = userToken($email, false);
    }
    foreach (['drv1', 'drv2', 'drv3'] as $key) {
        $driverIds[$key] = (int) App\Models\User::where('email', $E[$key])->value('id');
    }
    foreach (DB::table('products')->where('sku', 'like', 'DRL-SKU-%')->get(['id', 'price', 'sku']) as $r) {
        $P[(int) substr($r->sku, -4)] = ['id' => (int) $r->id, 'price_cents' => cents($r->price), 'sku' => $r->sku];
    }
    foreach (App\Models\User::where('email', 'like', 'drill.outlet%@ddp.test')->orderBy('email')->get() as $u) {
        $i = (int) substr($u->email, 12, 3);
        $outlets[$i] = ['id' => (int) App\Models\Outlet::where('user_id', $u->id)->value('id'), 'user_id' => (int) $u->id, 'email' => $u->email, 'token' => app(App\Services\AuthService::class)->createToken($u)['token'], 'credit' => ['none', 'large', 'tight'][$i % 3]];
    }
}

// ---- E. B2B orders ----------------------------------------------------------------------------------------------
$B2B_WEIGHTS = [
    'NEW' => 40, 'APPROVED' => 30, 'ASSIGNED' => 10, 'IN_PROGRESS' => 10, 'FAILED_DELIVERY' => 10,
    'CANCEL_NEW' => 15, 'CANCEL_APPROVED' => 15, 'CANCEL_ASSIGNED' => 5,
    'DELIVERED_UNPAID' => 35, 'PAID_CASH_FINANCE' => 35, 'PAID_TRANSFER_VERIFIED' => 40, 'PARTIAL_VERIFIED' => 40,
    'PENDING_VERIFICATION' => 15, 'REJECTED' => 10, 'REVERSED' => 20, 'MAKER_CHECKER' => 5,
];
$orderStats = [];
$b2bOrders = [];       // k => order pk
if (str_contains($workerPhase, 'E')) phase('E. B2B orders in all lifecycle states', function () use ($N, $T, $outlets, $P, $poolIndexes, $B2B_WEIGHTS, $driverIds, $E, &$orderStats, &$b2bOrders, $rerun, $shardI, $shardN) {
    $buckets = distribute($B2B_WEIGHTS, $N['orders'], 'b2bbucket');
    $driverKeys = ['drv1', 'drv2', 'drv3'];
    $outletByTerritory = [];
    foreach ($outlets as $i => $o) {
        if ($i % 4 !== 3) {
            $outletByTerritory[$i % 4][] = $i;
        }
    }
    $salesKeys = ['sales1', 'sales2', 'sales3'];

    $assign = function (int $orderPk, int $k) use ($T, $driverIds, $driverKeys): array {
        $existing = DB::table('deliveries')->where('order_id', $orderPk)->first();
        if ($existing) {
            return ['id' => (int) $existing->id, 'driver' => array_search((int) $existing->driver_id, $driverIds, true)];
        }
        $dk = $driverKeys[$k % 3];
        $r = call('POST', '/deliveries', ['order_id' => $orderPk, 'driver_id' => $driverIds[$dk], 'notes' => 'Pengiriman sintetis'], $T['admin1']);

        return ['id' => (int) $r['json']['data']['id'], 'driver' => $dk];
    };
    $deliveryStatus = fn (int $orderPk): ?string => DB::table('deliveries')->where('order_id', $orderPk)->value('status');
    $drive = function (int $orderPk, int $k, string $to) use ($assign, $deliveryStatus, $T): void {
        $d = $assign($orderPk, $k);
        $tok = $T[$d['driver']];
        $status = $deliveryStatus($orderPk);
        if ($status === 'assigned' && in_array($to, ['in_progress', 'delivered', 'failed_started'], true)) {
            call('PATCH', "/deliveries/{$d['id']}/status", ['status' => 'in_progress'], $tok);
            $status = 'in_progress';
        }
        if ($status === 'in_progress' && $to === 'delivered') {
            call('PATCH', "/deliveries/{$d['id']}/status", ['status' => 'delivered', 'recipient_name' => 'Penerima Sintetis', 'proof_of_delivery_url' => 'https://example.invalid/pod/'.$orderPk.'.jpg'], $tok);
        } elseif ($status === 'in_progress' && $to === 'failed_started') {
            call('PATCH', "/deliveries/{$d['id']}/status", ['status' => 'failed', 'failure_reason' => 'Outlet tutup saat pengantaran (sintetis)'], $tok);
        }
    };
    $approve = function (int $orderPk) use ($T): void {
        if (DB::table('orders')->where('id', $orderPk)->value('status') === 'New') {
            call('PUT', "/orders/$orderPk/approve", [], $T['admin1']);
        }
    };
    $pay = function (int $orderPk, string $tokenKeyOrToken, int $amountCents, string $method, string $key) use ($T): ?int {
        $existing = DB::table('payments')->where('idempotency_key', $key)->value('id');
        if ($existing) {
            return (int) $existing;
        }
        $tok = $T[$tokenKeyOrToken] ?? $tokenKeyOrToken;
        $r = call('POST', '/payments', ['order_id' => $orderPk, 'amount' => money($amountCents), 'payment_method' => $method, 'idempotency_key' => $key], $tok);

        return (int) $r['json']['data']['id'];
    };
    $verify = function (int $paymentId, string $by, string $ref) use ($T): void {
        if (DB::table('payments')->where('id', $paymentId)->value('status') === 'pending_verification') {
            call('POST', "/payments/$paymentId/verify", ['verification_reference' => $ref], $T[$by]);
        }
    };

    $created = 0;
    for ($k = 1; $k <= $N['orders']; $k++) {
        if ($k % $shardN !== $shardI) {
            continue;                                     // another worker owns this order index
        }
        $bucket = $buckets[$k - 1];
        $salesPath = $k % 5 === 0;
        $outletIdx = null;
        $salesKey = null;
        if ($salesPath) {
            $salesIdx = intdiv($k, 5) % 3;
            $salesKey = $salesKeys[$salesIdx];
            $list = $outletByTerritory[$salesIdx] ?? [];
            $outletIdx = $list[h('salesoutlet', $k) % max(1, count($list))] ?? null;
        }
        if ($outletIdx === null) {
            $salesPath = false;
            $outletIdx = 1 + (h('outlet', $k) % count($outlets));
        }
        $outlet = $outlets[$outletIdx];
        // 1-4 distinct products, quantity capped so every order stays well inside any credit limit (refusals are tested separately).
        $lines = [];
        $totalCents = 0;
        $n = 1 + (h('nitems', $k) % 4);
        for ($li = 0; $li < $n; $li++) {
            $pi = $poolIndexes[h('prod'.$li, $k) % count($poolIndexes)];
            if (isset($lines[$pi])) {
                continue;
            }
            $qty = rnd('qty'.$li, $k, 1, 20);
            while ($qty > 1 && $totalCents + $P[$pi]['price_cents'] * $qty > 150_000_000) {      // 1.5M IDR ceiling per order
                $qty = intdiv($qty, 2);
            }
            $lines[$pi] = $qty;
            $totalCents += $P[$pi]['price_cents'] * $qty;
        }
        $items = [];
        foreach ($lines as $pi => $qty) {
            $items[] = ['product_id' => $P[$pi]['id'], 'quantity' => $qty];
        }
        $key = 'drill-order-'.$k;
        if ($salesPath) {
            $r = call('POST', '/sales/orders', ['outlet_id' => $outlet['id'], 'items' => $items, 'idempotency_key' => $key], $T[$salesKey], [200, 201]);
        } else {
            $r = call('POST', '/orders', ['items' => $items, 'idempotency_key' => $key], $outlet['token'], [200, 201]);
        }
        if ($r['status'] === 200 && ! $rerun) {
            throw new RuntimeException("order $k unexpectedly replayed");
        }
        if ($r['status'] === 200) {
            $GLOBALS['S']['replays_ok']++;
        }
        $pk = (int) $r['json']['data']['id'];
        $b2bOrders[$k] = $pk;
        $created++;
        $orderStats[$bucket] = ($orderStats[$bucket] ?? 0) + 1;
        $total = cents(DB::table('orders')->where('id', $pk)->value('total_amount'));

        switch ($bucket) {
            case 'NEW':
                break;
            case 'APPROVED':
                $approve($pk);
                break;
            case 'ASSIGNED':
                $approve($pk);
                $assign($pk, $k);
                break;
            case 'IN_PROGRESS':
                $approve($pk);
                $drive($pk, $k, 'in_progress');
                break;
            case 'FAILED_DELIVERY':
                $approve($pk);
                $drive($pk, $k, 'failed_started');
                break;
            case 'CANCEL_NEW':
                if (DB::table('orders')->where('id', $pk)->value('status') !== 'Cancelled') {
                    call('PUT', "/orders/$pk/cancel", ['reason' => 'Dibatalkan pelanggan sebelum persetujuan (sintetis)'], $T['admin1']);
                }
                break;
            case 'CANCEL_APPROVED':
                $approve($pk);
                if (DB::table('orders')->where('id', $pk)->value('status') !== 'Cancelled') {
                    call('PUT', "/orders/$pk/cancel", ['reason' => 'Faktur dibatalkan admin (sintetis)'], $T['admin1']);
                }
                break;
            case 'CANCEL_ASSIGNED':
                $approve($pk);
                $assign($pk, $k);
                if (DB::table('orders')->where('id', $pk)->value('status') !== 'Cancelled') {
                    call('PUT', "/orders/$pk/cancel", ['reason' => 'Dibatalkan setelah penugasan sebelum jalan (sintetis)'], $T['admin1']);
                }
                break;
            default:
                // Every remaining bucket needs a delivered order.
                $approve($pk);
                $drive($pk, $k, 'delivered');
        }

        switch ($bucket) {
            case 'PAID_CASH_FINANCE':
                $pay($pk, 'fin1', $total, 'cash', "drill-pay-$k-1");
                break;
            case 'PAID_TRANSFER_VERIFIED':
                $id = $pay($pk, $k % 2 === 0 ? $outlet['token'] : $T['fin2'], $total, 'bank_transfer', "drill-pay-$k-1");
                $verify($id, 'admin1', "TRF-$k-1");
                break;
            case 'PARTIAL_VERIFIED':
                $first = intdiv($total * rnd('partial', $k, 30, 60), 100);
                $id = $pay($pk, $outlet['token'], $first, 'bank_transfer', "drill-pay-$k-1");
                $verify($id, 'admin1', "TRF-$k-1");
                if ($k % 3 === 0) {
                    $second = intdiv($total * 20, 100);
                    $id2 = $pay($pk, $outlet['token'], $second, 'transfer', "drill-pay-$k-2");
                    $verify($id2, 'admin2', "TRF-$k-2");
                }
                break;
            case 'PENDING_VERIFICATION':
                $pay($pk, $outlet['token'], $total, 'bank_transfer', "drill-pay-$k-1");
                break;
            case 'REJECTED':
                $id = $pay($pk, $outlet['token'], $total, 'bank_transfer', "drill-pay-$k-1");
                if (DB::table('payments')->where('id', $id)->value('status') === 'pending_verification') {
                    call('POST', "/payments/$id/reject", ['reason' => 'Bukti transfer tidak sesuai (sintetis)'], $T['admin1']);
                }
                if ($k % 2 === 0) {
                    $id2 = $pay($pk, $outlet['token'], $total, 'bank_transfer', "drill-pay-$k-2");
                    $verify($id2, 'admin2', "TRF-$k-2");
                }
                break;
            case 'REVERSED':
                if ($k % 2 === 0) {
                    $id = $pay($pk, 'fin1', $total, 'cash', "drill-pay-$k-1");
                } else {
                    $id = $pay($pk, $outlet['token'], $total, 'bank_transfer', "drill-pay-$k-1");
                    $verify($id, 'admin1', "TRF-$k-1");
                }
                if (DB::table('payments')->where('id', $id)->value('status') === 'completed') {
                    call('POST', "/payments/$id/reverse", ['reason' => 'Salah input nominal (sintetis)', 'idempotency_key' => "drill-rev-$k"], $T['owner']);
                }
                if ($k % 4 === 0) {
                    $pay($pk, 'fin2', $total, 'cash', "drill-pay-$k-3");
                }
                break;
            case 'MAKER_CHECKER':
                $id = $pay($pk, 'admin2', $total, 'bank_transfer', "drill-pay-$k-1");
                if (DB::table('payments')->where('id', $id)->value('status') === 'pending_verification') {
                    refuse('POST', "/payments/$id/verify", ['verification_reference' => "SELF-$k"], $T['admin2'], 403);
                    $verify($id, 'admin1', "TRF-$k-1");
                }
                break;
        }
    }
});

// ---- F. POS -----------------------------------------------------------------------------------------------------
$posStats = [];
if (str_contains($workerPhase, 'F')) phase('F. POS sales, deliveries and refunds', function () use ($N, $T, $outlets, $P, $poolIndexes, $driverIds, &$posStats, $rerun) {
    $weights = [
        'CASH_WALKIN' => 55, 'NONCASH_WALKIN' => 30, 'BUYER_OUTLET' => 20,
        'DELIVERY_AWAIT' => 4, 'DELIVERY_ASSIGNED' => 3, 'DELIVERY_IN_PROGRESS' => 3, 'DELIVERY_DELIVERED' => 3, 'DELIVERY_FAILED_REFUND' => 3, 'DELIVERY_FAILED_NO_RETURN' => 1,
        'PICKUP' => 15, 'REFUND_FULL_RESTOCK' => 15, 'REFUND_NO_RESTOCK' => 10, 'REFUND_PARTIAL_RESTOCK' => 8,
    ];
    $buckets = distribute($weights, $N['pos'], 'posbucket');
    $cashiers = ['admin1', 'admin2', 'owner'];
    $channels = array_merge([null], DB::table('sales_channels')->whereIn('code', ['WEB-DRILL', 'WA-DRILL', 'DIST-DRILL', 'POS-PUSAT'])->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all());
    $driverKeys = ['drv1', 'drv2', 'drv3'];
    $keyByDriverId = array_flip($driverIds);
    $outletIds = array_column($outlets, 'id');

    for ($j = 1; $j <= $N['pos']; $j++) {
        $bucket = $buckets[$j - 1];
        $cashier = $cashiers[$j % 3];
        $lines = [];
        $subtotal = 0;
        $n = 1 + (h('positems', $j) % 4);
        for ($li = 0; $li < $n; $li++) {
            $pi = $poolIndexes[h('posprod'.$li, $j) % count($poolIndexes)];
            if (isset($lines[$pi])) {
                continue;
            }
            $lines[$pi] = rnd('posqty'.$li, $j, 1, 6);
            $subtotal += $P[$pi]['price_cents'] * $lines[$pi];
        }
        $items = [];
        foreach ($lines as $pi => $qty) {
            $items[] = ['product_id' => $P[$pi]['id'], 'quantity' => $qty];
        }
        $isDelivery = str_starts_with($bucket, 'DELIVERY_');
        $noncash = $bucket === 'NONCASH_WALKIN' || ($bucket === 'BUYER_OUTLET' && $j % 2 === 0) || (str_starts_with($bucket, 'REFUND_') && $j % 3 === 0) || ($isDelivery && $j % 2 === 0);
        $method = $noncash ? ($j % 2 === 0 ? 'bank_transfer' : 'qris') : 'cash';
        $total = $subtotal + ($isDelivery ? 1_500_000 : 0);
        $body = [
            'items' => $items, 'payment_method' => $method,
            'fulfillment' => $isDelivery ? 'delivery' : ($bucket === 'PICKUP' ? 'pickup' : 'handover'),
            'idempotency_key' => 'drill-pos-'.$j,
            'amount_received' => $noncash ? money($total) : money($total + (($j % 3) * 500_00)),
        ];
        $channel = $channels[h('poschannel', $j) % count($channels)];
        if ($channel !== null) {
            $body['sales_channel_id'] = $channel;
        }
        if ($noncash) {
            $body['verification_reference'] = 'POSREF-'.$j;
        }
        if ($bucket === 'BUYER_OUTLET') {
            $body['buyer_outlet_id'] = $outletIds[h('posbuyer', $j) % count($outletIds)];
        } elseif ($j % 2 === 1) {
            $body['walk_in_name'] = 'Pembeli Sintetis '.$j;
            $body['walk_in_phone'] = '0877'.sprintf('%08d', 30000000 + $j);
        }
        if ($isDelivery) {
            $body['delivery'] = ['recipient_name' => 'Penerima Sintetis '.$j, 'phone' => '0878'.sprintf('%08d', 40000000 + $j), 'address' => 'Jl. Pengiriman Fiktif No. '.$j.', Jakarta', 'notes' => 'Titip satpam'];
        }
        $r = call('POST', '/pos/checkout', $body, $T[$cashier], [200, 201]);
        if ($r['status'] === 200) {
            $GLOBALS['S']['replays_ok']++;
        }
        $orderPk = (int) $r['json']['data']['order_pk'];
        $posStats[$bucket] = ($posStats[$bucket] ?? 0) + 1;
        $orderItems = DB::table('order_items')->where('order_id', $orderPk)->orderBy('id')->get(['id', 'quantity'])->all();

        $assign = function () use ($orderPk, $j, $T, $driverIds, $driverKeys): array {
            $existing = DB::table('deliveries')->where('order_id', $orderPk)->first();
            if ($existing) {
                return ['id' => (int) $existing->id, 'driver' => array_search((int) $existing->driver_id, $driverIds, true)];
            }
            $dk = $driverKeys[$j % 3];
            $res = call('POST', '/deliveries', ['order_id' => $orderPk, 'driver_id' => $driverIds[$dk], 'notes' => 'Pengiriman POS sintetis'], $T['admin1']);

            return ['id' => (int) $res['json']['data']['id'], 'driver' => $dk];
        };
        $status = fn (): ?string => DB::table('deliveries')->where('order_id', $orderPk)->value('status');
        $refund = function (array $restock, string $suffix = '') use ($orderPk, $j, $T): void {
            if (DB::table('pos_refunds')->where('order_id', $orderPk)->exists()) {
                return;
            }
            $body = ['reason' => 'Barang tidak sesuai pesanan (sintetis)', 'reference' => 'REFUND-'.$j, 'idempotency_key' => 'drill-refund-'.$j, 'items' => $restock];
            call('POST', "/pos/transactions/$orderPk/refund", $body, $T['admin1'], [200, 201]);
        };

        switch ($bucket) {
            case 'DELIVERY_AWAIT':
                break;
            case 'DELIVERY_ASSIGNED':
                $assign();
                break;
            case 'DELIVERY_IN_PROGRESS':
                $d = $assign();
                if ($status() === 'assigned') {
                    call('PATCH', "/deliveries/{$d['id']}/status", ['status' => 'in_progress'], $T[$d['driver']]);
                }
                break;
            case 'DELIVERY_DELIVERED':
                $d = $assign();
                if ($status() === 'assigned') {
                    call('PATCH', "/deliveries/{$d['id']}/status", ['status' => 'in_progress'], $T[$d['driver']]);
                }
                if ($status() === 'in_progress') {
                    call('PATCH', "/deliveries/{$d['id']}/status", ['status' => 'delivered', 'recipient_name' => 'Penerima Sintetis', 'proof_of_delivery_url' => 'https://example.invalid/pos-pod/'.$orderPk.'.jpg'], $T[$d['driver']]);
                }
                break;
            case 'DELIVERY_FAILED_REFUND':
            case 'DELIVERY_FAILED_NO_RETURN':
                $d = $assign();
                if ($status() === 'assigned') {
                    call('PATCH', "/deliveries/{$d['id']}/status", ['status' => 'in_progress'], $T[$d['driver']]);
                }
                if ($status() === 'in_progress') {
                    call('PATCH', "/deliveries/{$d['id']}/status", ['status' => 'failed', 'failure_reason' => 'Penerima tidak ditemukan (sintetis)'], $T[$d['driver']]);
                }
                if ($bucket === 'DELIVERY_FAILED_REFUND') {
                    if (! DB::table('pos_delivery_returns')->where('delivery_id', $d['id'])->exists()) {
                        $ret = [];
                        foreach ($orderItems as $oi) {
                            $ret[] = ['order_item_id' => (int) $oi->id, 'quantity_returned' => (int) $oi->quantity, 'quantity_saleable' => max(0, (int) $oi->quantity - ($j % 2))];
                        }
                        call('POST', "/deliveries/{$d['id']}/return", ['notes' => 'Barang kembali ke gudang (sintetis)', 'items' => $ret], $T['admin1']);
                    }
                    $restock = [];
                    foreach ($orderItems as $oi) {
                        $restock[] = ['order_item_id' => (int) $oi->id, 'quantity_restocked' => max(0, (int) $oi->quantity - ($j % 2))];
                    }
                    $refund($restock);
                } else {
                    $refund([]);                    // failed delivery, nothing recorded as returned: refund without restock
                }
                break;
            case 'REFUND_FULL_RESTOCK':
                $refund(array_map(fn ($oi) => ['order_item_id' => (int) $oi->id, 'quantity_restocked' => (int) $oi->quantity], $orderItems));
                break;
            case 'REFUND_NO_RESTOCK':
                $refund([]);
                break;
            case 'REFUND_PARTIAL_RESTOCK':
                $first = $orderItems[0];
                $refund([['order_item_id' => (int) $first->id, 'quantity_restocked' => (int) $first->quantity]]);
                break;
        }
    }
});

// ---- worker exit: hand the partial statistics to the orchestrator -----------------------------------------------------
if ($worker !== null) {
    file_put_contents($statsPath, json_encode(['S' => $S, 'orderStats' => $orderStats, 'posStats' => $posStats, 'b2bOrders' => $b2bOrders]));
    exit(0);
}

// ---- orchestrator: run phases E and F in concurrent worker processes ---------------------------------------------------
if (! $inline) {
    $workers = max(2, (int) (getenv('DRILL_WORKERS') ?: 4));
    $orderShards = $workers - 1;
    $jobs = [];
    for ($i = 0; $i < $orderShards; $i++) {
        $jobs[] = "E:$i:$orderShards";
    }
    $jobs[] = 'F:0:1';
    phase("E+F. B2B orders ($orderShards shards) and POS (1 worker) in ".count($jobs).' concurrent worker processes', function () use ($jobs, $scale, $rerun, &$S, &$orderStats, &$posStats, &$b2bOrders) {
        $running = [];
        foreach ($jobs as $job) {
            $stats = tempnam(sys_get_temp_dir(), 'drillstats');
            $cmd = [PHP_BINARY, '-d', 'memory_limit=1G', __FILE__, '--scale='.$scale, '--worker='.$job, '--stats='.$stats];
            if ($rerun) {
                $cmd[] = '--rerun';
            }
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
            if (! is_resource($proc)) {
                throw new RuntimeException("cannot start worker $job");
            }
            fclose($pipes[0]);
            $running[$job] = ['proc' => $proc, 'stats' => $stats];
        }
        $failed = null;
        while ($running !== []) {
            foreach ($running as $job => $r) {
                $st = proc_get_status($r['proc']);
                if (! $st['running']) {
                    $code = $st['exitcode'];
                    proc_close($r['proc']);
                    if ($code !== 0) {
                        $failed = "worker $job exited with code $code";
                    }
                    $data = is_file($r['stats']) ? json_decode((string) file_get_contents($r['stats']), true) : null;
                    @unlink($r['stats']);
                    if (is_array($data)) {
                        foreach (['calls', 'negative_ok', 'replays_ok', 'queries', 'db_ms'] as $k) {
                            $S[$k] += $data['S'][$k];
                        }
                        foreach ($data['S']['http'] as $status => $n) {
                            $S['http'][$status] = ($S['http'][$status] ?? 0) + $n;
                        }
                        foreach ($data['orderStats'] as $b => $n) {
                            $orderStats[$b] = ($orderStats[$b] ?? 0) + $n;
                        }
                        foreach ($data['posStats'] as $b => $n) {
                            $posStats[$b] = ($posStats[$b] ?? 0) + $n;
                        }
                        foreach ($data['b2bOrders'] as $k => $pk) {
                            $b2bOrders[(int) $k] = $pk;
                        }
                    }
                    unset($running[$job]);
                    if ($failed !== null) {
                        foreach ($running as $other) {
                            proc_terminate($other['proc']);
                        }
                        throw new RuntimeException($failed);
                    }
                }
            }
            usleep(200_000);
        }
    });
    ksort($b2bOrders);
}

// ---- G. negative tests, deactivation, summary ---------------------------------------------------------------------
phase('G. expected refusals (audited), product deactivation, replays', function () use ($N, $T, $outlets, $P, $specialLow, $specialBulk, $specialInactive, $b2bOrders, $rerun) {
    // Deactivate two products (soft delete) AFTER all sales, then prove they cannot be ordered.
    foreach ($specialInactive as $i) {
        if (DB::table('products')->where('id', $P[$i]['id'])->value('is_active')) {
            call('DELETE', '/admin/products/'.$P[$i]['id'], [], $T['admin1']);
        }
    }
    // Always-failing credit check: bulk product, quantity far above any limit (stock is ample, so it is the credit rule that refuses).
    $tight = null;
    foreach ($outlets as $o) {
        if ($o['credit'] === 'tight') {
            $tight = $o;
            break;
        }
    }
    refuse('POST', '/orders', ['items' => [['product_id' => $P[$specialBulk]['id'], 'quantity' => 400]], 'idempotency_key' => 'drill-neg-credit'], $tight['token'], 422);
    refuse('POST', '/orders', ['items' => [['product_id' => $P[$specialLow[0]]['id'], 'quantity' => 6]], 'idempotency_key' => 'drill-neg-stock'], $tight['token'], 422);
    refuse('POST', '/orders', ['items' => [['product_id' => $P[$specialInactive[0]]['id'], 'quantity' => 1]], 'idempotency_key' => 'drill-neg-inactive'], $tight['token'], 422);
    // Same idempotency key, different payload. The key is scoped to the outlet that placed order 1 (a non-sales order).
    $firstOutletId = (int) DB::table('orders')->where('id', $b2bOrders[1])->value('outlet_id');
    $first = array_values(array_filter($outlets, fn (array $o): bool => $o['id'] === $firstOutletId))[0];
    refuse('POST', '/orders', ['items' => [['product_id' => $P[$specialLow[1]]['id'], 'quantity' => 1]], 'idempotency_key' => 'drill-order-1'], $first['token'], 422);
    // RBAC: an outlet user cannot approve, verify or reverse; a finance user cannot verify (matrix default) or reverse.
    $anyOrder = (int) reset($b2bOrders);
    refuse('PUT', "/orders/$anyOrder/approve", [], $first['token'], 403);
    // A fully paid B2B order and one of its effective payments.
    $paidOrder = (int) DB::table('orders')->where('source', 'b2b')->where('status', 'Paid')->orderBy('id')->value('id');
    $paymentId = (int) DB::table('payments')->where('order_id', $paidOrder)->where('status', 'completed')->orderBy('id')->value('id');
    refuse('POST', "/payments/$paymentId/reverse", ['reason' => 'Percobaan tanpa izin (sintetis)'], $T['fin1'], 403);
    // State refusals: cancelling an order that has a payment, and an order whose goods already left the warehouse.
    refuse('PUT', "/orders/$paidOrder/cancel", ['reason' => 'Tidak boleh (sintetis)'], $T['admin1'], 409);
    $failedStarted = (int) DB::table('deliveries')->join('orders', 'orders.id', '=', 'deliveries.order_id')->where('deliveries.status', 'failed')->whereNotNull('deliveries.started_at')->where('orders.source', 'b2b')->orderBy('deliveries.id')->value('deliveries.order_id');
    refuse('PUT', "/orders/$failedStarted/cancel", ['reason' => 'Barang sudah keluar gudang (sintetis)'], $T['admin1'], 409);
    // Payment on a fully paid order and over-payment are refused.
    refuse('POST', '/payments', ['order_id' => $paidOrder, 'amount' => '1.00', 'payment_method' => 'cash', 'idempotency_key' => 'drill-neg-pay'], $T['fin1'], 422);
    // POS refusals: non-cash without a reference, underpaid cash, duplicate reference, double refund.
    $pid = $P[1]['id'];
    $cash = fn (string $amount, array $extra = [], string $key = 'x'): array => array_merge(['items' => [['product_id' => $pid, 'quantity' => 1]], 'payment_method' => 'cash', 'fulfillment' => 'handover', 'amount_received' => $amount, 'idempotency_key' => $key], $extra);
    refuse('POST', '/pos/checkout', $cash('1.00', [], 'drill-neg-pos-1'), $T['admin1'], 422);
    refuse('POST', '/pos/checkout', $cash(money($P[1]['price_cents']), ['payment_method' => 'bank_transfer'], 'drill-neg-pos-2'), $T['admin1'], 422);
    $usedRef = (string) DB::table('payments')->whereNotNull('verification_reference')->where('verification_reference', 'like', 'POSREF-%')->value('verification_reference');
    refuse('POST', '/pos/checkout', $cash(money($P[1]['price_cents']), ['payment_method' => 'bank_transfer', 'verification_reference' => $usedRef], 'drill-neg-pos-3'), $T['admin1'], 422);
    $refundedOrder = (int) DB::table('pos_refunds')->orderBy('id')->value('order_id');
    refuse('POST', "/pos/transactions/$refundedOrder/refund", ['reason' => 'Refund kedua (sintetis)', 'reference' => 'DOUBLE', 'idempotency_key' => 'drill-neg-refund-2'], $T['admin1'], 409);
    // A cashier-only role (finance has kasir:read) cannot check out.
    refuse('POST', '/pos/checkout', $cash(money($P[1]['price_cents']), [], 'drill-neg-pos-4'), $T['fin1'], 403);
    // Failed login (audited as auth.login_failed).
    refuse('POST', '/auth/login', ['email' => 'ratna.sari@ddp.test', 'password' => 'wrong-password-sintetis'], null, 401);

    // Idempotent replays: identical requests return the original result and add nothing.
    $replay = call('POST', '/orders', ['items' => DB::table('order_items')->where('order_id', $b2bOrders[1])->orderBy('product_id')->get(['product_id', 'quantity'])->map(fn ($r) => ['product_id' => (int) $r->product_id, 'quantity' => (int) $r->quantity])->all(), 'idempotency_key' => 'drill-order-1'], $first['token'], [200, 201]);
    if ($replay['status'] !== 200 && $replay['status'] !== 201) {
        throw new RuntimeException('replay failed');
    }
    $GLOBALS['S']['replays_ok']++;
});

// ---- summary ------------------------------------------------------------------------------------------------------
$elapsed = round(microtime(true) - $t0, 1);
$counts = [];
foreach (['users', 'outlets', 'products', 'orders', 'order_items', 'invoices', 'payments', 'payment_reversals', 'deliveries', 'stock_movements', 'pos_refunds', 'credit_limits', 'audit_logs'] as $table) {
    $counts[$table] = (int) DB::table($table)->count();
}
$summary = [
    'seed_seconds' => $elapsed, 'http_calls' => $S['calls'], 'sql_statements' => $S['queries'], 'sql_seconds' => round($S['db_ms'] / 1000, 1), 'http_status_counts' => $S['http'], 'expected_refusals_verified' => $S['negative_ok'],
    'replays_verified' => $S['replays_ok'], 'rerun' => $rerun, 'b2b_buckets' => $orderStats, 'pos_buckets' => $posStats, 'table_counts' => $counts, 'phase_ms' => $S['phase_ms'],
];
say('seed finished in '.$elapsed.' s; '.$S['calls'].' requests, '.$S['queries'].' SQL statements ('.round($S['db_ms'] / 1000, 1).' s in the database); refusals verified '.$S['negative_ok'].'; rows: '.json_encode($counts));
if ($summaryPath) {
    file_put_contents($summaryPath, json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
}
exit(0);
