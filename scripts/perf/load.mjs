#!/usr/bin/env node
// Standalone load generator for the ISOLATED perf stack (scripts/perf/perf-stack.sh). Node >= 18, built-in modules only.
//
//   node scripts/perf/load.mjs --env <stack.env> --out <results dir> --mode tokens|baseline|load|pageload|probe
//        [--label x] [--scale 1] [--duration 240] [--warmup 20] [--sample] [--page outlet-dashboard] [--pages N]
//
// It talks to the real HTTP endpoints through nginx with real JWTs (obtained through POST /auth/login, then cached in
// <out>/../tokens.json so repeated runs do not re-login) for the seeded users. It never reads or writes anything except the perf
// stack (HTTP on 127.0.0.1:<PERF_NGINX_PORT>, `docker exec ddpperf-db psql` for pool queries and database-side sampling).
//
// WORKLOAD MODEL (proposed, parameterised; see docs/performance/PERFORMANCE_VERIFICATION.md). Per virtual user (VU), base scale 1:
//   8 cashiers  : barcode lookup ~1/10 s, one cash checkout ~1/45 s
//   15 outlets  : catalogue browse ~1/15 s, own order list ~1/30 s, credit ~1/60 s, create order ~1/60 s, pay (transfer, only possible once the order is Delivered) ~1/45 s
//   4 admins    : approve ~1/20 s, assign delivery ~1/30 s, verify payments ~1/20 s, inventory/product/ledger query ~1/20 s,
//                 order list ~1/30 s, dashboard ~1/45 s
//   3 drivers   : delivery list ~1/15 s, status update (start, then deliver) ~1/10 s
//   2 finance   : payment list ~1/40 s (finance cannot verify: RBAC 403), invoice list ~1/20 s, invoice detail ~1/25 s, finance metrics ~1/60 s
//   1 report user: one heavy report/analytics call ~1/20 s (rotating over REPORTS)
//   every VU    : GET /auth/me ~1/90 s
// Scale 2 doubles the number of VUs of every role (stress). Streams are OPEN-LOOP: the next request is scheduled from a jittered
// timer, not from the completion of the previous one, so slow responses do not reduce the offered load (no coordinated omission).
// Orders flow through the real pipeline: created by an outlet, approved by an admin, assigned to a driver, delivered; payments
// are created by the outlet and verified by finance/admin (maker-checker holds because creator != verifier).
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { performance } from 'node:perf_hooks';

