import { PlantApi, PlantStore, plantDto, userFields, belongs } from './plants';
import { ApiError, SqlApiClient } from './client';
export const plant = (id = 'p1', extra = {}) => ({ id, name: id, price: '0.00', acquiredAt: '2026-03-29', description: null, links: [], revision: 1, photoGeneration: 7, photoKey: 'synthetic-reference', photoThumbKey: null, photo: null, pinned: false, hidden: false, replanted: false, isWishlisted: false, soldAt: null, deletedAt: null, salePrice: null, createdAt: null, notes: [], notesCount: 0, wateringLog: ['2026-03-28'], fertilizingLog: [], soilCheckLog: [], wateringSettings: { mode: 'smart' }, wateringCheckOverride: null, careHistoryRevision: 3, careHistoryVersion: 1, ...extra });
beforeAll(() => Object.defineProperty(globalThis, 'crypto', { configurable: true, value: require('crypto').webcrypto }));

function pagedSetup(sort = 'date') {
  const s = setup();
  const rows = Array.from({ length: 151 }, (_, i) => plant(`p${String(i).padStart(3, '0')}`, {
    wateringLog: [new Date(Date.UTC(2026, 0, i + 1)).toISOString()],
    forecast: { state: 'today', daysUntilCheck: i },
  }));
  const matching = query => rows.filter(row => belongs(row, 'collection') && !row.hidden && (!query.due || row.forecast.state === 'today') && row.name.includes(query.search))
    .sort((a, b) => {
      if (query.sort === 'watering') return a.wateringLog[0].localeCompare(b.wateringLog[0]) * (query.direction === 'desc' ? -1 : 1);
      if (query.sort === 'check') return a.forecast.daysUntilCheck - b.forecast.daysUntilCheck;
      return a.id.localeCompare(b.id);
    });
  const page = (query, offset) => {
    const list = matching(query);
    return { items: list.slice(offset, offset + 50), total: list.length, quota: s.quota };
  };
  s.api.settings.mockResolvedValue({ timezone: 'UTC', preferences: { plantsSortMode: sort }, revision: 1 });
  s.api.list.mockImplementation(async (query, offset) => page(query, offset));
  s.api.get.mockImplementation(async id => rows.find(row => row.id === id));
  const change = (id, patch) => {
    const i = rows.findIndex(row => row.id === id);
    rows[i] = { ...rows[i], ...patch, revision: rows[i].revision + 1 };
  };
  return { ...s, rows, page, matching, change };
}

test('ordinary care, notes, edit and photo updates keep both loaded pages and continue at offset 100', async () => {
  const s = pagedSetup(); await s.store.start(); await s.store.load(true);
  const before = s.state().items.map(row => row.id);
  for (const [id, command] of [
    ['p000', { kind: 'water' }], ['p099', { kind: 'water' }], ['p025', { kind: 'fertilize' }],
    ['p050', { kind: 'check', wateringAt: s.rows[50].wateringLog[0], condition: 'wet', days: 1, water: false }],
    ['p051', { kind: 'postpone', wateringAt: s.rows[51].wateringLog[0], days: 2 }],
    ['p052', { kind: 'delete', eventId: 'event', eventRevision: 1 }],
  ]) {
    s.change(id, { forecast: { state: 'soon', daysUntilCheck: 3 } });
    await s.store.care(id, command, s.store.entity(id).revision);
  }
  s.change('p001', { notesCount: 1 }); await s.store.note('p001', 'add', 'Synthetic');
  s.change('p001', { notesCount: 0 }); await s.store.note('p001', 'delete', '', { id: 'note', revision: 1 });
  s.change('p002', { name: 'Updated', replanted: true }); await s.store.patch('p002', { name: 'Updated', replanted: true }, 1);
  s.change('p003', { photoGeneration: 8 }); s.store.acceptPhoto(s.rows[3]);
  expect(s.state().items.map(row => row.id)).toEqual(before);
  expect(s.state().items[99].revision).toBe(2);
  expect(s.state().items[3].photoGeneration).toBe(8);
  expect(s.state().nextOffset).toBe(100);
  expect(s.api.list.mock.calls.map(call => call[1])).toEqual([0, 50]);
  await s.store.load(true); await s.store.load(true); await s.store.load(true);
  expect(s.api.list.mock.calls.map(call => call[1])).toEqual([0, 50, 100, 150]);
  expect(s.state().items.map(row => row.id)).toEqual(s.rows.map(row => row.id));
});

