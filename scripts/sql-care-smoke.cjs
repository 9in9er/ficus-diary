'use strict';
const assert = require('node:assert/strict');

module.exports = async function careSmoke({ loadTs, client, wire, fixture, check }) {
  const { PlantApi, PlantStore } = loadTs('plants');
  const { CareApi, CareStore } = loadTs('care');
  const { SqlApiClient, SqlAuthApi } = loadTs('client');
  const calls = [];
  let loseSingle = false, loseBulk = false, bytes = 0;
  const local = new SqlApiClient(async (url, options) => {
    const path = new URL(url).pathname;
    calls.push({ path, method: options.method, body: options.body, key: options.headers['Idempotency-Key'] });
    const response = await wire(url, options);
    bytes = response.byteLength;
    if ((loseSingle && path.endsWith('/care') && options.method === 'POST') || (loseBulk && path.endsWith('/bulk'))) {
      loseSingle = false; loseBulk = false;
      assert.equal(response.status, 200);
      throw Error('Synthetic committed response loss');
    }
    return response;
  }, 'https://localhost:3443');
  local.setCsrf((await new SqlAuthApi(client).session()).csrfToken);
  const plants = new PlantStore(new PlantApi(local));
  const care = new CareStore(new CareApi(local), () => plants.reconcileCare());
  let collection, dashboard;
  plants.subscribe(value => { collection = value; });
  care.subscribe(value => { dashboard = value; });
  const card = () => plants.entity(id);
  const measure = label => console.log('MEASURE_CARE ' + JSON.stringify({
    label, http: calls.length, dashboardReads: calls.filter(call => call.path === '/api/v1/care').length,
    plantReads: calls.filter(call => call.method === 'GET' && call.path.startsWith('/api/v1/plants')).length, responseBytes: bytes,
  }));
  let id;
  try {
    await plants.start();
    for (const [mode, fixedIntervalDays] of [['fixed', 1], ['smart'], ['off']]) {
      await plants.create({ name: 'Care smoke ' + mode, wateringSettings: { mode, fixedIntervalDays } }, mode);
    }
    id = collection.items.find(plant => plant.name === 'Care smoke fixed').id;
    check(collection.items.map(plant => plant.forecast.mode).sort().join() === 'fixed,off,smart', 'collection exposes server forecasts for all three settings');
    const command = (body, revision = card().revision) => plants.care(id, body, revision);
    calls.length = 0; loseSingle = true;
    await assert.rejects(command({ kind: 'water', at: '2026-03-21' }), error => error.code === 'network_error');
    const first = calls[0];
    calls.length = 0;
    await plants.replayPlant(id);
    check(calls.length === 2 && first.key === calls[0].key && first.body === calls[0].body && card().wateringLog.length === 1,
      'single water replay preserves original request and records once');
    measure('water-replay');
    await command({ kind: 'fertilize', at: '2026-03-22' });
    check(card().fertilizingLog.length === 1, 'fertilizing refreshes operational history');
    await command({ kind: 'check', wateringAt: card().wateringAt, condition: 'wet', days: 2, water: false });
    check(card().soilCheckLog.length === 1 && card().forecast.overrideReason === 'soilCheck', 'wet check schedules repeat examination');
    calls.length = 0;
    await command({ kind: 'check', wateringAt: card().wateringAt, condition: 'ready', days: 1, water: true });
    check(calls.length === 2 && card().wateringLog.length === 2 && card().soilCheckLog.length === 2, 'atomic check with watering uses one write');
    measure('atomic-check');
    calls.length = 0;
    await command({ kind: 'postpone', wateringAt: card().wateringAt, days: 5 });
    check(card().forecast.overrideReason === 'postponed', 'postpone refreshes server forecast');
    measure('postpone');
    const entry = card().careEntries.find(event => event.type === 'fertilizing');
    await command({ kind: 'delete', eventId: entry.id, eventRevision: entry.revision });
    check(card().fertilizingLog.length === 0 && card().wateringLog.length === 2 && card().soilCheckLog.length === 2, 'operative delete uses server event reference');
    await assert.rejects(command({ kind: 'postpone', wateringAt: null, days: 1 }), error => error.code === 'watering_cycle_conflict');
    check(!plants.hasPending('plant:' + id), 'cycle conflict is settled without implicit retry');

    fixture('seed-care-bulk');
    plants.pauseCollection();
    calls.length = 0;
    care.enter();
    await care.setQuery({ mode: 'all' });
    check(dashboard.page.items.length === 23 && dashboard.page.counts.total === 23, 'dashboard provides global groups and counters');
    calls.length = 0;
    await care.load();
    measure('dashboard');
    calls.length = 0;
    await care.setQuery({ search: 'Care measure' });
    check(dashboard.page.items.length === 20 && dashboard.page.counts.total === 23, 'server search preserves global counters');
    measure('search');
    calls.length = 0;
    await care.setQuery({ filter: 'wateredToday', search: '' });
    check(dashboard.page.items.some(task => task.id === id), 'watered-today filter reflects atomic watering');
    measure('filter');
    await care.setQuery({ filter: '', search: 'Care measure' });
    const targets = dashboard.page.items;
    await plants.patch(targets[0].id, { hidden: true }, targets[0].revision);
    calls.length = 0; loseBulk = true;
    await care.startBulk('water', targets);
    const original = calls.find(call => call.path.endsWith('/bulk')).body;
    check(dashboard.bulk.error?.code === 'network_error', 'lost bulk response leaves resumable manifest');
    calls.length = 0;
    await care.continueBulk();
    const result = dashboard.bulk.result;
    check(result.complete && result.succeeded.length === 19 && result.skipped[0]?.reason === 'unavailable'
      && calls.filter(call => call.path.endsWith('/bulk')).every(call => call.body === original), 'bulk continuation replays manifest and exposes partial outcome');
    check(calls.length === 4 && calls.every(call => !call.path.startsWith('/api/v1/plants')), '20-plant bulk resumes with three group requests and one dashboard refresh');
    measure('bulk-water-20-continuation');
    calls.length = 0;
    await care.startBulk('postpone', dashboard.page.items, 3);
    check(dashboard.bulk.result.complete && dashboard.bulk.result.succeeded.length === 19
      && dashboard.page.items.every(task => task.forecast.overrideReason === 'postponed'), 'bulk postpone updates task deadlines');
    measure('bulk-postpone-19');
    care.leave();
    plants.resumeCollection();
    await plants.select('collection');
    check(collection.items.filter(plant => plant.name.startsWith('Care measure')).every(plant => plant.wateringLog.length === 1 &&
      plant.forecast.overrideReason === 'postponed'), 'collection sees confirmed bulk projection without duplicate water');
    local.invalidate();
    check(!dashboard.bulk && !dashboard.page && !collection.items.length && !plants.pendingOperations().length, 'account reset clears queues and dashboard');
  } finally { care.dispose(); plants.dispose(); }
};
