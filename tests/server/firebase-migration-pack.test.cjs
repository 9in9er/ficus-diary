'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const os = require('node:os');
const { createHash, randomBytes } = require('node:crypto');
const { spawnSync } = require('node:child_process');
const { FORMAT, documentId } = require('../../scripts/firestore-backup-format.cjs');
const { captureAccounts, inventory } = require('../../scripts/capture-firebase-snapshot.cjs');
const { selectOwner, manualAccount } = require('../../scripts/select-firebase-owner.cjs');

const script = path.resolve(__dirname, '../../scripts/pack-firebase-migration.cjs');
const hash = data => createHash('sha256').update(data).digest('hex');
const write = (dir, name, data) => fs.writeFile(path.join(dir, name), data, { mode: 0o600 });
const line = data => JSON.stringify(data) + '\n';
const projectId = 'demo-ficus-pack';
const readTime = '2026-12-10T00:00:00Z';
const prefix = `projects/${projectId}/databases/(default)/documents/plants/`;

test('Firestore-only capture still rejects a synthetic project before any cloud access', async t => {
  const { source } = await fixture(t);
  const command = path.resolve(__dirname, '../../scripts/capture-firebase-snapshot.cjs');
  const result = spawnSync(process.execPath, [command, '--approved-firestore-only', source], {
    env: { ...process.env, FIREBASE_PROJECT_ID: projectId }, encoding: 'utf8',
  });
  assert.equal(result.status, 1);
  assert.match(result.stderr, /Snapshot setup or local access failed/);
  assert.equal(result.stdout, '');
});

async function fixture(t) {
  const source = path.join(os.tmpdir(), 'ficus-migration-legacy-' + randomBytes(8).toString('hex'));
  const target = path.join(os.tmpdir(), 'ficus-migration-output-' + randomBytes(8).toString('hex'));
  await Promise.all([fs.mkdir(source, { mode: 0o700 }), fs.mkdir(target, { mode: 0o700 })]);
  t.after(() => Promise.all([source, target].map(dir => fs.rm(dir, { recursive: true, force: true }))));
  const meta = { format: FORMAT, projectId, databaseId: '(default)', collection: 'plants', readTime };
  const doc = { name: prefix + 'fixture', createTime: readTime, updateTime: readTime,
    fields: { userId: { stringValue: 'owner' }, name: { stringValue: 'Синтетическое растение' }, price: { integerValue: '1000000000000' } } };
  const plants = JSON.stringify(meta).slice(0, -1) + ',"documents":[\n'
    + line({ id: documentId(doc, projectId), document: doc }) + '],"documentCount":1}\n';
  const event = { name: prefix + 'fixture/careEvents/watering_20261208', createTime: readTime, updateTime: readTime,
    fields: { type: { stringValue: 'watering' }, at: { stringValue: '2026-12-08' }, deleted: { booleanValue: true },
      userId: { stringValue: 'owner' }, plantId: { stringValue: 'fixture' } } };
  const archive = line({ projectId, readTime, collectionGroup: 'careEvents', documents: [event], documentCount: 1 });
  await Promise.all([
    write(source, 'plants.json', plants),
    write(source, 'integrity.json', line({ ...meta, file: 'plants.json', jsonValid: true, documentCount: 1, sourceCount: 1,
      sizeBytes: Buffer.byteLength(plants), sha256: hash(plants) })),
    write(source, 'care-events.json', archive),
    write(source, 'care-events-integrity.json', line({ file: 'care-events.json', readTime, documentCount: 1, sourceCount: 1, sha256: hash(archive) })),
    write(source, 'identity.json', line({ authCapturedAt: readTime, profiles: 'unavailable' })),
    write(source, 'accounts.ndjson', line({ uid: 'owner', email: 'owner@example.invalid', emailVerified: false, disabled: false })),
  ]);
  return { source, target, doc, event };
}

function pack(source, target) {
  return spawnSync(process.execPath, [script, source, target], {
    env: { ...process.env, FICUS_SQL_TESTS: 'isolated' }, encoding: 'utf8',
  });
}

