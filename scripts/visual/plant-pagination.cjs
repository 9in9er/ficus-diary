'use strict';

// Run against a local SQL production build. All requests are intercepted in
// an isolated Chromium context; the fixture contains only invented plants.
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright-core');

const origin = 'https://localhost:3443';
const build = path.resolve(process.env.FICUS_BROWSER_BUILD_DIR || 'build');
const image = require('sharp')({ create: { width: 120, height: 150, channels: 3, background: '#9eb894' } }).webp().toBuffer();
const forecast = { mode: 'fixed', state: 'today', daysUntilCheck: 0, progress: 100, count: 1, elapsedDays: 1, intervalDays: 1, intervals: [], lastWatering: '2026-12-22T10:00:00Z', nextCheck: '2026-12-23' };

function fixture(index) {
  return {
    id: 'p' + String(index).padStart(3, '0'), name: `Fixture ${String(index).padStart(3, '0')}`, description: null, links: [], price: null,
    acquiredAt: '2026-01-01', createdAt: '2026-01-01T00:00:00Z', revision: 1, photoGeneration: 1,
    photoKey: 'fixture-photo', photoThumbKey: 'fixture-thumb', photo: null, pinned: false, hidden: false,
    replanted: false, isWishlisted: false, soldAt: null, deletedAt: null, salePrice: null, notes: [], notesCount: 0,
    wateringLog: [forecast.lastWatering], fertilizingLog: [], soilCheckLog: [], wateringSettings: { mode: 'fixed', fixedIntervalDays: 1 },
    wateringCheckOverride: null, careHistoryVersion: 1, careHistoryRevision: 1, forecast: { ...forecast },
    nextCheck: '2026-12-23', wateringAt: forecast.lastWatering, careEntries: [],
  };
}

