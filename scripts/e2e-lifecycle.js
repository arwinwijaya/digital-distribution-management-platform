#!/usr/bin/env node
/**
 * Run manifest and cleanup decisions for the isolated browser E2E stack (QA-4).
 *
 * Why this exists: an external cleanup once dropped a throw-away database while its run was still migrating and seeding,
 * because "no port is listening yet" was read as "the run is dead". Phase and runner identity are now recorded in a
 * machine-readable manifest, and EVERY cleanup decision goes through `decideCleanup`, which refuses while the run's owner
 * process (verified by PID *and* start time *and* command line) is alive and the run has not reached a terminal phase.
 *
 * The manifest never holds credentials or personal data. Dependency-free on purpose (used by bash and by node:test).
 *
 * CLI (used by scripts/e2e-isolated.sh and scripts/e2e-cleanup.sh):
 *   init <runDir> <runId> <db> <container> <apiPort> <webPort> "<poolPorts>" <runnerWinPid>
 *   phase <runDir> <PHASE>            proc <runDir> <name> <winPid>      result <runDir> <exitCode> [failedPhase]
 *   cleanup <runDir> <PENDING|DONE|BLOCKED> [detail]     decide <runDir>     summary <runDir>     probe <winPid>
 */
'use strict';
const fs = require('fs');
const path = require('path');
const cp = require('child_process');

const PHASES = ['PRE_FLIGHT', 'PROVISIONING', 'INITIALIZING', 'STARTING', 'READY', 'RUNNING', 'COLLECTING', 'STOPPING', 'CLEANUP', 'COMPLETED', 'FAILED', 'INTERRUPTED'];
const TERMINAL = new Set(['COMPLETED', 'FAILED', 'INTERRUPTED']);
const DB_NAME = /^ddp_e2e_[0-9a-f]{8}$/;
const START_TOLERANCE_MS = 3000;

/** Only databases created by this harness may ever be dropped. `ddp_test` and every other name are protected. */
const isOwnedDatabase = (name) => typeof name === 'string' && DB_NAME.test(name);

const manifestPath = (runDir) => path.join(runDir, 'manifest.json');

function readManifest(runDir) {
  return JSON.parse(fs.readFileSync(manifestPath(runDir), 'utf8'));
}

/** Atomic replace so a concurrent reader never sees half a file. */
function writeManifest(runDir, manifest) {
  const target = manifestPath(runDir);
  const tmp = `${target}.${process.pid}.tmp`;
  fs.writeFileSync(tmp, JSON.stringify(manifest, null, 2));
  fs.renameSync(tmp, target);
}

function update(runDir, mutate) {
  const manifest = readManifest(runDir);
  mutate(manifest);
  writeManifest(runDir, manifest);
  return manifest;
}

/** Windows process identity: start time (UTC ISO) and command line, or null when no such process exists. */
function probeProcess(winPid) {
  if (!Number.isInteger(Number(winPid)) || Number(winPid) <= 0) return null;
  const script = `$p = Get-CimInstance Win32_Process -Filter 'ProcessId=${Number(winPid)}'; if ($p) { @{ startedAt = $p.CreationDate.ToUniversalTime().ToString('o'); commandLine = [string]$p.CommandLine } | ConvertTo-Json -Compress }`;
  try {
    const out = cp.execFileSync('powershell', ['-NoProfile', '-NonInteractive', '-Command', script], { encoding: 'utf8', timeout: 20000 }).trim();
    return out ? JSON.parse(out) : null;
  } catch {
    return null;
  }
}

/** The runner is "alive" only if the PID exists, started when the manifest says, and still runs this harness. */
function isRunnerAlive(manifest, probe = probeProcess) {
  const runner = manifest.runner;
  if (!runner || !runner.pid) return false;
  const found = probe(runner.pid);
  if (!found) return false;
  const sameStart = Math.abs(Date.parse(found.startedAt) - Date.parse(runner.startedAt)) <= START_TOLERANCE_MS;
  const sameProgram = /e2e-isolated/.test(found.commandLine || '');
  return sameStart && sameProgram;
}

/**
 * Single source of truth for "may this run's resources be removed by someone other than the run itself?".
 *   REFUSE_UNOWNED  - the recorded database is not one this harness creates (never touch it)
 *   REFUSE_ACTIVE   - the owner is alive and the run is not terminal (provisioning, migrating, seeding, starting, running...)
 *   ALREADY_CLEANED - cleanup finished earlier (idempotent no-op)
 *   CLEAN           - the owner is gone (crashed/interrupted) or the run is terminal: stop verified processes, drop the DB
 */
