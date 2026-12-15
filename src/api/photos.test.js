import { ApiError, SqlApiClient } from './client';
import { PhotoLinks } from './photos';
import { SqlPhotos } from './photoOperations';

beforeAll(() => Object.defineProperty(globalThis, 'crypto', { configurable: true, value: require('crypto').webcrypto }));
const file = new Blob(['synthetic'], { type: 'image/webp' });
const item = (id = 'p1', variant = 'thumbnail', photoGeneration = 1) => ({ plantId: id, variant, photoGeneration });
const signal = () => new AbortController().signal;
const syntheticLink = read => ({ ...read, state: 'local', url: '/api/v1/photo-files?token=synthetic-' + read.plantId, expiresIn: 600 });
const parent = { id: 'id-1', revision: 1, photoGeneration: 1, photoKey: 'old-key' };
const plant = { ...parent, revision: 2, photoGeneration: 2, photoKey: 'new-key' };

function reads() {
  const api = { links: jest.fn(async items => ({ owner: 'user-1', items: items.map(value => value.plantId === 'missing' ? { ...value, state: 'unavailable' } : syntheticLink(value)) })) };
  return { api, links: new PhotoLinks(api, 'user-1') };
}

describe('SQL signed photo cache', () => {
  beforeEach(() => jest.useFakeTimers());
  afterEach(() => jest.useRealTimers());

  test('50 visible thumbnails share bounded batches, duplicates join and full is separate', async () => {
    const { api, links } = reads();
    const items = Array.from({ length: 50 }, (_, index) => item('p' + index));
    const promises = items.map(value => links.read(value, signal()));
    const duplicate = links.read(items[0], signal());
    expect(api.links).not.toHaveBeenCalled();
    jest.advanceTimersByTime(16);
    expect(await duplicate).toEqual(await promises[0]);
    await Promise.all(promises);
    expect(api.links.mock.calls.map(([batch]) => batch.length)).toEqual([30, 20]);
    expect(api.links.mock.calls.flatMap(([batch]) => batch).every(value => value.variant === 'thumbnail')).toBe(true);
    await links.read(items[0], signal());
    expect(api.links).toHaveBeenCalledTimes(2);
    const original = links.read(item('p0', 'original'), signal());
    jest.advanceTimersByTime(16);
    await original;
    expect(api.links.mock.calls[2][0]).toEqual([item('p0', 'original')]);
  });

  test('one partial failure permits independent success and expiry respects server TTL minus safety margin', async () => {
    const { api, links } = reads();
    const missing = expect(links.read(item('missing'), signal())).rejects.toMatchObject({ status: 404 });
    const good = links.read(item(), signal());
    jest.advanceTimersByTime(16);
    await missing;
    const value = await good;
    jest.setSystemTime(value.refreshAt - 1);
    expect(await links.read(item(), signal())).toEqual(value);
    expect(api.links).toHaveBeenCalledTimes(1);
    jest.setSystemTime(value.refreshAt);
    const fresh = links.read(item(), signal());
    jest.advanceTimersByTime(16);
    expect((await fresh).refreshAt).toBeGreaterThan(value.refreshAt);
    expect(api.links).toHaveBeenCalledTimes(2);
  });

  test('change invalidates one generation, clear aborts and drops a late response', async () => {
    const { api, links } = reads();
    const first = [item(), item('unaffected')].map(value => links.read(value, signal()));
    jest.advanceTimersByTime(16);
    await Promise.all(first);
    links.changed({ id: 'p1', photoGeneration: 2 });
    await links.read(item('unaffected'), signal());
    let finish;
    api.links.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
    const current = item('p1', 'thumbnail', 2);
    const aborted = expect(links.read(current, signal())).rejects.toMatchObject({ code: 'request_aborted' });
    jest.advanceTimersByTime(16);
    links.clear();
    expect(api.links.mock.calls[1][1].aborted).toBe(true);
    finish({ owner: 'user-1', items: [syntheticLink(current)] });
    await aborted;
    const next = links.read(current, signal());
    jest.advanceTimersByTime(16);
    await next;
    expect(api.links).toHaveBeenCalledTimes(3);
  });

  test('aborting one waiter keeps a visible duplicate alive and rejects mismatched account', async () => {
    const { api, links } = reads();
    const controller = new AbortController();
    const cancelled = expect(links.read(item(), controller.signal)).rejects.toMatchObject({ code: 'request_aborted' });
    const visible = links.read(item(), signal());
    controller.abort();
    jest.advanceTimersByTime(16);
    await cancelled;
    await visible;
    expect(api.links).toHaveBeenCalledTimes(1);
    api.links.mockResolvedValueOnce({ owner: 'user-2', items: [syntheticLink(item('other'))] });
    const wrongOwner = expect(links.read(item('other'), signal())).rejects.toMatchObject({ code: 'invalid_response' });
    jest.advanceTimersByTime(16);
    await wrongOwner;
  });
});

function uploads() {
  const client = new SqlApiClient(jest.fn(), 'https://localhost:3443');
  const api = {
    client, draft: jest.fn(async () => ({ plant: parent, state: 'draft' })), cancel: jest.fn(async () => ({ id: parent.id, state: 'cancelled' })),
    ticket: jest.fn(async () => ({ uploadId: 'upload-1', expiresIn: 120, url: '/api/v1/photo-files?token=synthetic' })),
    put: jest.fn(async () => {}), prepare: jest.fn(async () => {}), commit: jest.fn(async () => plant),
    change: jest.fn(async () => plant), externalCreate: jest.fn(async () => plant),
  };
  const store = { detail: jest.fn(async () => plant), photoCreated: jest.fn(async () => {}), acceptPhoto: jest.fn(value => value) };
  return { client, api, store, photos: new SqlPhotos(api, store, 'user-1') };
}

