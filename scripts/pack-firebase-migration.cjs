#!/usr/bin/env node
'use strict';
// Packs existing REST backups without opening network connections.
const fs = require('node:fs/promises');
const path = require('node:path');
const os = require('node:os');
const { createHash, randomBytes } = require('node:crypto');
const { isDeepStrictEqual } = require('node:util');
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

async function verifyTree(source, project, readTime) {
  const tree = JSON.parse(await readFile(source, 'collection-integrity.json'));
  if (tree.format !== 'ficus-firestore-tree/v1' || tree.project !== project || tree.readTime !== readTime
    || !Array.isArray(tree.collections)) throw new Error('capture_integrity_mismatch');
  const files = new Set();
  const collections = new Set();
  const care = new Map();
  const prefix = `projects/${project}/databases/(default)/documents/plants`;
  for (const item of tree.collections) {
    if (!/^(?:plants|collection-\d+)\.json$/.test(item.file) || files.has(item.file)
      || typeof item.collectionPath !== 'string' || collections.has(item.collectionPath)) throw new Error('capture_integrity_mismatch');
    files.add(item.file);
    collections.add(item.collectionPath);
    const bytes = await readFile(source, item.file);
    const data = JSON.parse(bytes);
    if (item.sha256 !== digest(bytes) || item.size !== Buffer.byteLength(bytes) || data.readTime !== readTime
      || !Array.isArray(data.documents) || data.documents.length !== item.count) throw new Error('capture_integrity_mismatch');
    if (item.file === 'plants.json') {
      if (item.collectionPath !== prefix || data.projectId !== project) throw new Error('capture_integrity_mismatch');
    } else {
      if (data.collectionPath !== item.collectionPath) throw new Error('capture_integrity_mismatch');
      const relative = item.collectionPath.startsWith(prefix + '/') ? item.collectionPath.slice(prefix.length + 1) : '';
      if (/^[^/]+\/careEvents$/.test(relative)) {
        for (const doc of data.documents) {
          if (care.has(doc.name)) throw new Error('capture_integrity_mismatch');
          care.set(doc.name, doc);
        }
      }
    }
  }
  return care;
}

async function verifyCapture(source, project, readTime, accountBytes, identity) {
  const auth = JSON.parse(await readFile(source, 'auth-integrity.json', false, 32768));
  if (auth.authCapturedAt !== identity.authCapturedAt
    || auth.bytes !== Buffer.byteLength(accountBytes) || auth.sha256 !== digest(accountBytes)
    || auth.records !== accountBytes.split('\n').length - 1) throw new Error('capture_integrity_mismatch');
  return verifyTree(source, project, readTime);
}

const digest = value => createHash('sha256').update(value).digest('hex');