// ------------------------------------------------------------------------------------------------ args / env
const argv = process.argv.slice(2);
const A = {};
for (let i = 0; i < argv.length; i++) {
  if (argv[i].startsWith('--')) {
    const k = argv[i].slice(2);
    A[k] = argv[i + 1] === undefined || argv[i + 1].startsWith('--') ? true : argv[++i];
  }
}
const MODE = A.mode ?? 'load';
const SCALE = Number(A.scale ?? 1);
const DURATION = Number(A.duration ?? 240) * 1000;
const WARMUP = Number(A.warmup ?? 20) * 1000;
const LABEL = A.label ?? `${MODE}-x${SCALE}`;
const OUT = A.out;
if (!A.env || !OUT) { console.error('--env and --out are required'); process.exit(2); }
fs.mkdirSync(OUT, { recursive: true });
const env = Object.fromEntries(fs.readFileSync(A.env, 'utf8').split(/\r?\n/).filter((l) => /^[A-Z_]+=/.test(l)).map((l) => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const BASE_HOST = '127.0.0.1';
const BASE_PORT = Number(env.PERF_NGINX_PORT);
const DB_NAME = env.PERF_DB_NAME;
const TOKENS_FILE = path.join(path.dirname(path.resolve(OUT)), 'tokens.json');
const RUN = Date.now().toString(36);
const PASSWORD = 'password123'; // public synthetic fixture password (DatabaseSeeder); protects nothing
const agent = new http.Agent({ keepAlive: true, maxSockets: 512 });

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const rnd = (a, b) => a + Math.floor(Math.random() * (b - a + 1));
const pick = (arr) => arr[Math.floor(Math.random() * arr.length)];
const jitter = (mean) => mean * (0.7 + 0.6 * Math.random());
let seq = 0;
const key = (p) => `perf-${RUN}-${p}-${++seq}`;

// ------------------------------------------------------------------------------------------------ persistent psql session
class Psql {
  constructor() {
    this.p = spawn('docker', ['exec', '-i', '-e', `PGPASSWORD=${env.PERF_DB_PASSWORD}`, 'ddpperf-db', 'psql', '-q', '-At', '-F', '|', '-U', 'ddp_user', '-d', DB_NAME, '-v', 'ON_ERROR_STOP=0'], { stdio: ['pipe', 'pipe', 'pipe'] });
    this.buf = '';
    this.waiting = null;
    this.chain = Promise.resolve();
    this.p.stdout.on('data', (d) => { this.buf += d.toString(); this.flush(); });
    this.p.stderr.on('data', (d) => { this.err = (this.err ?? '') + d.toString(); });
  }
  flush() {
    const i = this.buf.indexOf('@@END@@');
    if (i >= 0 && this.waiting) {
      const out = this.buf.slice(0, i);
      this.buf = this.buf.slice(i + 8);
      const w = this.waiting; this.waiting = null;
      w(out.split('\n').filter((l) => l.length));
    }
  }
  query(sql) {
    this.chain = this.chain.then(() => new Promise((resolve) => {
      this.waiting = resolve;
      this.p.stdin.write(`${sql.replace(/\n/g, ' ')};\n\\echo @@END@@\n`);
    }));
    return this.chain;
  }
  close() { try { this.p.stdin.end(); } catch { /* ignore */ } }
}

// ------------------------------------------------------------------------------------------------ http + recording
const records = []; // {t, op, user, role, status, ms}
let T0 = performance.now();
function call(method, p, { token, body, op, user, role, json = false, timeout = 30000 } = {}) {
  return new Promise((resolve) => {
    const start = performance.now();
    const payload = body === undefined ? undefined : JSON.stringify(body);
    const headers = { Accept: 'application/json' };
    if (payload !== undefined) { headers['Content-Type'] = 'application/json'; headers['Content-Length'] = Buffer.byteLength(payload); }
    if (token) headers.Authorization = `Bearer ${token}`;
    let done = false;
    const finish = (status, data, err) => {
      if (done) return; done = true;
      const ms = performance.now() - start;
      if (op) records.push({ t: Math.round(start - T0), op, user, role, status: status ?? 0, ms: Math.round(ms * 10) / 10, err });
      let parsed = null;
      if (json && data) { try { parsed = JSON.parse(data); } catch { /* ignore */ } }
      resolve({ status: status ?? 0, ms, json: parsed });
    };
    const req = http.request({ host: BASE_HOST, port: BASE_PORT, method, path: p, headers, agent }, (res) => {
      const chunks = [];
      res.on('data', (c) => chunks.push(c));
      res.on('end', () => finish(res.statusCode, json ? Buffer.concat(chunks).toString() : null));
      res.on('error', (e) => finish(0, null, e.code ?? 'res_error'));
    });
    req.setTimeout(timeout, () => { req.destroy(new Error('timeout')); finish(0, null, 'timeout'); });
    req.on('error', (e) => finish(0, null, e.code ?? e.message));
    if (payload !== undefined) req.write(payload);
    req.end();
  });
}
const raw = (method, p, o = {}) => call(method, p, { ...o, json: true });

// ------------------------------------------------------------------------------------------------ users and tokens
const COUNTS = { cashier: 8, outlet: 15, admin: 4, driver: 3, finance: 2, owner: 1 }; // 'owner' = report/analytics user (admin role)
function emailFor(role, i) {
  if (role === 'cashier') return `perf.cashier${String(i).padStart(2, '0')}@ddp.test`;
  if (role === 'admin') return `perf.admin${String(i).padStart(2, '0')}@ddp.test`;
  if (role === 'finance') return `perf.finance${String(i).padStart(2, '0')}@ddp.test`;
  if (role === 'driver') return `perf.driver${String(i).padStart(2, '0')}@ddp.test`;
  if (role === 'outlet') return null; // chosen from the database (credit-safe outlets)
  return `perf.report${String(i).padStart(2, '0')}@ddp.test`; // admin-role account (the platform owner cannot call the outlet/admin AI endpoints)
}
let tokens = fs.existsSync(TOKENS_FILE) ? JSON.parse(fs.readFileSync(TOKENS_FILE, 'utf8')) : {};
async function ensureToken(email, role) {
  if (tokens[email]) return tokens[email];
  const r = await raw('POST', '/api/auth/login', { body: { email, password: PASSWORD }, op: 'login_setup', user: email, role });
  if (r.status !== 200) throw new Error(`login failed for ${role} (${r.status})`);
  tokens[email] = r.json.data.token;
  fs.writeFileSync(TOKENS_FILE, JSON.stringify(tokens));
  await sleep(2300); // real login limiter: 30 per minute per IP
  return tokens[email];
}

// ------------------------------------------------------------------------------------------------ percentile helpers
const pct = (sorted, p) => (sorted.length ? sorted[Math.min(sorted.length - 1, Math.ceil((p / 100) * sorted.length) - 1)] : null);
const r1 = (x) => (x === null ? null : Math.round(x * 10) / 10);
function summarise(recs, windowMs) {
  const byOp = {};
  for (const r of recs) (byOp[r.op] ??= []).push(r);
  const mk = (list) => {
    const ok = list.filter((r) => r.status >= 200 && r.status < 300);
    const lat = ok.map((r) => r.ms).sort((a, b) => a - b);
    const n429 = list.filter((r) => r.status === 429).length;
    const n5xx = list.filter((r) => r.status >= 500).length;
    const nNet = list.filter((r) => r.status === 0).length;
    const n4xx = list.filter((r) => r.status >= 400 && r.status < 500 && r.status !== 429).length;
    return {
      count: list.length, ok: ok.length, rps: r1(list.length / (windowMs / 1000)), n429, n4xx, n5xx, netErr: nNet,
      errorRate: list.length ? r1(((n5xx + nNet + n4xx) / list.length) * 100) : 0,
      p50: r1(pct(lat, 50)), p95: r1(pct(lat, 95)), p99: r1(pct(lat, 99)), max: r1(lat.length ? lat[lat.length - 1] : null), mean: r1(lat.length ? lat.reduce((a, b) => a + b, 0) / lat.length : null),
      statuses: list.reduce((m, r) => { m[r.status] = (m[r.status] ?? 0) + 1; return m; }, {}),
    };
  };
  const ops = {};
  for (const [op, list] of Object.entries(byOp)) ops[op] = mk(list);
  return { overall: mk(recs), ops };
}
// max requests by one user in any sliding 60 s window, per category regex
function perUserRates(recs, categories) {
  const out = {};
  for (const [cat, re] of Object.entries(categories)) {
    const by = {};
    for (const r of recs) if (re.test(r.op)) (by[r.user] ??= []).push(r.t);
    let maxOne = 0; let sum = 0; const per = [];
    for (const [u, ts] of Object.entries(by)) {
      ts.sort((a, b) => a - b);
      let lo = 0; let m = 0;
      for (let hi = 0; hi < ts.length; hi++) { while (ts[hi] - ts[lo] >= 60000) lo++; m = Math.max(m, hi - lo + 1); }
      per.push(m); maxOne = Math.max(maxOne, m); sum += ts.length;
    }
    per.sort((a, b) => a - b);
    out[cat] = { users: per.length, requests: sum, meanPerUserPerMin: per.length ? r1(sum / per.length / (DURATION / 60000)) : 0, p50MaxIn60s: pct(per, 50), p95MaxIn60s: pct(per, 95), maxIn60s: maxOne };
  }
  return out;
}
const CATEGORIES = {
  all_requests: /./,
  lookup: /^lookup$/,
  pos_checkout: /^checkout$/,
  payment_verify: /^payment_verify$/,
  report: /^(dashboard|finance_metrics|report_)/,
};

// ------------------------------------------------------------------------------------------------ database / system sampling
let sampler = null;
async function startSampler(light) {
  const s = { stop: false, rows: [], stats: [], fpm: [] };
  const sq = new Psql();
  const loopDb = (async () => {
    while (!s.stop && !light) {
      const t = Math.round(performance.now() - T0);
      const rows = await sq.query(`select coalesce(json_agg(x),'[]'::json)::jsonb::text from (select coalesce(wait_event_type,'-') wt, coalesce(wait_event,'-') we, state, count(*) n from pg_stat_activity where datname='${DB_NAME}' and pid<>pg_backend_pid() group by 1,2,3) x`);
      const locks = await sq.query(`select count(*) from pg_locks where not granted`);
      const dbstat = await sq.query(`select deadlocks||'|'||xact_commit||'|'||xact_rollback||'|'||numbackends||'|'||temp_files||'|'||blks_read||'|'||blks_hit from pg_stat_database where datname='${DB_NAME}'`);
      s.rows.push({ t, act: JSON.parse(rows[0] ?? '[]'), ungranted: Number(locks[0] ?? 0), db: dbstat[0] });
      await sleep(1000);
    }
  })();
  const loopFpm = (async () => {
    while (!s.stop) {
      const t = Math.round(performance.now() - T0);
      const r = await raw('GET', '/fpm-status?json', {});
      if (r.json) s.fpm.push({ t, active: r.json['active processes'], idle: r.json['idle processes'], total: r.json['total processes'], listenQueue: r.json['listen queue'], maxListenQueue: r.json['max listen queue'], maxActive: r.json['max active processes'], maxChildrenReached: r.json['max children reached'], accepted: r.json['accepted conn'], slow: r.json['slow requests'] });
      await sleep(1000);
    }
  })();
  const loopStats = (async () => {
    while (!s.stop && !light) {
      const t = Math.round(performance.now() - T0);
      const out = await new Promise((res) => {
        const p = spawn('docker', ['stats', '--no-stream', '--format', '{{json .}}', 'ddpperf-api', 'ddpperf-db', 'ddpperf-nginx', 'ddpperf-redis']);
        let b = ''; p.stdout.on('data', (d) => { b += d; }); p.on('close', () => res(b)); p.on('error', () => res(''));
      });
      const row = { t };
      for (const line of out.split('\n').filter(Boolean)) {
        try { const j = JSON.parse(line); row[j.Name] = { cpu: parseFloat(j.CPUPerc), mem: j.MemUsage.split('/')[0].trim(), memPerc: parseFloat(j.MemPerc), pids: Number(j.PIDs) }; } catch { /* ignore */ }
      }
      s.stats.push(row);
      await sleep(1500);
    }
  })();
  s.done = Promise.all([loopDb, loopFpm, loopStats]).then(() => sq.close());
  return s;
}
function memMb(str) { const m = /([\d.]+)\s*(KiB|MiB|GiB)/.exec(str ?? ''); if (!m) return null; return Number(m[1]) * ({ KiB: 1 / 1024, MiB: 1, GiB: 1024 }[m[2]]); }
function summariseSampler(s, fromMs, toMs) {
  const rows = s.rows.filter((r) => r.t >= fromMs && r.t <= toMs);
  const waits = {};
  let maxActive = 0; let maxConn = 0; let lockWaitSamples = 0; let maxUngranted = 0;
  for (const r of rows) {
    let act = 0; let conn = 0;
    for (const a of r.act) { conn += a.n; if (a.state === 'active') act += a.n; if (a.state === 'active' && a.wt !== '-' && a.wt !== 'Client') { const k = `${a.wt}:${a.we}`; waits[k] = (waits[k] ?? 0) + a.n; } }
    maxActive = Math.max(maxActive, act); maxConn = Math.max(maxConn, conn);
    if (r.act.some((a) => a.wt === 'Lock')) lockWaitSamples++;
    maxUngranted = Math.max(maxUngranted, r.ungranted);
  }
  const first = rows[0]?.db?.split('|').map(Number) ?? []; const last = rows[rows.length - 1]?.db?.split('|').map(Number) ?? [];
  const fpm = s.fpm.filter((r) => r.t >= fromMs && r.t <= toMs);
  const stats = s.stats.filter((r) => r.t >= fromMs && r.t <= toMs);
  const cont = {};
  for (const name of ['ddpperf-api', 'ddpperf-db', 'ddpperf-nginx', 'ddpperf-redis']) {
    const cpu = stats.map((r) => r[name]?.cpu).filter((x) => x !== undefined).sort((a, b) => a - b);
    const mem = stats.map((r) => memMb(r[name]?.mem)).filter((x) => x !== null);
    cont[name] = { cpuMean: r1(cpu.length ? cpu.reduce((a, b) => a + b, 0) / cpu.length : null), cpuP95: r1(pct(cpu, 95)), cpuMax: r1(cpu[cpu.length - 1] ?? null), memMaxMb: r1(mem.length ? Math.max(...mem) : null), samples: cpu.length };
  }
  return {
    samples: rows.length, pgSessionsMax: maxConn, pgActiveMax: maxActive, lockWaitSamples, maxUngrantedLocks: maxUngranted, waitEventSamples: waits,
    deadlocksDelta: last.length ? last[0] - first[0] : null, xactCommitDelta: last.length ? last[1] - first[1] : null, xactRollbackDelta: last.length ? last[2] - first[2] : null,
    tempFilesDelta: last.length ? last[4] - first[4] : null, blksReadDelta: last.length ? last[5] - first[5] : null, blksHitDelta: last.length ? last[6] - first[6] : null,
    fpm: { samples: fpm.length, activeMax: Math.max(0, ...fpm.map((r) => r.active)), activeMean: r1(fpm.length ? fpm.reduce((a, r) => a + r.active, 0) / fpm.length : 0), totalProcessesMax: Math.max(0, ...fpm.map((r) => r.total)), listenQueueMax: Math.max(0, ...fpm.map((r) => r.listenQueue)), samplesWithQueue: fpm.filter((r) => r.listenQueue > 0).length, maxChildrenReachedLast: fpm.length ? fpm[fpm.length - 1].maxChildrenReached : null, slowRequestsLast: fpm.length ? fpm[fpm.length - 1].slow : null },
    containers: cont,
  };
}

// ------------------------------------------------------------------------------------------------ pools
let psql;
async function loadPools() {
  const P = {};
  const prod = await psql.query(`select id, barcode, price, stock_quantity from products where barcode like '89900%' and is_active and stock_quantity >= 300 and price < 100000 order by id`);
  P.products = prod.map((l) => { const [id, barcode, price, stock] = l.split('|'); return { id: Number(id), barcode, price: Number(price), stock: Number(stock) }; });
  P.newOrders = (await psql.query(`select id from orders where status='New' and source='b2b' order by id limit 600`)).map(Number);
  P.pendingPayments = (await psql.query(`select id from payments where status='pending_verification' order by id limit 400`)).map(Number);
  P.invoices = (await psql.query(`select id from invoices order by id desc limit 800`)).map(Number);
  P.outletEmails = (await psql.query(`select u.email from users u where u.email like 'drill.outlet%@ddp.test' and (substring(u.email from 13 for 3)::int % 3) <> 2 order by u.email limit 80`));
  P.searchTerms = ['Produk', 'Sintetis 00', 'Sintetis 01', 'Sintetis 02', '0042', '0123'];
  P.driverIds = {};
  for (const l of await psql.query(`select id, email from users where email like 'perf.driver%@ddp.test' order by email`)) { const [id, email] = l.split('|'); P.driverIds[email] = Number(id); }
  return P;
}

// ------------------------------------------------------------------------------------------------ operations
const REPORTS = (A.reports ?? 'insight,invoice_pdf,ai_segmentation,ai_recommendations,sales_performance,geographic,suppliers,stock_planning').split(',');
const REPORT_PATH = {
  insight: () => '/api/analytics/insight',
  geographic: () => '/api/admin/analytics/geographic',
  suppliers: () => '/api/admin/analytics/suppliers',
  stock_planning: () => '/api/admin/analytics/stock-planning',
  sales_performance: () => '/api/admin/sales/performance',
  invoice_pdf: (P) => `/api/invoices/${pick(P.invoices)}/pdf`,
  ai_segmentation: () => '/api/ai/segmentation',
  ai_recommendations: () => '/api/ai/recommendations',
};
function makeOps(P) {
  const o = {};
  o.auth_me = (u) => call('GET', '/api/auth/me', { token: u.token, op: 'auth_me', user: u.email, role: u.role });
  o.lookup = (u) => call('GET', `/api/pos/lookup?code=${pick(P.products).barcode}`, { token: u.token, op: 'lookup', user: u.email, role: u.role });
  o.checkout = (u) => {
    const n = rnd(1, 3); const used = new Set(); const items = []; let total = 0;
    while (items.length < n) { const p = pick(P.products); if (used.has(p.id)) continue; used.add(p.id); const q = rnd(1, 3); items.push({ product_id: p.id, quantity: q }); total += p.price * q; }
    return call('POST', '/api/pos/checkout', { token: u.token, op: 'checkout', user: u.email, role: u.role, body: { items, payment_method: 'cash', fulfillment: 'handover', amount_received: (Math.ceil(total / 1000) * 1000 + 5000).toFixed(2), idempotency_key: key('pos'), walk_in_name: 'Pembeli Perf' } });
  };
  o.outlet_products = (u) => call('GET', `/api/marketplace/products?per_page=20${Math.random() < 0.5 ? `&search=${encodeURIComponent(pick(P.searchTerms))}` : ''}`, { token: u.token, op: 'outlet_products', user: u.email, role: u.role });
  o.outlet_orders = (u) => call('GET', '/api/orders?limit=20', { token: u.token, op: 'outlet_orders', user: u.email, role: u.role });
  o.credit = (u) => call('GET', '/api/credit-limit', { token: u.token, op: 'credit', user: u.email, role: u.role });
  o.order_create = async (u) => {
    const n = rnd(1, 3); const used = new Set(); const items = [];
    while (items.length < n) { const p = pick(P.products); if (used.has(p.id)) continue; used.add(p.id); items.push({ product_id: p.id, quantity: rnd(1, 5) }); }
    const r = await raw('POST', '/api/orders', { token: u.token, op: 'order_create', user: u.email, role: u.role, body: { items, idempotency_key: key('ord') } });
    return r.status === 201 || r.status === 200 ? { ok: true, id: r.json?.data?.id, total: r.json?.data?.total_amount } : { ok: false };
  };
  o.approve = (u, id) => call('PUT', `/api/orders/${id}/approve`, { token: u.token, op: 'approve', user: u.email, role: u.role });
  o.assign = (u, id, driverId) => raw('POST', '/api/deliveries', { token: u.token, op: 'delivery_assign', user: u.email, role: u.role, body: { order_id: id, driver_id: driverId, notes: 'perf' } });
  o.delivery_status = (u, id, st) => call('PATCH', `/api/deliveries/${id}/status`, { token: u.token, op: st === 'in_progress' ? 'delivery_start' : 'delivery_done', user: u.email, role: u.role, body: st === 'in_progress' ? { status: 'in_progress' } : { status: 'delivered', recipient_name: 'Penerima Perf', proof_of_delivery_url: 'https://example.invalid/pod/perf.jpg' } });
  o.delivery_list = (u) => call('GET', '/api/deliveries', { token: u.token, op: 'delivery_list', user: u.email, role: u.role });
  o.payment_create = (u, orderId, amount) => raw('POST', '/api/payments', { token: u.token, op: 'payment_create', user: u.email, role: u.role, body: { order_id: orderId, amount: Number(amount).toFixed(2), payment_method: 'bank_transfer', idempotency_key: key('pay') } });
  o.payment_verify = (u, id) => call('POST', `/api/payments/${id}/verify`, { token: u.token, op: 'payment_verify', user: u.email, role: u.role, body: { verification_reference: key('trf') } });
  o.invoice_list = (u) => call('GET', `/api/invoices?limit=20&page=${rnd(1, 5)}`, { token: u.token, op: 'invoice_list', user: u.email, role: u.role });
  o.invoice_detail = (u) => call('GET', `/api/invoices/${pick(P.invoices)}`, { token: u.token, op: 'invoice_detail', user: u.email, role: u.role });
  o.inventory = (u) => call('GET', `/api/admin/inventory?limit=20&search=${encodeURIComponent(pick(P.searchTerms))}`, { token: u.token, op: 'inventory', user: u.email, role: u.role });
  o.product_search = (u) => call('GET', `/api/admin/products?per_page=20&search=${encodeURIComponent(pick(P.searchTerms))}`, { token: u.token, op: 'product_search', user: u.email, role: u.role });
  o.stock_movements = (u) => call('GET', `/api/admin/stock-movements?limit=20&product_id=${pick(P.products).id}`, { token: u.token, op: 'stock_movements', user: u.email, role: u.role });
  o.orders_admin = (u) => call('GET', '/api/admin/orders?limit=20', { token: u.token, op: 'orders_admin', user: u.email, role: u.role });
  o.dashboard = (u) => call('GET', '/api/analytics/dashboard', { token: u.token, op: 'dashboard', user: u.email, role: u.role });
  o.payments_list = (u) => call('GET', `/api/payments?limit=20&page=${rnd(1, 5)}`, { token: u.token, op: 'payments_list', user: u.email, role: u.role });
  o.finance_metrics = (u) => call('GET', '/api/finance/metrics', { token: u.token, op: 'finance_metrics', user: u.email, role: u.role });
  o.report = (u, name) => call('GET', REPORT_PATH[name](P), { token: u.token, op: `report_${name}`, user: u.email, role: u.role });
  return o;
}

// ------------------------------------------------------------------------------------------------ build users
async function buildUsers(P) {
  const users = [];
  for (const role of ['cashier', 'outlet', 'admin', 'driver', 'finance', 'owner']) {
    const n = Math.max(1, Math.round(COUNTS[role] * SCALE));
    for (let i = 1; i <= n; i++) {
      const email = role === 'outlet' ? P.outletEmails[i - 1] : emailFor(role, i);
      if (!email) throw new Error(`not enough ${role} accounts for scale ${SCALE}`);
      users.push({ role, email, i });
    }
  }
  for (const u of users) u.token = await ensureToken(u.email, u.role);
  return users;
}

// ------------------------------------------------------------------------------------------------ load mode
async function runLoad() {
  psql = new Psql();
  const P = await loadPools();
  const users = await buildUsers(P);
  const ops = makeOps(P);
  const by = (role) => users.filter((u) => u.role === role);
  const Q = { newOrders: [], assign: [], verify: [], drivers: Object.fromEntries(by('driver').map((d) => [d.email, []])) };
  const preNew = [...P.newOrders]; const prePay = [...P.pendingPayments];
  by('outlet').forEach((u) => { u.delivered = []; });
  const driverUsers = by('driver');
  const driverIdOf = (d) => P.driverIds[d.email];
  let running = true;
  const inflight = new Set();
  const track = (pr) => { inflight.add(pr); pr.finally(() => inflight.delete(pr)); };
  const stream = (mean, fn, first) => { (async () => { await sleep(first ?? Math.random() * mean); while (running) { track(Promise.resolve().then(fn).catch(() => {})); await sleep(jitter(mean)); } })(); };

  await psql.query(`select pg_stat_statements_reset()`);
  const preDb = (await psql.query(`select deadlocks||'|'||xact_commit||'|'||xact_rollback from pg_stat_database where datname='${DB_NAME}'`))[0];
  const optBefore = await raw('GET', '/opcache-status', {});
  const fpmBefore = await raw('GET', '/fpm-status?json', {});
  T0 = performance.now();
  if (A.sample || A['sample-light']) sampler = await startSampler(!!A['sample-light'] && !A.sample);

  for (const u of by('cashier')) {
    stream(10000, () => ops.lookup(u));
    stream(45000, () => ops.checkout(u));
    stream(90000, () => ops.auth_me(u));
  }
  for (const u of by('outlet')) {
    stream(15000, () => ops.outlet_products(u));
    stream(30000, () => ops.outlet_orders(u));
    stream(60000, () => ops.credit(u));
    stream(60000, async () => { const r = await ops.order_create(u); if (r.ok && r.id) Q.newOrders.push({ id: r.id, outlet: u, total: r.total }); });
    stream(45000, async () => {
      const it = u.delivered.shift(); if (!it) return;
      const total = it.total ?? 1000;
      const r = await ops.payment_create(u, it.id, total);
      const pid = r.json?.data?.id; if (pid) Q.verify.push(pid);
    });
    stream(90000, () => ops.auth_me(u));
  }
  for (const u of by('admin')) {
    stream(20000, async () => {
      const it = Q.newOrders.shift();
      const id = it ? it.id : preNew.shift(); if (!id) return;
      const r = await ops.approve(u, id);
      if (r.status === 200 && it) Q.assign.push(it);
    });
    stream(30000, async () => {
      const it = Q.assign.shift(); if (!it) return;
      const d = pick(driverUsers);
      const r = await ops.assign(u, it.id, driverIdOf(d));
      const did = r.json?.data?.id; if (did) Q.drivers[d.email].push({ id: did, next: 'in_progress', order: it });
    });
    stream(20000, async () => { const id = Q.verify.shift() ?? prePay.shift(); if (id) await ops.payment_verify(u, id); });
    stream(20000, () => pick([ops.inventory, ops.product_search, ops.stock_movements])(u));
    stream(30000, () => ops.orders_admin(u));
    stream(45000, () => ops.dashboard(u));
    stream(90000, () => ops.auth_me(u));
  }
  for (const u of by('driver')) {
    stream(15000, () => ops.delivery_list(u));
    stream(10000, async () => { const t = Q.drivers[u.email].shift(); if (!t) return; const r = await ops.delivery_status(u, t.id, t.next); if (r.status === 200 && t.next === 'in_progress') Q.drivers[u.email].push({ ...t, next: 'delivered' }); else if (r.status === 200) t.order.outlet.delivered.push(t.order); });
    stream(90000, () => ops.auth_me(u));
  }
  for (const u of by('finance')) {
    stream(40000, () => ops.payments_list(u));
    stream(20000, () => ops.invoice_list(u));
    stream(25000, () => ops.invoice_detail(u));
    stream(60000, () => ops.finance_metrics(u));
    stream(90000, () => ops.auth_me(u));
  }
  let ri = 0;
  for (const u of by('owner')) stream(20000, () => ops.report(u, REPORTS[ri++ % REPORTS.length]));

  const total = WARMUP + DURATION;
  const tick = setInterval(() => { process.stderr.write(`\r[${LABEL}] ${Math.round((performance.now() - T0) / 1000)}s / ${total / 1000}s requests=${records.length}   `); }, 5000);
  await sleep(total);
  running = false;
  clearInterval(tick);
  await Promise.race([Promise.all([...inflight]), sleep(35000)]);
  const endMs = Math.round(performance.now() - T0);
  if (sampler) { sampler.stop = true; await sampler.done; }
  const postDb = (await psql.query(`select deadlocks||'|'||xact_commit||'|'||xact_rollback from pg_stat_database where datname='${DB_NAME}'`))[0];
  const extra = await dbReport(psql);
  const optAfter = await raw('GET', '/opcache-status', {});
  const fpmAfter = await raw('GET', '/fpm-status?json', {});
  psql.close();
  return finish({ users, P, Q: { leftover: { newOrders: Q.newOrders.length, assign: Q.assign.length, verify: Q.verify.length, driverTasks: Object.values(Q.drivers).reduce((a, l) => a + l.length, 0), preNewUsed: P.newOrders.length - preNew.length, prePayUsed: P.pendingPayments.length - prePay.length } }, endMs, preDb, postDb, extra, optBefore: optBefore.json, optAfter: optAfter.json, fpmBefore: fpmBefore.json, fpmAfter: fpmAfter.json });
}

async function dbReport(ps) {
  const out = {};
  out.maxConnections = Number((await ps.query('show max_connections'))[0]);
  out.sharedBuffers = (await ps.query('show shared_buffers'))[0];
  const cols = 'queryid, calls, round(total_exec_time::numeric,1) total_ms, round(mean_exec_time::numeric,3) mean_ms, round(max_exec_time::numeric,1) max_ms, rows, shared_blks_hit, shared_blks_read, left(regexp_replace(query, \'\\s+\', \' \', \'g\'), 260) q';
  const parse = (l) => { const [queryid, calls, total_ms, mean_ms, max_ms, rows, hit, read, ...q] = l.split('|'); return { queryid, calls: Number(calls), total_ms: Number(total_ms), mean_ms: Number(mean_ms), max_ms: Number(max_ms), rows: Number(rows), blks_hit: Number(hit), blks_read: Number(read), query: q.join('|') }; };
  out.topByTotal = (await ps.query(`select ${cols} from pg_stat_statements where dbid=(select oid from pg_database where datname='${DB_NAME}') and query not ilike '%pg_stat_%' order by total_exec_time desc limit 15`)).map(parse);
  out.topByMean = (await ps.query(`select ${cols} from pg_stat_statements where dbid=(select oid from pg_database where datname='${DB_NAME}') and calls >= 10 and query not ilike '%pg_stat_%' order by mean_exec_time desc limit 15`)).map(parse);
  const tot = (await ps.query(`select sum(calls), round(sum(total_exec_time)::numeric,0) from pg_stat_statements where dbid=(select oid from pg_database where datname='${DB_NAME}') and query not ilike '%pg_stat_%'`))[0].split('|');
  out.totalStatements = Number(tot[0]); out.totalExecMs = Number(tot[1]);
  return out;
}

function finish(ctx) {
  const win = records.filter((r) => r.t >= WARMUP && r.t < WARMUP + DURATION && r.op !== 'login_setup');
  const sum = summarise(win, DURATION);
  const result = {
    label: LABEL, mode: MODE, scale: SCALE, runId: RUN, startedAt: new Date().toISOString(), durationS: DURATION / 1000, warmupS: WARMUP / 1000,
    note: 'LOCAL PRODUCTION-LIKE (Docker Desktop VM, generator and server on one machine). NOT PRODUCTION.',
    vus: ctx.users ? ctx.users.reduce((m, u) => { m[u.role] = (m[u.role] ?? 0) + 1; return m; }, {}) : undefined,
    ...sum,
    perUser: perUserRates(win, CATEGORIES),
    pipeline: ctx.Q?.leftover,
    db: ctx.extra && { ...ctx.extra, deadlocksBefore_After: [ctx.preDb, ctx.postDb] },
    sampler: sampler ? summariseSampler(sampler, WARMUP, WARMUP + DURATION) : undefined,
    opcache: { before: ctx.optBefore, after: ctx.optAfter },
    fpm: { before: ctx.fpmBefore, after: ctx.fpmAfter },
  };
  fs.writeFileSync(path.join(OUT, `${LABEL}.json`), JSON.stringify(result, null, 1));
  fs.writeFileSync(path.join(OUT, `${LABEL}.samples.jsonl`), win.map((r) => JSON.stringify(r)).join('\n'));
  if (sampler) fs.writeFileSync(path.join(OUT, `${LABEL}.sampler.json`), JSON.stringify({ rows: sampler.rows, fpm: sampler.fpm, stats: sampler.stats }));
  printSummary(result);
  return result;
}

function printSummary(r) {
  console.log(`\n== ${r.label} (${r.mode}, scale ${r.scale}, ${r.durationS}s window) overall: n=${r.overall.count} rps=${r.overall.rps} p50=${r.overall.p50} p95=${r.overall.p95} p99=${r.overall.p99} 429=${r.overall.n429} 4xx=${r.overall.n4xx} 5xx=${r.overall.n5xx} net=${r.overall.netErr}`);
  const rows = Object.entries(r.ops).sort((a, b) => a[0].localeCompare(b[0]));
  for (const [op, s] of rows) console.log(`${op.padEnd(22)} n=${String(s.count).padStart(5)} rps=${String(s.rps).padStart(6)} p50=${String(s.p50).padStart(7)} p95=${String(s.p95).padStart(7)} p99=${String(s.p99).padStart(7)} max=${String(s.max).padStart(7)} 429=${s.n429} 4xx=${s.n4xx} 5xx=${s.n5xx} net=${s.netErr}`);
}

// ------------------------------------------------------------------------------------------------ baseline mode (single client)
async function runBaseline() {
  psql = new Psql();
  const P = await loadPools();
  const ops = makeOps(P);
  const U = {};
  const need = [['cashier', 'perf.cashier01@ddp.test'], ['admin', 'perf.admin01@ddp.test'], ['finance', 'perf.finance01@ddp.test'], ['driver', 'perf.driver01@ddp.test'], ['owner', emailFor('owner', 1)]];
  for (const [role, email] of need) U[role] = { role, email, token: await ensureToken(email, role) };
  const outlets = [];
  for (let i = 0; i < 10; i++) outlets.push({ role: 'outlet', email: P.outletEmails[i], token: await ensureToken(P.outletEmails[i], 'outlet') });
  await psql.query(`select pg_stat_statements_reset()`);
  T0 = performance.now();
  if (A.sample || A['sample-light']) sampler = await startSampler(!!A['sample-light'] && !A.sample);
  const optBefore = await raw('GET', '/opcache-status', {});
  const NR = Number(A.reads ?? 200); const NW = Number(A.writes ?? 100); const NREP = Number(A.reports_n ?? 20); const WARM = 20;
  const phaseMarks = {};
  // sequential blocks: WARM discarded warm-up requests (op name 'warmup'), then n measured
  const block = async (name, n, fn, warm = WARM) => {
    if (A.only && A.only !== name) return;
    const before = records.length;
    for (let i = 0; i < warm; i++) await fn(i, true);
    records.splice(before, records.length - before); // drop warm-up samples
    const t = performance.now();
    for (let i = 0; i < n; i++) await fn(i, false);
    phaseMarks[name] = { n, wallS: r1((performance.now() - t) / 1000) };
    process.stderr.write(`\r[${LABEL}] ${name} done   `);
  };
  // login: 30 samples, 3 s apart, rotating over 10 accounts (stays under the real login limiter: 10/min per account+IP, 30/min per IP)
  const loginAccts = [...Array.from({ length: 8 }, (_, i) => emailFor('admin', i + 1)), emailFor('cashier', 1), emailFor('cashier', 2)];
  await block('login', 30, async (i) => { await call('POST', '/api/auth/login', { body: { email: loginAccts[i % loginAccts.length], password: PASSWORD }, op: 'login', user: loginAccts[i % loginAccts.length], role: 'admin' }); await sleep(3000); }, 0);
  await block('auth_me', NR, () => ops.auth_me(U.admin));
  await block('lookup', NR, () => ops.lookup(U.cashier));
  await block('outlet_products', NR, () => ops.outlet_products(outlets[0]));
  await block('product_search', NR, () => ops.product_search(U.admin));
  await block('inventory', NR, () => ops.inventory(U.admin));
  await block('stock_movements', NR, () => ops.stock_movements(U.admin));
  await block('outlet_orders', NR, () => ops.outlet_orders(outlets[0]));
  await block('orders_admin', NR, () => ops.orders_admin(U.admin));
  await block('invoice_list', NR, () => ops.invoice_list(U.finance));
  await block('invoice_detail', NR, () => ops.invoice_detail(U.finance));
  await block('credit', NR, () => ops.credit(outlets[0]));
  await block('delivery_list', NR, () => ops.delivery_list(U.driver));
  await block('dashboard', NW, () => ops.dashboard(U.admin));
  await block('finance_metrics', NW, () => ops.finance_metrics(U.finance));
  await block('checkout', NW, () => ops.checkout(U.cashier));
  for (const name of REPORTS) await block(`report_${name}`, NREP, () => ops.report(U.owner, name), 3);
  // pipeline: create -> approve -> assign -> start -> done ; pay -> verify
  const created = [];
  await block('order_create', NW, async (i, warm) => { const r = await ops.order_create(outlets[i % outlets.length]); if (r.ok) created.push({ ...r, outlet: outlets[i % outlets.length] }); }, 5);
  const keep = created.slice(-NW);
  const approved = [];
  await block('approve', keep.length, async (i, warm) => { const it = keep[i]; if (!it) return; const r = await ops.approve(U.admin, it.id); if (r.status === 200) approved.push(it); }, 0);
  const deliveries = [];
  await block('delivery_assign', approved.length, async (i) => { const it = approved[i]; const r = await ops.assign(U.admin, it.id, P.driverIds[U.driver.email]); if (r.json?.data?.id) deliveries.push(r.json.data.id); }, 0);
  await block('delivery_start', deliveries.length, async (i) => { await ops.delivery_status(U.driver, deliveries[i], 'in_progress'); }, 0);
  await block('delivery_done', deliveries.length, async (i) => { await ops.delivery_status(U.driver, deliveries[i], 'delivered'); }, 0);
  const pays = [];
  await block('payment_create', approved.length, async (i) => { const it = approved[i]; const r = await ops.payment_create(it.outlet, it.id, it.total ?? 1000); if (r.json?.data?.id) pays.push(r.json.data.id); }, 0);
  await block('payment_verify', pays.length, async (i) => { await ops.payment_verify(U.admin, pays[i]); }, 0);
  const endMs = Math.round(performance.now() - T0);
  if (sampler) { sampler.stop = true; await sampler.done; }
  const extra = await dbReport(psql);
  const optAfter = await raw('GET', '/opcache-status', {});
  psql.close();
  // baseline: whole run is the window
  const all = records.filter((r) => r.op !== 'login_setup');
  const sum = summarise(all, endMs);
  const result = { label: LABEL, mode: 'baseline', scale: 1, runId: RUN, startedAt: new Date().toISOString(), note: 'LOCAL PRODUCTION-LIKE. NOT PRODUCTION. Single sequential client, 20 discarded warm-up requests per block.', phaseMarks, ...sum, db: extra, sampler: sampler ? summariseSampler(sampler, 0, endMs) : undefined, opcache: { before: optBefore.json, after: optAfter.json }, wallS: endMs / 1000 };
  fs.writeFileSync(path.join(OUT, `${LABEL}.json`), JSON.stringify(result, null, 1));
  fs.writeFileSync(path.join(OUT, `${LABEL}.samples.jsonl`), all.map((r) => JSON.stringify(r)).join('\n'));
  printSummary({ ...result, durationS: endMs / 1000 });
}

// ------------------------------------------------------------------------------------------------ page-load probe (rate limit)
async function runPageload() {
  psql = new Psql();
  const P = await loadPools();
  const outlet = { role: 'outlet', email: P.outletEmails[Number(A.outlet ?? 0)], token: null };
  outlet.token = await ensureToken(outlet.email, 'outlet');
  const admin = { role: 'admin', email: 'perf.admin01@ddp.test', token: await ensureToken('perf.admin01@ddp.test', 'admin') };
  psql.close();
  const interval = Number(A.interval ?? 6000);
  const pages = Number(A.pages ?? 0);
  T0 = performance.now();
  const loads = [];
  const outletLoad = async () => {
    const t = performance.now(); const calls = [];
    let cursor = 0; let more = true; let n = 0;
    do {
      const r = await raw('GET', `/api/orders?limit=100&cursor=${cursor}&sort=created_at&order=desc`, { token: outlet.token, op: 'page_orders', user: outlet.email, role: 'outlet' });
      calls.push(r.status); n++;
      if (r.status !== 200) break;
      cursor += r.json?.data?.length ?? 0; more = r.json?.meta?.has_more === true && (r.json?.data?.length ?? 0) > 0;
      if (pages && n < pages) more = true; // simulate an outlet with many orders: keep paging (same data) to reach N requests
    } while (more && n < (pages || 10));
    calls.push((await raw('GET', '/api/credit-limit', { token: outlet.token, op: 'page_credit', user: outlet.email, role: 'outlet' })).status);
    calls.push((await raw('GET', '/api/auth/me', { token: outlet.token, op: 'page_me', user: outlet.email, role: 'outlet' })).status);
    loads.push({ at: Math.round(t - T0), requests: calls.length, has429: calls.includes(429), ms: Math.round(performance.now() - t), statuses: calls });
  };
  const adminLoad = async () => {
    const t = performance.now(); const calls = [];
    for (const [op, p] of [['page_me', '/api/auth/me'], ['page_dashboard', '/api/analytics/dashboard'], ['page_orders', '/api/admin/orders?limit=20']]) calls.push((await raw('GET', p, { token: admin.token, op, user: admin.email, role: 'admin' })).status);
    loads.push({ at: Math.round(t - T0), requests: calls.length, has429: calls.includes(429), ms: Math.round(performance.now() - t), statuses: calls });
  };
  const fn = A.page === 'admin-dashboard' ? adminLoad : outletLoad;
  const end = DURATION;
  const inflight = [];
  while (performance.now() - T0 < end) { inflight.push(fn()); await sleep(interval); }
  await Promise.all(inflight);
  const perLoad = loads.length ? loads[0].requests : 0;
  const first429 = loads.findIndex((l) => l.has429);
  const result = { label: LABEL, mode: 'pageload', page: A.page ?? 'outlet-dashboard', intervalMs: interval, durationS: DURATION / 1000, note: 'LOCAL PRODUCTION-LIKE. NOT PRODUCTION.', requestsPerPageLoad: perLoad, pageLoads: loads.length, pageLoadsWith429: loads.filter((l) => l.has429).length, firstLoadWith429: first429 < 0 ? null : first429 + 1, totalRequests: records.length, total429: records.filter((r) => r.status === 429).length, loads };
  fs.writeFileSync(path.join(OUT, `${LABEL}.json`), JSON.stringify(result, null, 1));
  console.log(JSON.stringify({ ...result, loads: undefined }));
}


// ------------------------------------------------------------------------------------------------ race windows (lock waits, deadlocks)
async function runRace() {
  psql = new Psql();
  const P = await loadPools();
  const ops = makeOps(P);
  const cashiers = []; const outlets = []; const admins = [];
  for (let i = 1; i <= 16; i++) { const e = emailFor('cashier', i); cashiers.push({ role: 'cashier', email: e, token: await ensureToken(e, 'cashier') }); }
  for (let i = 0; i < 15; i++) outlets.push({ role: 'outlet', email: P.outletEmails[i], token: await ensureToken(P.outletEmails[i], 'outlet') });
  for (let i = 1; i <= 8; i++) { const e = emailFor('admin', i); admins.push({ role: 'admin', email: e, token: await ensureToken(e, 'admin') }); }
  const hot = [...P.products].sort((a, b) => b.stock - a.stock).slice(0, 3);   // three highest-stock SKUs, contended by every request
  const sq = new Psql();
  const waits = {}; let samples = 0; let maxUngranted = 0; let sampling = true; let lockWaitSamples = 0;
  const loop = (async () => {
    while (sampling) {
      const rows = JSON.parse((await sq.query(`select coalesce(json_agg(x),'[]'::json)::jsonb::text from (select coalesce(wait_event_type,'-') wt, coalesce(wait_event,'-') we, count(*) n from pg_stat_activity where datname='${DB_NAME}' and state='active' and pid<>pg_backend_pid() group by 1,2) x`))[0] ?? '[]');
      const ung = Number((await sq.query('select count(*) from pg_locks where not granted'))[0] ?? 0);
      samples++; maxUngranted = Math.max(maxUngranted, ung);
      if (rows.some((r) => r.wt === 'Lock')) lockWaitSamples++;
      for (const r of rows) if (r.wt !== '-' && r.wt !== 'Client') waits[`${r.wt}:${r.we}`] = (waits[`${r.wt}:${r.we}`] ?? 0) + r.n;
      await sleep(40);
    }
  })();
  const dl0 = Number((await psql.query(`select deadlocks from pg_stat_database where datname='${DB_NAME}'`))[0]);
  const results = {};
  const burst = async (name, n, mk) => {
    const before = records.length; const t = performance.now();
    await Promise.all(Array.from({ length: n }, (_, i) => mk(i)));
    const recs = records.slice(before); const lat = recs.filter((r) => r.status >= 200 && r.status < 300).map((r) => r.ms).sort((a, b) => a - b);
    results[name] = { n, wallMs: Math.round(performance.now() - t), statuses: recs.reduce((m, r) => { m[r.status] = (m[r.status] ?? 0) + 1; return m; }, {}), p50: r1(pct(lat, 50)), p95: r1(pct(lat, 95)), max: r1(lat[lat.length - 1] ?? null) };
  };
  T0 = performance.now();
  const rounds = Number(A.rounds ?? 3);
  for (let round = 0; round < rounds; round++) {
    // 1) 48 concurrent cash checkouts, every one containing the same 3 hot SKUs listed in a different order
    await burst(`checkout_hot_sku_r${round + 1}`, 48, (i) => {
      const order = [...hot].sort(() => Math.random() - 0.5);
      const items = order.map((p) => ({ product_id: p.id, quantity: 1 }));
      const total = order.reduce((a, p) => a + p.price, 0);
      return call('POST', '/api/pos/checkout', { token: cashiers[i % 16].token, op: 'race_checkout', user: cashiers[i % 16].email, role: 'cashier', body: { items, payment_method: 'cash', fulfillment: 'handover', amount_received: (Math.ceil(total / 1000) * 1000 + 5000).toFixed(2), idempotency_key: key('race-pos') } });
    });
    // 2) 45 concurrent B2B order creations (3 per outlet) over the same hot SKUs
    const created = [];
    await burst(`order_create_hot_sku_r${round + 1}`, 45, async (i) => {
      const u = outlets[i % 15]; const order = [...hot].sort(() => Math.random() - 0.5);
      const r = await raw('POST', '/api/orders', { token: u.token, op: 'race_order_create', user: u.email, role: 'outlet', body: { items: order.map((p) => ({ product_id: p.id, quantity: 2 })), idempotency_key: key('race-ord') } });
      if (r.json?.data?.id) created.push({ id: r.json.data.id, outlet: u, total: r.json.data.total_amount });
    });
    // 3) concurrent approve (8 admins) of those orders, each order approved twice at once (double-click race)
    await burst(`approve_double_r${round + 1}`, created.length * 2, (i) => call('PUT', `/api/orders/${created[i % created.length].id}/approve`, { token: admins[i % 8].token, op: 'race_approve', user: admins[i % 8].email, role: 'admin' }));
    // 4) concurrent cancel of half of them while 8 admins also try to assign deliveries (state-machine race)
    const half = created.slice(0, Math.floor(created.length / 2));
    await burst(`cancel_vs_assign_r${round + 1}`, half.length * 2, (i) => {
      const o = half[i % half.length]; const a = admins[i % 8];
      return i < half.length ? call('PUT', `/api/orders/${o.id}/cancel`, { token: a.token, op: 'race_cancel', user: a.email, role: 'admin', body: { reason: 'perf race' } })
        : call('POST', '/api/deliveries', { token: a.token, op: 'race_assign', user: a.email, role: 'admin', body: { order_id: o.id, driver_id: pick(Object.values(P.driverIds)), notes: 'race' } });
    });
    // 5) 12 concurrent verifications of ONE pending payment (idempotent replay / double-verify race)
    const one = P.pendingPayments.shift();
    if (one) await burst(`verify_same_payment_r${round + 1}`, 12, (i) => call('POST', `/api/payments/${one}/verify`, { token: admins[i % 8].token, op: 'race_verify', user: admins[i % 8].email, role: 'admin', body: { verification_reference: 'race-ref' } }));
    await sleep(500);
  }
  sampling = false; await loop;
  const dl1 = Number((await psql.query(`select deadlocks from pg_stat_database where datname='${DB_NAME}'`))[0]);
  const inv = await psql.query(`select 'neg_stock', count(*) from products where stock_quantity < 0`);
  const ledger = await psql.query(`select 'ledger_vs_stock_mismatch', count(*) from (select p.id from products p left join (select product_id, sum(quantity_change) s from stock_movements group by 1) m on m.product_id=p.id where p.id in (${hot.map((p) => p.id).join(',')}) and p.stock_quantity <> coalesce(m.s,0)) x`);
  sq.close(); psql.close();
  const result = { label: LABEL, mode: 'race', note: 'LOCAL PRODUCTION-LIKE. NOT PRODUCTION.', rounds, hotProducts: hot.map((p) => p.id), results, sampler: { samples, lockWaitSamples, maxUngrantedLocks: maxUngranted, waitEventSamples: waits, intervalMs: '~40 + query time' }, deadlocksDelta: dl1 - dl0, invariants: { neg_stock: inv[0], ledger_vs_stock: ledger[0] } };
  fs.writeFileSync(path.join(OUT, `${LABEL}.json`), JSON.stringify(result, null, 1));
  console.log(JSON.stringify(result, null, 1));
}

// ------------------------------------------------------------------------------------------------ tokens / probe
async function runTokens() {
  psql = new Psql();
  const P = await loadPools();
  const t0 = performance.now();
  const savedScale = SCALE;
  const users = [];
  for (const role of ['cashier', 'outlet', 'admin', 'driver', 'finance', 'owner']) {
    const n = Math.max(1, Math.round(COUNTS[role] * Number(A.maxscale ?? 2)));
    for (let i = 1; i <= n; i++) users.push({ role, email: role === 'outlet' ? P.outletEmails[i - 1] : emailFor(role, i) });
  }
  for (const u of users) { await ensureToken(u.email, u.role); }
  console.log(`tokens ready for ${users.length} users in ${Math.round((performance.now() - t0) / 1000)} s (scale ${savedScale} -> max 2)`);
  psql.close();
}

async function runProbe() {
  // one request of every operation, printing status + latency (functional check before a run)
  psql = new Psql();
  const P = await loadPools();
  const ops = makeOps(P);
  console.log(`pools: products=${P.products.length} newOrders=${P.newOrders.length} pendingPayments=${P.pendingPayments.length} invoices=${P.invoices.length} outletUsers=${P.outletEmails.length} drivers=${Object.keys(P.driverIds).length}`);
  const cash = { role: 'cashier', email: 'perf.cashier01@ddp.test' }; cash.token = await ensureToken(cash.email, 'cashier');
  const adm = { role: 'admin', email: 'perf.admin01@ddp.test' }; adm.token = await ensureToken(adm.email, 'admin');
  const fin = { role: 'finance', email: 'perf.finance01@ddp.test' }; fin.token = await ensureToken(fin.email, 'finance');
  const drv = { role: 'driver', email: 'perf.driver01@ddp.test' }; drv.token = await ensureToken(drv.email, 'driver');
  const own = { role: 'owner', email: emailFor('owner', 1) }; own.token = await ensureToken(own.email, 'owner');
  const out = { role: 'outlet', email: P.outletEmails[0] }; out.token = await ensureToken(out.email, 'outlet');
  T0 = performance.now();
  const show = (n, r) => console.log(`${n.padEnd(22)} ${r.status} ${Math.round(r.ms)} ms ${r.json ? JSON.stringify(r.json).slice(0, 160) : ''}`);
  show('auth_me', await ops.auth_me(adm));
  show('lookup', await ops.lookup(cash));
  show('checkout', await ops.checkout(cash));
  show('outlet_products', await ops.outlet_products(out));
  show('outlet_orders', await ops.outlet_orders(out));
  show('credit', await ops.credit(out));
  const oc = await ops.order_create(out); console.log('order_create', JSON.stringify(oc));
  if (oc.ok) {
    show('approve', await ops.approve(adm, oc.id));
    const a = await ops.assign(adm, oc.id, P.driverIds[drv.email]); show('assign', a);
    if (a.json?.data?.id) { show('delivery_start', await ops.delivery_status(drv, a.json.data.id, 'in_progress')); show('delivery_done', await ops.delivery_status(drv, a.json.data.id, 'delivered')); }
    const p = await ops.payment_create(out, oc.id, oc.total ?? 1000); show('payment_create', p);
    if (p.json?.data?.id) show('payment_verify', await ops.payment_verify(adm, p.json.data.id));
  }
  show('delivery_list', await ops.delivery_list(drv));
  show('invoice_list', await ops.invoice_list(fin));
  show('invoice_detail', await ops.invoice_detail(fin));
  show('inventory', await ops.inventory(adm));
  show('product_search', await ops.product_search(adm));
  show('stock_movements', await ops.stock_movements(adm));
  show('orders_admin', await ops.orders_admin(adm));
  show('dashboard', await ops.dashboard(adm));
  show('finance_metrics', await ops.finance_metrics(fin));
  for (const name of REPORTS) { const r = await ops.report(own, name); console.log(`${('report_' + name).padEnd(22)} ${r.status} ${Math.round(r.ms)} ms`); }
  psql.close();
}

const main = { tokens: runTokens, baseline: runBaseline, load: runLoad, pageload: runPageload, probe: runProbe, race: runRace }[MODE];
if (!main) { console.error(`unknown mode ${MODE}`); process.exit(2); }
main().then(() => { agent.destroy(); process.exit(0); }).catch((e) => { console.error(`\nFAILED: ${e.stack ?? e}`); process.exit(1); });
