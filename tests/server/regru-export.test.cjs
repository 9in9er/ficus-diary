const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const { createHash } = require('node:crypto');
const { exportPhotos, validKey } = require('../../scripts/export-regru-photos.cjs');

const key = `plants/${'a'.repeat(64)}/plant-1/photos/12345678-1234-1234-1234-123456789abc.webp`;
const bytes = Buffer.from('unchanged-source-binary-fixture');
const etag = `"${createHash('md5').update(bytes).digest('hex')}"`;
async function fixture(t) {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'ficus-export-'));
  t.after(async () => {
    assert.equal(path.dirname(root), path.resolve(os.tmpdir()));
    assert.ok(path.basename(root).startsWith('ficus-export-'));
    await fs.rm(root, { recursive: true, force: true });
  });
  return root;
}
function client(overrides = {}) {
  const calls = [];
  return { calls, async send(command) {
    calls.push(command);
    if (command.constructor.name === 'ListObjectsV2Command') {
      return overrides.list ? overrides.list(command, calls) : { Contents: [{ Key: key, Size: bytes.length, ETag: etag }] };
    }
    assert.equal(command.constructor.name, 'GetObjectCommand');
    assert.equal(command.input.IfMatch, etag);
    return overrides.get ? overrides.get(command) : { ContentLength: bytes.length, ETag: etag, Body: [bytes] };
  } };
}

test('REG.RU export preserves exact bytes and keys, verifies source twice, and can be repeated', async (t) => {
  const root = await fixture(t); const source = client();
  const result = await exportPhotos({ client: source, bucket: 'test-bucket', destination: root });
  assert.deepEqual(result, { count: 1, totalBytes: bytes.length });
  assert.deepEqual(await fs.readFile(path.join(root, ...key.split('/'))), bytes);
  const manifest = JSON.parse(await fs.readFile(path.join(root, 'manifest.json'), 'utf8'));
  assert.equal(manifest.complete, true); assert.equal(manifest.objects[0].key, key);
  assert.equal(manifest.objects[0].sha256, createHash('sha256').update(bytes).digest('hex'));
  assert.deepEqual(source.calls.map((c) => c.constructor.name), ['ListObjectsV2Command', 'GetObjectCommand', 'ListObjectsV2Command']);
  assert.deepEqual(await exportPhotos({ client: source, bucket: 'test-bucket', destination: root }), result);
});

test('REG.RU export rejects truncated, modified and checksum-mismatching sources without completion marker', async (t) => {
  for (const response of [
    { ContentLength: bytes.length, ETag: etag, Body: [bytes.subarray(1)] },
    { ContentLength: bytes.length, ETag: 'changed-etag', Body: [bytes] },
    { ContentLength: bytes.length, ETag: etag, Body: [Buffer.alloc(bytes.length)] },
  ]) {
    const root = await fixture(t);
    await assert.rejects(exportPhotos({ client: client({ get: () => response }), bucket: 'test-bucket', destination: root }));
    await assert.rejects(fs.stat(path.join(root, 'manifest.json')), { code: 'ENOENT' });
  }
});

test('REG.RU export invalidates stale manifest and refuses a changed final inventory', async (t) => {
  const root = await fixture(t);
  await fs.writeFile(path.join(root, 'manifest.json'), '{"complete":true}');
  let pages = 0;
  const source = client({ list: () => ({ Contents: ++pages === 1 ? [{ Key: key, Size: bytes.length, ETag: etag }] : [] }) });
  await assert.rejects(exportPhotos({ client: source, bucket: 'test-bucket', destination: root }), /inventory changed/);
  await assert.rejects(fs.stat(path.join(root, 'manifest.json')), { code: 'ENOENT' });
});

test('REG.RU export paginates, skips staging and rejects unexpected paths and duplicate keys', async (t) => {
  const root = await fixture(t);
  let pages = 0;
  const source = client({ list: () => ++pages % 2 === 1
    ? { Contents: [{ Key: key.replace('/photos/', '/uploads/'), Size: 1, ETag: etag }], IsTruncated: true, NextContinuationToken: 'page-2' }
    : { Contents: [{ Key: key, Size: bytes.length, ETag: etag }] } });
  assert.equal((await exportPhotos({ client: source, bucket: 'test-bucket', destination: root })).count, 1);
  assert.equal(validKey(key.replace('/plant-1/', '/../')), false);
  for (const contents of [[{ Key: '../outside', Size: 1, ETag: etag }], Array(2).fill({ Key: key, Size: 1, ETag: etag })]) {
    await assert.rejects(exportPhotos({ client: client({ list: () => ({ Contents: contents }) }), bucket: 'test-bucket', destination: root }));
  }
});

test('REG.RU export refuses symlink destinations', { skip: process.platform === 'win32' }, async (t) => {
  const root = await fixture(t); const outside = await fixture(t);
  await fs.symlink(outside, path.join(root, 'plants'));
  await assert.rejects(exportPhotos({ client: client(), bucket: 'test-bucket', destination: root }), /Unsafe destination/);
  assert.deepEqual(await fs.readdir(outside), []);
});

test('REG.RU export rejects multi-page token cycles and multipart objects use SHA-256 without treating ETag as MD5', async (t) => {
  const root = await fixture(t);
  let page = 0;
  const cycling = client({ list: () => ({ Contents: [], IsTruncated: true, NextContinuationToken: ++page % 2 ? 'a' : 'b' }) });
  await assert.rejects(exportPhotos({ client: cycling, bucket: 'test-bucket', destination: root }), /pagination/);
  const multipart = '"not-an-md5-2"';
  const source = { async send(command) {
    if (command.constructor.name === 'ListObjectsV2Command') return { Contents: [{ Key: key, Size: bytes.length, ETag: multipart }] };
    assert.equal(command.input.IfMatch, multipart);
    return { ContentLength: bytes.length, ETag: multipart, Body: [bytes] };
  } };
  await exportPhotos({ client: source, bucket: 'test-bucket', destination: root });
  const manifest = JSON.parse(await fs.readFile(path.join(root, 'manifest.json'), 'utf8'));
  assert.equal(manifest.objects[0].sha256, createHash('sha256').update(bytes).digest('hex'));
});