test.each(['watering', 'check'])('care rank changes under %s preserve the loaded prefix with just one detail request', async sort => {
  const s = pagedSetup(sort); await s.store.start(); await s.store.load(true);
  const inside = sort === 'watering' ? { wateringLog: ['2026-03-16T12:00:00.000Z'] } : { forecast: { state: 'soon', daysUntilCheck: 75.5 } };
  s.change('p000', inside); await s.store.care('p000', { kind: 'water' }, 1);
  expect(s.state().items.map(row => row.id)).toEqual(s.matching(s.store.query).slice(0, 100).map(row => row.id));
  const outside = sort === 'watering' ? { wateringLog: ['2026-12-01T00:00:00.000Z'] } : { forecast: { state: 'soon', daysUntilCheck: 200 } };
  s.change('p099', outside); await s.store.care('p099', { kind: 'water' }, 1);
  expect(s.state().items.map(row => row.id)).toEqual([...s.matching(s.store.query).slice(0, 99).map(row => row.id), 'p099']);
  expect(s.state().nextOffset).toBe(99);
  expect(s.api.list.mock.calls.map(call => call[1])).toEqual([0, 50]);
  expect(s.api.get).toHaveBeenCalledTimes(2);
  await s.store.load(true); await s.store.load(true);
  expect(s.api.list.mock.calls.map(call => call[1])).toEqual([0, 50, 99, 149]);
  expect(s.state().items.map(row => row.id)).toEqual(s.matching(s.store.query).map(row => row.id));
});

test('watering removes a plant from the due filter without skipping the next unloaded plant', async () => {
  const s = pagedSetup(); await s.store.start(); await s.store.setQuery({ due: true }); await s.store.load(true);
  s.change('p005', { forecast: { state: 'soon', daysUntilCheck: 4 } });
  await s.store.care('p005', { kind: 'water' }, 1);
  expect(s.state()).toMatchObject({ total: 150, nextOffset: 99 });
  expect(s.state().items).toHaveLength(99);
  await s.store.load(true); await s.store.load(true);
  expect(s.state().items.map(row => row.id)).toEqual(s.matching(s.store.query).map(row => row.id));
  expect(s.api.list.mock.calls.map(call => call[1])).toEqual([0, 0, 50, 99, 149]);
});

test('a retained card can move back into the server prefix before its next page arrives', async () => {
  const s = pagedSetup('watering'); await s.store.start(); await s.store.load(true);
  s.change('p000', { wateringLog: ['2026-12-01T00:00:00.000Z'] });
  await s.store.care('p000', { kind: 'water' }, 1);
  expect(s.state().items).toHaveLength(100);
  expect(s.state().nextOffset).toBe(99);
  s.change('p000', { wateringLog: ['2026-01-01T00:00:00.000Z'] });
  await s.store.care('p000', { kind: 'delete' }, 2);
  expect(s.state().nextOffset).toBe(100);
  expect(s.state().items[0].id).toBe('p000');
  await s.store.load(true); await s.store.load(true);
  expect(s.state().items.map(row => row.id)).toEqual(s.matching(s.store.query).map(row => row.id));
});

test('a concurrent page cannot overwrite a detail mutation or issue duplicate page requests', async () => {
  const s = pagedSetup(); await s.store.start();
  let release;
  s.api.list.mockImplementationOnce((query, offset) => new Promise(resolve => { release = () => resolve(s.page(query, offset)); }));
  const more = s.store.load(true); await s.store.load(true); await s.store.load(true);
  s.change('p000', { forecast: { state: 'soon', daysUntilCheck: 3 } });
  await s.store.care('p000', { kind: 'water' }, 1);
  release(); await more;
  expect(s.state().items).toHaveLength(100);
  expect(s.state().items[0].revision).toBe(2);
  expect(s.api.list.mock.calls.map(call => call[1])).toEqual([0, 50]);
});

test('sorted mutation overlapping a page cancels that response and repairs the loaded range atomically', async () => {
  const s = pagedSetup('watering'); await s.store.start(); await s.store.load(true);
  let release;
  s.api.list.mockImplementationOnce((query, offset) => new Promise(resolve => { const old = s.page(query, offset); release = () => resolve(old); }));
  const more = s.store.load(true); const oldSignal = s.api.list.mock.calls.at(-1)[2];
  s.change('p000', { wateringLog: ['2026-12-01T00:00:00.000Z'] });
  await s.store.care('p000', { kind: 'water' }, 1);
  expect(oldSignal.aborted).toBe(true);
  release(); await more;
  expect(s.state().items.map(row => row.id)).toEqual(s.matching(s.store.query).slice(0, 100).map(row => row.id));
  await s.store.load(true); await s.store.load(true);
  expect(s.state().items.map(row => row.id)).toEqual(s.matching(s.store.query).map(row => row.id));
});

test('delete and hide preserve loaded depth, and a failed range refresh keeps cards until retry', async () => {
  const s = pagedSetup(); await s.store.start(); await s.store.load(true);
  s.change('p000', { deletedAt: '2026-12-23' }); await s.store.lifecycle('p000', 'trash', {}, 1);
  expect(s.state().items).toHaveLength(100);
  expect(s.state().items[0].id).toBe('p001');
  s.change('p001', { hidden: true }); s.api.list.mockRejectedValueOnce(new ApiError(503, 'unavailable'));
  await s.store.patch('p001', { hidden: true }, 1);
  expect(s.state().items).toHaveLength(100);
  expect(s.state().moreError.status).toBe(503);
  await s.store.load(true);
  expect(s.state().items).toHaveLength(100);
  expect(s.state().items[0].id).toBe('p002');
  await s.store.load(true);
  expect(s.state().items.map(row => row.id)).toEqual(s.matching(s.store.query).map(row => row.id));
});

