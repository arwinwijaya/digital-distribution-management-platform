<?php
// Runs inside the perf api container (php /tmp/capture-sql.php): replays a few endpoints through the HTTP kernel once and prints
// every SQL statement with its bindings interpolated, so the main queries can be EXPLAIN (ANALYZE, BUFFERS)-ed by hand.
// Output: one JSON object per line {endpoint, ms, sql}. Read-only GET requests only.
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->instance('request', Request::create('/'));
$kernel->bootstrap();
config(['api.rate_limit_per_minute' => 1000000]);
$admin = App\Models\User::where('email', 'perf.admin01@ddp.test')->firstOrFail();
$token = app(App\Services\AuthService::class)->createToken($admin)['token'];
$endpoints = $argv[1] ?? '/api/analytics/dashboard,/api/analytics/insight,/api/finance/metrics,/api/admin/orders?limit=20,/api/admin/products?per_page=20&search=Produk,/api/invoices?limit=20,/api/payments?limit=20,/api/deliveries,/api/admin/inventory?limit=20&search=Produk,/api/pos/lookup?code=8990000000100';
$queries = [];
DB::listen(function ($q) use (&$queries) {
    $sql = $q->sql;
    foreach ($q->bindings as $b) {
        $v = is_bool($b) ? ($b ? 'true' : 'false') : (is_numeric($b) ? (string) $b : "'".str_replace("'", "''", (string) $b)."'");
        $sql = preg_replace_callback("/\?/", fn () => $v, $sql, 1);
    }
    $queries[] = ['ms' => round($q->time, 2), 'sql' => $sql];
});
foreach (explode(',', $endpoints) as $uri) {
    $queries = [];
    \Illuminate\Support\Facades\Auth::forgetGuards();
    $request = Request::create($uri, 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    $t = microtime(true);
    $resp = $kernel->handle($request);
    $total = round((microtime(true) - $t) * 1000, 1);
    foreach ($queries as $q) {
        echo json_encode(['endpoint' => $uri, 'status' => $resp->getStatusCode(), 'request_ms' => $total, 'ms' => $q['ms'], 'sql' => $q['sql']], JSON_UNESCAPED_SLASHES), "\n";
    }
}
