#!/usr/bin/env node
const fs = require('node:fs/promises');
const path = require('node:path');
const { inspectBackup } = require('./firestore-backup-format.cjs');
const { createHash } = require('node:crypto');

async function verifyBackup(directory, { requireHistory = false } = {}) {
  const manifest = JSON.parse(await fs.readFile(path.join(directory, 'integrity.json'), 'utf8'));
  if (manifest.file !== 'plants.json' || manifest.jsonValid !== true) throw new Error('Invalid integrity manifest');
  const actual = await inspectBackup(path.join(directory, 'plants.json'));
  for (const key of ['format', 'projectId', 'databaseId', 'collection', 'readTime', 'documentCount', 'sizeBytes', 'sha256']) {
    if (manifest[key] !== actual[key]) throw new Error('Backup integrity mismatch');
  }
  if (manifest.sourceCount !== actual.documentCount) throw new Error('Source document count mismatch');
  let history;
  const historyExists = await fs.stat(path.join(directory, 'care-events-integrity.json')).then(() => true, error => { if (error.code === 'ENOENT') return false; throw error; });
  if (requireHistory && !historyExists) throw Error('History integrity manifest required');
  if (historyExists) {
    const h = JSON.parse(await fs.readFile(path.join(directory, 'care-events-integrity.json'), 'utf8'));
    if (h.file !== 'care-events.json' || h.readTime !== actual.readTime) throw Error('History snapshot mismatch');
    const bytes = await fs.readFile(path.join(directory, 'care-events.json'));
    if (h.sha256 !== createHash('sha256').update(bytes).digest('hex')) throw Error('History digest mismatch');
    const data = JSON.parse(bytes.toString('utf8')), names = new Set();
    if (data.projectId !== actual.projectId || data.readTime !== actual.readTime || data.collectionGroup !== 'careEvents'
      || !Array.isArray(data.documents) || data.documentCount !== data.documents.length || h.documentCount !== data.documentCount
      || h.sourceCount !== data.documentCount) throw Error('History metadata mismatch');
    for (const document of data.documents) {
      const prefix = `projects/${actual.projectId}/databases/(default)/documents/plants/`;
      if (!document.name?.startsWith(prefix) || !/^[A-Za-z0-9_-]{1,128}\/careEvents\/[A-Za-z0-9_-]{1,128}$/.test(document.name.slice(prefix.length)) || names.has(document.name)) throw Error('History path or duplicate mismatch');
      names.add(document.name);
    }
    history = { documentCount: h.documentCount, sha256: h.sha256, verified: true, sameReadTime: true };
  }
  return { documentCount: actual.documentCount, sizeBytes: actual.sizeBytes, sha256: actual.sha256, jsonValid: true, ...(history ? { history } : {}) };
}

if (require.main === module) {
  const args = process.argv.slice(2);
  if (args.length !== 1) {
    console.error('Usage: npm.cmd run verify:firestore-backup -- "backups/<run-directory>"');
    process.exitCode = 1;
  } else {
    verifyBackup(path.resolve(args[0])).then((result) => console.log(JSON.stringify(result, null, 2))).catch(() => {
      console.error('Backup verification failed. JSON, count, file size or SHA-256 is invalid, or integrity.json is missing. Document data and raw errors are hidden.');
      process.exitCode = 1;
    });
  }
}

module.exports = { verifyBackup };