test('focus refresh retains loaded depth; explicit search discards even a late previous page', async () => {
  const s = pagedSetup(); await s.store.start(); await s.store.load(true); await s.store.refresh();
  expect(s.state().items).toHaveLength(100);
  let release;
  s.api.list.mockImplementationOnce((query, offset) => new Promise(resolve => { const old = s.page(query, offset); release = () => resolve(old); }));
  const more = s.store.load(true); await s.store.setQuery({ search: 'p150' }); release(); await more;
  expect(s.state().items.map(row => row.id)).toEqual(['p150']);
  expect(s.state().nextOffset).toBe(1);
});

test.each([{ due: true }, { sort: 'check' }])('changing %p during append rejects the previous page', async patch => {
  const s = pagedSetup(); await s.store.start();
  let release;
  s.api.list.mockImplementationOnce((query, offset) => new Promise(resolve => { const old = s.page(query, offset); release = () => resolve(old); }));
  const more = s.store.load(true); const signal = s.api.list.mock.calls.at(-1)[2];
  await s.store.setQuery(patch); release(); await more;
  expect(signal.aborted).toBe(true);
  expect(s.state().nextOffset).toBe(50);
  expect(s.state().items.map(row => row.id)).toEqual(s.matching(s.store.query).slice(0, 50).map(row => row.id));
});
function setup() {
  const client = new SqlApiClient(jest.fn(), 'https://localhost:3443'); client.setCsrf('a'.repeat(64));
  const api = new PlantApi(client), quota = { used: 1, active: 1, limit: 1000 };
  api.list = jest.fn().mockResolvedValue({ items: [plant()], total: 1, offset: 0, limit: 50, quota }); api.settings = jest.fn().mockResolvedValue({ timezone: 'Europe/Moscow', preferences: {}, revision: 1 }); api.get = jest.fn().mockResolvedValue(plant('p1', { revision: 2 })); api.notes = jest.fn().mockResolvedValue({ items: [], total: 0 }); client.request = jest.fn().mockResolvedValue({ id: 'p1', revision: 2 });
  const store = new PlantStore(api); let state; store.subscribe(value => { state = value; }); return { store, client, api, state: () => state, quota };
}
test('compact public DTO preserves exact prices, days, photos and operative care; drops SQL source', () => { const dto = plantDto({ ...plant(), source_data: { private: true } }); expect(dto.price).toBe('0.00'); expect(dto.acquiredAt).toBe('2026-03-29'); expect(dto.photoGeneration).toBe(7); expect(dto.wateringLog).toEqual(['2026-03-28']); expect(dto.source_data).toBeUndefined(); expect(plantDto(plant('p', { price: null })).price).toBeNull(); });
test('editable fields allowlist never sends photos, owner, revisions, archive or untouched fields', () => { expect(userFields({ name: 'changed', owner: 'other', photoKey: null, revision: 99, wateringLog: [], price: '0.00' }, plant())).toEqual({ name: 'changed' }); });
test('start loads settings then exactly one collection page, never details/notes per card', async () => { const s = setup(); s.api.list.mockResolvedValue({ items: Array.from({ length: 50 }, (_, i) => plant('p' + i)), total: 1000, limit: 50, offset: 0, quota: s.quota }); await s.store.start(); expect(s.state().items).toHaveLength(50); expect(s.api.list).toHaveBeenCalledTimes(1); expect(s.api.get).not.toHaveBeenCalled(); expect(s.api.notes).not.toHaveBeenCalled(); });
test('empty collection is distinct from failure; retry fetches first page', async () => { const s = setup(); s.api.list.mockRejectedValueOnce(new ApiError(503, 'unavailable')).mockResolvedValueOnce({ items: [], total: 0, quota: s.quota }); await s.store.start(); expect(s.state().error.status).toBe(503); await s.store.load(); expect(s.state().items).toEqual([]); expect(s.state().error).toBeNull(); });
test('overlapping pages cannot silently skip plants; retry restarts with a consistent collection', async () => { const s = setup(); s.api.list.mockResolvedValueOnce({ items: [plant()], total: 3, quota: s.quota }).mockResolvedValueOnce({ items: [plant(), plant('p2')], total: 3, quota: s.quota }).mockResolvedValueOnce({ items: [plant(), plant('p2')], total: 3, quota: s.quota }).mockResolvedValueOnce({items:[plant('p3')],total:3,quota:s.quota}); await s.store.start(); await s.store.load(true); expect(s.state().items.map(value => value.id)).toEqual(['p1']); expect(s.state().nextOffset).toBe(1); expect(s.state().moreError.code).toBe('collection_page_changed'); await s.store.load(true); expect(s.api.list.mock.calls[2][1]).toBe(0); await s.store.load(true); expect(s.state().items.map(value => value.id)).toEqual(['p1','p2','p3']); expect(s.state().nextOffset).toBe(3); });
test('load-more error keeps loaded cards and retries same offset', async () => { const s = setup(); s.api.list.mockResolvedValueOnce({ items: [plant()], total: 2, quota: s.quota }).mockRejectedValueOnce(new ApiError(503, 'unavailable')).mockResolvedValueOnce({ items: [plant('p2')], total: 2, quota: s.quota }); await s.store.start(); await s.store.load(true); expect(s.state().items).toHaveLength(1); expect(s.state().moreError.status).toBe(503); await s.store.load(true); expect(s.api.list.mock.calls[2][1]).toBe(1); expect(s.state().items).toHaveLength(2); });
test.each([{ search: 'unloaded' }, { sort: 'name' }, { sort: 'watering' }, { sort: 'check' }, { hidden: 'only' }, { needsReplant: true }, { due: true }])('query %p resets offset and reaches global server filter', async patch => { const s = setup(); await s.store.start(); await s.store.setQuery(patch); expect(s.api.list.mock.calls[1][0]).toMatchObject(patch); expect(s.api.list.mock.calls[1][1]).toBe(0); });
test('old query response is cancelled and cannot mix into new results even if transport ignores abort', async () => { const s = setup(); let finish; s.api.list.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; })); const old = s.store.load(); const signal = s.api.list.mock.calls[0][2]; await s.store.setQuery({ search: 'new' }); expect(signal.aborted).toBe(true); finish({ items: [plant('old')], total: 1 }); await old; expect(s.state().items[0].id).toBe('p1'); });
test('create after lost response retains exact key/body and does not issue duplicate new operation', async () => { const s = setup(); s.client.request.mockRejectedValueOnce(new ApiError(0, 'network_error')); const fields = { name: 'Synthetic', price: '0', acquiredAt: '2026-03-29' }; await expect(s.store.create(fields, 'draft')).rejects.toThrow('network_error'); await s.store.create(fields, 'draft'); expect(s.client.request.mock.calls[0][1].idempotencyKey).toBe(s.client.request.mock.calls[1][1].idempotencyKey); expect(s.client.request.mock.calls[1][1].body).toEqual(fields); expect(s.api.list).toHaveBeenCalledTimes(1); });
test('uncertain create blocks changing payload until original operation is resolved', async () => { const s = setup(); s.client.request.mockRejectedValueOnce(new ApiError(503, 'unavailable')); await expect(s.store.create({ name: 'original' }, 'draft')).rejects.toBeInstanceOf(ApiError); await expect(s.store.create({ name: 'changed' }, 'draft')).rejects.toThrow('pending_mutation'); expect(s.client.request).toHaveBeenCalledTimes(1); });
test('simple edit reads only changed card; If-Match and allowlist preserve photo references', async () => { const s = setup(); await s.store.start(); await s.store.patch('p1', { name: 'new', photoKey: null, photoGeneration: 0 }, 1); expect(s.client.request.mock.calls[0][1]).toMatchObject({ method: 'PATCH', revision: 1, body: { name: 'new' } }); expect(s.api.get).toHaveBeenCalledTimes(1); expect(s.api.list).toHaveBeenCalledTimes(1); expect(s.state().items[0].photoKey).toBe('synthetic-reference'); });
test.each(['pinned','hidden','replanted'])('%s refreshes only the current server query to reposition/remove cards', async field => { const s = setup(); await s.store.start(); if (field === 'replanted') s.store.query.needsReplant = true; await s.store.patch('p1', { [field]: true }, 1); expect(s.api.list).toHaveBeenCalledTimes(2); expect(s.api.get).not.toHaveBeenCalled(); });
test.each([401,403,409,422,429,503])('mutation HTTP %s preserves error and does not fake success', async status => { const s = setup(); s.client.request.mockRejectedValue(new ApiError(status, status === 409 ? 'revision_conflict' : 'server_error', 10)); await expect(s.store.patch('p1', { name: 'new' }, 1)).rejects.toMatchObject({ status, retryAfter: 10 }); expect(s.api.get).not.toHaveBeenCalled(); expect(s.api.list).not.toHaveBeenCalled(); });
test.each(['smart','fixed','off'])('watering %s sends only settings, no care mutation or photo changes', async mode => { const s = setup(); const settings = mode === 'fixed' ? { mode, fixedIntervalDays: 365 } : { mode }; await s.store.patch('p1', { wateringSettings: settings }, 1); expect(s.client.request.mock.calls[0][1].body).toEqual({ wateringSettings: settings }); });
test.each(['add','edit','delete'])('notes %s uses individual endpoint and note revision, refreshes compact card only', async action => { const s = setup(); const note = action === 'add' ? undefined : { id: 'n1', revision: 7 }; await s.store.note('p1', action, 'existing text', note); const [path, options] = s.client.request.mock.calls[0]; expect(path).toBe('/api/v1/plants/p1/notes' + (note ? '/n1' : '')); expect(options.revision).toBe(note?.revision); expect(options.body).toEqual(action === 'delete' ? {} : { text: 'existing text' }); expect(s.api.get).toHaveBeenCalledTimes(1); expect(s.api.list).not.toHaveBeenCalled(); });
test('full notes requested only explicitly with pagination', async () => { const s = setup(); await s.store.start(); expect(s.api.notes).not.toHaveBeenCalled(); await s.store.notes('p1', 100); expect(s.api.notes).toHaveBeenCalledWith('p1',100); });
test('known committed note does not become an uncertain mutation if card refresh fails', async () => { const s = setup(); s.api.get.mockRejectedValue(new ApiError(503,'unavailable')); await expect(s.store.note('p1','add','text')).resolves.toBeUndefined(); expect(s.state().error.status).toBe(503); });
test('preferences commit only after server success and retain unrelated wishlist keys', async () => { const s = setup(); s.api.settings.mockResolvedValue({ revision: 0, timezone: 'UTC', preferences: { wishlistGridColumns: 3 } }); await s.store.start(); await s.store.preferences({ plantsGridColumns: 8, plantsMobileCompact: true }); expect(s.client.request.mock.calls[0][1]).toMatchObject({ revision: 0, body: { preferences: { plantsGridColumns: 8, plantsMobileCompact: true } } }); expect(s.state().settings.preferences.wishlistGridColumns).toBe(3); });
test('preferences conflict leaves chosen values uncommitted; explicit refresh fetches current revision', async () => { const s = setup(); await s.store.start(); s.client.request.mockRejectedValue(new ApiError(409,'revision_conflict')); await expect(s.store.preferences({ plantsGridColumns: 8 })).rejects.toThrow(); expect(s.state().settings.preferences.plantsGridColumns).toBeUndefined(); await s.store.refreshSettings(); expect(s.api.settings).toHaveBeenCalledTimes(2); });
test('logout clears account entities/attempts and rejects late collection and mutation', async () => { const s = setup(); let finish; s.api.list.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; })); const pending = s.store.load(); s.client.invalidate(); finish({ items: [plant('old')], total: 1 }); await pending; expect(s.state().items).toEqual([]); let commit; s.client.request.mockImplementationOnce(() => new Promise(resolve => { commit = resolve; })); const mutation = s.store.patch('old', { name: 'edit' }, 1); s.store.dispose(); commit({ revision: 2 }); await expect(mutation).rejects.toThrow('stale_response'); expect(s.api.get).not.toHaveBeenCalled(); });
test('actual PlantApi encodes global filters on one list URL and never accepts injected plant IDs', async () => { const transport = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ data: { items: [], total: 0 } }) }); const api = new PlantApi(new SqlApiClient(transport, 'https://localhost:3443')); await api.list({ search: 'A & Б', sort: 'name', hidden: 'only', needsReplant: true, due: false }, 50); const url = new URL(transport.mock.calls[0][0]); expect(url.searchParams.get('search')).toBe('A & Б'); expect(url.searchParams.get('offset')).toBe('50'); expect(url.searchParams.get('hidden')).toBe('only'); expect(() => api.path('../foreign')).toThrow(); });
test('late page DTO cannot overwrite a newer mutation revision', async () => { const s = setup(); await s.store.start(); let finish; s.api.list.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; })); const pending = s.store.load(); await s.store.detail('p1'); finish({ items: [plant('p1', { revision: 1, name: 'stale' })], total: 1 }); await pending; expect(s.state().items[0].revision).toBe(2); expect(s.state().items[0].name).toBe('p1'); });
test('focus/reconnect refresh is deferred while unsaved form or notes exist', async () => { const s = setup(); await s.store.start(); s.store.holdRefresh('note-draft', true); await s.store.refresh(); expect(s.api.list).toHaveBeenCalledTimes(1); s.store.holdRefresh('note-draft', false); await new Promise(resolve => setTimeout(resolve, 0)); expect(s.api.list).toHaveBeenCalledTimes(2); });
test('late settings response never rolls back a successfully committed preference revision', async () => { const s = setup(); await s.store.start(); let finish; s.api.settings.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; })); const pending = s.store.refreshSettings(); await s.store.preferences({ plantsGridColumns: 8 }); finish({ revision: 1, timezone: 'UTC', preferences: { plantsGridColumns: 4 } }); await pending; expect(s.state().settings.revision).toBe(2); expect(s.state().settings.preferences.plantsGridColumns).toBe(8); });
test('rate rejection of an uncertain create replay never rotates its idempotency key', async () => { const s = setup(); s.client.request.mockRejectedValueOnce(new ApiError(0,'network_error')).mockRejectedValueOnce(new ApiError(429,'rate_limited',60)); const fields = { name: 'Synthetic' }; await expect(s.store.create(fields,'draft')).rejects.toThrow(); await expect(s.store.create(fields,'draft')).rejects.toThrow(); await s.store.create(fields,'draft'); const keys = s.client.request.mock.calls.map(([, options]) => options.idempotencyKey); expect(new Set(keys).size).toBe(1); });
test('new authoritative settings revision settles lost preference response before another choice', async () => { const s = setup(); await s.store.start(); s.client.request.mockRejectedValueOnce(new ApiError(0,'network_error')); await expect(s.store.preferences({ plantsSortMode: 'name' })).rejects.toThrow(); s.api.settings.mockResolvedValue({ timezone: 'UTC', revision: 2, preferences: { plantsSortMode: 'name' } }); await s.store.refreshSettings(); s.client.request.mockResolvedValue({ revision: 3 }); await s.store.preferences({ plantsGridColumns: 8 }); expect(s.state().settings.revision).toBe(3); expect(s.state().settings.preferences.plantsGridColumns).toBe(8); });
test.each([
  ['collection',{}], ['wishlist',{isWishlisted:true}], ['sold',{soldAt:'2026-03-29'}], ['trash',{deletedAt:'2026-03-30T00:00:00Z'}], ['trash',{soldAt:'2026-03-29',deletedAt:'2026-03-30T00:00:00Z'}], ['wishlistTrash',{isWishlisted:true,deletedAt:'2026-03-30T00:00:00Z'}], ['wishlistTrash',{isWishlisted:true,soldAt:'2026-03-29',deletedAt:'2026-03-30T00:00:00Z'}], ['wishlist',{isWishlisted:true,soldAt:'2026-03-29'}],
])('independent business flags route to %s with no incompatible membership', (view, flags) => { const value=plant('p1',flags); const views=['collection','wishlist','sold','trash','wishlistTrash']; expect(views.filter(candidate=>belongs(value,candidate))).toEqual([view]); });
test('one store keeps separate queries and one canonical entity across sections without prefetch', async () => { const s=setup(); await s.store.start(); await s.store.setQuery({search:'ficus',sort:'watering'}); s.api.list.mockResolvedValue({items:[plant('wish',{isWishlisted:true})],total:1,quota:s.quota}); await s.store.select('wishlist'); expect(s.state().view).toBe('wishlist'); expect(s.state().items[0].id).toBe('wish'); await s.store.setQuery({search:'wish search'}); expect(s.store.queryFor('collection').search).toBe('ficus'); expect(s.store.queryFor('collection').sort).toBe('watering'); expect(s.store.queryFor('wishlist').search).toBe('wish search'); expect(s.api.get).not.toHaveBeenCalled(); expect(s.store.entity('p1').id).toBe('p1'); });
test('direct wishlist bootstrap uses wishlist preferences and fetches no collection', async () => { const s=setup(); s.api.settings.mockResolvedValue({revision:1,timezone:'UTC',preferences:{wishlistSortMode:'name',plantsSortMode:'watering'}}); s.store.dispose(); const store=new PlantStore(s.api,'wishlist'); await store.start(); expect(s.api.list).toHaveBeenCalledTimes(1); expect(s.api.list.mock.calls[0][0]).toMatchObject({state:'wishlist',section:'wishlist',sort:'name'}); store.dispose(); });
test('section switch cancels in-flight old page and never mixes late results', async () => { const s=setup(); let finish; s.api.list.mockImplementationOnce(()=>new Promise(resolve=>{finish=resolve;})); const pending=s.store.load(); const signal=s.api.list.mock.calls[0][2]; await s.store.select('wishlist'); expect(signal.aborted).toBe(true); finish({items:[plant('old')],total:1}); await pending; expect(s.state().items).toEqual([]); expect(s.state().view).toBe('wishlist'); });
test('wishlist creation sends isWishlisted and preserves raw price rather than numeric parsing', async () => { const s=setup(); await s.store.create({name:'Wish',price:'1500–2000 ₽',description:'Original',links:['https://example.invalid/']},'wish-draft',true); expect(s.client.request.mock.calls[0][1].body).toMatchObject({isWishlisted:true,price:'1500–2000 ₽'}); });
test.each(['acquire','trash','restore','sale','cancel-sale'])('lifecycle %s uses original ID, correct method, revision and no photo/archive patch', async action => { const s=setup(); const body=action==='sale'?{soldAt:'2026-03-29',salePrice:'0.10'}:{}; await s.store.lifecycle('p1',action,body,7); const [path,options]=s.client.request.mock.calls[0]; expect(path).toBe('/api/v1/plants/p1/'+(action==='cancel-sale'?'sale':action)); expect(options.method).toBe(action==='cancel-sale'?'DELETE':'POST'); expect(options.revision).toBe(7); expect(options.body).toEqual(body); expect(s.api.get).toHaveBeenCalledWith('p1'); expect(s.api.list).toHaveBeenCalledTimes(1); });
test('acquire updates canonical DTO and removes old wishlist membership without fetching inactive sections', async () => { const s=setup(); let current=plant('p1',{isWishlisted:true,description:'kept',notes:[{id:'n',text:'kept',revision:1}]}); s.api.list.mockImplementation(async query=>({items:belongs(current,query.state==='wishlist'?'wishlist':'collection')?[current]:[],total:1,quota:s.quota})); s.api.get.mockImplementation(async()=>current); await s.store.start(); await s.store.select('wishlist'); current={...current,isWishlisted:false,revision:2}; const before=s.api.list.mock.calls.length; await s.store.lifecycle('p1','acquire',{},1); expect(s.state().items).toHaveLength(0); expect(s.store.entity('p1')).toMatchObject({id:'p1',description:'kept',photoKey:'synthetic-reference',photoGeneration:7}); expect(s.api.list).toHaveBeenCalledTimes(before+1); await s.store.select('collection'); expect(s.state().items[0].id).toBe('p1'); });
test('lifecycle replay after lost reply and section change retains original immutable payload/key/revision', async () => { const s=setup(); await s.store.start(); s.client.request.mockRejectedValueOnce(new ApiError(0,'network_error')); const fields={soldAt:'2026-03-29',salePrice:'0.10'}; await expect(s.store.lifecycle('p1','sale',fields,1)).rejects.toThrow(); fields.salePrice='999'; s.api.summary=jest.fn().mockResolvedValue({count:1,revenue:'0.10'}); s.api.list.mockResolvedValue({items:[],total:0,quota:s.quota}); await s.store.select('sold'); expect(s.store.pendingOperations()).toContainEqual({slot:'plant:p1',id:'p1'}); s.api.get.mockResolvedValue(plant('p1',{revision:2,soldAt:'2026-03-29',salePrice:'0.10'})); await s.store.replay('plant:p1'); const calls=s.client.request.mock.calls; expect(calls[1][1].body.salePrice).toBe('0.10'); expect(calls[1][1].revision).toBe(1); expect(calls[1][1].idempotencyKey).toBe(calls[0][1].idempotencyKey); expect(s.store.hasPending('plant:p1')).toBe(false); });
test('financial summary is lazy and authoritative, never calculated from a partial list', async()=>{const s=setup(); s.api.summary=jest.fn().mockResolvedValue({count:150,revenue:'0.30',purchase:'0.00',difference:'0.30'}); await s.store.start(); expect(s.api.summary).not.toHaveBeenCalled(); await s.store.select('wishlist'); expect(s.api.summary).not.toHaveBeenCalled(); await s.store.select('sold'); expect(s.state().summary.count).toBe(150); expect(s.state().summary.revenue).toBe('0.30'); expect(s.api.summary).toHaveBeenCalledTimes(1);});
test('successful sale plus summary refresh failure remains committed and exposes summary retry only',async()=>{const s=setup(); s.api.summary=jest.fn().mockResolvedValueOnce({count:0,revenue:'0.00'}).mockRejectedValueOnce(new ApiError(503,'unavailable')); await s.store.start(); await s.store.select('sold'); await expect(s.store.lifecycle('p1','sale',{soldAt:'2026-03-29',salePrice:'0.10'},1)).resolves.toBeUndefined(); expect(s.client.request).toHaveBeenCalledTimes(1); expect(s.state().summary).toBeNull(); expect(s.state().summaryError.status).toBe(503);});
test('summary late response after account reset cannot install private financial data',async()=>{const s=setup(); let finish; s.api.summary=jest.fn().mockImplementation(()=>new Promise(resolve=>{finish=resolve;})); const pending=s.store.loadSummary(); s.client.invalidate(); finish({count:1,revenue:'999.99'}); await pending; expect(s.state().summary).toBeNull();});
test('lifecycle conflict does not read or reassign a plant and a later explicit reload keeps monotone revision',async()=>{const s=setup(); await s.store.start(); s.client.request.mockRejectedValueOnce(new ApiError(409,'revision_conflict')); await expect(s.store.lifecycle('p1','trash',{},1)).rejects.toThrow(); expect(s.api.get).not.toHaveBeenCalled(); expect(s.state().items).toHaveLength(1); await s.store.detail('p1'); expect(s.store.entity('p1').revision).toBe(2);});
test('multi-page lifecycle invalidates memberships without losing independent search/sort or duplicating IDs',async()=>{const s=setup(); let collection=Array.from({length:100},(_,i)=>plant('c'+i)), wishlist=Array.from({length:101},(_,i)=>plant('w'+i,{isWishlisted:true})); s.api.list.mockImplementation(async(query,offset)=>{const rows=query.state==='wishlist'?wishlist:collection; return {items:rows.slice(offset,offset+50),total:rows.length,quota:s.quota};}); await s.store.start(); await s.store.setQuery({search:'collection search',sort:'watering'}); await s.store.load(true); expect(s.state().items).toHaveLength(100); await s.store.select('wishlist'); await s.store.setQuery({search:'wishlist search'}); await s.store.load(true); expect(s.state().items).toHaveLength(100); const moved={...wishlist[0],isWishlisted:false,revision:2}; wishlist=wishlist.slice(1); collection=[...collection,moved]; s.api.get.mockResolvedValue(moved); await s.store.lifecycle(moved.id,'acquire',{},1); expect(s.state().items.every(row=>row.isWishlisted)).toBe(true); expect(s.store.queryFor('wishlist').search).toBe('wishlist search'); await s.store.select('collection'); expect(s.store.query.search).toBe('collection search'); await s.store.load(true); await s.store.load(true); expect(s.state().items).toHaveLength(101); expect(new Set(s.state().items.map(row=>row.id)).size).toBe(101); expect(s.store.entity('w0').revision).toBe(2);});
test('account reset during lifecycle suppresses late response and every section/summary/replay cache',async()=>{const s=setup(); await s.store.start(); let finish; s.client.request.mockImplementationOnce(()=>new Promise(resolve=>{finish=resolve;})); const pending=s.store.lifecycle('p1','sale',{soldAt:'2026-03-29',salePrice:'0.00'},1); s.client.invalidate(); finish({id:'p1',revision:2}); await expect(pending).rejects.toThrow('stale_response'); expect(s.state().items).toEqual([]); expect(s.state().summary).toBeNull(); expect(s.store.entity('p1')).toBeUndefined(); expect(s.store.pendingOperations()).toEqual([]); expect(s.api.get).not.toHaveBeenCalled();});
test('abandoned sold query never starts a financial request after switching to wishlist',async()=>{const s=setup(); await s.store.start(); let finish; s.api.summary=jest.fn(); s.api.list.mockImplementationOnce(()=>new Promise(resolve=>{finish=resolve;})); const sold=s.store.select('sold'); await s.store.select('wishlist'); finish({items:[],total:0,quota:s.quota}); await sold; expect(s.state().view).toBe('wishlist'); expect(s.api.summary).not.toHaveBeenCalled();});
test('returning to sold fetches fresh financial aggregates after another tab changed sales',async()=>{const s=setup(); s.api.summary=jest.fn().mockResolvedValueOnce({count:0,revenue:'0.00'}).mockResolvedValueOnce({count:1,revenue:'0.30'}); await s.store.start(); await s.store.select('sold'); await s.store.select('collection'); await s.store.refresh(); expect(s.api.summary).toHaveBeenCalledTimes(1); await s.store.select('sold'); expect(s.api.summary).toHaveBeenCalledTimes(2); expect(s.state().summary.revenue).toBe('0.30');});

