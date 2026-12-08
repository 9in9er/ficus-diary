#!/usr/bin/env node
'use strict';
// One-time, read-only S3 exporter. Not used by the PHP backend.
const fs = require('node:fs/promises');
const path = require('node:path');
const { createHash, randomUUID } = require('node:crypto');
const { S3Client, ListObjectsV2Command, GetObjectCommand } = require('@aws-sdk/client-s3');

const validKey = (key) => typeof key === 'string'
  && /^plants\/[a-f0-9]{64}\/[A-Za-z0-9_-]{1,128}\/photos\/[a-f0-9-]{36}\.webp$/.test(key);
const digest = (bytes, algorithm = 'sha256') => createHash(algorithm).update(bytes).digest('hex');

async function inventory(client, bucket) {
  const entries = [];
  const tokens = new Set();
  let token;
  do {
    const page = await client.send(new ListObjectsV2Command({ Bucket: bucket, Prefix: 'plants/', ContinuationToken: token }));
    for (const object of page.Contents || []) {
      if (/\/uploads\//.test(object.Key)) continue; // Old, unfinished tickets deliberately do not migrate.
      if (!validKey(object.Key) || !object.ETag || !Number.isSafeInteger(object.Size) || object.Size < 1) throw new Error('Unexpected source object');
      entries.push({ key: object.Key, size: object.Size, etag: object.ETag });
    }
    if (page.IsTruncated && (!page.NextContinuationToken || tokens.has(page.NextContinuationToken))) throw new Error('Invalid source pagination');
    token = page.IsTruncated ? page.NextContinuationToken : undefined;
    if (token) tokens.add(token);
  } while (token);
  entries.sort((a, b) => a.key.localeCompare(b.key, 'en'));
  if (new Set(entries.map((x) => x.key)).size !== entries.length) throw new Error('Duplicate source keys');
  return entries;
}

async function safeDirectory(root, key) {
  let current = root;
  for (const part of key.split('/').slice(0, -1)) {
    current = path.join(current, part);
    try { await fs.mkdir(current, { mode: 0o700 }); } catch (e) { if (e.code !== 'EEXIST') throw e; }
    const stat = await fs.lstat(current);
    if (!stat.isDirectory() || stat.isSymbolicLink()) throw new Error('Unsafe destination path');
  }
  return current;
}

async function exportPhotos({ client, bucket, destination }) {
  // Use a dedicated private directory. No source writes/deletes exist in this script.
  const root = path.resolve(destination);
  const relative = path.relative(path.resolve(__dirname, '..'), root);
  const insideRepository = relative === '' || (relative !== '..' && !relative.startsWith('..' + path.sep) && !path.isAbsolute(relative));
  if (insideRepository && !['backups', 'migration-data'].includes(relative.split(path.sep)[0])) throw new Error('Photo exports must stay outside tracked/public repository directories');
  await fs.mkdir(root, { recursive: true, mode: 0o700 });
  if ((await fs.lstat(root)).isSymbolicLink() || await fs.realpath(root) !== root) throw new Error('Unsafe export root');
  const manifestPath = path.join(root, 'manifest.json');
  // Remove only the previous completion marker: failed reruns must never look complete.
  try { const stat = await fs.lstat(manifestPath); if (stat.isSymbolicLink()) throw new Error('Unsafe manifest'); await fs.unlink(manifestPath); }
  catch (e) { if (e.code !== 'ENOENT') throw e; }
  const before = await inventory(client, bucket);
  if (!before.length) throw new Error('No source photos; refusing empty migration');
  const objects = [];
  for (const item of before) {
    await safeDirectory(root, item.key);
    const response = await client.send(new GetObjectCommand({ Bucket: bucket, Key: item.key, IfMatch: item.etag }));
    const chunks = [];
    let length = 0;
    for await (const chunk of response.Body) {
      length += chunk.length;
      if (length > item.size) { response.Body.destroy?.(); throw new Error('Source length changed'); }
      chunks.push(chunk);
    }
    const bytes = Buffer.concat(chunks);
    if (bytes.length !== item.size || response.ContentLength !== item.size || response.ETag !== item.etag) throw new Error('Source object changed');
    const md5 = item.etag.replaceAll('"', '');
    if (/^[a-f0-9]{32}$/i.test(md5) && digest(bytes, 'md5') !== md5.toLowerCase()) throw new Error('Source checksum mismatch');
    const target = path.join(root, ...item.key.split('/'));
    try { if ((await fs.lstat(target)).isSymbolicLink()) throw new Error('Unsafe target'); }
    catch (e) { if (e.code !== 'ENOENT') throw e; }
    const temp = `${target}.${randomUUID()}.part`;
    await fs.writeFile(temp, bytes, { flag: 'wx', mode: 0o600 });
    if (digest(await fs.readFile(temp)) !== digest(bytes)) throw new Error('Export write mismatch');
    await fs.rename(temp, target);
    objects.push({ ...item, sha256: digest(bytes) });
  }
  const after = await inventory(client, bucket);
  if (JSON.stringify(before) !== JSON.stringify(after)) throw new Error('Source inventory changed; stop writes and repeat export');
  const manifest = { version: 1, complete: true, count: objects.length,
    totalBytes: objects.reduce((n, item) => n + item.size, 0), objects };
  const partial = path.join(root, `manifest-${randomUUID()}.part`);
  try {
    await fs.writeFile(partial, JSON.stringify(manifest, null, 2) + '\n', { flag: 'wx', mode: 0o600 });
    await fs.link(partial, manifestPath); // Never publish a partial completion manifest.
  } finally { await fs.unlink(partial).catch(() => {}); }
  return { count: manifest.count, totalBytes: manifest.totalBytes };
}

async function main() {
  const args = process.argv.slice(2);
  if (args.length !== 2 || args[0] !== '--destination') throw new Error('Usage: node scripts/export-regru-photos.cjs --destination PRIVATE_DIRECTORY');
  const env = process.env;
  if (!env.YANDEX_BUCKET_NAME || !env.YANDEX_ACCESS_KEY_ID || !env.YANDEX_SECRET_ACCESS_KEY) throw new Error('Missing source configuration');
  const endpoint = env.YANDEX_S3_ENDPOINT || 'https://storage.yandexcloud.net';
  const source = new URL(endpoint);
  if (source.origin !== 'https://storage.yandexcloud.net' || source.pathname !== '/' || source.search || source.hash || source.username || source.password) throw new Error('Unexpected source endpoint');
  const client = new S3Client({ endpoint, region: 'ru-central1', forcePathStyle: true,
    credentials: { accessKeyId: env.YANDEX_ACCESS_KEY_ID, secretAccessKey: env.YANDEX_SECRET_ACCESS_KEY },
    requestChecksumCalculation: 'WHEN_REQUIRED', responseChecksumValidation: 'WHEN_REQUIRED' });
  const result = await exportPhotos({ client, bucket: env.YANDEX_BUCKET_NAME, destination: args[1] });
  console.log(`Export verified: ${result.count} objects, ${result.totalBytes} bytes.`);
}
if (require.main === module) main().catch(() => { console.error('Export failed. No source objects were modified; no completion manifest is valid. Check private configuration, access and source freeze.'); process.exitCode = 1; });
module.exports = { validKey, inventory, exportPhotos };
