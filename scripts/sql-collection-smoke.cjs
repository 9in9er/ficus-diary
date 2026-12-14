'use strict';
const assert = require('node:assert/strict');
module.exports = async function collectionSmoke({ loadTs, client, wire, fixture, check }) {
  const { PlantApi, PlantStore } = loadTs('plants');
  const { SqlApiClient, SqlAuthApi } = loadTs('client');
  const session = await new SqlAuthApi(client).session();
  let loseReply = true, requests = 0, bytes = 0;
  const transport = async (url, options) => {
    requests++; const result = await wire(url, options);
    if (loseReply && options.method === 'POST' && new URL(url).pathname === '/api/v1/plants') { loseReply = false; await result.json(); throw Error('Synthetic lost HTTP reply'); }
    if (options.method === 'GET') { const data = await result.json(); bytes = result.byteLength; return { ...result, json: async () => data }; }
    return result;
  };
  const isolated = new SqlApiClient(transport, 'https://localhost:3443'); isolated.setCsrf(session.csrfToken);
  const { SqlSession } = loadTs('session'); const coordinator = new SqlSession(new SqlAuthApi(isolated)); await coordinator.check();
  const api = new PlantApi(isolated), store = new PlantStore(api); let state; store.subscribe(value => { state = value; });
  try {
    await store.start(); check(state.total === 0 && state.items.length === 0, 'SQL collection bootstrap is empty');
    const fields = { name: 'Фикус HTTP', price: '0', acquiredAt: '2026-03-29', description: 'Synthetic HTTP collection', links: ['https://example.invalid/plant'], wateringSettings: { mode: 'smart' } };
    await assert.rejects(store.create(fields, 'smoke-draft'), error => error.code === 'network_error'); await coordinator.check(true); await store.create(fields, 'smoke-draft');
    check(state.total === 1 && state.items.length === 1, 'lost create reply across confirmed focus replays same key without duplicate');
    const id = state.items[0].id;
    check(state.items[0].price === '0.00' && state.items[0].acquiredAt === '2026-03-29', 'SQL collection preserves zero DECIMAL and calendar day');
    await store.patch(id, { description: 'Changed description' }, state.items[0].revision); check(state.items[0].description === 'Changed description', 'SQL PATCH updates one compact card');
    await store.note(id, 'add', 'Synthetic note'); let notes = await store.notes(id); const note = notes.items[0];
    await store.note(id, 'edit', 'Edited synthetic note', note); notes = await store.notes(id); check(notes.items[0].text === 'Edited synthetic note' && state.items[0].notesCount === 1, 'individual note add/edit refresh compact DTO');
    await store.note(id, 'delete', '', notes.items[0]); check(state.items[0].notesCount === 0, 'individual note delete');
    await store.patch(id, { pinned: true, replanted: true }, state.items[0].revision); check(state.items[0].pinned && state.items[0].replanted, 'pin and replant use SQL revision');
    await store.patch(id, { hidden: true }, state.items[0].revision); check(state.items.length === 0, 'hide removes card from visible server query');
    await store.setQuery({ hidden: 'only' }); check(state.items[0].hidden, 'hidden filter reaches full SQL collection');
    await store.patch(id, { hidden: false }, state.items[0].revision); await store.setQuery({ hidden: 'visible' });
    for (const settings of [{ mode: 'fixed', fixedIntervalDays: 365 }, { mode: 'off' }, { mode: 'smart' }]) { await store.patch(id, { wateringSettings: settings }, state.items[0].revision); check(state.items[0].wateringSettings.mode === settings.mode, 'SQL watering settings ' + settings.mode); }
    await store.preferences({ plantsSortMode: 'name', plantsGridColumns: 8, plantsMobileCompact: true, wishlistSortMode: 'date', wishlistGridColumns: 4 });
    const saved = await api.settings(); check(saved.preferences.plantsGridColumns === 8 && saved.preferences.plantsMobileCompact, 'SQL preferences persist with revision');
    for (const size of [100, 500, 1000]) {
      process.env.FICUS_LOCAL_COLLECTION_SIZE = String(size); fixture('seed-collection');
      requests = 0; await store.load(); const first = { requests, bytes, cards: state.items.length, total: state.total };
      check(first.requests === 1 && first.cards === 50 && first.total === size, 'bounded first page, one HTTP request for ' + size);
      requests = 0; await store.load(true); check(requests === 1 && state.items.length === 100, 'single paginated request with no per-card HTTP for ' + size);
      requests = 0; await store.setQuery({ search: 'Контроль ' + String(size - 1).padStart(4, '0') }); check(requests === 1 && state.total === 1, 'global search finds unloaded card for ' + size);
      requests = 0; await store.setQuery({ search: '', sort: 'watering' }); check(requests === 1 && state.items.length === 50, 'global sort stays bounded for ' + size);
      requests = 0; await store.patch(state.items[0].id, { description: 'Synthetic measurement' }, state.items[0].revision); check(requests === 2, 'one mutation plus one compact card read for ' + size);
      console.log('MEASURE ' + JSON.stringify({ size, firstPageBytes: first.bytes, firstPageCards: first.cards, firstPageHttp: first.requests, searchHttp: 1, sortHttp: 1, mutationHttp: requests, notesOrHistoryRequests: 0 }));
    }
    isolated.invalidate(); check(state.items.length === 0 && state.settings === null, 'logout generation clears SQL collection/preferences');
  } finally { store.dispose(); coordinator.dispose(); delete process.env.FICUS_LOCAL_COLLECTION_SIZE; }
};