function decideCleanup(manifest, { probe = probeProcess } = {}) {
  if (!isOwnedDatabase(manifest.db)) return { action: 'REFUSE_UNOWNED', reason: `database '${manifest.db}' is not a ddp_e2e_<hex> harness database` };
  if (manifest.cleanup && manifest.cleanup.status === 'DONE') return { action: 'ALREADY_CLEANED', reason: 'cleanup already completed' };
  const alive = isRunnerAlive(manifest, probe);
  if (alive && !TERMINAL.has(manifest.phase)) return { action: 'REFUSE_ACTIVE', reason: `run ${manifest.runId} is still active (phase ${manifest.phase}, runner PID ${manifest.runner.pid})` };
  return { action: 'CLEAN', reason: alive ? `run reached terminal phase ${manifest.phase}` : `runner is no longer alive (last phase ${manifest.phase})` };
}

function gitBaseline(cwd) {
  const git = (args) => { try { return cp.execFileSync('git', args, { cwd, encoding: 'utf8' }).trim(); } catch { return ''; } };
  return { commit: git(['rev-parse', '--short', 'HEAD']) || 'unknown', dirty: git(['status', '--porcelain']).length > 0 };
}

function phaseDurations(manifest, now = new Date()) {
  const rows = [];
  manifest.phases.forEach((entry, i) => {
    const end = manifest.phases[i + 1] ? Date.parse(manifest.phases[i + 1].at) : now.getTime();
    rows.push({ phase: entry.name, seconds: Math.round((end - Date.parse(entry.at)) / 100) / 10 });
  });
  return rows;
}

function init(runDir, runId, db, container, apiPort, webPort, poolPorts, runnerPid) {
  if (!isOwnedDatabase(db)) throw new Error(`refusing to track database '${db}'`);
  fs.mkdirSync(runDir, { recursive: true });
  const now = new Date().toISOString();
  const runner = probeProcess(runnerPid);
  writeManifest(runDir, {
    schema: 1,
    runId,
    git: gitBaseline(path.resolve(__dirname, '..')),
    startedAt: now,
    db,
    dbServer: { container },
    ports: { api: Number(apiPort), web: Number(webPort), pool: String(poolPorts).split(/\s+/).filter(Boolean).map(Number) },
    runner: { pid: Number(runnerPid), startedAt: runner ? runner.startedAt : now },
    processes: [],
    phase: 'PRE_FLIGHT',
    phases: [{ name: 'PRE_FLIGHT', at: now }],
    artifacts: { dir: runDir, junit: path.join(runDir, 'junit.xml'), json: path.join(runDir, 'results.json') },
    result: null,
    cleanup: { status: 'PENDING', detail: '' },
  });
}

function setPhase(runDir, name) {
  if (!PHASES.includes(name)) throw new Error(`unknown phase '${name}'`);
  return update(runDir, (m) => {
    if (m.phase === name) return;
    m.phase = name;
    m.phases.push({ name, at: new Date().toISOString() });
  });
}

function main(argv) {
  const [command, runDir, ...rest] = argv;
  switch (command) {
    case 'init': return init(runDir, ...rest);
    case 'phase': setPhase(runDir, rest[0]); return undefined;
    case 'proc': update(runDir, (m) => { const probed = probeProcess(rest[1]); m.processes.push({ name: rest[0], pid: Number(rest[1]), startedAt: probed ? probed.startedAt : null }); }); return undefined;
    case 'result': update(runDir, (m) => { const code = Number(rest[0]); m.result = { exitCode: code, outcome: rest[1] ? 'INFRASTRUCTURE_FAILURE' : code === 0 ? 'PASSED' : 'FAILED', failedPhase: rest[1] || null }; }); return undefined;
    case 'cleanup': update(runDir, (m) => { m.cleanup = { status: rest[0], detail: rest.slice(1).join(' '), at: new Date().toISOString() }; }); return undefined;
    case 'decide': {
      const decision = decideCleanup(readManifest(runDir));
      console.log(JSON.stringify(decision));
      process.exitCode = decision.action === 'CLEAN' || decision.action === 'ALREADY_CLEANED' ? 0 : 10;
      return undefined;
    }
    case 'summary': {
      const m = readManifest(runDir);
      console.log(`run ${m.runId} @ ${m.git.commit}${m.git.dirty ? '+dirty' : ''}  phase=${m.phase}  result=${m.result ? `${m.result.outcome} (exit ${m.result.exitCode})` : 'n/a'}  cleanup=${m.cleanup.status}`);
      phaseDurations(m).forEach((row) => console.log(`  ${row.phase.padEnd(13)} ${String(row.seconds).padStart(7)} s`));
      return undefined;
    }
    case 'probe': console.log(JSON.stringify(probeProcess(runDir))); return undefined;
    default: console.error('unknown command'); process.exitCode = 2; return undefined;
  }
}

if (require.main === module) main(process.argv.slice(2));

module.exports = { PHASES, TERMINAL, isOwnedDatabase, readManifest, writeManifest, decideCleanup, isRunnerAlive, phaseDurations, init, setPhase, update, manifestPath };