async function pack(backup, output, { real = false } = {}) {
  if (!real && process.env.FICUS_SQL_TESTS !== 'isolated') throw new Error('isolated_mode_required');
  const checkRoot = real ? require('./capture-firebase-snapshot.cjs').privateRoot : privateRoot;
  const source = await checkRoot(backup);
  const target = await checkRoot(output);
  if (source === target || (await fs.readdir(target)).length) throw new Error('empty_distinct_output_required');
  const integrity = JSON.parse(await readFile(source, 'integrity.json', false, 32768));
  if (real ? (typeof integrity.projectId !== 'string' || demoProject.test(integrity.projectId)
    || !/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/.test(integrity.projectId)) : !demoProject.test(integrity.projectId)) {
    throw new Error('snapshot_project_mismatch');
  }
  const plantBytes = await readFile(source, 'plants.json');
  const historyBytes = await readFile(source, 'care-events.json', true);
  const historyIntegrity = await readFile(source, 'care-events-integrity.json', true, 32768);
  if ((historyBytes === null) !== (historyIntegrity === null)) throw new Error('history_pair_required');
  const verified = await verifyBackup(source, { requireHistory: historyBytes !== null });
  if (verified.sha256 !== digest(plantBytes) || (historyBytes !== null && verified.history.sha256 !== digest(historyBytes))) {
    throw new Error('verified_input_changed');
  }
  const plants = JSON.parse(plantBytes);
  const history = historyBytes === null ? null : JSON.parse(historyBytes);
  const identity = JSON.parse(await readFile(source, 'identity.json', false, 32768));
  if (Object.keys(identity).some(k => !['authCapturedAt', 'profiles'].includes(k))
    || typeof identity.authCapturedAt !== 'string' || !['complete', 'partial', 'unavailable'].includes(identity.profiles)) throw new Error('invalid_identity_metadata');
  const accountBytes = await readFile(source, 'accounts.ndjson');
  const accounts = takeRows(accountBytes, ['uid', 'email', 'emailVerified', 'disabled'], real ? ['createdAt', 'createdDate'] : ['createdAt']);
  if (real) {
    const care = await verifyCapture(source, integrity.projectId, plants.readTime, accountBytes, identity);
    if (!history || care.size !== history.documents.length
      || history.documents.some(doc => !isDeepStrictEqual(care.get(doc.name), doc))) throw new Error('archive_inventory_mismatch');
  } else if (accounts.some(row => typeof row.email !== 'string' || !row.email.toLowerCase().trim().endsWith('.invalid'))) {
    throw new Error('synthetic_account_required');
  }
  const profiles = takeRows(await readFile(source, 'profiles.ndjson', true), ['uid'], ['timezone', 'preferences']);
  const photos = takeRows(await readFile(source, 'photos.ndjson', true), ['uid', 'plantId', 'variant', 'key', 'size', 'sha256']);
  if (real) {
    const auth = JSON.parse(await readFile(source, 'auth-integrity.json', false, 32768));
    const selectionBytes = await readFile(source, 'selection.json', true, 32768);
    if (auth.method === 'owner_attested_console_record' || selectionBytes !== null) {
      if (auth.method !== 'owner_attested_console_record' || selectionBytes === null) throw Error('manual_selection_required');
      const selection = JSON.parse(selectionBytes);
      const requiredBytes = await readFile(source, 'required-photos.ndjson');
      const required = takeRows(requiredBytes, ['uid', 'plantId', 'variant', 'key']);
      const identityOf = row => stringify([row.uid, row.plantId, row.variant, row.key]);
      if (selection.format !== 'ficus-owner-selection/v1' || selection.readTime !== plants.readTime
        || selection.derived.plantsSha256 !== verified.sha256 || selection.derived.archiveSha256 !== verified.history.sha256
        || selection.derived.treeSha256 !== digest(await readFile(source, 'collection-integrity.json'))
        || selection.derived.photosSha256 !== digest(requiredBytes)
        || accounts.length !== 1 || accounts[0].uid !== selection.uid
        || profiles.length !== 1 || profiles[0].uid !== selection.uid
        || plants.documents.some(row => row.document.fields?.userId?.stringValue !== selection.uid)
        || history.documents.some(doc => doc.fields?.userId?.stringValue !== selection.uid)
        || required.some(row => row.uid !== selection.uid)
        || !isDeepStrictEqual(photos.map(identityOf).sort(), required.map(identityOf).sort())) throw Error('manual_selection_conflict');
    } else if (accounts.some(row => Object.hasOwn(row, 'createdDate'))) throw Error('manual_selection_required');
  }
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
    readTime: plants.readTime, authCapturedAt: identity.authCapturedAt,
    coverage: { history: history ? 'complete' : 'unavailable', profiles: identity.profiles }, counts,
  }), { flag: 'wx', mode: 0o600 });
  return { counts };
}

if (require.main === module) {
  const args = process.argv.slice(2);
  const real = args[0] === '--private-snapshot';
  if (real) args.shift();
  Promise.resolve().then(() => {
    if (args.length !== 2) throw new Error('invalid_arguments');
    return pack(args[0], args[1], { real });
  }).then(result => console.log(JSON.stringify(result))).catch(() => {
    console.error('Snapshot packing failed. Inspect private inputs locally.');
    process.exitCode = 1;
  });
}
module.exports = { pack, verifyTree, readFile };
