'use strict';

// BrowserRouter regression using only an isolated, synthetic SQL transport.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright-core');

const origin = 'https://localhost:3443';
const build = path.resolve(process.env.FICUS_BROWSER_BUILD_DIR || 'build');
const image = require('sharp')({ create: { width: 120, height: 150, channels: 3, background: '#9eb894' } }).webp().toBuffer();
const account = { id: 'fixture', email: 'fixture@example.invalid', emailVerified: true, role: 'member', status: 'active', revision: 1 };
const forecast = { mode: 'fixed', state: 'today', daysUntilCheck: 0, progress: 100, count: 1, elapsedDays: 1, intervalDays: 1, intervals: [] };
const plant = {
  id: 'p001', name: 'Synthetic plant', description: null, links: [], price: null,
  acquiredAt: '2026-01-01', createdAt: '2026-01-01T00:00:00Z', revision: 1, photoGeneration: 1,
  photoKey: 'fixture-photo', photoThumbKey: 'fixture-thumb', photo: null, pinned: false, hidden: false,
  replanted: false, isWishlisted: false, soldAt: null, deletedAt: null, salePrice: null, notes: [], notesCount: 0,
  wateringLog: ['2026-12-22T10:00:00Z'], fertilizingLog: [], soilCheckLog: [], wateringSettings: { mode: 'fixed', fixedIntervalDays: 1 },
  wateringCheckOverride: null, careHistoryVersion: 1, careHistoryRevision: 1, forecast,
  nextCheck: '2026-12-23', wateringAt: '2026-12-22T10:00:00Z', careEntries: [],
};
const wish = { ...plant, id: 'p002', name: 'Synthetic wish', isWishlisted: true };
const counts = { today: 1, attention: 1, total: 1, overdue: 0, upcoming: 0, wateredToday: 0 };
const sections = ['/plants', '/wishlist', '/care', '/account'];

