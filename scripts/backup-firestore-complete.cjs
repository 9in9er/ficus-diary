#!/usr/bin/env node
'use strict';
// Reuses the established plants backup and adds a verified snapshot of every flat root collection.
const fs = require('node:fs/promises');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { hash } = require('./regru-migration-state.cjs');
const { stringify } = require('./firestore-backup-format.cjs');
const { verifyBackup } = require('./verify-firestore-backup.cjs');
async function pages(read, kind, context, field) {
  const items = [], tokens = new Set(); let pageToken;
  do {
    const page = await read(kind, { ...context, pageToken });
    if (page[field] !== undefined && !Array.isArray(page[field])) throw new Error('Invalid page');
    items.push(...(page[field] || []));
    pageToken = page.nextPageToken;
    if (pageToken && (typeof pageToken !== 'string' || tokens.has(pageToken))) throw new Error('Pagination loop');
    if (pageToken) tokens.add(pageToken);
  } while (pageToken);
  return items;
}
async function completeBackup({ directory, projectId, read }) {
  const verified = await verifyBackup(directory);
  const plants = JSON.parse(await fs.readFile(path.join(directory, 'plants.json'), 'utf8'));
  if (plants.projectId !== projectId) throw new Error('Project mismatch');
  const readTime = plants.readTime;
  const collections = await pages(read, 'collections', { readTime }, 'collectionIds');
  if (new Set(collections).size !== collections.length || !collections.includes('plants')) throw new Error('Invalid collection inventory');
  const index = [{ collection: 'plants', file: 'plants.json', count: plants.documentCount, sha256: verified.sha256 }];
  const metadata = [];
  for (const collection of collections) {
    if (typeof collection !== 'string' || !collection || collection.includes('/') || ['.', '..'].includes(collection)) throw new Error('Invalid collection');
    const documents = await pages(read, 'documents', { collection, readTime, projection: collection === 'plants' }, 'documents');
    const seen = new Set(); const prefix = `projects/${projectId}/databases/(default)/documents/${collection}/`;
    for (const doc of documents) {
      const id = typeof doc.name === 'string' && doc.name.startsWith(prefix) ? doc.name.slice(prefix.length) : '';
      // showMissing also detects sparse parent documents. Never silently omit a nested collection.
      if (!id || id.includes('/') || !doc.createTime || !doc.updateTime || seen.has(id)) throw new Error('Unexpected or sparse document');
      seen.add(id); metadata.push(doc.name);
    }
    const countResult = await read('count', { collection, readTime });
    const counts = Array.isArray(countResult) ? countResult.filter(x => x.result?.aggregateFields?.documentCount) : [];
    if (counts.length !== 1 || counts[0].result.aggregateFields.documentCount.integerValue !== String(documents.length)) throw new Error('Count mismatch');
    if (collection === 'plants') {
      if (documents.length !== plants.documentCount) throw new Error('Primary backup mismatch');
      continue;
    }
    const file = `collection-${String(index.length).padStart(3, '0')}.json`;
    const bytes = Buffer.from(stringify({ format: 'ficus-firestore-collection/v1', projectId, readTime, collection, documents }));
    await fs.writeFile(path.join(directory, file), bytes, { flag: 'wx', mode: 0o600 });
    if (hash(await fs.readFile(path.join(directory, file))) !== hash(bytes)) throw new Error('Backup write mismatch');
    index.push({ collection, file, count: documents.length, sha256: hash(bytes) });
  }
  let next = 0;
  await Promise.all(Array.from({ length: 8 }, async () => {
    while (next < metadata.length) {
      const documentName = metadata[next++];
      const children = await pages(read, 'children', { documentName, readTime }, 'collectionIds');
      if (children.length) throw new Error('Nested collections require a separate complete export');
    }
  }));
  const manifest = { format: 'ficus-firestore-complete/v1', projectId, readTime, subcollectionsChecked: true,
    collections: index, documentCount: index.reduce((n, item) => n + item.count, 0), completedAt: new Date().toISOString() };
  await fs.writeFile(path.join(directory, 'complete-integrity.json'), JSON.stringify(manifest, null, 2), { flag: 'wx', mode: 0o600 });
  return verifyCompleteBackup(directory);
}
async function verifyCompleteBackup(directory) {
  const manifest = JSON.parse(await fs.readFile(path.join(directory, 'complete-integrity.json'), 'utf8'));
  if (manifest.format !== 'ficus-firestore-complete/v1' || manifest.subcollectionsChecked !== true || !Array.isArray(manifest.collections)) throw new Error('Incomplete backup');
  let count = 0; const names = new Set();
  for (const item of manifest.collections) {
    if (names.has(item.collection) || !/^(plants|collection-\d{3})\.json$/.test(item.file)) throw new Error('Invalid complete manifest');
    names.add(item.collection);
    const bytes = await fs.readFile(path.join(directory, item.file));
    if (hash(bytes) !== item.sha256) throw new Error('Checksum mismatch');
    const data = JSON.parse(bytes.toString('utf8'));
    if (data.projectId !== manifest.projectId || data.readTime !== manifest.readTime || data.collection !== item.collection || data.documents.length !== item.count) throw new Error('Snapshot mismatch');
    count += item.count;
  }
  if (!names.has('plants') || count !== manifest.documentCount) throw new Error('Count mismatch');
  await verifyBackup(directory);
  return { directory, collections: manifest.collections.length, documentCount: count, readTime: manifest.readTime, verified: true };
}
async function main() {
  const args = process.argv.slice(2);
  if (args.length === 2 && args[0] === '--verify') { console.log(JSON.stringify(await verifyCompleteBackup(path.resolve(args[1])))); return; }
  const { parseArgs, assertLocalProject } = require('./backup-firestore.cjs');
  const { projectId } = parseArgs(args); assertLocalProject(projectId, process.env);
  const child = spawnSync(process.execPath, [path.resolve(__dirname, 'backup-firestore.cjs'), '--project', projectId],
    { encoding: 'utf8', env: { ...process.env, GRPC_VERBOSITY: 'NONE' }, timeout: 240000, maxBuffer: 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'] });
  if (child.status !== 0) throw new Error('Primary backup failed');
  const primary = JSON.parse(child.stdout);
  const { auth, db } = require('../server/firebase.cjs').getFirebase();
  try {
    const resource = `projects/${projectId}/databases/(default)/documents`;
    const root = 'https://firestore.googleapis.com/v1/' + resource;
    const read = async (kind, data) => {
      const { access_token } = await auth.app.options.credential.getAccessToken();
      let url = root, body;
      if (kind === 'collections' || kind === 'children') {
        if (kind === 'children') {
          if (!data.documentName.startsWith(resource + '/')) throw new Error('Invalid resource');
          url = 'https://firestore.googleapis.com/v1/' + data.documentName.split('/').map(encodeURIComponent).join('/');
        }
        url += ':listCollectionIds'; body = { readTime: data.readTime, pageSize: 100, ...(data.pageToken ? { pageToken: data.pageToken } : {}) };
      } else if (kind === 'documents') {
        const target = new URL(root + '/' + encodeURIComponent(data.collection));
        target.searchParams.set('readTime', data.readTime); target.searchParams.set('pageSize', '100'); target.searchParams.set('showMissing', 'true');
        if (data.projection) target.searchParams.set('mask.fieldPaths', 'userId');
        if (data.pageToken) target.searchParams.set('pageToken', data.pageToken);
        url = target;
      } else if (kind === 'count') {
        url += ':runAggregationQuery'; body = { readTime: data.readTime, structuredAggregationQuery: { structuredQuery: { from: [{ collectionId: data.collection }] }, aggregations: [{ alias: 'documentCount', count: {} }] } };
      } else throw new Error('Read operation required');
      const response = await fetch(url, { method: body ? 'POST' : 'GET', headers: { Authorization: 'Bearer ' + access_token, 'Content-Type': 'application/json' },
        body: body ? JSON.stringify(body) : undefined, redirect: 'error', signal: AbortSignal.timeout(60000) });
      if (!response.ok) throw new Error('Snapshot read failed'); return response.json();
    };
    console.log(JSON.stringify(await completeBackup({ directory: primary.directory, projectId, read })));
  } finally { await db.terminate(); }
}
if (require.main === module) main().catch(() => { console.error('Complete backup not confirmed. Retain earlier backups; raw errors, credentials and documents are hidden.'); process.exitCode = 1; });
module.exports = { completeBackup, verifyCompleteBackup };
