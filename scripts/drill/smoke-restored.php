<?php

declare(strict_types=1);

/**
 * Read and write smoke tests against a RESTORED database, through the real HTTP API of a `php -S` server that points at
 * that database (started by scripts/pg-business-restore-drill.sh; nothing here touches any other server or database).
 *
 *   SMOKE_BASE=http://127.0.0.1:<port>/api  DB_HOST=.. DB_PORT=.. DB_DATABASE=ddp_bizdrill_restore_<hex> DB_USERNAME=.. DB_PASSWORD=..
 *   php scripts/drill/smoke-restored.php
 *
 * Verification of side effects is done with a read-only PDO connection to the same restored database (expected values are
 * derived independently with SQL, never from the API response being tested). Prints one PASS/FAIL line per check and exits
 * non-zero on any failure. Credentials are never printed.
 */

const PASSWORD = 'password123';   // public synthetic fixture password of DatabaseSeeder

$base = rtrim((string) getenv('SMOKE_BASE'), '/');
$dbHost = (string) getenv('DB_HOST');
if ($base === '' || ! preg_match('#^http://127\.0\.0\.1:\d+/api$#', $base) || ! in_array($dbHost, ['127.0.0.1', 'localhost'], true)
    || ! preg_match('/^ddp_bizdrill_restore_[0-9a-f]{8,}$/', (string) getenv('DB_DATABASE'))) {
    fwrite(STDERR, "ABORT: SMOKE_BASE must be http://127.0.0.1:<port>/api and DB_* must name a ddp_bizdrill_restore_<hex> database on localhost.\n");
    exit(2);
}
$pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $dbHost, getenv('DB_PORT'), getenv('DB_DATABASE')), (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$fails = 0;
$passes = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails, $passes;
    if ($ok) {
        $passes++;
        echo "PASS  $name\n";
    } else {
        $fails++;
        echo "FAIL  $name".($detail !== '' ? " -- $detail" : '')."\n";
    }
}

/** @return array{0:int,1:array<string,mixed>|null} */
function http(string $method, string $path, array $body = [], ?string $token = null): array
{
    global $base;
    $ch = curl_init($base.$path.($method === 'GET' && $body ? '?'.http_build_query($body) : ''));
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer '.$token;
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60]);
    if ($method !== 'GET') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return [$status, is_string($raw) ? json_decode($raw, true) : null];
}

function q(string $sql, array $params = []): mixed
{
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchColumn();
}

