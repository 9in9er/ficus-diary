#!/usr/bin/env node
'use strict';
// Packs existing synthetic REST backups. This module has no Firebase client.
const fs = require('node:fs/promises');
const path = require('node:path');
const os = require('node:os');
const { createHash, randomBytes } = require('node:crypto');
const { stringify } = require('./firestore-backup-format.cjs');
const { verifyBackup } = require('./verify-firestore-backup.cjs');

const bytesLimit = 32 * 1024 * 1024;
const recordLimit = 30000;
const demoProject = /^demo-ficus-[a-z0-9-]{1,19}$/;

async function privateRoot(input) {
  const resolved = await fs.realpath(input);
  const info = await fs.lstat(input);
  if (!info.isDirectory() || path.dirname(resolved) !== await fs.realpath(os.tmpdir())
    || !/^ficus-migration-[a-z0-9-]{8,80}$/.test(path.basename(resolved))
    || (process.platform !== 'win32' && (info.mode & 0o077) !== 0)) throw new Error('private_root_required');
  return resolved;
}

async function readFile(root, name, optional = false, limit = bytesLimit) {
  const file = path.join(root, name);
  let info;
  try { info = await fs.lstat(file); }
  catch (error) { if (optional && error.code === 'ENOENT') return null; throw error; }
  if (!info.isFile() || await fs.realpath(file) !== file || info.nlink !== 1 || info.size > limit
    || (process.platform !== 'win32' && (info.mode & 0o077) !== 0)) throw new Error('private_input_file_required');
  return fs.readFile(file, 'utf8');
}

function takeRows(text, required, optional = []) {
  if (text === null || text === '') return [];
  if (!text.endsWith('\n')) throw new Error('incomplete_supplement');
  return text.slice(0, -1).split('\n').map(line => {
    const row = JSON.parse(line);
    if (!row || typeof row !== 'object' || Array.isArray(row)
      || required.some(key => !Object.hasOwn(row, key))
      || Object.keys(row).some(key => !required.includes(key) && !optional.includes(key))) throw new Error('unexpected_supplement_fields');
    return row;
  });
}

async function pack(backup, output) {
  if (process.env.FICUS_SQL_TESTS !== 'isolated') throw new Error('isolated_mode_required');
  const source = await privateRoot(backup);
  const target = await privateRoot(output);
  if (source === target || (await fs.readdir(target)).length) throw new Error('empty_distinct_output_required');
  const integrity = JSON.parse(await readFile(source, 'integrity.json', false, 32768));
  if (!demoProject.test(integrity.projectId)) throw new Error('synthetic_project_required');
  const plantBytes = await readFile(source, 'plants.json');
  const historyBytes = await readFile(source, 'care-events.json', true);
  const historyIntegrity = await readFile(source, 'care-events-integrity.json', true, 32768);
  if ((historyBytes === null) !== (historyIntegrity === null)) throw new Error('history_pair_required');
  const verified = await verifyBackup(source, { requireHistory: historyBytes !== null });
  const digest = value => createHash('sha256').update(value).digest('hex');
  if (verified.sha256 !== digest(plantBytes) || (historyBytes !== null && verified.history.sha256 !== digest(historyBytes))) {
    throw new Error('verified_input_changed');
  }
  const plants = JSON.parse(plantBytes);
  const history = historyBytes === null ? null : JSON.parse(historyBytes);
  const identity = JSON.parse(await readFile(source, 'identity.json', false, 32768));
  if (Object.keys(identity).some(k => !['authCapturedAt', 'profiles'].includes(k))
    || typeof identity.authCapturedAt !== 'string' || !['complete', 'partial', 'unavailable'].includes(identity.profiles)) throw new Error('invalid_identity_metadata');
  const accounts = takeRows(await readFile(source, 'accounts.ndjson'), ['uid', 'email', 'emailVerified', 'disabled'], ['createdAt']);
  if (accounts.some(row => typeof row.email !== 'string' || !row.email.toLowerCase().trim().endsWith('.invalid'))) throw new Error('synthetic_account_required');
  const profiles = takeRows(await readFile(source, 'profiles.ndjson', true), ['uid'], ['timezone', 'preferences']);
  const photos = takeRows(await readFile(source, 'photos.ndjson', true), ['uid', 'plantId', 'variant', 'key', 'size', 'sha256']);
  const datasets = {
    accounts, profiles, plants: plants.documents.map(item => item.document),
    'care-events': history?.documents ?? [], photos,
  };
  const counts = Object.fromEntries(Object.entries(datasets).map(([name, rows]) => [name, rows.length]));
  if (Object.values(counts).reduce((sum, count) => sum + count, 0) > recordLimit
    || counts.plants !== verified.documentCount || (identity.profiles === 'unavailable' && counts.profiles)) throw new Error('snapshot_count_or_budget');
  const entries = Object.entries(datasets).map(([name, rows]) => [name, rows.map(row => stringify(row) + '\n').join('')]);
  if (entries.reduce((sum, [, contents]) => sum + Buffer.byteLength(contents), 0) > bytesLimit) throw new Error('snapshot_budget_exceeded');
  for (const [name, contents] of entries) {
    await fs.writeFile(path.join(target, name + '.ndjson'), contents, { flag: 'wx', mode: 0o600 });
  }
  await fs.writeFile(path.join(target, 'source.json'), JSON.stringify({
    format: 'ficus-firebase-mysql/v1', snapshotId: randomBytes(16).toString('hex'), projectId: integrity.projectId,
    readTime: verified.readTime, authCapturedAt: identity.authCapturedAt,
    coverage: { history: history ? 'complete' : 'unavailable', profiles: identity.profiles }, counts,
  }), { flag: 'wx', mode: 0o600 });
  return { counts };
}

if (require.main === module) {
  const args = process.argv.slice(2);
  Promise.resolve().then(() => {
    if (args.length !== 2) throw new Error('invalid_arguments');
    return pack(...args);
  }).then(result => console.log(JSON.stringify(result))).catch(() => {
    console.error('Synthetic snapshot packing failed. Inspect private inputs locally.');
    process.exitCode = 1;
  });
}
module.exports = { pack };