test('focus shares one loaded range traversal and performs one bounded trailing check for remote edits', async () => {
  jest.useFakeTimers();
  const s = pagedSetup();
  try {
    await s.store.start(); await s.store.load(true);
    s.api.list.mockClear();
    s.store.onFocus(); s.store.onFocus();
    await s.store.refresh();
    expect(s.api.list.mock.calls.map(([, offset]) => offset)).toEqual([0, 50]);
    for (let i = 0; i < 5; i++) s.store.onFocus();
    s.change('p099', { description: 'remote revision' });
    jest.advanceTimersByTime(14999);
    expect(s.api.list).toHaveBeenCalledTimes(2);
    jest.advanceTimersByTime(1);
    await s.store.refresh();
    expect(s.state().items[99].description).toBe('remote revision');
    expect(s.state().nextOffset).toBe(100);
    expect(s.api.list).toHaveBeenCalledTimes(4);
    s.store.onFocus();
    await s.store.refresh();
    expect(s.api.list).toHaveBeenCalledTimes(6);
    await s.store.load(true);
    expect(s.state().items).toHaveLength(150);
  } finally { s.store.dispose(); jest.useRealTimers(); }
});

test('explicit reconnect bypasses focus delay and failed reconciliation is retried at next focus', async () => {
  const s = pagedSetup();
  await s.store.start(); await s.store.load(true);
  await s.store.refresh();
  s.api.list.mockClear();
  s.store.onFocus();
  expect(s.api.list).not.toHaveBeenCalled();
  s.api.list.mockRejectedValueOnce(new ApiError(503, 'unavailable'));
  await s.store.refresh();
  expect(s.state().items).toHaveLength(100);
  expect(s.state().moreError.status).toBe(503);
  s.store.onFocus(); await s.store.refresh();
  expect(s.api.list.mock.calls.map(([, offset]) => offset)).toEqual([0, 0, 50]);
  expect(s.state().moreError).toBeNull();
  s.store.dispose();
});