function row(string $sql, array $params = []): array
{
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

function login(string $email): string
{
    [$status, $json] = http('POST', '/auth/login', ['email' => $email, 'password' => PASSWORD]);
    check("login $email", $status === 200 && isset($json['data']['token']), "HTTP $status");

    return (string) ($json['data']['token'] ?? '');
}

function cents(mixed $v): int
{
    return (int) round(((float) $v) * 100);
}

// ================================================================== READ smoke tests
echo "== read smoke tests\n";
[$status] = http('GET', '/health');
check('GET /health', $status === 200, "HTTP $status");
$admin = login('ratna.sari@ddp.test');
[$status, $me] = http('GET', '/auth/me', [], $admin);
check('GET /auth/me (admin) returns role and RBAC map', $status === 200 && ($me['data']['role'] ?? '') === 'admin' && ! empty($me['data']['rbac']), "HTTP $status");

[$status, $list] = http('GET', '/admin/orders', ['limit' => 5], $admin);
$expected = (int) q("select count(*) from orders where source = 'b2b'");
check('GET /admin/orders total equals B2B orders in the database', $status === 200 && (int) ($list['meta']['total'] ?? -1) === $expected, "HTTP $status total=".($list['meta']['total'] ?? 'n/a')." expected=$expected");
$orderId = (int) q("select id from orders where source = 'b2b' and status = 'Paid' order by id limit 1");
[$status, $one] = http('GET', "/admin/orders/$orderId", [], $admin);
$itemRows = (int) q('select count(*) from order_items where order_id = ?', [$orderId]);
check('GET /admin/orders/{id} returns the order with its items and history', $status === 200 && count($one['data']['items'] ?? []) === $itemRows && ! empty($one['data']['status_history']), "HTTP $status");

[$status, $inv] = http('GET', '/invoices', ['limit' => 10], $admin);
check('GET /invoices returns invoices', $status === 200 && ! empty($inv['data']), "HTTP $status");
$invoiceId = (int) q("select id from invoices where status = 'paid' order by id limit 1");
[$status, $detail] = http('GET', "/invoices/$invoiceId", [], $admin);
$invoiceRow = row('select total_amount, paid_amount from invoices where id = ?', [$invoiceId]);
check('GET /invoices/{id} paid amount matches the database', $status === 200 && cents($detail['data']['paid_amount'] ?? -1) === cents($invoiceRow['paid_amount']), "HTTP $status");

[$status, $inventory] = http('GET', '/admin/inventory', ['limit' => 5], $admin);
check('GET /admin/inventory total equals products in the database', $status === 200 && (int) ($inventory['meta']['total'] ?? -1) === (int) q('select count(*) from products'), "HTTP $status");
[$status, $moves] = http('GET', '/admin/stock-movements', ['limit' => 5], $admin);
check('GET /admin/stock-movements total equals the ledger rows', $status === 200 && (int) ($moves['meta']['total'] ?? -1) === (int) q('select count(*) from stock_movements'), "HTTP $status");
[$status, $pay] = http('GET', '/payments', ['limit' => 5], $admin);
check('GET /payments total equals B2B payment rows', $status === 200 && (int) ($pay['meta']['total'] ?? -1) === (int) q("select count(*) from payments p join orders o on o.id = p.order_id where o.source = 'b2b'"), "HTTP $status");
[$status, $deliveries] = http('GET', '/deliveries', [], $admin);
check('GET /deliveries returns every delivery', $status === 200 && count($deliveries['data'] ?? []) === (int) q('select count(*) from deliveries'), "HTTP $status");
[$status, $pos] = http('GET', '/pos/transactions', ['limit' => 5], $admin);
check('GET /pos/transactions total equals POS orders', $status === 200 && (int) ($pos['meta']['total'] ?? -1) === (int) q("select count(*) from orders where source = 'pos'"), "HTTP $status");
$auditBefore = (int) q('select count(*) from audit_logs');
[$status, $audit] = http('GET', '/admin/audit-logs', ['limit' => 5], $admin);
check('GET /admin/audit-logs total equals audit rows', $status === 200 && (int) ($audit['meta']['total'] ?? -1) === $auditBefore, "HTTP $status total=".($audit['meta']['total'] ?? 'n/a')." expected=$auditBefore");

// An outlet user sees only their own data and the credit summary the application computes.
$outletEmail = 'drill.outlet002@ddp.test';
$outletToken = login($outletEmail);
$outletId = (int) q('select o.id from outlets o join users u on u.id = o.user_id where u.email = ?', [$outletEmail]);
[$status, $mine] = http('GET', '/orders', ['limit' => 100], $outletToken);
check('GET /orders as outlet is scoped to the own outlet', $status === 200 && (int) ($mine['meta']['total'] ?? -1) === (int) q("select count(*) from orders where outlet_id = ? and source = 'b2b'", [$outletId]), "HTTP $status");
[$status, $credit] = http('GET', '/credit-limit', [], $outletToken);
$sqlOutstanding = (int) q("select coalesce(sum(greatest(0, round(total_amount*100) - round(paid_amount*100))),0) from orders where outlet_id = ? and status in ('New','Confirmed','Delivered','Partially Paid')", [$outletId]);
$sqlLimit = q('select round(limit_amount*100) from credit_limits where outlet_id = ?', [$outletId]);
check('GET /credit-limit matches limit and outstanding computed in SQL', $status === 200 && cents($credit['data']['outstanding_balance'] ?? -1) === $sqlOutstanding && ($sqlLimit === false || cents($credit['data']['credit_limit'] ?? -1) === (int) $sqlLimit), "HTTP $status");

// ================================================================== WRITE smoke tests
echo "== write smoke tests\n";
$maxOrderId = (int) q('select max(id) from orders');
$maxMovementId = (int) q('select max(id) from stock_movements');
$auditStart = (int) q('select count(*) from audit_logs');
$auditMaxStart = (int) q('select coalesce(max(id), 0) from audit_logs');

$sku = 'DRL-SKU-0005';
$productId = (int) q('select id from products where sku = ?', [$sku]);
$price = cents(q('select price from products where id = ?', [$productId]));
$stock0 = (int) q('select stock_quantity from products where id = ?', [$productId]);
$buyerEmail = 'drill.outlet003@ddp.test';
$buyer = login($buyerEmail);

// --- B2B order 1: create, replay, approve, deliver, pay (finance trusted cash), reverse
[$status, $created] = http('POST', '/orders', ['items' => [['product_id' => $productId, 'quantity' => 3]], 'idempotency_key' => 'smoke-order-1'], $buyer);
check('B2B: POST /orders creates an order', $status === 201 && isset($created['data']['id']), "HTTP $status");
$o1 = (int) ($created['data']['id'] ?? 0);
check('B2B: stock balance decreased by the ordered quantity', (int) q('select stock_quantity from products where id = ?', [$productId]) === $stock0 - 3);
$mv = row("select id, quantity_change, balance_after from stock_movements where type = 'order_deduction' and reference_type = 'order' and reference_id = ?", [$o1]);
check('B2B: exactly one order_deduction ledger row, balance_after equals the new balance', $mv !== [] && (int) $mv['quantity_change'] === -3 && (int) $mv['balance_after'] === $stock0 - 3 && (int) q("select count(*) from stock_movements where reference_type = 'order' and reference_id = ?", [$o1]) === 1);
[$status, $replay] = http('POST', '/orders', ['items' => [['product_id' => $productId, 'quantity' => 3]], 'idempotency_key' => 'smoke-order-1'], $buyer);
check('B2B: replay of the same idempotency key returns the same order without a second deduction', $status === 200 && (int) ($replay['data']['id'] ?? 0) === $o1 && (int) q('select stock_quantity from products where id = ?', [$productId]) === $stock0 - 3);
[$status] = http('PUT', "/orders/$o1/approve", [], $admin);
$invoice = row('select id, total_amount, balance_amount, status from invoices where order_id = ?', [$o1]);
check('B2B: approve confirms the order and creates one unpaid invoice for the order total', $status === 200 && $invoice !== [] && $invoice['status'] === 'unpaid' && cents($invoice['total_amount']) === 3 * $price && cents($invoice['balance_amount']) === 3 * $price, "HTTP $status");
$driverEmail = 'joko.widodo@ddp.test';
$driverId = (int) q('select id from users where email = ?', [$driverEmail]);
[$status, $delivery] = http('POST', '/deliveries', ['order_id' => $o1, 'driver_id' => $driverId], $admin);
check('B2B: admin assigns a driver', $status === 201, "HTTP $status");
$deliveryId = (int) ($delivery['data']['id'] ?? 0);
$driver = login($driverEmail);
[$s1] = http('PATCH', "/deliveries/$deliveryId/status", ['status' => 'in_progress'], $driver);
[$s2] = http('PATCH', "/deliveries/$deliveryId/status", ['status' => 'delivered', 'recipient_name' => 'Penerima Smoke', 'proof_of_delivery_url' => 'https://example.invalid/pod/smoke.jpg'], $driver);
check('B2B: driver starts and completes the delivery, order becomes Delivered', $s1 === 200 && $s2 === 200 && q('select status from orders where id = ?', [$o1]) === 'Delivered', "HTTP $s1/$s2");
$finance = login('dewi.lestari@ddp.test');
[$status, $payment] = http('POST', '/payments', ['order_id' => $o1, 'amount' => number_format(3 * $price / 100, 2, '.', ''), 'payment_method' => 'cash', 'idempotency_key' => 'smoke-pay-1'], $finance);
$paymentId = (int) ($payment['data']['id'] ?? 0);
$o1row = row('select status, paid_amount from orders where id = ?', [$o1]);
$inv1 = row('select status, paid_amount, balance_amount from invoices where order_id = ?', [$o1]);
check('B2B: finance cash payment is effective immediately: order Paid, invoice paid, balance 0', $status === 201 && $o1row['status'] === 'Paid' && $inv1['status'] === 'paid' && cents($inv1['paid_amount']) === 3 * $price && cents($inv1['balance_amount']) === 0, "HTTP $status");
check('B2B: payment row is completed with a receipt reference', q('select status from payments where id = ?', [$paymentId]) === 'completed' && q('select receipt_reference from payments where id = ?', [$paymentId]) !== null);
$owner = login('ahmad.wijaya@ddp.test');
[$status] = http('POST', "/payments/$paymentId/reverse", ['reason' => 'Smoke test reversal', 'idempotency_key' => 'smoke-rev-1'], $owner);
$inv1 = row('select status, paid_amount, balance_amount from invoices where order_id = ?', [$o1]);
check('B2B: owner reversal restores the receivable: payment reversed, order Delivered, invoice unpaid, one reversal record', $status === 201
    && q('select status from payments where id = ?', [$paymentId]) === 'reversed' && q('select status from orders where id = ?', [$o1]) === 'Delivered'
    && $inv1['status'] === 'unpaid' && cents($inv1['balance_amount']) === 3 * $price && (int) q('select count(*) from payment_reversals where payment_id = ?', [$paymentId]) === 1, "HTTP $status");
[$status] = http('POST', "/payments/$paymentId/verify", [], $admin);
check('B2B: a reversed payment cannot be verified again (409)', $status === 409, "HTTP $status");

// --- B2B order 2: create then cancel -> ledger compensation
$stockBefore2 = (int) q('select stock_quantity from products where id = ?', [$productId]);
[$status, $created2] = http('POST', '/orders', ['items' => [['product_id' => $productId, 'quantity' => 2]], 'idempotency_key' => 'smoke-order-2'], $buyer);
$o2 = (int) ($created2['data']['id'] ?? 0);
http('PUT', "/orders/$o2/approve", [], $admin);
[$status] = http('PUT', "/orders/$o2/cancel", ['reason' => 'Smoke test cancellation'], $admin);
$ded = (int) q("select id from stock_movements where type = 'order_deduction' and reference_id = ?", [$o2]);
$comp = row("select id, quantity_change, reverses_movement_id from stock_movements where type = 'order_cancellation' and reference_id = ?", [$o2]);
check('B2B cancel: order Cancelled, stock fully restored, one compensation row linked by reverses_movement_id', $status === 200 && q('select status from orders where id = ?', [$o2]) === 'Cancelled'
    && (int) q('select stock_quantity from products where id = ?', [$productId]) === $stockBefore2 && $comp !== [] && (int) $comp['reverses_movement_id'] === $ded && (int) $comp['quantity_change'] === 2, "HTTP $status");
[$status] = http('PUT', "/orders/$o2/cancel", ['reason' => 'Smoke test cancellation again'], $admin);
check('B2B cancel: a second cancellation is refused (409) and adds no compensation', $status === 409 && (int) q("select count(*) from stock_movements where type = 'order_cancellation' and reference_id = ?", [$o2]) === 1, "HTTP $status");

// --- POS checkout + refund
$posSku = 'DRL-SKU-0007';
$posProduct = (int) q('select id from products where sku = ?', [$posSku]);
$posPrice = cents(q('select price from products where id = ?', [$posProduct]));
$posStock0 = (int) q('select stock_quantity from products where id = ?', [$posProduct]);
[$status, $sale] = http('POST', '/pos/checkout', [
    'items' => [['product_id' => $posProduct, 'quantity' => 2]], 'payment_method' => 'cash', 'fulfillment' => 'handover',
    'amount_received' => number_format(2 * $posPrice / 100 + 5000, 2, '.', ''), 'idempotency_key' => 'smoke-pos-1', 'walk_in_name' => 'Pembeli Smoke',
], $admin);
$posOrder = (int) ($sale['data']['order_pk'] ?? 0);
check('POS: checkout returns a receipt (201)', $status === 201 && $posOrder > 0, "HTTP $status");
check('POS: order Paid, one completed cash payment, one paid POS invoice, stock reduced via pos_sale ledger row',
    q('select status from orders where id = ?', [$posOrder]) === 'Paid'
    && (int) q("select count(*) from payments where order_id = ? and status = 'completed'", [$posOrder]) === 1
    && q('select status from invoices where order_id = ?', [$posOrder]) === 'paid'
    && (int) q('select stock_quantity from products where id = ?', [$posProduct]) === $posStock0 - 2
    && (int) q("select count(*) from stock_movements where type = 'pos_sale' and reference_id = ? and quantity_change = -2", [$posOrder]) === 1);
[$status, $again] = http('POST', '/pos/checkout', [
    'items' => [['product_id' => $posProduct, 'quantity' => 2]], 'payment_method' => 'cash', 'fulfillment' => 'handover',
    'amount_received' => number_format(2 * $posPrice / 100 + 5000, 2, '.', ''), 'idempotency_key' => 'smoke-pos-1', 'walk_in_name' => 'Pembeli Smoke',
], $admin);
check('POS: replay of the same checkout is idempotent (200, no second deduction)', $status === 200 && (int) q('select stock_quantity from products where id = ?', [$posProduct]) === $posStock0 - 2, "HTTP $status");
$itemId = (int) q('select id from order_items where order_id = ? order by id limit 1', [$posOrder]);
[$status] = http('POST', "/pos/transactions/$posOrder/refund", ['reason' => 'Smoke test refund', 'reference' => 'SMOKE-REFUND', 'idempotency_key' => 'smoke-refund-1', 'items' => [['order_item_id' => $itemId, 'quantity_restocked' => 2]]], $admin);
check('POS: full refund with restock records one refund and one pos_refund ledger row, stock restored, original order unchanged',
    $status === 201 && (int) q('select count(*) from pos_refunds where order_id = ?', [$posOrder]) === 1
    && (int) q('select stock_quantity from products where id = ?', [$posProduct]) === $posStock0
    && (int) q("select count(*) from stock_movements where type = 'pos_refund' and quantity_change = 2 and reference_id = (select id from pos_refunds where order_id = ?)", [$posOrder]) === 1
    && q('select status from orders where id = ?', [$posOrder]) === 'Paid', "HTTP $status");
[$status] = http('POST', "/pos/transactions/$posOrder/refund", ['reason' => 'Smoke second refund', 'reference' => 'SMOKE-2', 'idempotency_key' => 'smoke-refund-2'], $admin);
check('POS: a second refund of the same transaction is refused (409)', $status === 409, "HTTP $status");

// --- ledger, sequences and audit after the writes
check('new rows received ids beyond the restored maxima (sequences continue)', (int) q('select min(id) from orders where id > ?', [$maxOrderId]) === $maxOrderId + 1 && (int) q('select min(id) from stock_movements where id > ?', [$maxMovementId]) === $maxMovementId + 1);
check('stock ledger still reconciles with balances for the touched products',
    (int) q('select count(*) from products p where p.id in (?, ?) and p.stock_quantity <> coalesce((select sum(quantity_change) from stock_movements m where m.product_id = p.id), 0)', [$productId, $posProduct]) === 0);
$auditActions = q("select count(distinct action) from audit_logs where id > ? and action in ('payment.recorded','payment.reversed','order.approved','order.cancelled','pos.checkout','pos.refund','auth.login')", [$auditMaxStart]);
check('the writes produced audit rows through the normal path', (int) q('select count(*) from audit_logs') > $auditStart && (int) $auditActions >= 6, "distinct audited actions=$auditActions");

echo "\nsmoke result: $passes passed, $fails failed\n";
exit($fails === 0 ? 0 : 1);
