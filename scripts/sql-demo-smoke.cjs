'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { spawnSync } = require('node:child_process');

module.exports = async function demoSmoke({ loadTs, wire, check, directory, php }) {
  // The owner's demo is left untouched. Mutations run on a separate demo copy.
  const label = path.basename(directory);
  assert.match(label, /^check-[a-z0-9-]+$/);
  const credentials = fs.readFileSync(path.join(directory, 'demo-login.txt'), 'utf8');
  const passwords = Array.from(credentials.matchAll(/: ([a-f0-9]{48})/g), match => match[1]);
  assert.equal(passwords.length, 2);
  const { SqlApiClient, SqlAuthApi } = loadTs('client');
  const { SqlSession } = loadTs('session');
  const { PlantApi, PlantStore } = loadTs('plants');
  const { CareApi, CareStore } = loadTs('care');
  const { AnalyticsApi } = loadTs('analytics');
  const { PhotoApi } = loadTs('photos');
  const { SqlPhotos } = loadTs('photoOperations');
  const calls = [];
  let dropped = false;
  const keys = [];
  const client = new SqlApiClient(async (url, options) => {
    const path = new URL(url).pathname;
    calls.push({ path, method: options.method });
    const response = await wire(url, options);
    if (path.endsWith('/notes') && options.method === 'POST') {
      keys.push(options.headers['Idempotency-Key']);
      if (dropped) { dropped = false; throw Error('Synthetic committed response loss'); }
    }
    return response;
  }, 'https://localhost:3443');
  const auth = new SqlAuthApi(client);
  const broadcast = [];
  const session = new SqlSession(auth, type => broadcast.push(type));
  let identity;
  session.subscribe(state => { identity = state; });
  const api = new PlantApi(client);
  const store = new PlantStore(api);
  let page;
  store.subscribe(state => { page = state; });
  const care = new CareStore(new CareApi(client), ids => store.reconcileCare(ids));
  let dashboard;
  care.subscribe(state => { dashboard = state; });
  const analytics = new AnalyticsApi(client, api);
  const photoApi = new PhotoApi(client, api);
  let photos;
  const signal = () => new AbortController().signal;
  const wait = async predicate => {
    for (let i = 0; i < 80; i++) {
      if (predicate()) return;
      await new Promise(resolve => setTimeout(resolve, 25));
    }
    throw Error('Demo smoke state not reached');
  };
  const makeFile = color => {
    const result = spawnSync(php, ['-r', '$im=imagecreatetruecolor(400,600); imagefill($im,0,0,imagecolorallocate($im,' + color + ',120,90)); imagewebp($im);']);
    assert.equal(result.status, 0);
    return new Blob([result.stdout], { type: 'image/webp' });
  };
  const today = new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Moscow' });

  try {
    await session.check();
    await session.login(process.env.FICUS_SQL_DEMO_RESUME === '1' ? 'change-demo@example.invalid' : 'local@example.invalid', passwords[0]);
    const originalId = identity.user.id;
    check(identity.user.emailVerified, 'primary demo account is verified and authenticated');
    if (process.env.FICUS_SQL_DEMO_RESUME === '1') {
      await store.start();
      check(page.settings.preferences.plantsGridColumns === 8 && page.settings.preferences.plantsSortMode === 'name'
        && page.settings.timezone === 'Europe/Paris', 'stopping and restarting the same fixture preserves settings and timezone');
      await store.setQuery({ search: 'Integration synthetic fern' });
      check(page.items.some(plant => plant.name === 'Integration synthetic fern'), 'same fixture retains user-created plant after restart');
      await session.logout();
      return;
    }
    photos = new SqlPhotos(photoApi, store, identity.user.id);
    // Inspect the dedicated views without warming the main collection.
    await store.select('wishlist');
    calls.length = 0;
    await store.start();
    check(page.navigation.sold === 8 && page.navigation.trash === 5 && page.navigation.wishlistTrash === 3,
      'navigation separates sold, deleted with sales metadata and wishlist trash');
    check(page.total === 12 && calls.filter(call => call.path === '/api/v1/plants').length === 1, 'direct wishlist reads only its own page');
    await store.select('wishlistTrash');
    check(page.total === 3, 'wishlist trash contains three fixtures');
    await store.select('trash');
    check(page.total === 5 && page.items.some(plant => plant.soldAt), 'collection trash includes a previously sold plant');
    await store.select('sold');
    check(page.total === 8 && page.summary?.incompleteData, 'sales fixture contains eight entries and incomplete prices');
    await store.select('collection');
    check(page.items.length === 50 && page.total === 70, 'visible collection has 70 plants with a 50-card first page');
    await store.load(true);
    check(page.items.length === 70, 'second page loads remaining plants');
    const card = page.items.find(plant => plant.photoKey);
    const variants = await photoApi.links(['thumbnail','original'].map(variant => ({ plantId: card.id, photoGeneration: card.photoGeneration, variant })), signal());
    for (const item of variants.items) assert.equal((await photoApi.file(item.url)).type, 'image/webp');
    check(variants.items.every(item => item.state === 'local') && page.items.some(plant => !plant.photoKey), 'demo serves both WebP versions and has plants without photos');
    await store.setQuery({ hidden: 'only' });
    check(page.total === 5, 'hidden filter has five plants');
    await store.setQuery({ hidden: 'visible', search: '' });

    const fern = await photos.save('fern', { file: makeFile(80) }, { fields: { name: 'Integration synthetic fern', price: '0.00' } });
    await store.patch(fern.id, { description: 'Synthetic revision check' }, fern.revision);
    await assert.rejects(store.patch(fern.id, { description: 'Stale' }, fern.revision), { status: 409 });
    dropped = true;
    await assert.rejects(store.note(fern.id, 'add', 'Synthetic note'), { code: 'network_error' });
    await store.replay('notes:' + fern.id);
    check(keys.length === 2 && keys[0] === keys[1] && store.entity(fern.id).notesCount === 1, 'stale edit rejects and lost note response replays without duplication');
    for (const kind of ['water', 'fertilize', 'check']) {
      const current = store.entity(fern.id);
      const fields = kind === 'check' ? { wateringAt: current.wateringAt, condition: 'wet', days: 2, water: false } : {};
      await store.care(fern.id, { kind, ...fields }, current.revision);
    }
    const archive = await analytics.history({ plantId: fern.id }, null, signal());
    const stats = await analytics.plant(fern.id, { period: 'all' }, signal());
    const replacement = await photos.save('replace', { file: makeFile(150) }, { parent: store.entity(fern.id) });
    check(archive.items.length === 3 && stats.counts.watering === 1 && stats.counts.fertilizing === 1
      && replacement.photoKey !== fern.photoKey && replacement.notesCount === 1, 'plant create edit note care archive statistics and photo replacement share one ID');

    await store.select('wishlist');
    const wish = await photos.save('wish', { file: makeFile(100) }, { fields: { name: 'Integration synthetic wish', isWishlisted: true } });
    await store.patch(wish.id, { description: 'Synthetic purchase plan' }, wish.revision);
    await store.lifecycle(wish.id, 'acquire', { acquiredAt: today }, store.entity(wish.id).revision);
    await store.select('collection');
    const acquired = store.entity(wish.id);
    await store.care(wish.id, { kind: 'water' }, acquired.revision);
    check(!acquired.isWishlisted && acquired.photoKey === wish.photoKey && store.entity(wish.id).wateringLog.length === 1, 'wishlist edits and acquisition preserve refs and allow care');

    const current = () => store.entity(fern.id);
    await store.lifecycle(fern.id, 'sale', { soldAt: today, salePrice: '0.30' }, current().revision);
    await store.select('sold');
    const soldCount = page.summary.count;
    await store.lifecycle(fern.id, 'trash', {}, current().revision);
    check(page.summary.count === soldCount - 1, 'selling and trashing update the financial summary');
    await store.select('trash');
    await store.lifecycle(fern.id, 'restore', {}, current().revision);
    await store.select('sold');
    check(page.items.some(value => value.id === fern.id) && current().soldAt === today, 'previously sold plant restores to sold');
    await store.lifecycle(fern.id, 'cancel-sale', {}, current().revision);
    await store.select('collection');
    check(!current().soldAt && current().photoKey === replacement.photoKey, 'cancelled sale returns to collection with photo intact');

    store.pauseCollection();
    calls.length = 0;
    await care.setQuery({ mode: 'all', search: 'Integration synthetic' });
    care.enter();
    await wait(() => dashboard.page?.items.length === 2);
    check(!calls.some(call => call.path === '/api/v1/plants'), 'care can open and filter without a collection request');
    const task = dashboard.page.items.find(value => value.id === fern.id);
    await store.care(task.id, { kind: 'postpone', wateringAt: task.wateringAt, days: 3 }, task.revision);
    await care.load();
    const tasks = dashboard.page.items;
    await care.startBulk('water', tasks);
    const amended = await analytics.history({ plantId: fern.id }, null, signal());
    check(dashboard.bulk.result.succeeded.length === 2 && amended.items.some(event => event.type === 'checkPostponed'),
      'care postpone and bulk watering update dashboard and archive');
    care.leave();
    store.resumeCollection();
    await store.preferences({ plantsGridColumns: 8, plantsSortMode: 'name', plantsMobileCompact: true });
    await store.timezone('Europe/Paris');
    const refreshed = await api.settings();
    check(refreshed.preferences.plantsGridColumns === 8 && refreshed.preferences.plantsSortMode === 'name'
      && refreshed.timezone === 'Europe/Paris', 'grid, sort, mobile mode and timezone persist in SQL');

    await session.reauth(passwords[0]);
    const changedEmail = 'change-demo@example.invalid';
    await auth.changeEmail(changedEmail);
    const outbox = spawnSync(process.execPath, ['scripts/sql-demo.cjs', 'outbox', label], { windowsHide: true });
    assert.equal(outbox.status, 0);
    let proof;
    for (const filename of fs.readdirSync(directory).filter(name => /^mail-.*\.json$/.test(name))) {
      const mail = JSON.parse(fs.readFileSync(path.join(directory, filename), 'utf8'));
      if (mail.to === changedEmail) proof = /purpose=email_change&token=([a-f0-9]{64})/.exec(mail.text)?.[1];
    }
    assert.ok(proof, 'private synthetic email-change proof');
    check((await auth.session()).user.email === 'local@example.invalid', 'email remains unchanged until confirmation');
    await auth.post('email-change/confirm', { token: proof });
    await session.check();
    await session.login(changedEmail, passwords[0]);
    check(identity.user.id === originalId && identity.user.email === changedEmail, 'email proof changes the same verified SQL identity');
    await session.reauth(passwords[0]);
    const newPassword = crypto.randomBytes(24).toString('hex');
    await session.changePassword(passwords[0], newPassword);
    await wait(() => identity.status === 'anonymous');
    check(broadcast.includes('logout'), 'password change revokes old sessions and broadcasts logout');
    await assert.rejects(session.login(changedEmail, passwords[0]), { code: 'invalid_credentials' });
    await session.login(changedEmail, newPassword);
    // Restore only the verification account's test credentials for the restart check.
    await session.reauth(newPassword);
    await session.changePassword(newPassword, passwords[0]);
    await wait(() => identity.status === 'anonymous');
    await session.login(changedEmail, passwords[0]);
    await session.logout();
    await session.login('second@example.invalid', passwords[1]);
    await store.start();
    check(page.total === 2 && page.items.every(plant => plant.id.startsWith('demo_b_')) && !store.entity(fern.id),
      'second account receives only its own collection after logout');
    await assert.rejects(api.get(fern.id), { status: 404 });
    await session.logout();
  } finally { photos?.dispose(); care.dispose(); store.dispose(); session.dispose(); }
};