async function check(browser, width) {
  const page = await browser.newPage({ viewport: { width, height: 900 }, locale: 'ru-RU' });
  let session = 'anonymous', loginCount = 0, logoutCount = 0, protectedReads = 0, photoReads = 0, expireOnCare = false;
  const errors = [], unexpected = [];
  let role = 'member', adminReads = 0;
  const invite = { email: 'beta@example.invalid', status: 'pending', handle: 'f'.repeat(64), expires_at: '2027-01-01T00:00:00Z' };
  page.on('pageerror', error => errors.push(error.message));
  await page.route('**/*', async route => {
    const request = route.request(), url = new URL(request.url()), pathname = url.pathname;
    if (url.origin !== origin) return route.abort();
    if (request.resourceType() === 'document') return route.fulfill({ path: path.join(build, 'index.html'), contentType: 'text/html' });
    if (!pathname.startsWith('/api/')) {
      const file = path.resolve(build, pathname.slice(1));
      if (file.startsWith(build + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()) return route.fulfill({ path: file });
      return route.fulfill({ status: 404 });
    }
    const json = (data, error, status = 200) => route.fulfill({ status, json: error ? { error: { code: error } } : { data } });
    const sessionData = () => ({ user: session === 'authenticated' ? { ...account, role } : null, csrfToken: 'a'.repeat(64), accountDeletionEnabled: false });
    if (pathname === '/api/v1/auth/session') return session === 'expired' ? json(null, 'unauthorized', 401) : json(sessionData());
    if (pathname === '/api/v1/auth/login') {
      assert.equal(request.method(), 'POST');
      assert.deepEqual(request.postDataJSON(), { email: account.email, password: 'synthetic browser passphrase' });
      loginCount++; session = 'authenticated';
      return json(sessionData());
    }
    if (pathname === '/api/v1/auth/logout') {
      assert.equal(request.method(), 'POST');
      logoutCount++; session = 'anonymous';
      return json({ loggedOut: true });
    }
    protectedReads++;
    if (pathname === '/api/v1/care' && expireOnCare) {
      expireOnCare = false;
      session = 'expired';
    }
    if (session !== 'authenticated') return json(null, 'unauthorized', 401);
    if (pathname === '/api/v1/admin') {
      adminReads++;
      assert.equal(role, 'admin');
      if (request.method() === 'POST') {
        const input = request.postDataJSON();
        assert.equal(input.action, 'invite');
        assert.equal(input.email, invite.email);
        assert.equal(request.headers()['x-csrf-token'], 'a'.repeat(64));
        return json({ link: origin + '/auth/action#purpose=invitation&token=' + 'b'.repeat(64) });
      }
      return json({ open: false, size: 2, limit: 15, invitations: [invite], users: [{
        ...account, email: 'long-fixture-address-for-mobile-layout@example.invalid', verified: true,
        created_at: invite.expires_at, plants: 3, used: 4, plant_limit: 100, upload_hourly: 5, upload_daily: 20, parallel_uploads: 2,
      }] });
    }
    if (pathname === '/api/v1/settings') return json({ timezone: 'UTC', revision: 1, preferences: { plantsGridColumns: 4 } });
    if (pathname === '/api/v1/plants') {
      const items = [url.searchParams.get('state') === 'wishlist' ? wish : plant];
      return json({ items, total: 1, offset: 0, limit: 50, quota: { used: 2, active: 1, limit: 1000 }, navigation: { attention: 1, sold: 0, trash: 0, wishlistTrash: 0 } });
    }
    if (pathname === '/api/v1/care') return json({ counts, groups: { today: 1 }, total: 1, items: [{ ...plant, group: 'today', actions: { water: true, fertilize: true, check: true, bulkPostpone: true } }], timezone: 'UTC', asOf: '2026-12-23T12:00:00Z' });
    if (/^\/api\/v1\/plants\/p\d+\/photo$/.test(pathname)) {
      photoReads++;
      return route.fulfill({ contentType: 'image/webp', body: await image });
    }
    unexpected.push(pathname);
    return json(null, 'not_found', 404);
  });

  const at = async pathname => page.waitForURL(url => url.origin === origin && url.pathname === pathname);
  const visible = async pathname => {
    await at(pathname);
    if (pathname === '/plants') await page.getByRole('listitem', { name: plant.name }).waitFor();
    else if (pathname === '/wishlist') await page.getByRole('listitem', { name: wish.name }).waitFor();
    else if (pathname === '/care') {
      await page.getByRole('group', { name: 'Раздел ухода' }).waitFor();
      await page.getByRole('listitem', { name: plant.name }).waitFor();
    }
    else if (pathname === '/account') await page.getByRole('heading', { name: 'Личный кабинет' }).waitFor();
    else if (pathname === '/login') await page.getByRole('button', { name: 'Войти', exact: true }).waitFor();
  };
  async function login() {
    await visible('/login');
    await page.getByLabel('Email').fill(account.email);
    await page.getByLabel('Пароль').fill('synthetic browser passphrase');
    await page.getByRole('button', { name: 'Войти', exact: true }).click();
    await visible('/plants');
  }
  try {
    // Every protected direct entry redirects before reaching a data endpoint.
    for (const section of [...sections, '/admin']) {
      await page.goto(origin + section);
      await visible('/login');
    }
    assert.equal(protectedReads, 0);
    await login();
    await page.getByRole('button', { name: /Увеличить фото: Synthetic plant/ }).waitFor();
    await page.waitForFunction(() => document.querySelector('.plantPhotoButton')?.disabled === false);

    await page.getByRole('link', { name: 'Вишлист' }).click(); await visible('/wishlist');
    await page.getByRole('link', { name: /Уход/ }).click(); await visible('/care');
    await page.getByRole('link', { name: 'Личный кабинет' }).click(); await visible('/account');
    await page.goBack(); await visible('/care');
    await page.goBack(); await visible('/wishlist');
    await page.goForward(); await visible('/care');
    await page.goForward(); await visible('/account');

    // Each route restores the existing session after full document loads.
    for (const section of sections) {
      await page.goto(origin + section);
      await visible(section);
      await page.reload();
      await visible(section);
    }
    await page.goto(origin + '/admin'); await visible('/account');
    assert.equal(await page.locator('a[href="/admin"]').count(), 0);
    assert.equal(adminReads, 0);
    role = 'admin';
    await page.reload();
    await page.locator('a[href="/admin"]').click();
    await at('/admin');
    await page.locator('input[name=email]').fill(invite.email);
    await page.getByRole('button', { name: 'Создать ссылку' }).click();
    await page.locator('input[readonly]').waitFor();
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    await page.getByRole('button', { name: 'Скрыть' }).click();
    await page.reload();
    await page.getByText(invite.email, { exact: true }).waitFor();
    assert.equal(await page.locator('input[readonly]').count(), 0);
    await page.getByRole('button', { name: 'Пользователи' }).click();
    await page.getByRole('button', { name: 'Квоты' }).click();
    assert.equal(await page.locator('input[name="plant-limit"]').inputValue(), '100');
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    role = 'member';
    assert.equal(loginCount, 1);
    await page.goto(origin + '/'); await visible('/plants');
    await page.goto(origin + '/unknown/nested'); await visible('/plants');
    await page.goto(origin + '/login'); await visible('/plants');

    // The real nested action route scrubs its synthetic proof; reload cannot
    // recover a consumed fragment from history or storage.
    await page.goto(origin + '/auth/action#purpose=reset_password&token=' + 'c'.repeat(64));
    await page.getByRole('heading', { name: 'Новый пароль' }).waitFor();
    assert.equal(new URL(page.url()).hash, '');
    await page.reload();
    await page.getByRole('heading', { name: 'Ссылка недействительна' }).waitFor();

    await page.goto(origin + '/account'); await visible('/account');
    await page.getByRole('button', { name: 'Выйти' }).click(); await visible('/login');
    assert.equal(session, 'anonymous');
    const readsAfterLogout = protectedReads;
    await page.goto(origin + '/plants'); await visible('/login');
    assert.equal(protectedReads, readsAfterLogout);

    // Expiration on focus invalidates session, clears protected data and
    // follows the same guard redirect as a logged-out direct visit.
    await login(); session = 'expired';
    await page.evaluate(() => window.dispatchEvent(new Event('focus')));
    await visible('/login');
    assert.equal(await page.getByRole('listitem', { name: plant.name }).count(), 0);
    assert.equal(session, 'anonymous');
    assert.equal(logoutCount, 2);

    // An unauthorized data response also uses the existing recovery path.
    await login(); expireOnCare = true;
    await page.getByRole('link', { name: /Уход/ }).click(); await visible('/login');
    assert.equal(session, 'anonymous');
    assert.equal(logoutCount, 3);
    assert.equal(loginCount, 3);
    assert.ok(photoReads > 0);
    assert.deepEqual(unexpected, []);
    assert.deepEqual(errors, []);
    console.log(JSON.stringify({ width, sections: sections.length, loginCount, logoutCount, photoReads, protectedReads, navigation: 'passed' }));
  } finally { await page.close(); }
}

(async () => {
  const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
  try {
    for (const width of [375, 1440]) await check(browser, width);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
