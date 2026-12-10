#!/usr/bin/env node
// This stage permits local emulator migration only. No credentials or production fallback.
const path = require('node:path');
const { loadClient } = require('../tests/helpers/load-client.cjs');
const { legacyEvents } = loadClient(path.resolve(__dirname, '../src/utils/careHistory.js'));

async function migratePlant(db, id, { dryRun = true } = {}) {
  const ref = db.collection('plants').doc(id);
  return db.runTransaction(async tx => {
    const snapshot = await tx.get(ref);
    if (!snapshot.exists || snapshot.data()._photoDeleting) return { found: 0, migrated: 0, skipped: 0, invalid: 0, locked: 1 };
    const plant = snapshot.data();
    const events = legacyEvents(plant, id);
    const raw = ['wateringLog', 'fertilizingLog', 'soilCheckLog'].reduce((sum, field) => sum + (Array.isArray(plant[field]) ? plant[field].length : 0), 0);
    const refs = events.map(e => ref.collection('careEvents').doc(e.id));
    const existing = await Promise.all(refs.map(r => tx.get(r)));
    const missing = existing.filter(s => !s.exists).length;
    const mismatched = existing.filter((s, i) => s.exists && (typeof s.data().deleted !== 'boolean'
      || Object.keys(events[i]).filter(key => key !== 'id' && key !== 'deleted').some(key => s.data()[key] !== events[i][key]))).length;
    if (!dryRun && !mismatched && (missing || plant.careHistoryVersion !== 1)) {
      events.forEach((event, index) => {
        if (existing[index].exists) return; // Tombstones are never resurrected.
        const { id: ignored, ...data } = event; tx.create(refs[index], data);
      });
      tx.update(ref, { careHistoryVersion: 1, careHistoryRevision: (plant.careHistoryRevision || 0) + 1 });
    }
    return { found: events.length, migrated: dryRun || mismatched ? 0 : missing, planned: missing, skipped: events.length - missing,
      existing: events.length - missing, tombstones: existing.filter(s => s.exists && s.data().deleted === true).length,
      invalid: raw - events.length, locked: 0, mismatched,
      initialized: plant.careHistoryVersion === 1 ? 1 : 0, uninitialized: plant.careHistoryVersion === 1 ? 0 : 1 };
  });
}
async function main(args) {
  if (args.includes('--help')) { console.log('Emulator-only care history migration: node scripts/migrate-care-history.cjs [--dry-run | --apply]. Counts only; no source deletion.'); return; }
  if (args.some(arg => !['--dry-run', '--apply'].includes(arg)) || args.length > 1) throw Error('Invalid arguments');
  const host = process.env.FIRESTORE_EMULATOR_HOST;
  if (!host || !/^(127\.0\.0\.1|localhost):\d+$/.test(host)) throw Error('Local Firestore emulator required; production migration is disabled');
  const { initializeApp } = require('firebase-admin/app');
  const { getFirestore, FieldPath } = require('firebase-admin/firestore');
  const app = initializeApp({ projectId: 'demo-ficus-diary-rules' });
  const db = getFirestore(app), totals = { plants: 0, found: 0, migrated: 0, planned: 0, skipped: 0, invalid: 0, locked: 0 };
  let cursor;
  try {
    for (;;) {
      let q = db.collection('plants').orderBy(FieldPath.documentId()).limit(100);
      if (cursor) q = q.startAfter(cursor);
      const page = await q.get();
      for (const snapshot of page.docs) {
        const result = await migratePlant(db, snapshot.id, { dryRun: !args.includes('--apply') });
        totals.plants++; for (const key of Object.keys(result)) totals[key] = (totals[key] || 0) + result[key];
      }
      if (page.size < 100) break; cursor = page.docs.at(-1);
    }
    console.log(JSON.stringify({ dryRun: !args.includes('--apply'), ...totals }));
  } finally { await app.delete(); }
}
if (require.main === module) main(process.argv.slice(2)).catch(() => { console.error('Migration stopped; no confidential details printed. Check emulator and arguments.'); process.exitCode = 1; });
module.exports = { migratePlant };