async function check(browser, width, columns, mobileCompact, exerciseError = false, sort = 'date') {
  const page = await browser.newPage({ viewport: { width, height: 900 }, locale: 'ru-RU' });
  const rows = Array.from({ length: 151 }, (_, index) => fixture(index));
  const offsets = [], photoReads = new Map(), errors = [];
  let detailReads = 0, careWrites = 0, failNext = false;
  page.on('pageerror', error => errors.push(error.message));
  await page.route('**/*', async route => {
    const request = route.request(), url = new URL(request.url());
    if (url.origin !== origin) return route.abort();
    const pathname = url.pathname;
    const json = (data, status = 200) => route.fulfill({ status, json: status === 200 ? { data } : { error: { code: 'unavailable' } } });
    if (pathname === '/' || pathname === '/plants') return route.fulfill({ path: path.join(build, 'index.html'), contentType: 'text/html' });
    if (pathname.startsWith('/static/')) return route.fulfill({ path: path.join(build, pathname.slice(1)) });
    if (pathname === '/api/v1/auth/session') return json({ user: { id: 'fixture', email: 'fixture@example.invalid', emailVerified: true, role: 'member', status: 'active', revision: 1 }, csrfToken: 'a'.repeat(64) });
    if (pathname === '/api/v1/settings') return json({ timezone: 'UTC', revision: 1, preferences: { plantsGridColumns: columns, plantsMobileCompact: mobileCompact, plantsSortMode: sort } });
    if (pathname === '/api/v1/plants') {
      const offset = Number(url.searchParams.get('offset'));
      offsets.push(offset);
      if (failNext && offset > 0) { failNext = false; return json(null, 503); }
      const selected = rows.filter(row => row.name.includes(url.searchParams.get('search') || ''));
      if (url.searchParams.get('sort') === 'watering') selected.sort((a, b) => a.wateringLog.at(-1).localeCompare(b.wateringLog.at(-1)) || a.id.localeCompare(b.id));
      return json({ items: selected.slice(offset, offset + 50), total: selected.length, offset, limit: 50, quota: { used: rows.length, active: rows.length, limit: 1000 }, ...(offset === 0 ? { navigation: { attention: rows.length, sold: 0, trash: 0, wishlistTrash: 0 } } : {}) });
    }
    if (pathname === '/api/v1/photo-links') return json({ owner: 'fixture', items: request.postDataJSON().items.map(item => ({ ...item, state: 'local', url: '/api/v1/photo-files?token=fixture-' + item.plantId + '-' + item.variant, expiresIn: 600 })) });
    if (pathname === '/api/v1/photo-files') {
      const id = url.searchParams.get('token');
      photoReads.set(id, (photoReads.get(id) || 0) + 1);
      return route.fulfill({ contentType: 'image/webp', body: await image });
    }
    // The local beta branch uses direct photo reads. The same browser
    // regression can exercise that transport without changing this fixture.
    const directPhoto = pathname.match(/^\/api\/v1\/plants\/(p\d+)\/photo$/);
    if (directPhoto && request.method() === 'GET') {
      const id = directPhoto[1] + '-' + url.searchParams.get('variant');
      photoReads.set(id, (photoReads.get(id) || 0) + 1);
      return route.fulfill({ contentType: 'image/webp', body: await image });
    }
    const match = pathname.match(/^\/api\/v1\/plants\/(p\d+)(\/care)?$/);
    if (match) {
      const row = rows.find(item => item.id === match[1]);
      if (match[2]) {
        careWrites++;
        assert.equal(request.postDataJSON().kind, 'water');
        row.revision++; row.wateringLog.push('2026-12-23T12:00:00Z');
        row.wateringAt = row.wateringLog.at(-1);
        row.forecast = { ...row.forecast, state: 'soon', progress: 0, elapsedDays: 0, daysUntilCheck: 1 };
        return json({ id: row.id, revision: row.revision });
      }
      detailReads++;
      return json(row);
    }
    return route.fulfill({ status: 404 });
  });
  const cards = page.getByRole('list', { name: 'Растения' }).getByRole('listitem');
  const count = expected => page.waitForFunction(n => document.querySelectorAll('.plantListWrap > [role="listitem"]').length === n, expected);
  const bottom = () => page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  async function water(index, expectedCount) {
    const card = page.getByRole('listitem', { name: `Fixture ${String(index).padStart(3, '0')}`, exact: true });
    const button = card.getByRole('button', { name: 'Полить', exact: true });
    await button.scrollIntoViewIfNeeded();
    // Let viewport-triggered reads finish first, including the beta client's
    // paced queue. Count only requests attributable to the ensuing action.
    await page.waitForFunction(() => [...document.querySelectorAll('.plantListWrap [role="listitem"]')].every(element => {
      const rect = element.getBoundingClientRect();
      const image = element.querySelector('img.plantPhoto');
      return rect.bottom < -300 || rect.top > innerHeight + 300 || !image || !!image.getAttribute('src');
    }));
    await page.waitForTimeout(200);
    const scrollBefore = await page.evaluate(() => scrollY);
    const callsBefore = offsets.length;
    const photosBefore = new Map(photoReads);
    await button.click();
    await card.getByRole('progressbar').waitFor();
    await page.waitForFunction(name => document.querySelector(`[aria-label="${name}"] [role="progressbar"]`)?.getAttribute('aria-valuenow') === '0', `Fixture ${String(index).padStart(3, '0')}`);
    await page.waitForTimeout(150);
    assert.equal(await cards.count(), expectedCount);
    assert.equal(offsets.length, callsBefore);
    const delta = Math.abs(await page.evaluate(() => scrollY) - scrollBefore);
    if (sort === 'date') assert.ok(delta <= 4, `Scroll moved ${delta}px after watering`);
    for (const [key, value] of photosBefore) assert.equal(photoReads.get(key), value, `Repeated photo read ${key}`);
    return delta;
  }
  try {
    await page.goto(origin + '/plants');
    await count(50);
    assert.equal(await page.getByRole('button', { name: 'Показать ещё' }).count(), 0);
    await bottom(); await count(100);
    const firstScroll = await water(0, 100);
    const lastScroll = await water(75, 100);
    if (exerciseError) {
      failNext = true; await bottom();
      const retry = page.getByRole('button', { name: 'Повторить дозагрузку' });
      await retry.waitFor(); assert.equal(await cards.count(), 100);
      await page.waitForTimeout(250); assert.deepEqual(offsets, [0, 50, 100]);
      await retry.click(); await count(150);
    } else { await bottom(); await count(150); }
    await bottom(); await count(151);
    await page.waitForTimeout(250);
    assert.equal(await page.getByRole('button', { name: /Показать ещё|Повторить дозагрузку/ }).count(), 0);
    assert.deepEqual(offsets, sort === 'watering' ? [0, 50, 98, 148] : exerciseError ? [0, 50, 100, 100, 150] : [0, 50, 100, 150]);
    assert.equal(new Set(await cards.evaluateAll(elements => elements.map(element => element.getAttribute('aria-label')))).size, 151);
    assert.equal(detailReads, 2); assert.equal(careWrites, 2);
    assert.deepEqual(errors, []);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
    console.log(JSON.stringify({ width, columns, mobileCompact, sort, offsets, detailReads, careWrites, firstScroll, lastScroll, repeatedPhotoReads: [...photoReads.values()].filter(n => n > 1).length }));
  } finally { await page.close(); }
}

(async () => {
  const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
  try {
    for (const [width, columns, compact, error, sort] of [[375, 4, false, true], [375, 4, true], [800, 4, false], [800, 8, false], [1280, 8, false], [1440, 4, false], [1440, 8, false], [1920, 4, false], [1920, 5, false], [1920, 8, false], [1440, 4, false, false, 'watering']]) {
      await check(browser, width, columns, compact, error, sort);
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
