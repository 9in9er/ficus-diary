'use strict';
const { createHash } = require('node:crypto');
const fs = require('node:fs/promises');
const path = require('node:path');
const { verifyBackup } = require('./verify-firestore-backup.cjs');
const { validKey } = require('./export-regru-photos.cjs');

const hash = (value) => createHash('sha256').update(value).digest('hex');
function snapshotDigest(documents) {
  const entries = documents.map(({ id, document }) => [id, document.updateTime]);
  entries.sort((a, b) => Buffer.compare(Buffer.from(a[0]), Buffer.from(b[0])));
  const digest = createHash('sha256');
  for (const [id, updated] of entries) {
    if (typeof id !== 'string' || typeof updated !== 'string' || !updated) throw new Error('Invalid snapshot metadata');
    digest.update(`${Buffer.byteLength(id)}:${id}:${updated}\n`);
  }
  return digest.digest('hex');
}
function validateReceipt(receipt, { copying = false, now = Date.now() } = {}) {
  if (!receipt || receipt.version !== 1 || !/^[a-z][a-z0-9-]{4,62}$/.test(receipt.projectId)
    || !/^[a-f0-9]{64}$/.test(receipt.plantsDigest) || !Number.isSafeInteger(receipt.documentCount) || receipt.documentCount < 0
    || !Number.isSafeInteger(receipt.sourceObjects) || receipt.sourceObjects < 1
    || !Number.isSafeInteger(receipt.sourceBytes) || receipt.sourceBytes < 1
    || !Number.isFinite(Date.parse(receipt.readTime)) || !Number.isFinite(Date.parse(receipt.createdAt))
    || Date.parse(receipt.createdAt) > now + 60000) throw new Error('Invalid migration receipt');
  if (copying && (receipt.freezeConfirmed !== true || !Number.isFinite(Date.parse(receipt.frozenAt))
    || Date.parse(receipt.readTime) < Date.parse(receipt.frozenAt) + 360000
    || !Array.isArray(receipt.oldOrigins) || !receipt.oldOrigins.includes('https://ficus-diary.ru') || !receipt.oldOrigins.some(x => typeof x === 'string' && x.endsWith('.vercel.app'))
    || Date.parse(receipt.createdAt) < Date.parse(receipt.readTime)
    || now - Date.parse(receipt.createdAt) > 3600000 || now - Date.parse(receipt.readTime) > 3600000)) {
    throw new Error('Fresh frozen snapshot required');
  }
  return receipt;
}
async function prepareReceipt({ directory, objects, projectId, freeze, now = Date.now() }) {
  const integrity = await verifyBackup(directory);
  const backup = JSON.parse(await fs.readFile(path.join(directory, 'plants.json'), 'utf8'));
  if (backup.projectId !== projectId || integrity.documentCount !== backup.documents.length) throw new Error('Project mismatch');
  const keys = new Set(objects.map(x => x.key));
  if (keys.size !== objects.length || objects.some(x => !validKey(x.key))) throw new Error('Invalid source inventory');
  let originals = 0, thumbnails = 0;
  for (const { id, document } of backup.documents) {
    for (const field of ['photoKey', 'photoThumbKey']) {
      const value = document.fields?.[field];
      if (!value || Object.hasOwn(value, 'nullValue') || value.stringValue === '') continue;
      const key = value.stringValue, uid = document.fields?.userId?.stringValue;
      if (!uid || !validKey(key) || !key.startsWith(`plants/${hash(uid)}/${id}/photos/`) || !keys.has(key)) throw new Error('Missing or foreign referenced source object');
      if (field === 'photoKey') originals++; else thumbnails++;
    }
  }
  if (freeze && (freeze.projectId !== projectId || freeze.status !== 'frozen' || !freeze.originalRuleset || !freeze.frozenAt)) throw new Error('Invalid freeze state');
  const receipt = { version: 1, projectId, readTime: backup.readTime, documentCount: backup.documentCount,
    plantsDigest: snapshotDigest(backup.documents), sourceObjects: objects.length,
    sourceBytes: objects.reduce((n, x) => n + x.size, 0), originalReferences: originals, thumbnailReferences: thumbnails,
    createdAt: new Date(now).toISOString(), freezeConfirmed: Boolean(freeze), frozenAt: freeze?.frozenAt || null, oldOrigins: freeze?.oldOrigins || [] };
  return validateReceipt(receipt, { copying: Boolean(freeze), now });
}
module.exports = { snapshotDigest, validateReceipt, prepareReceipt, hash };
