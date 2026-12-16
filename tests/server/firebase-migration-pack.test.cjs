'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const os = require('node:os');
const { createHash, randomBytes } = require('node:crypto');
const { spawnSync } = require('node:child_process');
const { FORMAT, documentId } = require('../../scripts/firestore-backup-format.cjs');

const script = path.resolve(__dirname, '../../scripts/pack-firebase-migration.cjs');
const hash = data => createHash('sha256').update(data).digest('hex');
const write = (dir, name, data) => fs.writeFile(path.join(dir, name), data, { mode: 0o600 });
const line = data => JSON.stringify(data) + '\n';
const projectId = 'demo-ficus-pack';
const readTime = '2026-12-10T00:00:00Z';
const prefix = `projects/${projectId}/databases/(default)/documents/plants/`;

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

test('packs verified REST plants and archive with exact typed values and separate identity inventory', async t => {
  const { source, target, doc, event } = await fixture(t);
  const result = pack(source, target);
  assert.equal(result.status, 0, result.stderr);
  assert.deepEqual(JSON.parse(await fs.readFile(path.join(target, 'plants.ndjson'), 'utf8')), doc);
  assert.deepEqual(JSON.parse(await fs.readFile(path.join(target, 'care-events.ndjson'), 'utf8')), event);
  const metadata = JSON.parse(await fs.readFile(path.join(target, 'source.json'), 'utf8'));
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
