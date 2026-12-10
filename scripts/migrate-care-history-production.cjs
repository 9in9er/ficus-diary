#!/usr/bin/env node
const { assertLocalProject } = require('./backup-firestore.cjs');
const { migratePlant } = require('./migrate-care-history.cjs');

function parseArgs(args) {
  if (args.length === 1 && args[0] === '--help') return { help: true };
  if (![2, 3].includes(args.length) || args[0] !== '--project' || !/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/.test(args[1])
    || args[1].startsWith('demo-') || (args[2] && !['--apply', '--dry-run'].includes(args[2]))) throw Error('Explicit production project required');
  return { projectId: args[1], dryRun: args[2] !== '--apply' };
}
async function migrateCollection(db, { dryRun = true, FieldPath, onSummary = () => {} } = {}) {
  const totals = { plants: 0, found: 0, planned: 0, migrated: 0, existing: 0, skipped: 0, invalid: 0, locked: 0, mismatched: 0, initialized: 0, uninitialized: 0 };
  let cursor;
  try {
    for (;;) {
      let q = db.collection('plants').orderBy(FieldPath.documentId()).limit(100);
      if (cursor) q = q.startAfter(cursor);
      const page = await q.get();
      for (const snapshot of page.docs) {
        const result = await migratePlant(db, snapshot.id, { dryRun });
        totals.plants++;
        for (const [key, count] of Object.entries(result)) totals[key] = (totals[key] || 0) + count;
        if (result.mismatched) throw Error('Archive mismatch');
      }
      if (page.size < 100) break; cursor = page.docs.at(-1);
    }
    onSummary({ dryRun, complete: true, ...totals });
    return totals;
  } catch { onSummary({ dryRun, complete: false, ...totals }); throw Error('Migration stopped; inspect aggregate counts before retry'); }
}
async function main(args) {
  const options = parseArgs(args);
  if (options.help) { console.log('Production care backfill: --project PROJECT [--dry-run | --apply]. Local configured Admin credentials only. No emulator fallback. Aggregate output only.'); return; }
  assertLocalProject(options.projectId, process.env);
  const { db, auth } = require('../server/firebase.cjs').getFirebase();
  if (db.projectId !== options.projectId || db.databaseId !== '(default)' || auth.app.options.projectId !== options.projectId) throw Error('Initialized project mismatch');
  try {
    // Applying before gate activation could allow an old client to create archive gaps.
    const gate = await db.doc('_careHistoryRollout/enforced').get();
    if (!options.dryRun && !gate.exists) throw Error('Rollout gate must be enabled');
    const { FieldPath } = require('firebase-admin/firestore');
    await migrateCollection(db, { dryRun: options.dryRun, FieldPath, onSummary: summary => console.log(JSON.stringify(summary)) });
  } finally { await db.terminate(); }
}
if (require.main === module) main(process.argv.slice(2)).catch(() => { console.error('Production migration not completed. No credentials or document details printed.'); process.exitCode = 1; });
module.exports = { parseArgs, migrateCollection };
