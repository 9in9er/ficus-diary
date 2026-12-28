import { ApiError, SqlApiClient } from './client';
import { PhotoImages, PhotoApi, photoPath } from './photos';
import { SqlPhotos } from './photoOperations';

beforeAll(() => Object.defineProperty(globalThis, 'crypto', { configurable: true, value: require('crypto').webcrypto }));
const file = new Blob(['synthetic'], { type: 'image/webp' });
const item = (id = 'p1', variant = 'thumbnail', photoGeneration = 1) => ({ plantId: id, variant, photoGeneration });
const signal = () => new AbortController().signal;
const parent = { id: 'id-1', revision: 1, photoGeneration: 1, photoKey: 'old-key' };
const plant = { ...parent, revision: 2, photoGeneration: 2, photoKey: 'new-key' };

function reads() {
  const api = { client: { canHoldThumbnail: jest.fn(() => true) }, file: jest.fn(async () => file) };
  return { api, images: new PhotoImages(api) };
}

describe('SQL photo scheduling', () => {
  beforeEach(() => {
    URL.createObjectURL = jest.fn(() => 'blob:synthetic');
    URL.revokeObjectURL = jest.fn();
  });

  test('direct URLs contain only identity and generation', () => {
    expect(photoPath(item())).toBe('/api/v1/plants/p1/photo?variant=thumbnail&photoGeneration=1');
    expect(() => photoPath(item('../private'))).toThrow();
  });

  test('duplicates share one active response; remount creates a fresh URL from cached bytes', async () => {
    const { api, images } = reads();
    const first = new AbortController(), second = new AbortController();
    const a = images.read(item(), first.signal), b = images.read(item(), second.signal);
    expect(await a).toBe(await b);
    expect(api.file).toHaveBeenCalledTimes(1);
    first.abort();
    expect(URL.revokeObjectURL).not.toHaveBeenCalled();
    second.abort();
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:synthetic');
    await images.read(item(), signal());
    expect(URL.createObjectURL).toHaveBeenCalledTimes(2);
    expect(api.file).toHaveBeenCalledTimes(1);
    images.clear();
  });

  test('visible cards precede originals and nearby cards; concurrency is bounded', async () => {
    const { api, images } = reads();
    const started = [];
    let active = 0, peak = 0;
    api.file.mockImplementation(async value => {
      started.push(value.plantId);
      active++; peak = Math.max(peak, active);
      await new Promise(resolve => setTimeout(resolve, 750));
      active--; return file;
    });
    const jobs = [images.read(item('near'), signal(), 2), images.read(item('full','original'), signal(), 1),
      ...Array.from({ length: 5 }, (_, i) => images.read(item('v' + i), signal(), 0))];
    await Promise.all(jobs);
    expect(started).toEqual(['v0','v1','v2','v3','v4','full','near']);
    expect(peak).toBeLessThanOrEqual(4);
    images.clear();
  });

  test('429 pauses other requests and no automatic retry on 404', async () => {
    const { api, images } = reads();
    const started = [];
    api.file.mockImplementation(async value => {
      started.push({ id: value.plantId, at: Date.now() });
      if (started.length === 1) throw new ApiError(429, 'rate_limited', 1);
      if (value.plantId === 'missing') throw new ApiError(404, 'photo_unavailable');
      return file;
    });
    const first = images.read(item(), signal(), 0);
    const missing = expect(images.read(item('missing'), signal(), 2)).rejects.toMatchObject({ status: 404 });
    await first; await missing;
    expect(started[1].at - started[0].at).toBeGreaterThanOrEqual(1000);
    expect(started.filter(value => value.id === 'missing')).toHaveLength(1);
    images.clear();
  });

  test('generation replacement and account invalidation cancel pending responses', async () => {
    const { api, images } = reads();
    let finish;
    api.file.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
    const rejected = expect(images.read(item(), signal())).rejects.toMatchObject({ code: 'request_aborted' });
    await new Promise(resolve => setTimeout(resolve, 20));
    images.changed({ id: 'p1', photoGeneration: 2 });
    expect(api.file.mock.calls[0][1].aborted).toBe(true);
    finish(file); await rejected;
    const queued = expect(images.read(item('other'), signal())).rejects.toMatchObject({ code: 'request_aborted' });
    images.clear(); await queued;
    expect(URL.createObjectURL).not.toHaveBeenCalled();
  });

  test.each([401, 403, 404, 409])('HTTP %i is final for one request', async status => {
    const { api, images } = reads();
    api.file.mockRejectedValue(new ApiError(status, 'photo_unavailable'));
    await expect(images.read(item(), signal())).rejects.toMatchObject({ status });
    expect(api.file).toHaveBeenCalledTimes(1);
    images.clear();
  });

  test('temporary network errors have a finite retry budget', async () => {
    const { api, images } = reads();
    api.file.mockRejectedValue(new ApiError(0, 'network_error'));
    await expect(images.read(item(), signal())).rejects.toMatchObject({ code: 'network_error' });
    expect(api.file).toHaveBeenCalledTimes(3);
    images.clear();
  });
});
function uploads() {
  const client = new SqlApiClient(jest.fn(), 'https://localhost:3443');
  const api = {
    client, draft: jest.fn(async () => ({ plant: parent, state: 'draft' })), cancel: jest.fn(async () => ({ id: parent.id, state: 'cancelled' })),
    ticket: jest.fn(async () => ({ uploadId: 'upload-1', expiresIn: 120, url: '/api/v1/photo-uploads/00000000-0000-4000-8000-000000000001/content' })),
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
describe('session thumbnail retention', () => {
  beforeEach(() => {
    URL.createObjectURL = jest.fn(() => 'blob:synthetic');
    URL.revokeObjectURL = jest.fn();
  });
  const consume = async (images, value = item()) => {
    const viewport = new AbortController();
    await images.read(value, viewport.signal, 0);
    viewport.abort();
  };
  test('invalidating the account discards even identical plant IDs and generations', async () => {
    const { client, api, photos } = uploads();
    api.file = jest.fn(async () => file);
    const expires = new Date(Date.now() + 60000).toISOString();
    client.setCsrf('a'.repeat(64), expires);
    await consume(photos.links);
    await consume(photos.links);
    expect(api.file).toHaveBeenCalledTimes(1);
    client.invalidate();
    client.setCsrf('b'.repeat(64), expires);
    await consume(photos.links);
    expect(api.file).toHaveBeenCalledTimes(2);
    photos.dispose();
  });
  test('a new generation bypasses the old thumbnail and removal clears it', async () => {
    const { images, api } = reads();
    await consume(images);
    const next = item('p1', 'thumbnail', 2);
    await consume(images, next);
    images.changed({ id: 'p1', photoGeneration: 2 });
    await consume(images, next);
    expect(api.file).toHaveBeenCalledTimes(2);
    images.changed({ id: 'p1', photoGeneration: 3 });
    await consume(images, next);
    expect(api.file).toHaveBeenCalledTimes(3);
    images.clear();
  });
  test('absolute TTL does not slide when a thumbnail returns to the viewport', async () => {
    const { images, api } = reads();
    await consume(images);
    const now = jest.spyOn(Date, 'now'), start = Date.now();
    try {
      now.mockReturnValue(start + 179000);
      await consume(images);
      expect(api.file).toHaveBeenCalledTimes(1);
      now.mockReturnValue(start + 180001);
      await consume(images);
      expect(api.file).toHaveBeenCalledTimes(2);
    } finally { now.mockRestore(); images.clear(); }
  });
  test.each(['changed', 'logout', 'blur', 'expired', 'original'])('never reuse after %s', async reason => {
    const { images, api } = reads();
    const value = item('p1', reason === 'original' ? 'original' : 'thumbnail');
    await consume(images, value);
    if (reason === 'changed') images.changed({ id: 'p1', photoGeneration: 2 });
    if (reason === 'logout') images.clear();
    if (reason === 'blur') images.forgetRecent();
    if (reason === 'expired') api.client.canHoldThumbnail.mockReturnValue(false);
    await consume(images, value);
    expect(api.file).toHaveBeenCalledTimes(2);
    images.clear();
  });
  test('byte bound evicts an older thumbnail before retaining another', async () => {
    const { images, api } = reads();
    api.file.mockResolvedValue(new Blob([new Uint8Array(9 * 1024 * 1024)], { type: 'image/webp' }));
    await consume(images); await consume(images, item('other'));
    await consume(images, item('other')); expect(api.file).toHaveBeenCalledTimes(2);
    await consume(images); expect(api.file).toHaveBeenCalledTimes(3);
    images.clear();
  });
  test('revocation and in-flight invalidation cannot repopulate retained data', async () => {
    const { images, api } = reads();
    await consume(images);
    api.file.mockRejectedValueOnce(new ApiError(403, 'denied'));
    await expect(images.read(item('blocked'), signal())).rejects.toMatchObject({ status: 403 });
    await consume(images);
    expect(api.file).toHaveBeenCalledTimes(3);
    let finish;
    api.file.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
    const job = consume(images, item('late'));
    await new Promise(resolve => setTimeout(resolve, 30));
    images.forgetRecent(); finish(file); await job;
    await consume(images, item('late'));
    expect(api.file).toHaveBeenCalledTimes(5);
    images.clear();
  });
});
test('the 513th idle thumbnail evicts the least recently used entry', async () => {
  URL.createObjectURL = jest.fn(() => 'blob:synthetic');
  URL.revokeObjectURL = jest.fn();
  const { images, api } = reads();
  jest.useFakeTimers('modern');
  async function visit(i) {
    const viewport = new AbortController();
    const response = images.read(item('card' + i), viewport.signal, 0);
    jest.advanceTimersByTime(130);
    await response;
    viewport.abort();
  }
  try {
    for (let i = 0; i < 512; i++) await visit(i);
    await visit(0);
    await visit(512);
    await visit(0);
    expect(api.file).toHaveBeenCalledTimes(513);
    await visit(1);
    expect(api.file).toHaveBeenCalledTimes(514);
  } finally { images.clear(); jest.useRealTimers(); }
});
