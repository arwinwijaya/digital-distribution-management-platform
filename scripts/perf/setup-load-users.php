<?php

declare(strict_types=1);

/**
 * Creates the extra load-test accounts in the ISOLATED perf database (never anywhere else) and re-hashes a few existing ones at
 * the application's default bcrypt cost, so that login latency is measured with a production-like hash cost.
 *
 *   DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=.. DB_DATABASE=ddp_bizdrill_<hex> DB_USERNAME=.. DB_PASSWORD=.. \
 *   php scripts/perf/setup-load-users.php [--cashiers=16] [--admins=8] [--finance=4] [--drivers=6] [--outlets-rehash=30]
 *
 * Same safety guard as scripts/drill/seed-business-data.php. The password is the public synthetic fixture password of the
 * DatabaseSeeder (password123); it protects nothing. Each account is a plain users row (the application has no bulk-create
 * endpoint); drivers also get a driver_profiles row exactly like DatabaseSeeder does.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$o = getopt('', ['cashiers::', 'admins::', 'finance::', 'drivers::', 'reports::', 'outlets-rehash::']);
$want = [
    'cashier' => (int) ($o['cashiers'] ?? 16), 'admin' => (int) ($o['admins'] ?? 8),
    'finance' => (int) ($o['finance'] ?? 4), 'driver' => (int) ($o['drivers'] ?? 6), 'report' => (int) ($o['reports'] ?? 2),
];
$rehash = (int) ($o['outlets-rehash'] ?? 30);

$db = (string) getenv('DB_DATABASE');
if (! in_array((string) getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true) || preg_match('/^ddp_bizdrill_[0-9a-f]{8,}$/', $db) !== 1 || getenv('DB_CONNECTION') !== 'pgsql') {
    fwrite(STDERR, "ABORT: needs DB_CONNECTION=pgsql, DB_HOST=127.0.0.1|localhost and DB_DATABASE=ddp_bizdrill_<hex>.\n");
    exit(2);
}
$root = dirname(__DIR__, 2).'/apps/api';
putenv('APP_CONFIG_CACHE='.sys_get_temp_dir().'/perf-no-config-cache.php');
$_ENV['APP_CONFIG_CACHE'] = $_SERVER['APP_CONFIG_CACHE'] = sys_get_temp_dir().'/perf-no-config-cache.php';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->instance('request', Request::create('/'));
$kernel->bootstrap();
if (DB::connection()->getDatabaseName() !== $db) {
    fwrite(STDERR, "ABORT: connected database mismatch.\n");
    exit(2);
}

$hash = Hash::make('password123');   // default cost of the application (BCRYPT_ROUNDS unset => 12)
$created = [];
foreach ($want as $kind => $n) {
    $role = ['cashier' => 'admin', 'admin' => 'admin', 'finance' => 'finance', 'driver' => 'driver', 'report' => 'admin'][$kind];
    for ($i = 1; $i <= $n; $i++) {
        $email = sprintf('perf.%s%02d@ddp.test', $kind, $i);
        $user = App\Models\User::where('email', $email)->first();
        if (! $user) {
            $user = App\Models\User::create(['name' => ucfirst($kind).' Perf '.$i, 'email' => $email, 'password' => $hash, 'role' => $role, 'phone' => '0899'.sprintf('%03d%05d', crc32($kind) % 1000, $i), 'is_active' => true]);
            DB::table('users')->where('id', $user->id)->update(['email_verified_at' => now()]);
            if ($role === 'driver') {
                App\Models\DriverProfile::firstOrCreate(['user_id' => $user->id], ['vehicle_type' => 'motor', 'plate_number' => sprintf('B %04d PRF', $i), 'capacity_kg' => 150, 'shift_start' => '00:00:00', 'shift_end' => '23:59:00', 'is_available' => true]);
            }
        }
        $created[$kind] = ($created[$kind] ?? 0) + 1;
    }
}
$n = DB::table('users')->where('email', 'like', 'drill.outlet%@ddp.test')->orderBy('email')->limit($rehash)->update(['password' => $hash]);
// the unique-per-role seeded accounts used by the single-client login benchmark keep their own hash; rehash them too
DB::table('users')->whereIn('email', ['ahmad.wijaya@ddp.test', 'ratna.sari@ddp.test', 'dimas.pratama@ddp.test', 'dewi.lestari@ddp.test', 'tono.sugiarto@ddp.test', 'joko.widodo@ddp.test', 'andi.saputra@ddp.test', 'rudi.hermawan@ddp.test'])->update(['password' => $hash]);
echo json_encode(['created_or_present' => $created, 'outlets_rehashed' => $n, 'hash_cost' => password_get_info($hash)['options']['cost'] ?? null]), "\n";
