const { before, after, beforeEach, test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { initializeTestEnvironment, assertSucceeds, assertFails } = require('@firebase/rules-unit-testing');
const { collection, doc, addDoc, setDoc, updateDoc, deleteDoc, deleteField,
  getDoc, getDocs, query, where, runTransaction, writeBatch, setLogLevel } = require('firebase/firestore');
const { initializeApp, deleteApp } = require('firebase-admin/app');
const { getFirestore } = require('firebase-admin/firestore');
const { createPhotoService } = require('../../server/photos.cjs');
const { plantPrefix, ownsPhotoKey } = require('../../server/storage.cjs');

// Hard fail instead of ever falling back to a real Firebase project or endpoint.
const PROJECT_ID = 'demo-ficus-diary-rules';
const host = process.env.FIRESTORE_EMULATOR_HOST;
if (!host || !/^(127\.0\.0\.1|localhost):\d+$/.test(host)) {
  throw new Error('Rules tests require a local FIRESTORE_EMULATOR_HOST. Run npm run test:rules.');
}
if (process.env.GCLOUD_PROJECT && process.env.GCLOUD_PROJECT !== PROJECT_ID) {
  throw new Error('Rules tests must use the isolated demo project. Run npm run test:rules.');
}

const DATE = '2026-11-20T10:00:00.000Z';
const base = () => ({
  name: 'Фикус', acquiredAt: '2026-11-20', wateringLog: [], fertilizingLog: [], notes: [],
  userId: 'alice', createdAt: DATE, pinned: false, hidden: false, deletedAt: null,
});
const wish = () => ({
  name: 'Монстера', description: 'Большие листья', price: '1000 ₽', links: ['https://example.com/plant'],
  isWishlisted: true, userId: 'alice', createdAt: DATE, deletedAt: null, hidden: false, pinned: false,
});
const legacy = () => ({ ...base(), photo: 'data:image/jpeg;base64,bGVnYWN5', historicalField: 'preserve' });
const key = `${plantPrefix('alice', 'plant')}photos/12345678-1234-1234-1234-123456789abc.webp`;
let env;
let adminApp;
let admin;
const client = (uid = 'alice') => uid ? env.authenticatedContext(uid).firestore() : env.unauthenticatedContext().firestore();
const plantRef = (db = client(), id = 'plant') => doc(db, 'plants', id);
const seed = (value = legacy(), id = 'plant') => admin.collection('plants').doc(id).set(value);

function historyService(db = client()) {
  const { loadClient } = require('../helpers/load-client.cjs');
  return loadClient(resolve(__dirname, '../../src/services/careHistory.js'), { [resolve(__dirname, '../../src/firebase.js')]: { db } });
}
test('the private rollout gate blocks stale clients before migration without blocking new transactional clients', async () => {
  await seed();
  await admin.doc('_careHistoryRollout/enforced').set({ enabled: true });
  await assertFails(updateDoc(plantRef(), { wateringLog: [DATE] }));
  await assertFails(setDoc(doc(client(), '_careHistoryRollout/enforced'), { enabled: false }));
  await assertFails(getDoc(doc(client(), '_careHistoryRollout/enforced')));
  await historyService().mutateCare('alice', 'plant', { kind: 'water', at: DATE });
  assert.equal((await admin.collection('plants/plant/careEvents').get()).size, 1);
});
test('enforced history rejects revision-only journal changes and mismatched archive payloads', async () => {
  await seed({ ...base(), wateringLog: [DATE] });
  await admin.doc('_careHistoryRollout/enforced').set({ enabled: true });
  for (const patch of [{ wateringLog: ['2026-12-10'] }, { fertilizingLog: [DATE] }, { wateringLog: [] },
    { soilCheckLog: [{ checkedAt: DATE, wateringAt: DATE, condition: 'wet' }] },
    { wateringCheckOverride: { until: '2026-12-12', wateringAt: DATE, reason: 'postponed', createdAt: DATE } }]) {
    await assertFails(updateDoc(plantRef(), { ...patch, careHistoryRevision: 1, careHistoryVersion: 1 }));
  }
  const db = client();
  await assertFails(runTransaction(db, async tx => {
    await tx.get(plantRef(db));
    tx.update(plantRef(db), { wateringLog: [DATE, '2026-12-10'], careHistoryRevision: 1, careHistoryVersion: 1 });
    tx.set(doc(db, 'plants/plant/careEvents/watering_20261210'), { type: 'fertilizing', at: '2026-12-10', plantId: 'plant', userId: 'alice', deleted: false });
  }));
  assert.deepEqual((await getDoc(plantRef())).data().wateringLog, [DATE]);
  await historyService().mutateCare('alice', 'plant', { kind: 'water', at: '2026-12-10T10:00:00.000Z' });
  await assertFails(updateDoc(plantRef(), { wateringLog: [], careHistoryRevision: 2, careHistoryVersion: 1 }));
});
test('care history atomically registers all types, links ready watering, survives replay and conflicting devices', async () => {
  await seed({ ...base(), wateringLog: [DATE], wateringSettings: { mode: 'fixed', fixedIntervalDays: 7 } });
  const service = historyService();
  const at = '2026-12-10T10:00:00.000Z';
  const operation = { kind: 'soil', at, action: { kind: 'check', wateringAt: DATE, condition: 'ready', water: true } };
  await service.mutateCare('alice', 'plant', operation).catch(error => { throw new Error('Ready + water: ' + error.code); });
  await service.mutateCare('alice', 'plant', operation);
  let saved = (await getDoc(plantRef())).data();
  assert.deepEqual(saved.wateringLog, [DATE, at]); assert.equal(saved.soilCheckLog.length, 1);
  await service.mutateCare('alice', 'plant', { kind: 'fertilize', at: '2026-12-10T11:00:00.000Z' }).catch(error => { throw new Error('Fertilize: ' + error.code); });
  await service.mutateCare('alice', 'plant', { kind: 'soil', at: '2026-12-10T12:00:00.000Z', action: { kind: 'postpone', wateringAt: at, days: 2 } }).catch(error => { throw new Error('Postpone: ' + error.code); });
  await Promise.all(['13', '14'].map(hour => service.mutateCare('alice', 'plant', { kind: 'water', at: `2026-12-10T${hour}:00:00.000Z` })));
  saved = (await getDoc(plantRef())).data(); assert.equal(saved.wateringLog.length, 4);
  const events = await admin.collection('plants/plant/careEvents').get();
  assert.equal(events.size, 7);
  const check = events.docs.map(d => d.data()).find(e => e.type === 'soilCheck');
  assert.equal(check.at, at); assert.equal(check.wateringAt, DATE);
  await assert.rejects(historyService(client('bob')).mutateCare('bob', 'plant', { kind: 'water', at }));
});

test('migration dry-run, duplicate/invalid handling and rerun preserve dates, tombstones and every plant section', async () => {
  const { migratePlant } = require('../../scripts/migrate-care-history.cjs');
  for (const [id, extra] of [['active', {}], ['trash', { deletedAt: DATE }], ['wish', { isWishlisted: true }], ['sold', { soldAt: '2026-12-01', salePrice: 1 }], ['hidden', { hidden: true }]]) {
    await seed({ ...base(), wateringLog: [DATE, DATE, 'bad'], fertilizingLog: ['2026-11-01'], ...extra }, id);
    const dry = await migratePlant(admin, id);
    assert.equal(dry.planned, 2); assert.equal(dry.migrated, 0); assert.equal(dry.invalid, 2);
    assert.equal((await admin.collection(`plants/${id}/careEvents`).get()).size, 0);
    const applied = await migratePlant(admin, id, { dryRun: false }); assert.equal(applied.migrated, 2);
    assert.equal((await migratePlant(admin, id, { dryRun: false })).skipped, 2);
    assert.deepEqual((await admin.doc(`plants/${id}`).get()).data().wateringLog, [DATE, DATE, 'bad']);
  }
  await admin.doc('plants/active/careEvents/watering_20261120100000000').update({ deleted: true });
  await migratePlant(admin, 'active', { dryRun: false });
  assert.equal((await admin.doc('plants/active/careEvents/watering_20261120100000000').get()).data().deleted, true);
});

test('deletion refills the bounded history, invalidates a linked override and cannot resurrect after migration', async () => {
  await seed({ ...base(), wateringLog: [], wateringSettings: { mode: 'fixed', fixedIntervalDays: 7 } });
  const service = historyService();
  for (let day = 1; day <= 10; day++) await service.mutateCare('alice', 'plant', { kind: 'water', at: `2026-12-${String(day).padStart(2, '0')}T10:00:00.000Z` });
  const entry = '2026-12-10T10:00:00.000Z';
  await service.mutateCare('alice', 'plant', { kind: 'soil', at: '2026-12-10T11:00:00.000Z', action: { kind: 'postpone', wateringAt: entry, days: 2 } });
  await service.mutateCare('alice', 'plant', { kind: 'delete', type: 'watering', entry, at: '2026-12-10T12:00:00.000Z' });
  const saved = (await getDoc(plantRef())).data();
  assert.equal(saved.wateringLog.length, 8); assert.equal(saved.wateringLog[0], '2026-12-02T10:00:00.000Z'); assert.equal(saved.wateringLog.at(-1), '2026-12-09T10:00:00.000Z'); assert.equal(saved.wateringCheckOverride, null);
  const { migratePlant } = require('../../scripts/migrate-care-history.cjs');
  await migratePlant(admin, 'plant', { dryRun: false });
  assert.equal((await admin.doc('plants/plant/careEvents/watering_20261210100000000').get()).data().deleted, true);
});

test('history queries paginate by stable document cursor, restrict owners and preserve events through lifecycle changes', async () => {
  await seed({ ...base(), wateringLog: [DATE] });
  const service = historyService();
  await service.mutateCare('alice', 'plant', { kind: 'water', at: '2026-12-01T10:00:00.000Z' });
  await seed({ ...base(), userId: 'bob' }, 'foreign');
  await historyService(client('bob')).mutateCare('bob', 'foreign', { kind: 'water', at: '2026-12-01T10:00:00.000Z' });
  const options = { uid: 'alice', from: '2026-01-01', to: '2027-01-01', size: 1 };
  const one = await service.loadHistoryPage(options), two = await service.loadHistoryPage({ ...options, cursor: one.cursor });
  assert.equal(one.events.length, 1); assert.equal(two.events.length, 1); assert.notEqual(one.events[0].id, two.events[0].id);
  await assert.rejects(service.loadHistoryPage({ ...options, uid: 'bob' }));
  for (const patch of [{ deletedAt: DATE }, { deletedAt: null }, { isWishlisted: true }, { isWishlisted: false }, { soldAt: '2026-12-01', salePrice: 1 }, { soldAt: null, salePrice: null }]) await updateDoc(plantRef(), patch);
  assert.equal((await service.loadHistoryPage({ ...options, plantId: 'plant', size: 50 })).events.length, 2);
  // Old clients fail safely once the parent is enrolled; no silent archive gaps.
  await assertFails(updateDoc(plantRef(), { wateringLog: ['2026-12-02'] }));
});

test('history schema rejects foreign parents, arbitrary fields, invalid types, dates, cycle links and unlocks', async () => {
  await seed();
  const event = { type: 'watering', at: DATE, userId: 'alice', plantId: 'plant', deleted: false };
  const save = async (value, db = client()) => runTransaction(db, async tx => {
    await tx.get(plantRef(db)); tx.update(plantRef(db), { careHistoryRevision: 1, careHistoryVersion: 1 });
    tx.set(doc(db, 'plants/plant/careEvents/watering_20261120100000000'), value);
  });
  for (const value of [{ ...event, type: 'other' }, { ...event, at: '2026-02-30' }, { ...event, plantId: 'foreign' }, { ...event, userId: 'bob' }, { ...event, extra: true }, { ...event, type: 'soilCheck', condition: 'ready', wateringAt: {} }]) await assertFails(save(value));
  await assertFails(save(event, client('bob'))); await assertSucceeds(save(event));
  await assertFails(updateDoc(doc(client(), 'plants/plant/careEvents/watering_20261120100000000'), { type: 'fertilizing' }));
  await assertFails(setDoc(doc(client(), 'plants/missing/careEvents/event'), event));
  await seed({ ...base(), _photoDeleting: true }); await assertFails(save(event));
});

test('bulk care uses real client transactions, preserves current fields and retries partial foreign-owner failures without duplicates', async () => {
  const { loadClient } = require('../helpers/load-client.cjs');
  const db = client();
  const { executeBulkCare } = loadClient(resolve(__dirname, '../../src/services/bulkCare.js'), { [resolve(__dirname, '../../src/firebase.js')]: { db } });
  const ids = Array.from({ length: 30 }, (_, i) => `bulk-${i}`);
  await Promise.all(ids.map((id, i) => seed({ ...base(), userId: i === 27 ? 'bob' : 'alice', wateringLog: [DATE], notes: ['preserve'] }, id)));
  const request = { ids, kind: 'water', at: '2026-12-09T12:00:00.000Z' };
  const first = await executeBulkCare('alice', request);
  assert.equal(first.succeeded.length, 25); assert.equal(first.failed.length, 5);
  assert.deepEqual((await admin.collection('plants').doc(ids[26]).get()).data().wateringLog, [DATE]);
  await admin.collection('plants').doc(ids[27]).update({ userId: 'alice' });
  const retry = await executeBulkCare('alice', { ...request, ids: first.failed });
  assert.equal(retry.succeeded.length, 5);
  // Retrying the whole operation is also safe after an ambiguous acknowledgement.
  await executeBulkCare('alice', request);
  for (const id of ids) {
    const saved = (await getDoc(plantRef(db, id))).data();
    assert.deepEqual(saved.wateringLog, [DATE, request.at]); assert.equal(saved.wateringCheckOverride, null); assert.deepEqual(saved.notes, ['preserve']);
    assert.equal((await admin.collection(`plants/${id}/careEvents`).get()).size, 2);
  }
});

test('a full five-plant group archives 8/8/32 legacy entries within atomic write and Rules limits', async () => {
  const { loadClient } = require('../helpers/load-client.cjs');
  const db = client();
  const { executeBulkCare } = loadClient(resolve(__dirname, '../../src/services/bulkCare.js'), { [resolve(__dirname, '../../src/firebase.js')]: { db } });
  const wateringLog = Array.from({ length: 8 }, (_, i) => `2026-11-${String(i + 1).padStart(2, '0')}`);
  const soilCheckLog = Array.from({ length: 32 }, (_, i) => ({ checkedAt: `2026-11-09T10:00:${String(i).padStart(2, '0')}.000Z`, wateringAt: wateringLog.at(-1), condition: 'wet' }));
  const ids = ['full0', 'full1', 'full2', 'full3', 'full4'];
  for (const id of ids) await seed({ ...base(), wateringLog, fertilizingLog: wateringLog, soilCheckLog }, id);
  const result = await executeBulkCare('alice', { kind: 'water', at: '2026-12-10T10:00:00.000Z', ids });
  assert.equal(result.succeeded.length, 5);
  for (const id of ids) assert.equal((await admin.collection(`plants/${id}/careEvents`).get()).size, 49);
});

test('migration racing a new care event retains both histories and soil cycle links', async () => {
  const { migratePlant } = require('../../scripts/migrate-care-history.cjs');
  const check = { checkedAt: '2026-11-21T10:00:00.000Z', condition: 'wet', wateringAt: DATE };
  await seed({ ...base(), wateringLog: [DATE], soilCheckLog: [check] });
  await Promise.all([migratePlant(admin, 'plant', { dryRun: false }), historyService().mutateCare('alice', 'plant', { kind: 'water', at: '2026-12-10T10:00:00.000Z' })]);
  const events = await admin.collection('plants/plant/careEvents').get(); assert.equal(events.size, 3);
  assert.equal(events.docs.map(d => d.data()).find(e => e.type === 'soilCheck').wateringAt, DATE);
  assert.equal((await getDoc(plantRef())).data().wateringLog.length, 2);
});
test('production runner algorithm defaults to dry-run, survives partial progress and stops on mismatched archive data', async () => {
  const { migrateCollection } = require('../../scripts/migrate-care-history-production.cjs');
  const { FieldPath } = require('firebase-admin/firestore');
  await seed({ ...base(), wateringLog: [DATE] }, 'a'); await seed({ ...base(), wateringLog: [DATE] }, 'b');
  let summary;
  const options = { FieldPath, onSummary: value => { summary = value; } };
  await migrateCollection(admin, options); assert.equal(summary.planned, 2); assert.equal(summary.migrated, 0);
  const { migratePlant } = require('../../scripts/migrate-care-history.cjs');
  await migratePlant(admin, 'a', { dryRun: false });
  await migrateCollection(admin, { ...options, dryRun: false }); assert.equal(summary.migrated, 1);
  await migrateCollection(admin, options); assert.equal(summary.planned, 0); assert.equal(summary.initialized, 2);
  await admin.doc('plants/b/careEvents/watering_20261120100000000').update({ at: '2026-11-21' });
  await assert.rejects(migrateCollection(admin, { ...options, dryRun: false })); assert.equal(summary.complete, false); assert.equal(summary.mismatched, 1);
});

test('bulk postponement rechecks visibility and forecast eligibility without changing logs or shortening a later date', async () => {
  const { loadClient } = require('../helpers/load-client.cjs');
  const db = client();
  const { executeBulkCare } = loadClient(resolve(__dirname, '../../src/services/bulkCare.js'), { [resolve(__dirname, '../../src/firebase.js')]: { db } });
  const ids = ['eligible', 'off', 'hidden', 'later', 'unplanned', 'sold'];
  const original = { ...base(), wateringLog: [DATE], wateringSettings: { mode: 'fixed', fixedIntervalDays: 3 }, soilCheckLog: [] };
  for (const id of ids) await seed({ ...original, ...(id === 'off' ? { wateringSettings: { mode: 'off' } } : id === 'hidden' ? { hidden: true } : id === 'later' ? { wateringCheckOverride: { until: '2026-12-25', wateringAt: DATE, createdAt: '2026-12-08T10:00:00.000Z', reason: 'postponed' } } : id === 'unplanned' ? { wateringSettings: { mode: 'smart' } } : id === 'sold' ? { soldAt: '2026-12-01', salePrice: 0 } : {}) }, id);
  const result = await executeBulkCare('alice', { ids, kind: 'postpone', at: '2026-12-09T12:00:00.000Z', days: 2 });
  assert.deepEqual(result.succeeded, ['eligible']); assert.equal(result.skipped.length, 5);
  assert.equal((await getDoc(plantRef(db, 'eligible'))).data().wateringCheckOverride.until, '2026-12-11');
  assert.equal((await getDoc(plantRef(db, 'later'))).data().wateringCheckOverride.until, '2026-12-25');
  for (const id of ids) { const saved = (await getDoc(plantRef(db, id))).data(); assert.deepEqual(saved.wateringLog, [DATE]); assert.deepEqual(saved.soilCheckLog, []); }
});

const soilCheck = { checkedAt: '2026-12-09T10:00:00.000Z', wateringAt: DATE, condition: 'wet' };
const checkOverride = { until: '2026-12-11', wateringAt: DATE, reason: 'soilCheck', createdAt: soilCheck.checkedAt };
test('soil feedback validates every nested entry, full 32-entry limit and calendar/event formats', async () => {
  await seed({ ...legacy(), wateringLog: [DATE] });
  const fullLog = Array.from({ length: 32 }, (_, index) => ({ ...soilCheck, checkedAt: `2026-12-09T10:00:${String(index).padStart(2, '0')}.000Z` }));
  for (let count = 1; count <= 32; count++) await assertSucceeds(updateDoc(plantRef(), { soilCheckLog: fullLog.slice(0, count), wateringCheckOverride: checkOverride }));
  await assertSucceeds(updateDoc(plantRef(), { soilCheckLog: [...fullLog.slice(1), { ...soilCheck, checkedAt: '2026-12-09T10:00:32.000Z' }] }));
  await assertFails(updateDoc(plantRef(), { soilCheckLog: [{ ...soilCheck, condition: 'ready' }, { ...soilCheck, condition: 'slightlyMoist' }] }));
  for (const patch of [
    { soilCheckLog: Array(33).fill(soilCheck) }, { soilCheckLog: null }, { soilCheckLog: {} },
    ...['condition', 'checkedAt', 'wateringAt'].map(field => ({ soilCheckLog: [{ ...soilCheck, [field]: 'bad' }] })),
    { soilCheckLog: [{ ...soilCheck, extra: true }] }, { soilCheckLog: [{ checkedAt: soilCheck.checkedAt, condition: 'wet' }] },
    { soilCheckLog: [{ ...soilCheck, checkedAt: '2026-02-30T10:00:00.000Z' }] },
    { soilCheckLog: [{ ...soilCheck, checkedAt: '2026-12-09T24:00:00.000Z' }] },
    { soilCheckLog: [...Array(31).fill(soilCheck), { ...soilCheck, condition: 'dry' }] },
    { wateringCheckOverride: { ...checkOverride, until: '2026-02-29' } },
    { wateringCheckOverride: { ...checkOverride, until: '2026-12-11T00:00:00Z' } },
    { wateringCheckOverride: { ...checkOverride, reason: 'wet' } },
    { wateringCheckOverride: { ...checkOverride, extra: true } },
    { wateringCheckOverride: { ...checkOverride, createdAt: 'bad' } },
  ]) await assertFails(updateDoc(plantRef(), patch));
  for (const condition of ['ready', 'slightlyMoist', 'wet']) await assertSucceeds(updateDoc(plantRef(), { soilCheckLog: [{ ...soilCheck, condition, wateringAt: null }] }));
  await assertSucceeds(updateDoc(plantRef(), { wateringCheckOverride: { ...checkOverride, until: '2028-02-29', reason: 'postponed', wateringAt: null } }));
  await assertSucceeds(updateDoc(plantRef(), { soilCheckLog: [], wateringCheckOverride: null }));
});

test('feedback preserves owner protection, legacy data and inactive plant restrictions', async () => {
  const patch = { soilCheckLog: [soilCheck], wateringCheckOverride: checkOverride };
  await seed();
  for (const uid of [null, 'bob']) await assertFails(updateDoc(plantRef(client(uid)), patch));
  for (const extra of [{ isWishlisted: true }, { soldAt: '2026-12-01', salePrice: 0 }, { deletedAt: DATE }, { _photoDeleting: true }, { wateringSettings: { mode: 'off' } }]) {
    await seed({ ...legacy(), ...extra }); await assertFails(updateDoc(plantRef(), patch));
  }
  await seed({ ...legacy(), ...patch });
  for (const update of [{ name: 'Updated' }, { hidden: true }, { soldAt: '2026-12-01', salePrice: 0 }, { deletedAt: DATE }, { deletedAt: null }, { soldAt: null, salePrice: null }]) await assertSucceeds(updateDoc(plantRef(), update));
  assert.deepEqual((await getDoc(plantRef())).data().soilCheckLog, patch.soilCheckLog);
  await assertSucceeds(setDoc(plantRef(client(), 'new'), { ...base(), ...patch }));
  await assertFails(setDoc(plantRef(client(), 'wish-feedback'), { ...wish(), ...patch }));
});

test('real client transactions atomically save ready plus watering, retry competing devices and persist after reconnect', async () => {
  const ts = require('typescript'); const source = readFileSync(resolve(__dirname, '../../src/utils/soilChecks.ts'), 'utf8');
  const feedback = {}; new Function('exports', ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText)(feedback);
  await seed({ ...legacy(), wateringLog: [DATE], notes: ['preserve'] });
  const save = (db, time, water = false) => runTransaction(db, async tx => {
    const ref = plantRef(db); const current = (await tx.get(ref)).data();
    tx.update(ref, feedback.soilActionPatch(current, { kind: 'check', wateringAt: DATE, condition: water ? 'ready' : 'wet', days: 2, water }, new Date(time)));
  });
  await Promise.all([save(client(), '2026-12-08T10:00:00.000Z'), save(client(), '2026-12-08T11:00:00.000Z')]);
  let saved = (await getDoc(plantRef(client()))).data();
  assert.equal(saved.soilCheckLog.length, 2); assert.deepEqual(saved.wateringLog, [DATE]);
  await save(client(), '2026-12-09T10:00:00.000Z', true);
  saved = (await getDoc(plantRef(client()))).data();
  assert.equal(saved.soilCheckLog.length, 3); assert.equal(saved.wateringLog.length, 2);
  assert.equal(saved.wateringCheckOverride, null); assert.deepEqual(saved.notes, ['preserve']);
  await assert.rejects(save(client(), '2026-12-10T10:00:00.000Z'), /изменилась/);
  assert.equal((await getDoc(plantRef(client()))).data().soilCheckLog.length, 3);
});

test('a restored legacy plant with no purchase price can be sold for 600 on a past date', async () => {
  const original = { ...legacy(), name: 'Каладиум роузбад 2', deletedAt: DATE,
    photoKey: key, photoThumbKey: key, notes: [{ id: 'note', text: 'Keep history' }] };
  await seed(original);
  await assertSucceeds(updateDoc(plantRef(), { deletedAt: null }));
  await assertSucceeds(updateDoc(plantRef(), { soldAt: '2026-11-23', salePrice: 600, hidden: false, pinned: false }));
  assert.deepEqual((await getDoc(plantRef())).data(), {
    ...original, deletedAt: null, soldAt: '2026-11-23', salePrice: 600,
  });
});

test('sale lifecycle keeps document, all photo keys, notes and care history; trash restores to sold', async () => {
  const original = { ...legacy(), price: 850, photoKey: key, photoThumbKey: key,
    notes: [{ id: 'note', text: 'Keep me' }], wateringLog: [DATE], fertilizingLog: [DATE] };
  await seed(original);
  const ref = plantRef();
  await assertSucceeds(updateDoc(ref, { soldAt: '2026-11-26', salePrice: 0, hidden: false, pinned: false }));
  await assertSucceeds(updateDoc(ref, { price: 0, salePrice: 1200, soldAt: '2026-10-01' }));
  await assertSucceeds(updateDoc(ref, { deletedAt: DATE }));
  await assertFails(updateDoc(ref, { salePrice: 100 }));
  await assertSucceeds(updateDoc(ref, { deletedAt: null }));
  assert.deepEqual((await getDoc(ref)).data(), { ...original, price: 0, soldAt: '2026-10-01', salePrice: 1200 });
  await assertSucceeds(updateDoc(ref, { soldAt: null, salePrice: null }));
  assert.deepEqual((await getDoc(ref)).data(), { ...original, price: 0, soldAt: null, salePrice: null });
});

test('sale validation rejects negative, incomplete, malformed and wishlist sales without weakening ownership or photo locks', async () => {
  for (const patch of [
    { soldAt: '2026-11-26' }, { salePrice: 10 },
    { soldAt: '2026-11-26', salePrice: -1 }, { soldAt: '2026-11-26', salePrice: '10' },
    { soldAt: '2026-13-01', salePrice: 10 }, { soldAt: 'invalid', salePrice: 10 },
    { soldAt: '2026-02-30', salePrice: 0 }, { soldAt: '2026-02-29', salePrice: 0 },
    { soldAt: '0000-01-01', salePrice: 0 }, { soldAt: '2026-04-31', salePrice: 0 },
    { price: -1 }, { price: 'abc' }, { soldAt: null, salePrice: 10 },
  ]) {
    await seed();
    await assertFails(updateDoc(plantRef(), patch));
  }
  const sale = { soldAt: '2026-11-26', salePrice: 0 };
  await seed(wish());
  await assertFails(updateDoc(plantRef(), sale));
  await seed();
  for (const uid of [null, 'bob']) await assertFails(updateDoc(plantRef(client(uid)), sale));
  await seed({ ...legacy(), _photoDeleting: true });
  await assertFails(updateDoc(plantRef(), sale));
  await assertFails(setDoc(plantRef(client(), 'bad-sale'), { ...base(), soldAt: '2026-11-26', salePrice: -1 }));
  await seed();
  await assertSucceeds(updateDoc(plantRef(), { soldAt: '2024-02-29', salePrice: 0 }));
});

test('old wishlist string prices survive acquisition and later sale without migration', async () => {
  await seed(wish());
  await assertSucceeds(updateDoc(plantRef(), { isWishlisted: false, acquiredAt: '2026-11-25' }));
  await assertSucceeds(updateDoc(plantRef(), { soldAt: '2026-11-26', salePrice: 1200 }));
  assert.equal((await getDoc(plantRef())).data().price, '1000 ₽');
});

before(async () => {
  setLogLevel('silent'); // Expected PERMISSION_DENIED cases are asserted below.
  const [hostname, port] = host.split(':');
  env = await initializeTestEnvironment({ projectId: PROJECT_ID,
    firestore: { host: hostname, port: Number(port), rules: readFileSync(resolve(__dirname, '../../firestore.rules'), 'utf8') },
  });
  // A real Admin SDK connection to this same local emulator, without credentials.
  adminApp = initializeApp({ projectId: PROJECT_ID }, 'rules-server-integration');
  admin = getFirestore(adminApp);
});
beforeEach(async () => { await env.clearFirestore(); });
after(async () => {
  if (admin) await admin.terminate();
  if (adminApp) await deleteApp(adminApp);
  if (env) await env.cleanup();
});

test('addDoc: owner creates ordinary plant and wishlist using current application payloads', async () => {
  const db = client();
  await assertSucceeds(addDoc(collection(db, 'plants'), base()));
  await assertSucceeds(addDoc(collection(db, 'plants'), wish()));
});

test('create accepts optional replanted for both plant kinds, without requiring it on old payloads', async () => {
  const db = client();
  await assertSucceeds(setDoc(plantRef(db, 'plant'), { ...base(), replanted: false }));
  await assertSucceeds(setDoc(plantRef(db, 'wish'), { ...wish(), replanted: true }));
});

for (const uid of [null, 'bob']) {
  test(`create/read/update/delete reject ${uid || 'unauthenticated'} access to alice's plant`, async () => {
    await seed();
    const db = client(uid);
    await assertFails(addDoc(collection(db, 'plants'), base()));
    await assertFails(getDoc(plantRef(db)));
    await assertFails(updateDoc(plantRef(db), { name: 'Changed' }));
    await assertFails(deleteDoc(plantRef(db)));
  });
}

test('owner-scoped query used by onSnapshot is permitted; unfiltered and foreign-owner queries are denied', async () => {
  await seed();
  await seed({ ...base(), userId: 'bob' }, 'foreign');
  const db = client();
  const result = await assertSucceeds(getDocs(query(collection(db, 'plants'), where('userId', '==', 'alice'))));
  assert.deepEqual(result.docs.map((item) => item.id), ['plant']);
  await assertFails(getDocs(collection(db, 'plants')));
  await assertFails(getDocs(query(collection(db, 'plants'), where('userId', '==', 'bob'))));
});

const changes = [
  ['plant metadata', { name: 'Новое название', acquiredAt: '2026-11-01' }],
  ['wishlist details', { name: 'Новое желание', description: 'Описание', price: '500 ₽', links: ['https://example.org/plant'] }],
  ['watering append', { wateringLog: [DATE] }],
  ['watering removal', { wateringLog: [] }],
  ['fertilizing append', { fertilizingLog: [DATE] }],
  ['fertilizing removal', { fertilizingLog: [] }],
  ['note append', { notes: [{ id: 'note-1', text: 'Новый лист', createdAt: DATE }] }],
  ['note removal', { notes: [] }],
  ['replant on', { replanted: true }],
  ['replant off', { replanted: false }],
  ['pin', { pinned: true }],
  ['unpin', { pinned: false }],
  ['hide', { hidden: true }],
  ['unhide', { hidden: false }],
  ['move to trash', { deletedAt: DATE, hidden: false, pinned: false }],
  ['restore', { deletedAt: null }],
  ['acquire wishlist', { isWishlisted: false, acquiredAt: '2026-11-20', createdAt: DATE,
    wateringLog: [], fertilizingLog: [], notes: [], pinned: false, hidden: false, replanted: false, deletedAt: null }],
];
for (const [operation, patch] of changes) {
  test(`updateDoc permits ${operation}, preserves legacy photo and unknown historical fields`, async () => {
    // Seed opposite/non-empty states so removals and resets are actual changes.
    const original = { ...legacy(), acquiredAt: '', createdAt: '2020-01-01', isWishlisted: true,
      wateringLog: ['old'], fertilizingLog: ['old'], notes: [{ id: 'old', text: 'Old note', createdAt: '2020-01-01' }],
      pinned: !patch.pinned, hidden: !patch.hidden, replanted: !patch.replanted,
      deletedAt: patch.deletedAt === null ? DATE : null };
    await seed(original);
    await assertSucceeds(updateDoc(plantRef(), patch));
    const stored = (await admin.collection('plants').doc('plant').get()).data();
    for (const [field, value] of Object.entries(patch)) assert.deepEqual(stored[field], value);
    assert.equal(stored.photo, original.photo);
    assert.equal(stored.historicalField, original.historicalField);
  });
}

test('post-migration key-only and no-photo documents permit every current metadata operation', async () => {
  for (const photoFields of [{ photoKey: key }, { photoKey: key, photoThumbKey: key.replace('12345678-', '22345678-') }, {}]) {
    for (const [, patch] of changes) {
      const original = { ...base(), ...photoFields, historicalField: 'preserve',
        acquiredAt: '', createdAt: '2020-01-01', isWishlisted: true,
        wateringLog: ['old'], fertilizingLog: ['old'], notes: [{ id: 'old', text: 'Old note' }],
        pinned: !patch.pinned, hidden: !patch.hidden, replanted: !patch.replanted,
        deletedAt: patch.deletedAt === null ? DATE : null };
      await seed(original);
      await assertSucceeds(updateDoc(plantRef(), patch));
      const stored = (await assertSucceeds(getDoc(plantRef()))).data();
      assert.deepEqual(stored, { ...original, ...patch });
      assert.equal(Object.hasOwn(stored, 'photo'), false);
    }
  }
});

test('final rules restore 47 synthetic legacy trash plants without losing base64 or care history', async () => {
  // Synthetic data only: no production IDs, documents, credentials or photos.
  for (let index = 0; index < 47; index++) {
    const id = `legacy-trash-${index}`;
    const original = { ...legacy(), deletedAt: '2020-01-01T00:00:00.000Z',
      isWishlisted: index % 2 === 0, wateringLog: [DATE], fertilizingLog: [DATE],
      notes: [{ id: 'note', text: 'Keep care history', createdAt: DATE }] };
    await seed(original, id);
    const ref = plantRef(client(), id);
    await assertSucceeds(updateDoc(ref, { deletedAt: null }));
    const stored = (await assertSucceeds(getDoc(ref))).data();
    assert.deepEqual(stored, { ...original, deletedAt: null });
    assert.equal(Object.hasOwn(stored, 'photoKey'), false);
    // Restoring does not migrate the photo, and subsequent care edits still work.
    await assertSucceeds(updateDoc(ref, { name: 'Restored plant', wateringLog: [] }));
    assert.equal((await getDoc(ref)).data().photo, original.photo);
  }
});

test('final rules reject old forms adding photo:null to cleaned documents and photo:null on create', async () => {
  await seed({ ...base(), photoKey: key });
  await assertFails(updateDoc(plantRef(), { name: 'Old form', photo: null }));
  await assertFails(setDoc(plantRef(client(), 'new'), { ...base(), photo: null }));
  assert.deepEqual((await getDoc(plantRef())).data(), { ...base(), photoKey: key });
});

for (const [field, value] of Object.entries({ userId: 'bob', photo: 'new-base64', photoKey: 'attacker/key', photoThumbKey: 'attacker/thumb', _photoDeleting: true })) {
  test(`client cannot create, add, overwrite or remove protected ${field}`, async () => {
    const db = client();
    if (field !== 'userId') await assertFails(setDoc(plantRef(db, 'new'), { ...base(), [field]: value }));
    else await assertFails(setDoc(plantRef(db, 'new'), { ...base(), userId: 'bob' }));
    await seed({ ...legacy(), photoKey: key, photoThumbKey: key.replace('12345678-', '22345678-'), _photoDeleting: false });
    await assertFails(updateDoc(plantRef(db), { [field]: value }));
    await assertFails(updateDoc(plantRef(db), { [field]: deleteField() }));
    // A full replacement cannot silently drop protected fields.
    await assertFails(setDoc(plantRef(db), { ...base(), name: 'Replacement' }));
    if (field !== 'userId') {
      await seed(base(), 'without-protected');
      await assertFails(updateDoc(plantRef(db, 'without-protected'), { [field]: value }));
    }
  });
}

test('unknown fields and nested changes to protected photoKey are rejected', async () => {
  await seed({ ...legacy(), photoKey: key });
  await assertFails(setDoc(plantRef(client(), 'new'), { ...base(), arbitrary: true }));
  await assertFails(updateDoc(plantRef(), { arbitrary: true }));
  await assertFails(updateDoc(plantRef(), { 'photoKey.nested': 'attack' }));
});

test('merge setDoc and transactions obey the same protected-field restrictions', async () => {
  await seed({ ...legacy(), photoKey: key });
  const db = client();
  const ref = plantRef(db);
  await assertSucceeds(setDoc(ref, { name: 'Merged' }, { merge: true }));
  await assertFails(setDoc(ref, { photoKey: 'changed' }, { merge: true }));
  await assertSucceeds(runTransaction(db, async (tx) => {
    await tx.get(ref); tx.update(ref, { pinned: true });
  }));
  await assertFails(runTransaction(db, async (tx) => {
    await tx.get(ref); tx.update(ref, { userId: 'bob' });
  }));
  const batch = writeBatch(db);
  batch.update(ref, { name: 'Batch name', photo: 'new-base64' });
  await assertFails(batch.commit());
  assert.equal((await admin.collection('plants').doc('plant').get()).data().name, 'Merged');
});

test('server photoKey does not block subsequent normal client edits', async () => {
  await seed({ ...legacy(), photoKey: key, _photoDeleting: false });
  await assertSucceeds(updateDoc(plantRef(), { name: 'Ficus', replanted: true, wateringLog: [DATE] }));
  assert.equal((await admin.collection('plants').doc('plant').get()).data().photoKey, key);
});

test('unchanged protected photo fields do not block metadata edits or drop historical fields', async () => {
  const original = { ...legacy(), photoKey: key };
  await seed(original);
  await assertSucceeds(updateDoc(plantRef(), { name: 'Updated', photo: original.photo, photoKey: key }));
  const stored = (await admin.collection('plants').doc('plant').get()).data();
  assert.equal(stored.name, 'Updated');
  assert.equal(stored.photo, original.photo);
  assert.equal(stored.photoKey, key);
  assert.equal(stored.historicalField, original.historicalField);
});

test('null photo is rejected on create and cannot be added to plants or wishes with or without photoKey', async () => {
  const db = client();
  for (const fields of [base(), wish()]) {
    await assertFails(addDoc(collection(db, 'plants'), { ...fields, photo: null }));
    for (const photoFields of [{}, { photoKey: key }]) {
      await seed({ ...fields, ...photoFields });
      await assertFails(updateDoc(plantRef(db), { name: 'Rejected', photo: null }));
      const stored = (await admin.collection('plants').doc('plant').get()).data();
      assert.equal(stored.name, fields.name);
      assert.equal(Object.hasOwn(stored, 'photo'), false);
    }
  }
});

test('deletion lock prevents edits, unlocks and restores; even owner cannot delete a document directly', async () => {
  await seed({ ...legacy(), photoKey: key, deletedAt: DATE, _photoDeleting: true });
  await assertSucceeds(getDoc(plantRef()));
  await assertFails(updateDoc(plantRef(), { name: 'Cannot edit' }));
  await assertFails(updateDoc(plantRef(), { deletedAt: null }));
  await assertFails(updateDoc(plantRef(), { _photoDeleting: false }));
  await assertFails(deleteDoc(plantRef()));
  await seed({ ...legacy(), deletedAt: DATE });
  await assertFails(deleteDoc(plantRef()));
});

test('private upload tickets, arbitrary collections and plant subcollections are inaccessible', async () => {
  await admin.collection('_photoUploads').doc('ticket').set({ uid: 'alice' });
  const db = client();
  const ticket = doc(db, '_photoUploads', 'ticket');
  await assertFails(getDoc(ticket));
  await assertFails(setDoc(ticket, { uid: 'alice' }));
  await assertFails(updateDoc(ticket, { committedKey: 'attack' }));
  await assertFails(deleteDoc(ticket));
  await assertFails(setDoc(doc(db, 'other', 'document'), { userId: 'alice' }));
  await assertFails(setDoc(doc(db, 'plants', 'plant', 'notes', 'note'), { text: 'attack' }));
});

test('real server photo service uses Admin transactions successfully under these rules', async () => {
  let sequence = 0;
  const files = {
    MAX_PHOTO_BYTES: 5 * 1024 * 1024, UPLOAD_SECONDS: 300, READ_SECONDS: 600,
    plantPrefix, ownsPhotoKey,
    signUpload: async () => 'https://storage.invalid/upload',
    validateUpload: async () => Buffer.from('local-fake-photo'),
    storePhotoVersions: async (uid, plantId) => ({
      photoKey: `${plantPrefix(uid, plantId)}photos/00000000-0000-0000-0000-${String(++sequence).padStart(12, '0')}.webp`,
      photoThumbKey: `${plantPrefix(uid, plantId)}photos/00000000-0000-0000-0000-${String(++sequence).padStart(12, '0')}.webp`,
    }),
    deletePhotoVersions: async () => {},
    readUrl: async () => 'https://storage.invalid/read',
    deletePlantFiles: async () => {},
  };
  const service = createPhotoService({ db: admin, files, deletionEnabled: true });
  for (const isWishlisted of [false, true]) {
    const plantId = isWishlisted ? 'server-wish' : 'server-plant';
    const fields = isWishlisted ? { name: 'Wish', description: '', price: '', links: [] } : { name: 'Ficus', acquiredAt: '' };
    const ticket = await service('alice', { action: 'upload', plantId, size: 100, creating: true });
    const created = await service('alice', { action: 'commit', plantId, uploadId: ticket.uploadId, fields, isWishlisted });
    const ref = plantRef(client(), plantId);
    assert.equal((await assertSucceeds(getDoc(ref))).data().photoKey, created.photoKey);
    assert.equal((await assertSucceeds(getDoc(ref))).data().photoThumbKey, created.photoThumbKey);
    await assertSucceeds(updateDoc(ref, { pinned: true }));
    await assertFails(updateDoc(ref, { photoKey: 'client-replacement' }));
    await assertFails(updateDoc(ref, { photoThumbKey: 'client-thumbnail' }));
    const replacement = await service('alice', { action: 'upload', plantId, size: 100 });
    const updated = await service('alice', { action: 'commit', plantId, uploadId: replacement.uploadId, fields });
    assert.notEqual(updated.photoKey, created.photoKey);
    assert.notEqual(updated.photoThumbKey, created.photoThumbKey);
    await assertSucceeds(updateDoc(ref, { deletedAt: DATE }));
    await assertSucceeds(updateDoc(ref, { deletedAt: null }));
    assert.equal((await getDoc(ref)).data().photoThumbKey, updated.photoThumbKey);
    await assertSucceeds(updateDoc(ref, { deletedAt: DATE }));
    await assertFails(deleteDoc(ref));
    await service('alice', { action: 'delete', plantId });
    assert.equal((await admin.collection('plants').doc(plantId).get()).exists, false);
  }
  const original = { ...legacy(), deletedAt: DATE };
  await seed(original);
  await assertSucceeds(updateDoc(plantRef(), { deletedAt: null }));
  assert.deepEqual(await service('alice', { action: 'read', plantId: 'plant' }), { url: null });
  const ticket = await service('alice', { action: 'upload', plantId: 'plant', size: 100 });
  const committed = await service('alice', { action: 'commit', plantId: 'plant', uploadId: ticket.uploadId,
    fields: { name: 'Restored with new photo', acquiredAt: '' } });
  const restored = (await assertSucceeds(getDoc(plantRef()))).data();
  assert.equal(restored.photo, original.photo);
  assert.equal(restored.photoKey, committed.photoKey);
  assert.equal(restored.deletedAt, null);
  await assertSucceeds(updateDoc(plantRef(), { wateringLog: [DATE] }));
});

test('watering settings allow only supported nested fields, modes and integer ranges', async () => {
  const valid = [{ mode: 'smart' }, { mode: 'off' }, { mode: 'fixed', fixedIntervalDays: 1 }, { mode: 'fixed', fixedIntervalDays: 365 }, { mode: 'off', fixedIntervalDays: 12 }];
  for (const wateringSettings of valid) {
    await assertSucceeds(setDoc(plantRef(), { ...base(), wateringSettings }));
    await assertSucceeds(updateDoc(plantRef(), { wateringSettings: { mode: 'smart', fixedIntervalDays: 12 } }));
    await assertSucceeds(updateDoc(plantRef(), { wateringSettings }));
  }
  for (const wateringSettings of [null, [], {}, 'smart', { mode: 'wrong' }, { mode: 1 }, { mode: 'fixed' },
    ...[0, 366, 1.5, '7', null, true, [], {}].map(fixedIntervalDays => ({ mode: 'fixed', fixedIntervalDays })),
    { mode: 'smart', extra: 7 }, { mode: 'off', fixedIntervalDays: 0 }]) {
    await assertFails(setDoc(plantRef(), { ...base(), wateringSettings }));
    await seed();
    await assertFails(updateDoc(plantRef(), { wateringSettings }));
  }
  await seed();
  for (const uid of [null, 'bob']) await assertFails(updateDoc(plantRef(client(uid)), { wateringSettings: valid[2] }));
  await seed({ ...base(), _photoDeleting: true });
  await assertFails(updateDoc(plantRef(), { wateringSettings: valid[2] }));
});
test('settings survive legacy operations, sales, trash, restore and optional field removal', async () => {
  const wateringSettings = { mode: 'fixed', fixedIntervalDays: 12 };
  await seed({ ...legacy(), wateringSettings });
  for (const [, patch] of changes) {
    await seed({ ...legacy(), wateringSettings, isWishlisted: true,
      acquiredAt: '', createdAt: '2020-01-01',
      pinned: !patch.pinned, hidden: !patch.hidden, replanted: !patch.replanted,
      deletedAt: patch.deletedAt === null ? DATE : null });
    await assertSucceeds(updateDoc(plantRef(), patch));
    assert.deepEqual((await getDoc(plantRef())).data().wateringSettings, wateringSettings);
  }
  await assertSucceeds(updateDoc(plantRef(), { soldAt: '2026-11-26', salePrice: 0 }));
  await assertSucceeds(updateDoc(plantRef(), { deletedAt: DATE }));
  await assertSucceeds(updateDoc(plantRef(), { deletedAt: null }));
  assert.deepEqual((await getDoc(plantRef())).data().wateringSettings, wateringSettings);
  await assertSucceeds(updateDoc(plantRef(), { wateringSettings: deleteField() }));
  assert.equal(Object.hasOwn((await getDoc(plantRef())).data(), 'wateringSettings'), false);
  // Bad historical optional settings do not block unrelated legacy updates.
  await seed({ ...legacy(), wateringSettings: { mode: 'unknown' } });
  await assertSucceeds(updateDoc(plantRef(), { wateringLog: [DATE] }));
});
