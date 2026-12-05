#!/usr/bin/env node
// Renders markdown tables from the raw JSON results of scripts/perf/load.mjs.
//   node scripts/perf/report.mjs <results dir> <label> [<label> ...]      per-operation tables for each label
//   node scripts/perf/report.mjs <results dir> --compare <labelA> <labelB> ...   one P95 column per label
//   node scripts/perf/report.mjs <results dir> --system <label> ...        database / php-fpm / container summary per label
import fs from 'node:fs';
import path from 'node:path';

const [dir, ...rest] = process.argv.slice(2);
const load = (l) => JSON.parse(fs.readFileSync(path.join(dir, `${l}.json`), 'utf8'));
const f = (x) => (x === null || x === undefined ? '-' : String(x));

if (rest[0] === '--compare') {
  const labels = rest.slice(1);
  const rs = labels.map(load);
  const ops = [...new Set(rs.flatMap((r) => Object.keys(r.ops)))].sort();
  console.log(`| Operation | ${labels.map((l) => `${l} n / P95`).join(' | ')} |`);
  console.log(`|---|${labels.map(() => '---:').join('|')}|`);
  for (const op of ops) console.log(`| ${op} | ${rs.map((r) => (r.ops[op] ? `${r.ops[op].count} / ${f(r.ops[op].p95)}` : '-')).join(' | ')} |`);
  console.log(`| **overall** | ${rs.map((r) => `${r.overall.count} / ${f(r.overall.p95)}`).join(' | ')} |`);
} else if (rest[0] === '--system') {
  for (const l of rest.slice(1)) {
    const r = load(l); const s = r.sampler; if (!s) { console.log(`${l}: no sampler data`); continue; }
    console.log(`| ${l} | ${s.fpm.activeMax} / ${s.fpm.activeMean} | ${s.fpm.listenQueueMax} (${s.fpm.samplesWithQueue}/${s.fpm.samples} samples) | ${s.fpm.maxChildrenReachedLast} | ${s.containers['ddpperf-api'].cpuMean} / ${s.containers['ddpperf-api'].cpuMax} | ${s.containers['ddpperf-db'].cpuMean} / ${s.containers['ddpperf-db'].cpuMax} | ${s.containers['ddpperf-nginx'].cpuMean} | ${s.containers['ddpperf-redis'].cpuMean} | ${s.containers['ddpperf-api'].memMaxMb} / ${s.containers['ddpperf-db'].memMaxMb} | ${s.pgSessionsMax} / ${r.db?.maxConnections} | ${s.pgActiveMax} | ${s.lockWaitSamples}/${s.samples} | ${s.deadlocksDelta} |`);
  }
} else {
  for (const l of rest) {
    const r = load(l);
    console.log(`\n#### ${l}  (${r.mode}, scale ${r.scale}, window ${r.durationS ?? r.wallS}s; overall n=${r.overall.count}, ${r.overall.rps} rps, P50 ${f(r.overall.p50)}, P95 ${f(r.overall.p95)}, P99 ${f(r.overall.p99)}, 429: ${r.overall.n429}, errors: ${r.overall.errorRate}%)\n`);
    console.log('| Operation | n | rps | P50 ms | P95 ms | P99 ms | max ms | 429 | other 4xx | 5xx | net err |');
    console.log('|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|');
    for (const [op, s] of Object.entries(r.ops).sort((a, b) => a[0].localeCompare(b[0]))) console.log(`| ${op} | ${s.count} | ${s.rps} | ${f(s.p50)} | ${f(s.p95)} | ${f(s.p99)} | ${f(s.max)} | ${s.n429} | ${s.n4xx} | ${s.n5xx} | ${s.netErr} |`);
  }
}