test.each(['draft', 'ticket', 'put', 'prepare', 'commit'])('lost %s reply replays only the unresolved phase with its original arguments', async phase => {
  const { api, photos, store } = uploads();
  api[phase].mockRejectedValueOnce(new ApiError(0, 'network_error'));
  const slot = 'wishlist-upload';
  await expect(photos.save(slot, { file }, { fields: { name: 'Synthetic wish', isWishlisted: true } })).rejects.toMatchObject({ code: 'network_error' });
  expect(store.photoCreated).not.toHaveBeenCalled();
  await expect(photos.resume(slot)).resolves.toEqual(plant);
  expect(api[phase]).toHaveBeenCalledTimes(2);
  const comparable = args => args.filter(value => !(value instanceof AbortSignal));
  expect(comparable(api[phase].mock.calls[1])).toEqual(comparable(api[phase].mock.calls[0]));
  for (const stage of ['draft', 'ticket', 'put', 'prepare', 'commit'].filter(value => value !== phase)) expect(api[stage]).toHaveBeenCalledTimes(1);
  expect(store.photoCreated).toHaveBeenCalledTimes(1);
  expect(photos.has(slot)).toBe(false);
});

test('confirmed expiry renews a ticket while keeping the original revision', async () => {
  const { api, photos } = uploads();
  api.prepare.mockRejectedValueOnce(new ApiError(410, 'photo_ticket_expired'));
  await photos.save('replace', { file }, { parent });
  const [before, after] = api.ticket.mock.calls;
  expect(after.slice(0, 4)).toEqual(before.slice(0, 4));
  expect(after[4]).not.toBe(before[4]);
  expect(api.commit).toHaveBeenCalledTimes(1);
});

test('double submit stays single and session invalidation rejects a late response', async () => {
  const { client, api, photos, store } = uploads();
  let unblock;
  api.put.mockReturnValueOnce(new Promise(resolve => { unblock = resolve; }));
  const pending = photos.save('edit', { file }, { parent });
  await expect(photos.save('edit', { file }, { parent })).rejects.toMatchObject({ code: 'mutation_busy' });
  client.invalidate();
  expect(photos.slots()).toEqual([]);
  unblock();
  await expect(pending).rejects.toMatchObject({ code: 'stale_response' });
  expect(api.commit).not.toHaveBeenCalled();
  expect(store.acceptPhoto).not.toHaveBeenCalled();
});

test('conflict keeps the old photo and never retargets a retry to a new revision', async () => {
  const { api, store, photos } = uploads();
  api.commit.mockRejectedValueOnce(new ApiError(409, 'revision_conflict'));
  await expect(photos.save('edit', { file }, { parent })).rejects.toMatchObject({ code: 'revision_conflict' });
  expect(photos.has('edit')).toBe(false);
  expect(api.commit).toHaveBeenCalledTimes(1);
  expect(store.acceptPhoto).not.toHaveBeenCalled();
});

test('draft cancellation resolves a lost draft reply, then retries the same cancellation key', async () => {
  const { api, photos } = uploads();
  api.draft.mockRejectedValueOnce(new ApiError(0, 'network_error'));
  await expect(photos.save('draft', { file }, { fields: { name: 'Synthetic draft' } })).rejects.toMatchObject({ code: 'network_error' });
  api.cancel.mockRejectedValueOnce(new ApiError(0, 'network_error'));
  await expect(photos.cancel('draft')).rejects.toMatchObject({ code: 'network_error' });
  await photos.cancel('draft');
  expect(api.draft.mock.calls[0].slice(0, 2)).toEqual(api.draft.mock.calls[1]);
  expect(api.cancel.mock.calls[0]).toEqual(api.cancel.mock.calls[1]);
  expect(api.commit).not.toHaveBeenCalled();
  expect(photos.has('draft')).toBe(false);
});

test('detail failure after acknowledged external mutation only retries detail', async () => {
  const { api, photos, store } = uploads();
  store.detail.mockRejectedValueOnce(new ApiError(503, 'unavailable'));
  await expect(photos.save('edit', { url: 'https://example.invalid/synthetic' }, { parent })).rejects.toMatchObject({ status: 503 });
  await photos.resume('edit');
  expect(api.change).toHaveBeenCalledTimes(1);
  expect(store.detail).toHaveBeenCalledTimes(2);
});

test('cancelling an active draft upload stops the browser transfer and confirms draft cancellation', async () => {
  const { api, photos } = uploads();
  let reached;
  const waiting = new Promise(resolve => { reached = resolve; });
  api.put.mockImplementationOnce((ticket, binary, signal) => new Promise((resolve, reject) => {
    signal.addEventListener('abort', () => reject(new ApiError(0, 'request_aborted')), { once: true });
    reached();
  }));
  const outcome = expect(photos.save('draft', { file }, { fields: { name: 'Synthetic draft' } })).rejects.toMatchObject({ code: 'photo_paused' });
  await waiting;
  await photos.cancel('draft');
  await outcome;
  expect(api.cancel).toHaveBeenCalledTimes(1);
  expect(api.commit).not.toHaveBeenCalled();
  expect(photos.has('draft')).toBe(false);
});