test('owner selection preserves only matching plants and archive, with an attested calendar date', async t => {
  const { source, target, doc, event } = await fixture(t);
  const other = { ...doc, name: prefix + 'other', fields: { ...doc.fields, userId: { stringValue: 'friend' } } };
  const otherEvent = { ...event, name: prefix + 'other/careEvents/watering_20261208',
    fields: { ...event.fields, userId: { stringValue: 'friend' }, plantId: { stringValue: 'other' } } };
  const meta = { format: FORMAT, projectId, databaseId: '(default)', collection: 'plants', readTime };
  const plants = JSON.stringify(meta).slice(0, -1) + ',"documents":[\n'
    + line({ id: 'fixture', document: doc }) + ',' + line({ id: 'other', document: other }) + '],"documentCount":2}\n';
  const archive = line({ projectId, readTime, collectionGroup: 'careEvents', documents: [event, otherEvent], documentCount: 2 });
  await write(source, 'plants.json', plants);
  await write(source, 'integrity.json', line({ ...meta, file: 'plants.json', jsonValid: true, documentCount: 2, sourceCount: 2,
    sizeBytes: Buffer.byteLength(plants), sha256: hash(plants) }));
  await write(source, 'care-events.json', archive);
  await write(source, 'care-events-integrity.json', line({ file: 'care-events.json', readTime, documentCount: 2, sourceCount: 2, sha256: hash(archive) }));
  const collections = [{ collectionPath: prefix.slice(0, -1), file: 'plants.json', count: 2, size: Buffer.byteLength(plants), sha256: hash(plants) }];
  for (const [i, doc] of [event, otherEvent].entries()) {
    const collectionPath = doc.name.slice(0, doc.name.lastIndexOf('/'));
    const file = 'collection-' + i + '.json';
    const contents = line({ readTime, collectionPath, documents: [doc] });
    await write(source, file, contents);
    collections.push({ collectionPath, file, count: 1, size: Buffer.byteLength(contents), sha256: hash(contents) });
  }
  await write(source, 'collection-integrity.json', line({ format: 'ficus-firestore-tree/v1', project: projectId, readTime, collections }));
  const counts = await selectOwner(source, target, 'owner');
  assert.equal(counts.plants, 1);
  assert.equal(counts.archive, 1);
  assert.deepEqual(JSON.parse(await fs.readFile(path.join(target, 'plants.json'), 'utf8')).documents, [{ id:'fixture', document:doc }]);
  assert.deepEqual(JSON.parse(await fs.readFile(path.join(target, 'care-events.json'), 'utf8')).documents, [event]);
  assert.equal(await fs.readFile(path.join(source, 'plants.json'), 'utf8'), plants);
  const account = { uid: 'owner', email: 'owner@example.invalid', emailVerified: false, disabled: false, createdDate: '2025-12-10' };
  await assert.rejects(manualAccount(target, { ...account, uid: 'friend' }, {}), /manual_account_invalid/);
  await assert.rejects(manualAccount(target, { ...account, passwordHash: 'synthetic-placeholder' }, {}), /manual_account_invalid/);
  await assert.rejects(manualAccount(target, { ...account, createdDate: '2025-02-31' }, {}), /manual_account_invalid/);
  await manualAccount(target, account, {});
  assert.deepEqual(JSON.parse(await fs.readFile(path.join(target, 'accounts.ndjson'), 'utf8')), account);
  assert.deepEqual(JSON.parse(await fs.readFile(path.join(target, 'profiles.ndjson'), 'utf8')), { uid:'owner', timezone:'Europe/Moscow', preferences:{} });
});

test('packs verified REST plants and archive with exact typed values and separate identity inventory', async t => {
  const { source, target, doc, event } = await fixture(t);
  const result = pack(source, target);
  assert.equal(result.status, 0, result.stderr);
  assert.deepEqual(JSON.parse(await fs.readFile(path.join(target, 'plants.ndjson'), 'utf8')), doc);
  assert.deepEqual(JSON.parse(await fs.readFile(path.join(target, 'care-events.ndjson'), 'utf8')), event);
  const metadata = JSON.parse(await fs.readFile(path.join(target, 'source.json'), 'utf8'));
  assert.equal(metadata.readTime, readTime);
  assert.deepEqual(metadata.coverage, { history: 'complete', profiles: 'unavailable' });
  assert.deepEqual(metadata.counts, { accounts: 1, profiles: 0, plants: 1, 'care-events': 1, photos: 0 });
  assert.equal(pack(source, target).status, 1);
});

test('refuses Auth fields outside the allowlist and leaves destination empty', async t => {
  const { source, target } = await fixture(t);
  await write(source, 'accounts.ndjson', line({
    uid: 'owner', email: 'owner@example.invalid', emailVerified: false, disabled: false, passwordHash: 'synthetic-placeholder',
  }));
  assert.equal(pack(source, target).status, 1);
  assert.deepEqual(await fs.readdir(target), []);
});

