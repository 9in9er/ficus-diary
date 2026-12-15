'use strict';
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');

module.exports = async function photoSmoke({ loadTs, wire, fixture, check, php }) {
  const { SqlApiClient, SqlAuthApi } = loadTs('client');
  const { SqlSession } = loadTs('session');
  const { PhotoApi } = loadTs('photos');
  const { SqlPhotos } = loadTs('photoOperations');
  const { PlantApi, PlantStore } = loadTs('plants');
  const image = code => {
    const result = spawnSync(php, ['-r', code], { maxBuffer: 1024 * 1024 });
    assert.equal(result.status, 0, 'synthetic image CLI');
    return result.stdout;
  };
  const makeFile = color => new Blob([image(`
    $im=imagecreatetruecolor(800,400);
    imagefill($im,0,0,imagecolorallocate($im,${color},70,120));
    imagewebp($im,null,90);
  `)], { type: 'image/webp' });
  const first = makeFile(120), second = makeFile(230);
  let losePath = '', replayKeys = [];
  let batches = [], gets = 0;
  let holdPut;
  let started;
  const transport = async (url, options) => {
    const pathname = new URL(url).pathname;
    if (holdPut && pathname.endsWith('/photo-files') && options.method === 'PUT') {
      started();
      await holdPut;
    }
    const response = await wire(url, options);
    if (pathname.endsWith('/photo-links')) {
      const items = JSON.parse(options.body).items;
      batches.push({ count: items.length, variant: items[0].variant, bytes: response.byteLength });
    }
    if (pathname.endsWith('/photo-files') && options.method === 'GET') gets++;
    if (pathname.endsWith('/commit')) replayKeys.push(options.headers['Idempotency-Key']);
    if (losePath && pathname.endsWith(losePath)) {
      losePath = '';
      await response.json();
      throw Error('Synthetic lost reply');
    }
    return response;
  };
  const client = new SqlApiClient(transport, 'https://localhost:3443');
  const session = new SqlSession(new SqlAuthApi(client));
  let auth;
  session.subscribe(state => { auth = state; });
  await session.check();
  check(auth.status === 'authenticated', 'photo domain uses the authenticated HTTPS SqlSession');
  const plants = new PlantStore(new PlantApi(client));
  const owner = auth.user.id;
  const api = new PhotoApi(client, plants.api);
  const photos = new SqlPhotos(api, plants, owner);
  const signal = () => new AbortController().signal;
  const link = (plant, variant = 'thumbnail') => photos.links.read({ plantId: plant.id, photoGeneration: plant.photoGeneration, variant }, signal());
  const get = async (plant, variant = 'thumbnail') => api.file((await link(plant, variant)).url);
  const dimensions = async blob => {
    assert.equal(blob.type, 'image/webp');
    const result = spawnSync(php, ['-r', '$p=getimagesizefromstring(stream_get_contents(STDIN)); echo json_encode([$p[0],$p[1],$p["mime"]]);'], {
      input: Buffer.from(await blob.arrayBuffer()), encoding: 'utf8',
    });
    assert.equal(result.status, 0);
    return JSON.parse(result.stdout);
  };
  try {
    let state;
    plants.subscribe(value => { state = value; });
    await plants.start();
    let plant = await photos.save('photo-plant', { file: first }, { fields: { name: 'Photo measurement source' } });
    check(plant.photoGeneration === 1 && !!plant.photoKey && !!plant.photoThumbKey && state.items.some(value => value.id === plant.id),
      'local draft publishes both refs and reaches the active collection');
    assert.deepEqual(await dimensions(await get(plant)), [300, 150, 'image/webp']);
    assert.deepEqual(await dimensions(await get(plant, 'original')), [800, 400, 'image/webp']);
    check(batches.map(batch => batch.variant).join(',') === 'thumbnail,original', 'real WebP variants have distinct sizes and separate on-demand links');

    await plants.select('wishlist');
    const wish = await photos.save('photo-wish', { file: first }, { fields: { name: 'Synthetic photo wish', isWishlisted: true, description: 'Synthetic note', links: ['https://example.invalid/item'], price: '1.25' } });
    check(state.items.some(value => value.id === wish.id) && wish.description === 'Synthetic note' && wish.price === '1.25' && wish.links.length === 1, 'photo wishlist retains all form fields');
    await plants.lifecycle(wish.id, 'acquire', { acquiredAt: '2026-03-29' }, wish.revision);
    const acquired = plants.entity(wish.id);
    check(!acquired.isWishlisted && acquired.photoKey === wish.photoKey && acquired.photoThumbKey === wish.photoThumbKey && acquired.photoGeneration === wish.photoGeneration, 'wishlist transfer retains immutable refs');
    await plants.select('collection');

    const bad = new Blob(['not WebP'], { type: 'image/webp' });
    await assert.rejects(photos.save('invalid-photo', { file: bad }, { parent: plant }), error => error.status >= 400 && error.status < 500);
    check((await plants.detail(plant.id)).photoKey === plant.photoKey && (await get(plant)).size > 0, 'server rejects invalid bytes and previous photo stays readable');
    await photos.cancel('invalid-photo');

    replayKeys = [];
    losePath = '/commit';
    await assert.rejects(photos.save('replace-photo', { file: second }, { parent: plant }), { code: 'network_error' });
    const replaced = await photos.resume('replace-photo');
    check(replayKeys.length === 2 && replayKeys[0] === replayKeys[1] && replaced.photoGeneration === plant.photoGeneration + 1 && replaced.photoKey !== plant.photoKey, 'lost commit response replays once and returns a new immutable reference');
    plant = replaced;

    let external = await photos.save('external-photo', { url: 'https://example.invalid/synthetic.webp' }, { parent: plant });
    check(external.photoKey === null && external.photoGeneration === plant.photoGeneration + 1, 'external URL replaces local refs without contacting the external host');
    plant = await photos.save('local-again', { file: first }, { parent: external });
    check(plant.photo === null && !!plant.photoKey && (await get(plant)).size > 0, 'local replacement clears the external reference');
    const detached = await photos.save('detach-photo', { url: null }, { parent: acquired });
    check(detached.photoKey === null && detached.photoThumbKey === null && detached.photoGeneration === acquired.photoGeneration + 1, 'detach preserves the plant and clears its photo refs');

    const externalWish = await photos.save('external-wish', { url: 'https://example.invalid/wish.webp' }, { fields: { name: 'Synthetic external wish', isWishlisted: true } });
    check(externalWish.isWishlisted && !!externalWish.photo && externalWish.photoGeneration === 1, 'external wishlist create uses the atomic external endpoint');
    losePath = '/photo-drafts';
    await assert.rejects(photos.save('cancel-draft', { file: second }, { fields: { name: 'Synthetic cancelled draft' } }), { code: 'network_error' });
    await photos.cancel('cancel-draft');
    await plants.load();
    check(!state.items.some(value => value.name === 'Synthetic cancelled draft') && !photos.has('cancel-draft'), 'lost draft creation reply resolves safely for cancellation without publication');

    process.env.FICUS_LOCAL_PLANT_ID = plant.id;
    try { fixture('seed-photo-measurement'); }
    finally { delete process.env.FICUS_LOCAL_PLANT_ID; }
    await plants.setQuery({ search: 'Photo measurement' });
    const measurement = state.items.filter(value => value.photoKey);
    check(measurement.length === 50, '50-card synthetic photo measurement has valid local refs');
    photos.links.clear(); batches = []; gets = 0;
    for (const section of [measurement.slice(0, 30), measurement.slice(30)]) {
      const thumbnails = await Promise.all(section.map(value => link(value)));
      // Simulated file GETs are separate from the signed link batch and bounded.
      for (let offset = 0; offset < thumbnails.length; offset += 10) {
        await Promise.all(thumbnails.slice(offset, offset + 10).map(value => api.file(value.url)));
      }
    }
    check(batches.map(batch => batch.count).join(',') === '30,20' && batches.every(batch => batch.variant === 'thumbnail') && gets === 50, 'cold measurement uses two thumbnail POSTs, 50 file GETs and zero original reads');
    console.log('MEASURE cold batch response bytes: ' + batches.map(batch => batch.bytes).join(' + '));
    batches = []; gets = 0;
    await Promise.all(measurement.map(value => link(value)));
    check(batches.length === 0 && gets === 0, 'warm measurement reuses all 50 links before file retrieval');
    await plants.select('wishlist'); await plants.select('collection');
    await Promise.all(measurement.map(value => link(value)));
    check(batches.length === 0, 'switching sections does not evict thumbnail links');
    await plants.care(plant.id, { kind: 'water' }, plant.revision);
    plant = plants.entity(plant.id);
    await Promise.all(measurement.map(value => link(value)));
    check(batches.length === 0 && gets === 0, 'watering changes revision without evicting valid photo links');
    const latest = await photos.save('one-change', { file: second }, { parent: plant });
    await Promise.all(measurement.map(value => link(value.id === latest.id ? latest : value)));
    check(batches.length === 1 && batches[0].count === 1, 'one replacement refreshes only one thumbnail link');

    let release;
    holdPut = new Promise(resolve => { release = resolve; });
    const reached = new Promise(resolve => { started = resolve; });
    const pending = photos.save('logout-upload', { file: first }, { parent: latest });
    const rejected = assert.rejects(pending, { code: 'stale_response' });
    await Promise.race([reached, pending]);
    await session.logout();
    release();
    await rejected;
    check(auth.status === 'anonymous' && photos.slots().length === 0 && plants.entity(latest.id) === undefined, 'real logout clears photo operations and rejects the late upload');
    await assert.rejects(link(latest));
    check(true, 'cleared cache cannot return an old account signed link');
  } finally { photos.dispose(); plants.dispose(); session.dispose(); }
};
