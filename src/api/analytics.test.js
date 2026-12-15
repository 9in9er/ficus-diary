import { AnalyticsApi, AnalyticsStore } from './analytics';
import { ApiError, SqlApiClient } from './client';
import { PlantApi, PlantStore } from './plants';

function deferred() {
  let resolve;
  const promise = new Promise(done => { resolve = done; });
  return { promise, resolve };
}
const flush = async () => { for (let i = 0; i < 10; i++) await Promise.resolve(); };
const item = (id, plantId = 'ficus', revision = 1) => ({ id, plantId, revision });
const page = (items, cursor = null) => ({ items, cursor });
function setup() {
  let clear;
  const client = {
    request: jest.fn(), registerCache: fn => { clear = fn; return () => {}; },
  };
  const api = new AnalyticsApi(client, new PlantApi(client));
  return { client, api, analytics: new AnalyticsStore(api), clear: () => clear() };
}

test('archive uses the original cursor, keeps the first page on error and deduplicates by plant and event', async () => {
  const { client, analytics } = setup();
  const cursor = 'synthetic+/=.cursor';
  client.request.mockResolvedValueOnce(page([item('shared')], cursor))
    .mockRejectedValueOnce(new ApiError(503, 'statistics_budget_exceeded'))
    .mockResolvedValueOnce(page([item('shared', 'ficus', 2), item('shared', 'alocasia')]));
  const publish = jest.fn();
  const reader = analytics.history({ type: 'watering', state: 'visible', from: '2026-03-01', to: '2026-03-22', limit: 1 }, publish);
  await flush();
  await reader.more();
  expect(publish.mock.lastCall[0]).toMatchObject({ data: page([item('shared')], cursor), moreError: { status: 503 } });
  await reader.more();
  expect(publish.mock.lastCall[0].data.items).toEqual([item('shared', 'ficus', 2), item('shared', 'alocasia')]);
  const [, next, retry] = client.request.mock.calls.map(([url]) => url);
  expect(next).toBe(retry);
  expect(Object.fromEntries(new URL(next, 'https://localhost').searchParams)).toEqual({
    type: 'watering', state: 'visible', from: '2026-03-01', to: '2026-03-22', limit: '1', cursor,
  });
  expect(next).not.toContain('offset');
});

test('closing a period aborts and drops late data, including after an account reset', async () => {
  const { client, analytics, clear } = setup();
  const first = deferred(), second = deferred();
  client.request.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
  const old = jest.fn(), current = jest.fn();
  analytics.plant('ficus', { period: '30' }, old).close();
  analytics.plant('ficus', { period: 'all' }, current);
  expect(client.request.mock.calls[0][1].signal.aborted).toBe(true);
  first.resolve({ counts: { watering: 90 } });
  await flush();
  expect(old).toHaveBeenCalledTimes(1);
  clear();
  expect(client.request.mock.calls[1][1].signal.aborted).toBe(true);
  second.resolve({ counts: { watering: 365 } });
  await flush();
  expect(current.mock.lastCall[0].data).toBeNull();
  expect(client.request.mock.calls.map(([url]) => url)).toEqual([
    '/api/v1/plants/ficus/statistics?period=30', '/api/v1/plants/ficus/statistics?period=all',
  ]);
});

test('changes invalidate only affected open queries and never load a closed view', async () => {
  const { client, analytics } = setup();
  client.request.mockResolvedValue(page([]));
  const history = analytics.history({ plantId: 'ficus' }, jest.fn());
  analytics.plant('ficus', { period: '90' }, jest.fn());
  analytics.plant('alocasia', { period: '30' }, jest.fn());
  const collection = analytics.collection({ period: '365' }, jest.fn());
  await flush();
  client.request.mockClear();
  analytics.invalidate({ kind: 'care', ids: ['ficus'] });
  expect(client.request.mock.calls.map(([url]) => url)).toEqual([
    '/api/v1/care/history?plantId=ficus', '/api/v1/plants/ficus/statistics?period=90', '/api/v1/care/statistics?period=365',
  ]);
  client.request.mockClear();
  history.close(); collection.close();
  analytics.invalidate({ kind: 'membership', ids: ['alocasia'] });
  expect(client.request.mock.calls.map(([url]) => url)).toEqual(['/api/v1/plants/alocasia/statistics?period=30']);
  client.request.mockClear();
  analytics.invalidate({ kind: 'name', ids: ['alocasia'] });
  expect(client.request).not.toHaveBeenCalled();
});

test('plain photo DTO updates do not cause calculation or history refresh', () => {
  const client = new SqlApiClient(jest.fn(), 'https://localhost:3443');
  const plants = new PlantStore(new PlantApi(client));
  const changed = jest.fn();
  plants.onChange(changed);
  plants.acceptPhoto({ id: 'ficus', revision: 1, photoGeneration: 1 });
  plants.acceptPhoto({ id: 'ficus', revision: 2, photoGeneration: 2 });
  expect(changed).not.toHaveBeenCalled();
  expect(plants.entity('ficus').photoGeneration).toBe(2);
  plants.dispose();
});
