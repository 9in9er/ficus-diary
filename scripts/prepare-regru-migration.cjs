#!/usr/bin/env node
'use strict';
const fs = require('node:fs/promises');
const { S3Client } = require('@aws-sdk/client-s3');
const { inventory } = require('./export-regru-photos.cjs');
const { prepareReceipt } = require('./regru-migration-state.cjs');
async function main() {
  const args = process.argv.slice(2);
  if (![4, 6].includes(args.length) || args[0] !== '--snapshot' || args[2] !== '--output'
    || (args.length === 6 && args[4] !== '--freeze-state')) throw new Error('Explicit snapshot/output required');
  const projectId = process.env.FIREBASE_PROJECT_ID;
  require('./backup-firestore.cjs').assertLocalProject(projectId, process.env);
  if (!process.env.YANDEX_ACCESS_KEY_ID || !process.env.YANDEX_SECRET_ACCESS_KEY || !process.env.YANDEX_BUCKET_NAME) throw new Error('Source configuration missing');
  const client = new S3Client({ endpoint: 'https://storage.yandexcloud.net', region: 'ru-central1', forcePathStyle: true,
    credentials: { accessKeyId: process.env.YANDEX_ACCESS_KEY_ID, secretAccessKey: process.env.YANDEX_SECRET_ACCESS_KEY },
    requestChecksumCalculation: 'WHEN_REQUIRED', responseChecksumValidation: 'WHEN_REQUIRED' });
  const objects = await inventory(client, process.env.YANDEX_BUCKET_NAME);
  const freeze = args.length === 6 ? JSON.parse(await fs.readFile(args[5], 'utf8')) : undefined;
  if (freeze) {
    // Recheck the live frozen rules and the old API before authorizing a copy receipt.
    const { db } = require('../server/firebase.cjs').getFirebase();
    try {
      const current = await require('firebase-admin/security-rules').getSecurityRules().getFirestoreRuleset();
      const { hash } = require('./regru-migration-state.cjs');
      const expected = hash(await fs.readFile(require('node:path').resolve(__dirname, '../firestore.migration-freeze.rules'), 'utf8'));
      if (current.name !== freeze.frozenRuleset || freeze.freezeSourceHash !== expected || current.source.length !== 1 || hash(current.source[0].content) !== expected) throw new Error('Freeze no longer active');
      await require('./regru-freeze.cjs').checkOldOrigins(freeze.oldOrigins);
    } finally { await db.terminate(); }
  }
  const receipt = await prepareReceipt({ directory: args[1], objects, projectId, freeze });
  await fs.writeFile(args[3], JSON.stringify(receipt, null, 2), { flag: 'wx', mode: 0o600 });
  console.log(JSON.stringify({ documents: receipt.documentCount, objects: receipt.sourceObjects, bytes: receipt.sourceBytes,
    originalReferences: receipt.originalReferences, thumbnailReferences: receipt.thumbnailReferences, copyAuthorized: receipt.freezeConfirmed }));
}
if (require.main === module) main().catch(() => { console.error('Migration preparation failed. No source or target data changed; private snapshot, state and configuration must be checked.'); process.exitCode = 1; });
