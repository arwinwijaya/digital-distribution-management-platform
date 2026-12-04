'use strict';
/**
 * Regression tests for the QA-4 run lifecycle (node --test scripts/e2e-lifecycle.test.js).
 * Incident covered: a run that was still migrating/seeding (no port listening yet) was treated as dead and its
 * throw-away database was dropped under it. No Docker, no browser, no real processes: the process probe is injected.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const os = require('os');
const path = require('path');
const life = require('./e2e-lifecycle');

const STARTED = '2026-12-03T08:16:07.000Z';
const manifest = (overrides = {}) => ({
  schema: 1, runId: '09484e79', db: 'ddp_e2e_09484e79', phase: 'RUNNING',
  runner: { pid: 4242, startedAt: STARTED }, cleanup: { status: 'PENDING', detail: '' },
  phases: [{ name: 'PRE_FLIGHT', at: '2026-12-03T08:16:07.000Z' }], ...overrides,
});
const aliveProbe = (startedAt = STARTED, commandLine = 'bash scripts/e2e-isolated.sh --reporter=list') => () => ({ startedAt, commandLine });
const deadProbe = () => null;
const decide = (m, probe) => life.decideCleanup(m, { probe }).action;

test('only ddp_e2e_<8 hex> databases are ever owned; ddp_test and look-alikes are protected', () => {
  assert.equal(life.isOwnedDatabase('ddp_e2e_09484e79'), true);
  for (const name of ['ddp_test', 'postgres', 'ddp_e2e_', 'ddp_e2e_XYZ12345', 'ddp_e2e_09484e79; DROP', 'prod_ddp_e2e_09484e79', '', undefined, null]) {
    assert.equal(life.isOwnedDatabase(name), false, String(name));
  }
});

test('INCIDENT: a run that is provisioning, migrating or seeding is never cleaned while its owner is alive', () => {
  for (const phase of ['PRE_FLIGHT', 'PROVISIONING', 'INITIALIZING', 'STARTING', 'READY', 'RUNNING', 'COLLECTING', 'STOPPING', 'CLEANUP']) {
    assert.equal(decide(manifest({ phase }), aliveProbe()), 'REFUSE_ACTIVE', phase);
  }
});

test('a crashed or interrupted run (owner gone) can be cleaned whatever phase it died in', () => {
  for (const phase of ['PROVISIONING', 'INITIALIZING', 'STARTING', 'RUNNING']) assert.equal(decide(manifest({ phase }), deadProbe), 'CLEAN', phase);
});

test('a reused PID does not keep a dead run alive (start time must match)', () => {
  assert.equal(decide(manifest(), aliveProbe('2026-12-03T10:00:00.000Z')), 'CLEAN');
});

test('an unrelated process on the recorded PID is not mistaken for the runner (command line must match)', () => {
  assert.equal(decide(manifest(), aliveProbe(STARTED, 'node.exe C:\\somebody\\else.js')), 'CLEAN');
});

test('a run that reached a terminal phase may be cleaned even if the shell is still exiting', () => {
  for (const phase of ['COMPLETED', 'FAILED', 'INTERRUPTED']) assert.equal(decide(manifest({ phase }), aliveProbe()), 'CLEAN', phase);
});

test('cleanup is idempotent: a finished cleanup stays a no-op', () => {
  const done = manifest({ phase: 'COMPLETED', cleanup: { status: 'DONE', detail: '' } });
  assert.equal(decide(done, deadProbe), 'ALREADY_CLEANED');
  assert.equal(decide(done, deadProbe), 'ALREADY_CLEANED');
});

test('a BLOCKED cleanup (database still in use) can be retried once the owner is gone', () => {
  assert.equal(decide(manifest({ phase: 'FAILED', cleanup: { status: 'BLOCKED', detail: '1 session' } }), deadProbe), 'CLEAN');
});

test('a manifest pointing at a protected database is refused outright', () => {
  assert.equal(decide(manifest({ db: 'ddp_test' }), deadProbe), 'REFUSE_UNOWNED');
  assert.equal(decide(manifest({ db: 'postgres', phase: 'FAILED' }), deadProbe), 'REFUSE_UNOWNED');
});

test('init refuses to track a protected database and records no credentials', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-life-'));
  try {
    assert.throws(() => life.init(path.join(dir, 'a'), 'x', 'ddp_test', 'ddp-pgtest', '8091', '3101', '8092 8093', String(process.pid)), /refusing/);
    life.init(path.join(dir, 'b'), '09484e79', 'ddp_e2e_09484e79', 'ddp-pgtest', '8091', '3101', '8092 8093 8094', String(process.pid));
    const text = fs.readFileSync(life.manifestPath(path.join(dir, 'b')), 'utf8');
    assert.doesNotMatch(text, /password|secret|token|PGTEST_USER/i);
    const m = life.readManifest(path.join(dir, 'b'));
    assert.deepEqual(m.ports.pool, [8092, 8093, 8094]);
    assert.equal(m.phase, 'PRE_FLIGHT');
    assert.equal(m.cleanup.status, 'PENDING');
  } finally { fs.rmSync(dir, { recursive: true, force: true }); }
});

test('phases advance in order, unknown phases are rejected, repeated phases are not duplicated, durations are derived', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-life-'));
  try {
    life.init(dir, 'ab12cd34', 'ddp_e2e_ab12cd34', 'ddp-pgtest', '8091', '3101', '8092', String(process.pid));
    life.setPhase(dir, 'PROVISIONING');
    life.setPhase(dir, 'PROVISIONING');
    life.setPhase(dir, 'RUNNING');
    assert.throws(() => life.setPhase(dir, 'WHATEVER'), /unknown phase/);
    const m = life.readManifest(dir);
    assert.deepEqual(m.phases.map((p) => p.name), ['PRE_FLIGHT', 'PROVISIONING', 'RUNNING']);
    const rows = life.phaseDurations(m, new Date(Date.now() + 5000));
    assert.equal(rows.length, 3);
    assert.ok(rows[2].seconds >= 5);
  } finally { fs.rmSync(dir, { recursive: true, force: true }); }
});
