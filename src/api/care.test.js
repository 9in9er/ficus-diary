import { CareApi, CareStore } from './care';
import { ApiError } from './client';
import { nextAccountDay } from '../sql/carePresentation';

const task = (id, revision = 1) => ({ id, revision, wateringAt: null, group: 'today' });
const dashboard = (items = [], total = items.length) => ({
  items, total, groups: { today: total }, counts: { total: 70, attention: 10 },
  timezone: 'Europe/Moscow', asOf: '2026-03-28T20:59:00Z',
});
const result = (extra = {}) => ({ succeeded: [], skipped: [], failed: [], complete: false, ...extra });
const deferred = () => {
  let resolve;
  const promise = new Promise(done => { resolve = done; });
  return { promise, resolve };
};
function setup() {
  let clear, state;
  const client = {
    request: jest.fn().mockResolvedValue(dashboard()),
    registerCache: callback => { clear = callback; return () => {}; },
  };
  const changed = jest.fn();
  const api = new CareApi(client);
  const store = new CareStore(api, changed);
  store.subscribe(value => { state = value; });
  return { client, api, store, changed, state: () => state, clear: () => clear() };
}
beforeAll(() => Object.defineProperty(globalThis, 'crypto', { configurable: true, value: require('node:crypto').webcrypto }));

test('global query filters and pagination retain server totals and newest duplicate revision', async () => {
  const s = setup();
  s.store.active = true;
  s.client.request.mockResolvedValueOnce(dashboard([task('first', 3)], 3)).mockResolvedValueOnce(dashboard([task('first', 2), task('next')], 3));
  await s.store.setQuery({ mode: 'upcoming', filter: 'upcoming', search: 'фикус' });
  await s.store.load(true);
  const params = new URL(s.client.request.mock.calls[1][0], 'https://localhost').searchParams;
  expect(Object.fromEntries(params)).toMatchObject({ filter: 'upcoming', mode: 'upcoming', offset: '1', limit: '50', search: 'фикус' });
  expect(s.state().page.items).toEqual([task('first', 3), task('next')]);
  expect(s.state().page.counts.total).toBe(70);
  expect(s.store.hasMore()).toBe(false);
});

test('changing the query aborts the old request and ignores late responses', async () => {
  const s = setup(), old = deferred();
  s.store.active = true;
  s.client.request.mockReturnValueOnce(old.promise).mockResolvedValueOnce(dashboard([task('new')]));
  const first = s.store.load();
  await s.store.setQuery({ filter: 'today' });
  expect(s.client.request.mock.calls[0][1].signal.aborted).toBe(true);
  old.resolve(dashboard([task('old')]));
  await first;
  expect(s.state().page.items).toEqual([task('new')]);
});

test('pagination errors leave the page in place and preserve the retry offset', async () => {
  const s = setup();
  s.store.active = true;
  s.client.request.mockResolvedValueOnce(dashboard([task('first')], 2)).mockRejectedValueOnce(new ApiError(503, 'unavailable')).mockResolvedValueOnce(dashboard([task('second')], 2));
  await s.store.load();
  await s.store.load(true);
  expect(s.state().moreError.status).toBe(503);
  expect(s.state().page.items).toEqual([task('first')]);
  await s.store.load(true);
  expect(s.client.request.mock.calls[1][0]).toBe(s.client.request.mock.calls[2][0]);
  expect(s.state().page.items).toHaveLength(2);
});

test.each([1, 2, 3, 5])('bulk postpone preserves the cycle and interval %i across response loss', async days => {
  const s = setup();
  s.store.active = true;
  const bulk = jest.spyOn(s.api, 'bulk');
  bulk.mockRejectedValueOnce(new ApiError(0, 'network_error')).mockResolvedValueOnce(result({
    succeeded: ['p1'], skipped: [{ id: 'p2', reason: 'changed' }], complete: true,
  }));
  const p1 = { ...task('p1'), wateringAt: '2026-03-28' };
  await s.store.startBulk('postpone', [p1, p1, task('p2')], days);
  expect(s.state().bulk.error.code).toBe('network_error');
  await s.store.continueBulk();
  expect(bulk.mock.calls[0][0]).toBe(bulk.mock.calls[1][0]);
  expect(bulk.mock.calls[1][0]).toMatchObject({ kind: 'postpone', ids: ['p1', 'p2'], days, cycles: { p1: '2026-03-28', p2: null } });
  expect(s.state().bulk.result.skipped[0].reason).toBe('changed');
});

test('navigation stops between groups and keeps the original manifest for continuation', async () => {
  const s = setup(), group = deferred();
  s.store.active = true;
  const bulk = jest.spyOn(s.api, 'bulk').mockReturnValueOnce(group.promise).mockResolvedValueOnce(result({ complete: true }));
  const running = s.store.startBulk('water', [task('p1'), task('p2')]);
  await s.store.continueBulk();
  s.store.leave();
  group.resolve(result({ succeeded: ['p1'], pending: ['p2'] }));
  await running;
  expect(bulk).toHaveBeenCalledTimes(1);
  expect(s.client.request).not.toHaveBeenCalled();
  s.store.enter();
  await s.store.continueBulk();
  expect(bulk.mock.calls[0][0]).toBe(bulk.mock.calls[1][0]);
});

test('expired operation preserves receipts and allows a new operation with a fresh ID', async () => {
  const s = setup();
  s.store.active = true;
  const bulk = jest.spyOn(s.api, 'bulk').mockResolvedValueOnce(result({ succeeded: ['p1'], failed: ['p2'], error: 'bulk_expired' }))
    .mockResolvedValueOnce(result({ succeeded: ['p2'], complete: true }));
  await s.store.startBulk('water', [task('p1'), task('p2')]);
  expect(s.state().bulk.result.succeeded).toEqual(['p1']);
  await s.store.continueBulk();
  expect(bulk).toHaveBeenCalledTimes(1);
  await s.store.startBulk('water', [task('p2')]);
  expect(bulk.mock.calls[0][0].operationId).not.toBe(bulk.mock.calls[1][0].operationId);
});

test('logout discards late bulk completion and prevents further groups', async () => {
  const s = setup(), group = deferred();
  s.store.active = true;
  const bulk = jest.spyOn(s.api, 'bulk').mockReturnValueOnce(group.promise);
  const running = s.store.startBulk('water', [task('p1'), task('p2')]);
  s.clear();
  group.resolve(result({ pending: ['p2'] }));
  await running;
  expect(s.state()).toMatchObject({ bulk: null, page: null });
  expect(s.changed).not.toHaveBeenCalled();
  expect(bulk).toHaveBeenCalledTimes(1);
});

test('account day rollover follows local midnight during a daylight saving transition', () => {
  const now = Date.parse('2026-03-29T00:00:00Z');
  expect(new Date(nextAccountDay(now, 'Europe/Berlin')).toISOString()).toBe('2026-03-29T22:00:00.000Z');
});
