#!/usr/bin/env node
/**
 * Tiny least-busy reverse proxy used ONLY by scripts/e2e-isolated.sh (QA-4 isolated stack).
 *
 * Why: PHP's built-in server is single-threaded and not supported with PHP_CLI_SERVER_WORKERS on Windows, so a browser
 * that fires parallel API calls (and idle speculative preconnections) queues them head-of-line: pages took 5-27 s per
 * request in measurement. This listens on the public E2E API port and spreads requests over N `php -S` backends, which
 * is closer to how production serves the API (php-fpm workers). No dependencies; loopback only.
 *
 * Usage: node scripts/e2e-api-pool.js <listenPort> <backendPort> [<backendPort> ...]
 */
const http = require('http');

const [listenPort, ...backendPorts] = process.argv.slice(2).map(Number);
if (!listenPort || backendPorts.length === 0 || [listenPort, ...backendPorts].some((p) => !Number.isInteger(p) || p < 1024 || p === 8080 || p === 8000)) {
  console.error('usage: e2e-api-pool.js <listenPort> <backendPort>...  (ports >= 1024, never 8000/8080)');
  process.exit(2);
}

const backends = backendPorts.map((port) => ({ port, busy: 0 }));
// No upstream keep-alive: php -S serves ONE connection at a time, so an idle kept-alive socket would block that backend
// until it times out (Node >= 19 enables keep-alive on the global agent by default).
const upstreamAgent = new http.Agent({ keepAlive: false });

const server = http.createServer((req, res) => {
  const backend = backends.reduce((best, candidate) => (candidate.busy < best.busy ? candidate : best));
  backend.busy += 1;
  let released = false;
  const release = () => { if (!released) { released = true; backend.busy -= 1; } };

  const upstream = http.request({ host: '127.0.0.1', port: backend.port, path: req.url, method: req.method, headers: { ...req.headers, connection: 'close' }, agent: upstreamAgent }, (upstreamRes) => {
    res.writeHead(upstreamRes.statusCode || 502, upstreamRes.headers);
    upstreamRes.pipe(res);
    upstreamRes.on('end', release);
    upstreamRes.on('error', release);
  });
  upstream.on('error', () => {
    release();
    if (!res.headersSent) res.writeHead(502, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ status: 'error', message: 'e2e api pool: backend unavailable' }));
  });
  res.on('close', release);
  req.pipe(upstream);
});

server.keepAliveTimeout = 5000;
server.listen(listenPort, '127.0.0.1', () => console.log(`e2e api pool on 127.0.0.1:${listenPort} -> ${backendPorts.join(',')}`));