test('a revision conflict cancels recent focus reuse', async () => {
  const s = setup(); await s.store.start(); await s.store.refresh();
  s.client.request.mockRejectedValueOnce(new ApiError(409, 'revision_conflict'));
  await expect(s.store.note('p1', 'add', 'Synthetic')).rejects.toMatchObject({ status: 409 });
  s.store.onFocus();
  expect(s.api.settings).toHaveBeenCalledTimes(3);
  await s.store.refresh(); s.store.dispose();
});

test('reverse watering keeps search and filter across a care change and subsequent pages', async () => {
  const s = pagedSetup('watering');
  await s.store.start();
  await s.store.setQuery({ search: 'p', due: true, direction: 'desc' });
  await s.store.load(true);
  expect(s.state().items[0].id).toBe('p150');
  s.change('p150', { wateringLog: ['2025-01-01T00:00:00.000Z'] });
  await s.store.care('p150', { kind: 'waterAndFertilize' }, 1);
  expect(s.state().nextOffset).toBe(99);
  await s.store.load(true);
  await s.store.load(true);
  expect(s.api.list).toHaveBeenLastCalledWith(expect.objectContaining({ direction: 'desc', search: 'p', due: true }), 149, expect.anything());
  expect(s.state().items.map(row => row.id)).toEqual(s.matching(s.store.query).map(row => row.id));
});
