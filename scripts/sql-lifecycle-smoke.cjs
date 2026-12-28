'use strict';
const assert = require('node:assert/strict');
module.exports = async function lifecycleSmoke({ loadTs, client, wire, fixture, check }) {
  const { PlantApi, PlantStore } = loadTs('plants'), { SqlApiClient, SqlAuthApi } = loadTs('client');
  const session = await new SqlAuthApi(client).session(); let requests = 0, bytes = 0, loseSale = false; const saleKeys = [];
  const transport = async (url, options) => {
    requests++; const response = await wire(url, options); bytes = response.byteLength;
    if (new URL(url).pathname.endsWith('/sale') && options.method === 'POST') { saleKeys.push(options.headers['Idempotency-Key']); if (loseSale) { loseSale = false; await response.json(); throw Error('Synthetic lost sale reply'); } }
    return response;
  };
  const isolated = new SqlApiClient(transport, 'https://localhost:3443'); isolated.setCsrf(session.csrfToken);
  const store = new PlantStore(new PlantApi(isolated)); let state; store.subscribe(value => { state = value; });
  const retain = id => { const value = store.entity(id); return value.id === id && value.price === '0.10' && value.notesCount === 1 && value.photoKey === 'synthetic/lifecycle.webp' && value.photoGeneration === 9 && value.wateringLog[0] === '2026-03-28'; };
  try {
    await store.start(); await store.select('wishlist');
    await store.create({ name: 'Lifecycle synthetic wish', price: '0.10', description: 'Preserved description', links: ['https://example.invalid/plant'] }, 'life-wish', true);
    const id = state.items[0].id; await store.patch(id, { description: 'Edited description' }, state.items[0].revision); await store.note(id, 'add', 'Synthetic retained note');
    process.env.FICUS_LOCAL_PLANT_ID = id; fixture('seed-lifecycle-reference'); delete process.env.FICUS_LOCAL_PLANT_ID; await store.detail(id);
    check(retain(id) && store.entity(id).description === 'Edited description', 'wishlist create/edit/note and synthetic imported photo reference');
    requests = 0; await store.lifecycle(id, 'acquire', { acquiredAt: '2026-03-29' }, store.entity(id).revision);
    check(requests === 3 && state.items.length === 0 && retain(id), 'acquire updates one canonical ID and only active query, three HTTP requests');
    await store.select('collection'); check(state.items.some(value => value.id === id) && store.entity(id).acquiredAt === '2026-03-29', 'acquired item is in collection with exact day');
    const revision = store.entity(id).revision; loseSale = true;
    await assert.rejects(store.lifecycle(id, 'sale', { soldAt: '2026-03-30', salePrice: '0.30' }, revision), error => error.code === 'network_error');
    await store.select('sold'); requests = 0; await store.replay('plant:' + id);
    check(saleKeys[0] === saleKeys[1] && store.entity(id).revision === revision + 1 && retain(id), 'lost sale reply across sections replays exact key once');
    check(requests === 4 && state.summary.count === 1 && state.summary.revenue === '0.30' && state.summary.difference === '0.20', 'sold view uses exact SQL summary with four lifecycle HTTP requests');
    await store.lifecycle(id, 'trash', {}, store.entity(id).revision); check(state.items.length === 0 && state.summary.count === 0, 'sold trash removes financial membership');
    await store.select('trash'); check(state.items.some(value => value.id === id), 'trashed sold item is visible in collection trash');
    requests = 0; await store.lifecycle(id, 'restore', {}, store.entity(id).revision); check(requests === 3 && store.entity(id).soldAt === '2026-03-30' && retain(id), 'restore keeps sale and assets without cancel-sale');
    await store.select('sold'); check(state.summary.revenue === '0.30', 'restored sale returns to server aggregate');
    await store.lifecycle(id, 'cancel-sale', {}, store.entity(id).revision); check(state.summary.count === 0 && store.entity(id).salePrice === null && retain(id), 'cancel-sale clears sale only and refreshes financial aggregate');
    await store.select('collection'); await store.lifecycle(id, 'trash', {}, store.entity(id).revision); await store.select('trash'); await store.lifecycle(id, 'restore', {}, store.entity(id).revision);
    check(store.entity(id).soldAt === null && !store.entity(id).isWishlisted && retain(id), 'ordinary collection trash/restore preserves user data');
    await store.select('wishlist'); await store.create({ name: 'Restore wishlist synthetic', price: null }, 'life-wish-restore', true); const wishId = state.items[0].id;
    await store.lifecycle(wishId, 'trash', {}, store.entity(wishId).revision); await store.select('wishlistTrash'); check(state.items.some(value => value.id === wishId), 'wishlist trash uses separate query scope');
    await store.lifecycle(wishId, 'restore', {}, store.entity(wishId).revision); await store.select('wishlist'); check(state.items.some(value => value.id === wishId) && store.entity(wishId).price === null, 'wishlist restores to wishlist with unknown price retained');
    fixture('seed-lifecycle-pages');
    for (const view of ['wishlist','trash','sold']) { await store.select(view); requests = 0; await store.load(); check(requests === 1 && state.items.length >= 5 && state.items.length <= 50, 'one compact page request for ' + view); console.log('MEASURE_LIFECYCLE ' + JSON.stringify({ view, cards: state.items.length, bytes, http: requests, notesOrHistoryHttp: 0 })); }
    requests = 0; await store.loadSummary(); check(requests === 1 && state.summary.count === 5 && state.summary.revenue === '1.50', 'one authoritative summary request for all retained sales');
    isolated.invalidate(); check(state.items.length === 0 && state.summary === null && store.pendingOperations().length === 0, 'logout clears all section caches, finance and replay snapshots');
  } finally { store.dispose(); delete process.env.FICUS_LOCAL_PLANT_ID; }
};
