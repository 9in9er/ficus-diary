const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const os = require('node:os');
const { createHash } = require('node:crypto');
const { snapshotDigest, validateReceipt, prepareReceipt } = require('../../scripts/regru-migration-state.cjs');
const { exportPlants } = require('../../scripts/backup-firestore.cjs');
const { runFreeze } = require('../../scripts/regru-freeze.cjs');
const { completeBackup, verifyCompleteBackup } = require('../../scripts/backup-firestore-complete.cjs');
async function root(t) {
  const value = await fs.mkdtemp(path.join(os.tmpdir(), 'ficus-migration-state-'));
  t.after(async () => { assert.equal(path.dirname(value), path.resolve(os.tmpdir())); assert.ok(path.basename(value).startsWith('ficus-migration-state-')); await fs.rm(value, { recursive: true, force: true }); });
  return value;
}
const now = Date.parse('2026-12-08T12:00:00Z');
const key = `plants/${createHash('sha256').update('owner').digest('hex')}/plant-1/photos/12345678-1234-1234-1234-123456789abc.webp`;
test('copy receipt requires a frozen, recent, independently verified snapshot and wait for old PUT URLs', async (t) => {
  const directory = await root(t);
  const readTime = new Date(now - 1000).toISOString();
  const document = { name: 'projects/example-project/databases/(default)/documents/plants/plant-1', createTime: readTime, updateTime: readTime,
    fields: { userId: { stringValue: 'owner' }, photoKey: { stringValue: key } } };
  const backup = await exportPlants({ projectId: 'example-project', backupRoot: directory, readTime,
    read: async (kind) => kind === 'list' ? { documents: [document] } : [{ result: { aggregateFields: { documentCount: { integerValue: '1' } } } }] });
  const args = { directory: backup.directory, objects: [{ key, size: 12, etag: 'etag' }], projectId: 'example-project', now };
  const prepared = await prepareReceipt(args);
  assert.equal(prepared.freezeConfirmed, false);
  assert.throws(() => validateReceipt(prepared, { copying: true, now }));
  const freeze = { projectId: 'example-project', status: 'frozen', originalRuleset: 'original', frozenAt: new Date(now - 600000).toISOString(), oldOrigins: ['https://ficus-diary.ru', 'https://example.vercel.app'] };
  const receipt = await prepareReceipt({ ...args, freeze });
  assert.equal(validateReceipt(receipt, { copying: true, now }).documentCount, 1);
  for (const patch of [{ freezeConfirmed: false }, { frozenAt: new Date(now - 1000).toISOString() }, { createdAt: new Date(now - 7200000).toISOString() }, { projectId: '../other' }]) {
    assert.throws(() => validateReceipt({ ...receipt, ...patch }, { copying: true, now }));
  }
  await assert.rejects(prepareReceipt({ ...args, objects: [] }));
  await assert.rejects(prepareReceipt({ ...args, objects: [args.objects[0], args.objects[0]] }));
});
test('snapshot digest ignores listing order but detects metadata edits, deletion and additions', () => {
  const a = { id: 'one', document: { updateTime: '2026-12-08T11:00:00Z' } };
  const b = { id: 'two', document: { updateTime: '2026-12-08T11:01:00Z' } };
  assert.equal(snapshotDigest([a, b]), snapshotDigest([b, a]));
  assert.notEqual(snapshotDigest([a, b]), snapshotDigest([a]));
  assert.notEqual(snapshotDigest([a, b]), snapshotDigest([a, { ...b, document: { updateTime: '2026-12-08T11:02:00Z' } }]));
});
test('freeze preparation is read-only and an accessible old backend prevents any rules change', async (t) => {
  const stateFile = path.join(await root(t), 'state.json');
  let writes = 0;
  const rules = { getFirestoreRuleset: async () => ({ name: 'original', source: [{ name: 'firestore.rules', content: 'original rules' }] }),
    releaseFirestoreRulesetFromSource: async () => { writes++; } };
  await runFreeze({ mode: '--prepare', stateFile, rules, projectId: 'example-project' });
  assert.equal(writes, 0);
  await assert.rejects(runFreeze({ mode: '--freeze', stateFile, rules, projectId: 'example-project', origins: ['https://ficus-diary.ru', 'https://example.vercel.app'], fetchImpl: async () => ({ status: 405 }) }));
  assert.equal(writes, 0);
});
test('freeze and restore retain exact original rules and never restore over a concurrent change', async (t) => {
  const stateFile = path.join(await root(t), 'state.json');
  const original = { name: 'original', source: [{ name: 'firestore.rules', content: 'original rules' }] };
  let current = original;
  const rules = { getFirestoreRuleset: async () => current,
    releaseFirestoreRulesetFromSource: async (source) => (current = { name: 'frozen', source: [{ name: 'firestore.rules', content: source }] }),
    releaseFirestoreRuleset: async (name) => { assert.equal(name, 'original'); current = original; } };
  const options = { stateFile, rules, projectId: 'example-project', origins: ['https://ficus-diary.ru', 'https://example.vercel.app'], fetchImpl: async () => ({ status: 403 }) };
  await runFreeze({ ...options, mode: '--prepare' });
  await runFreeze({ ...options, mode: '--freeze' });
  assert.equal(current.name, 'frozen');
  const frozen = stateFile + '.frozen.json';
  current = { name: 'concurrent', source: [] };
  await assert.rejects(runFreeze({ ...options, stateFile: frozen, mode: '--restore' }));
  current = JSON.parse(await fs.readFile(frozen, 'utf8'));
  current = { name: current.frozenRuleset };
  await runFreeze({ ...options, stateFile: frozen, mode: '--restore' });
  assert.equal(current.name, 'original');
});
test('data workflow cannot receive source credentials or copy photographs', async () => {
  const yaml = require('js-yaml');
  const workflow = yaml.load(await fs.readFile(path.resolve(__dirname, '../../.github/workflows/regru-data.yml'), 'utf8'));
  assert.deepEqual(workflow.on.push.branches, ['feature/regru-migration']);
  assert.equal(workflow.on.pull_request, undefined);
  const transfer = workflow.jobs.data.steps.find(x => x.name === 'Prepare private receiver and check target');
  assert.ok(!Object.keys(transfer.env).some(x => /YANDEX|RECEIPT|COPY_REQUESTED/.test(x)));
  assert.equal(workflow.jobs.data.if.trim(), "github.event.head_commit.message == 'migration: preflight REG.RU data transfer'");
  assert.match(transfer.run, /bash scripts\/check-regru-data-target\.sh/);
});
test('complete backup includes transient collections at one readTime and rejects unbacked subcollections', async (t) => {
  const directory = await root(t), readTime = new Date(now).toISOString();
  const primary = { name: 'projects/example-project/databases/(default)/documents/plants/one', createTime: readTime, updateTime: readTime, fields: {} };
  const ticket = { name: 'projects/example-project/databases/(default)/documents/_photoUploads/ticket', createTime: readTime, updateTime: readTime, fields: { size: { integerValue: '123' } } };
  const make = async () => exportPlants({ projectId: 'example-project', backupRoot: directory, readTime,
    read: async (kind) => kind === 'list' ? { documents: [primary] } : [{ result: { aggregateFields: { documentCount: { integerValue: '1' } } } }] });
  const read = async (kind, data) => {
    assert.equal(data.readTime, readTime);
    if (kind === 'collections') return { collectionIds: ['plants', '_photoUploads'] };
    if (kind === 'documents') return { documents: data.collection === 'plants' ? [primary] : [ticket] };
    if (kind === 'count') return [{ result: { aggregateFields: { documentCount: { integerValue: '1' } } } }];
    if (kind === 'children') return {};
    throw Error('Unexpected non-read operation');
  };
  const first = await make();
  const result = await completeBackup({ directory: first.directory, projectId: 'example-project', read });
  assert.equal(result.documentCount, 2); assert.equal(result.collections, 2);
  assert.equal((await verifyCompleteBackup(first.directory)).verified, true);
  await fs.appendFile(path.join(first.directory, 'collection-001.json'), 'x');
  await assert.rejects(verifyCompleteBackup(first.directory));
  const second = await make();
  await assert.rejects(completeBackup({ directory: second.directory, projectId: 'example-project', read: (kind, data) => kind === 'children' ? { collectionIds: ['unbacked'] } : read(kind, data) }));
  await assert.rejects(fs.stat(path.join(second.directory, 'complete-integrity.json')), { code: 'ENOENT' });
});
