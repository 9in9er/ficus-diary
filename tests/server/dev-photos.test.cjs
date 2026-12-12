const { test } = require('node:test');
const assert = require('node:assert/strict');
const express = require('express');
const photos = require('../../server/photos.cjs');
const setupProxy = require('../../src/setupProxy');

test('CRA serves the photo API with the production handler and bounded JSON requests', async (t) => {
  const createHandler = photos.createHandler;
  t.mock.method(photos, 'createHandler', () => createHandler({
    getServices: () => ({
      auth: { verifyIdToken: async (token, revoked) => {
        assert.equal(token, 'local-test-token');
        assert.equal(revoked, true);
        return { uid: 'owner' };
      } },
      db: { collection: () => ({ doc: () => ({ get: async () => ({
        exists: true, data: () => ({ userId: 'owner' }),
      }) }) }) },
    }),
  }));
  const app = express();
  setupProxy(app, { env: { FICUS_PHOTO_BACKEND: 'legacy' } });
  const server = await new Promise((resolve, reject) => {
    const listener = app.listen(0, '127.0.0.1', () => resolve(listener));
    listener.on('error', reject);
  });
  t.after(() => new Promise((resolve) => server.close(resolve)));
  const url = `http://127.0.0.1:${server.address().port}/api/photos`;
  const post = (body, authenticated = true) => fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json',
      ...(authenticated ? { Authorization: 'Bearer local-test-token' } : {}) },
    body,
  });

  await t.test('GET reaches the API instead of returning a CRA 404', async () => {
    const response = await fetch(url);
    assert.equal(response.status, 405);
    assert.equal(response.headers.get('allow'), 'POST');
    assert.equal(typeof (await response.json()).error, 'string');
  });
  await t.test('POST still requires authentication', async () => {
    const response = await post('{}', false);
    assert.equal(response.status, 401);
    assert.equal(typeof (await response.json()).error, 'string');
  });
  await t.test('authenticated JSON reaches the photo service', async () => {
    const response = await post(JSON.stringify({ action: 'read', plantId: 'plant-1' }));
    assert.equal(response.status, 200);
    assert.equal(response.headers.get('cache-control'), 'private, no-store');
    assert.deepEqual(await response.json(), { url: null });
  });
  await t.test('malformed JSON is rejected by the handler', async () => {
    const response = await post('{broken');
    assert.equal(response.status, 400);
    assert.equal(typeof (await response.json()).error, 'string');
  });
  await t.test('oversized JSON returns a JSON error', async () => {
    const response = await post(JSON.stringify({ text: 'x'.repeat(32768) }));
    assert.equal(response.status, 413);
    assert.equal(response.headers.get('cache-control'), 'private, no-store');
    assert.deepEqual(await response.json(), { error: 'Слишком большой запрос.' });
  });
});

test('CRA proxies migrated photo API and relative signed files on the local origin', async (t) => {
  const bytes = Buffer.from('synthetic-webp-bytes');
  const received = [];
  const upstream = express();
  upstream.use(express.raw({ type: () => true, limit: '6mb' }));
  upstream.use((req, res) => {
    received.push({ method: req.method, url: req.originalUrl, auth: req.headers.authorization,
      cookie: req.headers.cookie, body: req.body });
    if (req.path === '/api/photos') {
      if (!req.headers.authorization) return res.status(401).json({ error: 'Войдите в аккаунт.' });
      return res.set('Cache-Control', 'private, no-store').json({ url: '/api/files?token=test-capability' });
    }
    if (req.method === 'PUT') return res.json({ uploaded: true });
    return res.type('image/webp').set('Cache-Control', 'private, max-age=300').send(bytes);
  });
  const listen = (app) => new Promise((resolve) => {
    const server = app.listen(0, '127.0.0.1', () => resolve(server));
  });
  const backend = await listen(upstream);
  t.after(() => new Promise((resolve) => backend.close(resolve)));
  const app = express();
  setupProxy(app, { env: { FICUS_PHOTO_API_ORIGIN: `http://127.0.0.1:${backend.address().port}` } });
  app.use((req, res) => res.status(404).send('frontend fallback'));
  const frontend = await listen(app);
  t.after(() => new Promise((resolve) => frontend.close(resolve)));
  const origin = `http://127.0.0.1:${frontend.address().port}`;
  const body = JSON.stringify({ action: 'read', plantId: 'test-plant', variant: 'thumbnail' });
  const api = await fetch(origin + '/api/photos', { method: 'POST', headers: {
    Authorization: 'Bearer test-id-token', 'Content-Type': 'application/json', Cookie: 'local-only=test',
  }, body });
  assert.equal(api.status, 200);
  assert.equal(api.headers.get('cache-control'), 'private, no-store');
  const { url } = await api.json();
  const image = await fetch(new URL(url, origin));
  assert.equal(image.headers.get('content-type'), 'image/webp');
  assert.deepEqual(Buffer.from(await image.arrayBuffer()), bytes);
  const upload = await fetch(new URL(url, origin), { method: 'PUT', headers: { 'Content-Type': 'image/webp' }, body: bytes });
  assert.equal(upload.status, 200);
  assert.equal(received[0].auth, 'Bearer test-id-token');
  assert.equal(received[0].cookie, undefined);
  assert.equal(received[0].body.toString(), body);
  assert.equal(received[1].url, '/api/files?token=test-capability');
  assert.deepEqual(received[2].body, bytes);
  assert.equal((await fetch(origin + '/api/photos', { method: 'POST' })).status, 401);
  assert.equal(await (await fetch(origin + '/plants')).text(), 'frontend fallback');
});

test('CRA rejects insecure remote photo targets', () => {
  for (const target of ['http://remote.invalid', 'https://user:password@example.com', 'https://example.com/api']) {
    assert.throws(() => setupProxy(express(), { env: { FICUS_PHOTO_API_ORIGIN: target } }));
  }
});
