#!/usr/bin/env node
'use strict';
// --prepare is read-only. --execute is only for a separately approved maintenance window.
const fs = require('node:fs/promises');
const path = require('node:path');
const { spawn } = require('node:child_process');

async function command(script, args) {
  return new Promise((resolve, reject) => {
    const child = spawn(process.execPath, [path.resolve(__dirname, script), ...args], { env: process.env, stdio: ['ignore', 'pipe', 'pipe'] });
    let stdout = '';
    child.stdout.on('data', chunk => { stdout += chunk; if (stdout.length > 1024 * 1024) child.kill(); });
    child.stderr.on('data', () => {}); // Never forward credentials, SDK errors or user data.
    child.on('error', () => reject(new Error('Migration step unavailable')));
    child.on('close', code => { if (code !== 0) reject(new Error('Migration step failed')); else { try { resolve(JSON.parse(stdout)); } catch { reject(new Error('Invalid step result')); } } });
  });
}
async function main() {
  const args = process.argv.slice(2);
  if (args.length !== 5 || !['--prepare', '--execute'].includes(args[0]) || args[1] !== '--connection' || args[3] !== '--output') throw new Error('Explicit operation, private SSH connection and private output required');
  const execute = args[0] === '--execute', profile = path.resolve(args[2]), output = path.resolve(args[4]);
  const parent = await fs.realpath(path.dirname(output)), repo = await fs.realpath(path.resolve(__dirname, '..'));
  const relative = path.relative(repo, parent);
  if ((!relative.startsWith('..' + path.sep) && relative !== '..' && !path.isAbsolute(relative))
    && !['backups', 'migration-data'].includes(relative.split(path.sep)[0])) throw new Error('Result must stay in a private backup directory');
  // Never overwrite an earlier receipt or result.
  try { await fs.lstat(output); throw new Error('Output already exists'); } catch (error) { if (error.code !== 'ENOENT') throw error; }
  const projectId = process.env.FIREBASE_PROJECT_ID;
  require('./backup-firestore.cjs').assertLocalProject(projectId, process.env);
  if (execute) await require('./regru-freeze.cjs').checkOldOrigins(JSON.parse(process.env.REGRU_OLD_ORIGINS || 'null'));
  console.log('Preparing complete read-only snapshot and direct SSH checks.');
  const initial = await command('backup-firestore-complete.cjs', ['--project', projectId]);
  const state = path.join(initial.directory, 'freeze-state.json');
  const prepared = path.join(initial.directory, 'preparation-receipt.json');
  await command('regru-freeze.cjs', ['--prepare', state]);
  await command('prepare-regru-migration.cjs', ['--snapshot', initial.directory, '--output', prepared]);
  await command('transfer-regru-photos.cjs', ['--check', '--connection', profile, '--receipt', prepared]);
  if (!execute) {
    await fs.writeFile(output, JSON.stringify({ status: 'prepared', backup: initial.directory, state, prepared, productionChanged: false }, null, 2), { flag: 'wx', mode: 0o600 });
    console.log(JSON.stringify({ status: 'prepared', directSshVerified: true, productionChanged: false })); return;
  }
  // No automatic rollback or DNS change. Once frozen, failures keep writes blocked.
  await command('regru-freeze.cjs', ['--freeze', state]);
  const frozenState = state + '.frozen.json';
  console.log('Writes frozen. Waiting for old functions and upload URLs to expire.');
  const until = Date.now() + 360000;
  while (Date.now() < until) { await new Promise(resolve => setTimeout(resolve, Math.min(30000, until - Date.now()))); console.log('Maintenance expiry wait in progress.'); }
  const finalBackup = await command('backup-firestore-complete.cjs', ['--project', projectId]);
  const receipt = path.join(finalBackup.directory, 'frozen-receipt.json');
  await command('prepare-regru-migration.cjs', ['--snapshot', finalBackup.directory, '--output', receipt, '--freeze-state', frozenState]);
  const result = await command('transfer-regru-photos.cjs', ['--copy', '--connection', profile, '--receipt', receipt, '--export-dir', path.join(finalBackup.directory, 'photo-export')]);
  await fs.writeFile(output, JSON.stringify({ status: 'copied-and-verified', backup: finalBackup.directory, frozenState, receipt, ...result }, null, 2), { flag: 'wx', mode: 0o600 });
  console.log(JSON.stringify({ status: 'copied-and-verified', objects: result.objects, bytes: result.bytes, references: result.references,
    sourceObjectsRetained: true, writesStillFrozen: true, dnsChanged: false }));
}
if (require.main === module) main().catch(() => { console.error('Migration not confirmed. Inspect private state and connection settings. Do not retry freeze or restore blindly; no automatic DNS, rollback or deletion is performed.'); process.exitCode = 1; });