test('refuses modified archive or unpaired history manifest', async t => {
  const { source, target } = await fixture(t);
  await fs.appendFile(path.join(source, 'care-events.json'), ' ');
  assert.equal(pack(source, target).status, 1);
  await fs.unlink(path.join(source, 'care-events-integrity.json'));
  assert.equal(pack(source, target).status, 1);
  assert.deepEqual(await fs.readdir(target), []);
});

test('Auth checks IAM before listing and masks every page before storing account attributes', async t => {
  const { target } = await fixture(t);
  const usersGet = 'firebaseauth.users.get';
  const forbidden = ['firebaseauth.configs.getHashConfig', 'firebaseauth.users.create',
    'firebaseauth.users.update', 'firebaseauth.users.delete'];
  let requests = 0;
  for (const permission of forbidden) {
    await assert.rejects(captureAccounts(projectId, async (_, body) => {
      requests++;
      assert.deepEqual(body.permissions, [usersGet, ...forbidden]);
      return { permissions: [usersGet, permission] };
    }, target), /auth_read_permission_required/);
  }
  assert.equal(requests, forbidden.length);
  assert.deepEqual(await fs.readdir(target), []);
  const read = async (url, body) => {
    if (body) return { permissions: [usersGet] };
    assert.equal(url.searchParams.get('fields'), 'nextPageToken,users(localId,email,emailVerified,disabled,createdAt)');
    if (url.searchParams.get('nextPageToken')) return { users: [{ localId: 'without-email' }] };
    return { users: [{ localId: 'owner', email: 'owner@example.invalid', createdAt: '1000' }], nextPageToken: 'next' };
  };
  const result = await captureAccounts(projectId, read, target);
  assert.equal(result.records, 2);
  const stored = await fs.readFile(path.join(target, 'accounts.ndjson'), 'utf8');
  assert.deepEqual(stored.trim().split('\n').map(JSON.parse), [
    { uid: 'owner', email: 'owner@example.invalid', emailVerified: false, disabled: false, createdAt: '1970-01-01T00:00:01.000Z' },
    { uid: 'without-email', email: null, emailVerified: false, disabled: false },
  ]);
  assert.equal(result.sha256, hash(stored));
});

test('Auth rejects a response that contains fields outside the server projection', async t => {
  const { target } = await fixture(t);
  await assert.rejects(captureAccounts(projectId, async (_, body) => body
    ? { permissions: ['firebaseauth.users.get'] }
    : { users: [{ localId: 'owner', passwordHash: 'synthetic-placeholder' }] }, target), /auth_projection_mismatch/);
  assert.deepEqual(await fs.readdir(target), []);
});

test('tree capture checks all nested collections including descendants with a missing parent', async t => {
  const { source, doc, event } = await fixture(t);
  const resource = prefix.slice(0, -'/plants/'.length);
  const sparse = prefix + 'deleted';
  const nestedDoc = { ...event, name: sparse + '/other/child' };
  const children = new Map([[resource, ['plants']], [doc.name, ['careEvents']], [sparse, ['other']]]);
  const documents = new Map([
    [resource + '/plants', [doc, { name: sparse }]], [doc.name + '/careEvents', [event]], [sparse + '/other', [nestedDoc]],
  ]);
  const read = async (url, body) => {
    url = new URL(url);
    const address = decodeURIComponent(url.pathname.slice('/v1/'.length));
    assert.equal(body?.readTime ?? url.searchParams.get('readTime'), readTime);
    if (address.endsWith(':listCollectionIds')) return { collectionIds: children.get(address.split(':')[0]) ?? [] };
    if (address.endsWith(':runAggregationQuery')) {
      const target = address.split(':')[0] + '/' + body.structuredAggregationQuery.structuredQuery.from[0].collectionId;
      const count = documents.get(target).filter(d => d.createTime).length;
      return [{ result: { aggregateFields: { documentCount: { integerValue: String(count) } } } }];
    }
    return { documents: documents.get(address) };
  };
  const result = await inventory(projectId, readTime, read, source, 1);
  assert.equal(result.length, 3);
  assert.equal(result[0].missingParents, 1);
  const nested = result.find(item => item.collectionPath === sparse + '/other');
  const bytes = await fs.readFile(path.join(source, nested.file));
  assert.equal(nested.sha256, hash(bytes));
  assert.deepEqual(JSON.parse(bytes).documents, [nestedDoc]);
});
