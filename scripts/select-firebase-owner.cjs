#!/usr/bin/env node
'use strict';

const fs = require('node:fs/promises');
const path = require('node:path');
const { createHash } = require('node:crypto');
const { isDeepStrictEqual } = require('node:util');
const { privateRoot } = require('./capture-firebase-snapshot.cjs');
const { verifyBackup } = require('./verify-firestore-backup.cjs');
const { verifyTree, readFile } = require('./pack-firebase-migration.cjs');
const { stringify, inspectBackup, ARRAY_START } = require('./firestore-backup-format.cjs');
const hash = value => createHash('sha256').update(value).digest('hex');
const write = (root, file, value) => fs.writeFile(path.join(root, file), value, { flag: 'wx', mode: 0o600 });
const line = value => stringify(value) + '\n';

async function selectOwner(source, target, uid) {
  if (typeof uid !== 'string' || !uid || uid.length > 128 || /[\x00-\x1f/]/.test(uid)) throw Error('invalid_owner');
  if (source === target || (await fs.readdir(target)).length) throw Error('empty_distinct_output_required');
  const verified = await verifyBackup(source, { requireHistory: true });
  const full = JSON.parse(await readFile(source, 'plants.json'));
  const history = JSON.parse(await readFile(source, 'care-events.json'));
  const { projectId, readTime, documents, documentCount, ...header } = full;
  const tree = await verifyTree(source, projectId, readTime);
  if (tree.size !== history.documents.length || history.documents.some(doc => !isDeepStrictEqual(tree.get(doc.name), doc))) throw Error('archive_inventory_mismatch');
  const prefix = `projects/${projectId}/databases/(default)/documents/plants/`;
  const selected = documents.filter(row => row.document.fields?.userId?.stringValue === uid);
  if (!selected.length) throw Error('owner_not_found');
  const names = new Set(selected.map(row => row.document.name));
  const events = history.documents.filter(doc => {
    const parent = doc.name.split('/careEvents/')[0];
    const owned = doc.fields?.userId?.stringValue === uid;
    if (names.has(parent) !== owned || (owned && doc.fields?.plantId?.stringValue !== parent.slice(prefix.length))) throw Error('owner_archive_conflict');
    return owned;
  });
  const photos = [];
  const keys = new Set();
  const counts = { plants: selected.length, collection: 0, wishlist: 0, collectionTrash: 0, wishlistTrash: 0, hidden: 0, sold: 0, notes: 0, operationalEntries: 0, archive: events.length, tombstones: 0, externalPhotoFields: 0 };
  for (const { id, document } of selected) {
    const f = document.fields;
    const present = field => f[field] !== undefined && f[field]?.nullValue === undefined && f[field]?.stringValue !== '';
    const wish = f.isWishlisted?.booleanValue === true;
    counts[present('deletedAt') ? (wish ? 'wishlistTrash' : 'collectionTrash') : (wish ? 'wishlist' : 'collection')]++;
    if (f.hidden?.booleanValue === true) counts.hidden++;
    if (present('soldAt')) counts.sold++;
    counts.notes += f.notes?.arrayValue?.values?.length ?? 0;
    for (const field of ['wateringLog', 'fertilizingLog', 'soilCheckLog']) counts.operationalEntries += f[field]?.arrayValue?.values?.length ?? 0;
    if (/^https?:\/\//i.test(f.photo?.stringValue ?? '')) counts.externalPhotoFields++;
    for (const [field, variant] of [['photoKey', 'original'], ['photoThumbKey', 'thumbnail']]) {
      if (!present(field)) continue;
      const key = f[field].stringValue;
      const canonical = typeof key === 'string' && key.replace(/^legacy\//, 'plants/');
      if (!canonical || !/^plants\/[a-f0-9]{64}\/[A-Za-z0-9_-]{1,128}\/photos\/[a-f0-9-]{36}\.webp$/.test(canonical)
        || !canonical.startsWith(`plants/${hash(uid)}/${id}/photos/`)) throw Error('owner_photo_conflict');
      photos.push({ uid, plantId: id, variant, key });
      keys.add(canonical);
    }
  }
  counts.tombstones = events.filter(doc => doc.fields?.deleted?.booleanValue === true).length;
  counts.photoReferences = photos.length;
  counts.photoFiles = keys.size;
  const plantText = stringify({ ...header, projectId, readTime }).slice(0, -1) + ARRAY_START + '\n'
    + selected.map((row, i) => (i ? ',' : '') + line(row)).join('') + '],"documentCount":' + selected.length + '}\n';
  await write(target, 'plants.json', plantText);
  const info = await inspectBackup(path.join(target, 'plants.json'));
  await write(target, 'integrity.json', line({ ...info, file: 'plants.json', sourceCount: selected.length }));
  const archiveText = line({ ...history, documents: events, documentCount: events.length });
  await write(target, 'care-events.json', archiveText);
  await write(target, 'care-events-integrity.json', line({ file: 'care-events.json', readTime, documentCount: events.length, sourceCount: events.length, sha256: hash(archiveText) }));
  const collections = [{ collectionPath: prefix.slice(0, -1), file: 'plants.json', count: selected.length, missingParents: 0, size: Buffer.byteLength(plantText), sha256: hash(plantText) }];
  const group = new Map();
  for (const event of events) {
    const collectionPath = event.name.slice(0, event.name.lastIndexOf('/'));
    if (!group.has(collectionPath)) group.set(collectionPath, []);
    group.get(collectionPath).push(event);
  }
  for (const [collectionPath, documents] of group) {
    const file = 'collection-' + collections.length + '.json';
    const text = line({ readTime, collectionPath, documents });
    await write(target, file, text);
    collections.push({ collectionPath, file, count: documents.length, missingParents: 0, size: Buffer.byteLength(text), sha256: hash(text) });
  }
  await write(target, 'collection-integrity.json', line({ format: 'ficus-firestore-tree/v1', project: projectId, readTime, collections }));
  await write(target, 'required-photos.ndjson', photos.map(line).join(''));
  const derived = await verifyBackup(target, { requireHistory: true });
  const derivedTree = await verifyTree(target, projectId, readTime);
  if (derived.documentCount !== selected.length || derivedTree.size !== events.length) throw Error('derived_count_mismatch');
  await write(target, 'selection.json', line({ format: 'ficus-owner-selection/v1', uid, readTime, counts,
    parent: { plantsSha256: verified.sha256, archiveSha256: verified.history.sha256,
      treeSha256: hash(await readFile(source, 'collection-integrity.json')) },
    derived: { plantsSha256: derived.sha256, archiveSha256: derived.history.sha256,
      treeSha256: hash(await readFile(target, 'collection-integrity.json')), photosSha256: hash(photos.map(line).join('')) } }));
  return counts;
}

async function manualAccount(root, account, preferences) {
  const selection = JSON.parse(await readFile(root, 'selection.json'));
  if (!account || typeof account !== 'object' || Object.keys(account).some(k => !['uid','email','emailVerified','disabled','createdAt','createdDate'].includes(k))
    || account.uid !== selection.uid || typeof account.email !== 'string' || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(account.email)
    || typeof account.emailVerified !== 'boolean' || typeof account.disabled !== 'boolean'
    || (account.createdAt !== undefined && (typeof account.createdAt !== 'string'
      || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?Z$/.test(account.createdAt) || !Number.isFinite(Date.parse(account.createdAt))))
    || (account.createdDate !== undefined && (account.createdAt !== undefined || typeof account.createdDate !== 'string'
      || !/^\d{4}-\d{2}-\d{2}$/.test(account.createdDate) || !Number.isFinite(Date.parse(account.createdDate))
      || new Date(account.createdDate).toISOString().slice(0,10) !== account.createdDate))) throw Error('manual_account_invalid');
  if (!preferences || typeof preferences !== 'object' || Array.isArray(preferences)) throw Error('manual_preferences_invalid');
  const allowed = { plantsSortMode: ['date','name','watering','check'], wishlistSortMode: ['date','name','watering'],
    plantsGridColumns: [2,3,4,5,8], wishlistGridColumns: [2,3,4,5], plantsMobileCompact: [true,false] };
  if (Object.entries(preferences).some(([k,v]) => !Object.hasOwn(allowed,k) || !allowed[k].includes(v))) throw Error('manual_preferences_invalid');
  const capturedAt = new Date().toISOString();
  const accountBytes = line(account);
  for (const file of ['accounts.ndjson','identity.json','auth-integrity.json','profiles.ndjson']) {
    if (await fs.stat(path.join(root,file)).then(() => true, error => { if (error.code === 'ENOENT') return false; throw error; })) throw Error('manual_manifest_exists');
  }
  await write(root, 'accounts.ndjson', accountBytes);
  await write(root, 'profiles.ndjson', line({ uid: account.uid, timezone: 'Europe/Moscow', preferences }));
  await write(root, 'identity.json', line({ authCapturedAt: capturedAt, profiles: 'complete' }));
  await write(root, 'auth-integrity.json', line({ method: 'owner_attested_console_record', authCapturedAt: capturedAt,
    records: 1, bytes: Buffer.byteLength(accountBytes), sha256: hash(accountBytes) }));
  return { accounts: 1, profiles: 1, preferences: Object.keys(preferences).length };
}

async function main() {
  const [mode, source, target] = process.argv.slice(2);
  let input = '';
  for await (const chunk of process.stdin) {
    input += chunk;
    if (input.length > 16384) throw Error('input_limit');
  }
  if (mode === '--select-owner' && target) return selectOwner(await privateRoot(source), await privateRoot(target), input.trim());
  if (mode === '--manual-account' && !target) {
    const { account, preferences } = JSON.parse(input);
    return manualAccount(await privateRoot(source), account, preferences);
  }
  throw Error('invalid_arguments');
}
if (require.main === module) main().then(result => console.log(JSON.stringify(result))).catch(() => {
  console.error('Owner snapshot operation failed. Private inputs are withheld.');
  process.exitCode = 1;
});
module.exports = { selectOwner, manualAccount };
