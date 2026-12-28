'use strict';
const assert = require('node:assert/strict');

module.exports = async function analyticsSmoke({ loadTs, wire, check, restartBackend, fixture }) {
  const { PlantApi, PlantStore } = loadTs('plants');
  const { CareApi, CareStore } = loadTs('care');
  const { SqlApiClient, SqlAuthApi } = loadTs('client');
  const { SqlSession } = loadTs('session');
  const { AnalyticsApi, AnalyticsStore } = loadTs('analytics');
  const day = offset => new Date(Date.now() - offset * 86400000).toISOString().slice(0, 10);
  const calls = [];
  let loss = false;
  const keys = [];
  const client = new SqlApiClient(async (url, options) => {
    const path = new URL(url).pathname;
    const response = await wire(url, options);
    calls.push({ path, method: options.method, bytes: response.byteLength });
    if (path.endsWith('/care') && options.method === 'POST' && JSON.parse(options.body).kind === 'delete') {
      keys.push(options.headers['Idempotency-Key']);
      if (loss) { loss = false; throw Error('Synthetic committed response loss'); }
    }
    return response;
  }, 'https://localhost:3443');
  const session = new SqlSession(new SqlAuthApi(client));
  let auth;
  session.subscribe(state => { auth = state; });
  await session.check();
  check(auth.status === 'authenticated', 'analytics uses the authenticated HTTPS SqlSession');
  const plants = new PlantStore(new PlantApi(client));
  const care = new CareStore(new CareApi(client), ids => plants.reconcileCare(ids));
  const analytics = new AnalyticsStore(new AnalyticsApi(client, plants.api));
  const unsub = plants.onChange(change => analytics.invalidate(change));
  const analyticsCalls = () => calls.filter(call => call.path.includes('/statistics') || call.path.endsWith('/history'));
  const signal = () => new AbortController().signal;
  const measure = (label, measured) => console.log('MEASURE ' + label + ': ' + measured.length + ' requests, JSON bytes ' + measured.map(call => call.bytes).join(' + '));
  const awaitState = async predicate => {
    for (let i = 0; i < 80; i++) {
      if (predicate()) return;
      await new Promise(resolve => setTimeout(resolve, 25));
    }
    throw Error('Synthetic analytics state not reached');
  };
  let collection, dashboard;
  plants.subscribe(state => { collection = state; });
  care.subscribe(state => { dashboard = state; });
  try {
    calls.length = 0;
    await plants.start();
    check(calls.length === 2 && analyticsCalls().length === 0, 'collection startup reads settings and list without archive or statistics');
    measure('open collection', calls);
    const create = async (name, price, acquiredAt) => {
      await plants.create({ name, price, acquiredAt }, name);
      return collection.items.find(plant => plant.name === name);
    };
    let a = await create('Analytics synthetic fern', '0.00', day(5));
    let b = await create('Analytics synthetic anthurium', null, day(60));
    await create('Analytics synthetic palm', '0.30', day(60));
    for (const [kind, ago] of [['water', 400], ['water', 10], ['water', 3], ['fertilize', 2]]) {
      await plants.care(a.id, { kind, at: day(ago) }, plants.entity(a.id).revision);
    }
    await plants.care(b.id, { kind: 'water', at: day(4) }, b.revision);
    b = plants.entity(b.id);
    await plants.care(b.id, { kind: 'check', at: day(2) + 'T12:00:00.000Z', wateringAt: day(4), condition: 'wet', days: 2, water: false }, b.revision);
    check(analyticsCalls().length === 0 && plants.entity(a.id).wateringLog.length === 3, 'closed analytics stays idle after individual care');

    calls.length = 0;
    let history;
    const archive = analytics.history({ plantId: a.id, limit: 2 }, state => { history = state; });
    await awaitState(() => history.data);
    check(history.data.items.length === 2 && history.data.cursor && history.data.items.every(event => event.plantId === a.id && event.plantName === a.name && event.canDelete), 'archive first page includes delete metadata without detail requests');
    measure('open plant archive', analyticsCalls());
    calls.length = 0;
    await archive.more();
    check(history.data.items.length === 4 && !history.data.cursor && new Set(history.data.items.map(event => event.id)).size === 4, 'opaque cursor retrieves next page without duplicates');
    measure('next archive page', analyticsCalls());
    const filtered = await analytics.api.history({ type: 'soilCheck', state: 'visible', from: day(3), to: day(-1) }, null, signal());
    check(filtered.items.length === 1 && filtered.items[0].plantId === b.id && filtered.items[0].day === day(2) && filtered.limitedHistory.checkPostponed.days === 90, 'archive combines event type, range and parent state using event day and retention metadata');

    calls.length = 0;
    let stats;
    const active = analytics.plant(a.id, { period: '30' }, state => { stats = state; });
    await awaitState(() => stats.data);
    check(stats.data.counts.watering === 2 && stats.data.counts.fertilizing === 1 && stats.data.median !== null, 'plant forecast and interval statistics come from server aggregates');
    measure('open plant statistics', analyticsCalls());
    active.close();
    calls.length = 0;
    const allTime = analytics.plant(a.id, { period: 'all' }, state => { stats = state; });
    await awaitState(() => stats.data);
    check(stats.data.counts.watering === 3 && stats.data.forecast.mode === 'smart' && analyticsCalls().length === 1, 'period change makes one all-time plant query');
    measure('change period', analyticsCalls());

    calls.length = 0;
    let groupStats;
    const group = analytics.collection({ period: '365' }, state => { groupStats = state; });
    await awaitState(() => groupStats.data);
    check(groupStats.data.counts.watering === 3 && groupStats.data.uniquePlants === 2 && !('median' in groupStats.data) && groupStats.data.activityGrouping === 'day', 'collection aggregates actual care over all applicable plants');
    measure('open collection statistics', analyticsCalls());
    await assert.rejects(analytics.api.collection({ period: 'all' }, signal()), { status: 422, code: 'collection_period_max_365_days' });
    check(true, 'collection rejects all time while plant keeps it');

    calls.length = 0;
    await plants.care(a.id, { kind: 'water', at: day(0) }, plants.entity(a.id).revision);
    await awaitState(() => stats.data?.counts.watering === 4 && history.data?.items[0].day === day(0) && groupStats.data?.counts.watering === 4);
    check(calls.filter(call => call.path === '/api/v1/plants').length === 0 && analyticsCalls().length === 3, 'open archive and two open aggregates each refresh once after watering');
    measure('watering with open archive and aggregates', calls);
    group.close();
    allTime.close();
    await archive.more();
    const archived = history.data.items.find(event => event.day === day(10));
    assert.ok(archived);
    const deletion = { kind: 'delete', eventId: archived.id, eventRevision: archived.revision };
    loss = true;
    await assert.rejects(plants.care(a.id, deletion, archived.plantRevision), { code: 'network_error' });
    await plants.care(a.id, deletion, archived.plantRevision);
    await awaitState(() => history.data && !history.data.items.some(event => event.id === archived.id));
    const remaining = await analytics.api.plant(a.id, { period: 'all' }, signal());
    check(keys.length === 2 && keys[0] === keys[1] && remaining.counts.watering === 3 && !plants.entity(a.id).wateringLog.includes(day(10)), 'delete replays with the original key and updates archive, statistics and operative projection');
    archive.close();

    process.env.FICUS_LOCAL_PLANT_ID = b.id;
    try { fixture('seed-analytics-incomplete'); } finally { delete process.env.FICUS_LOCAL_PLANT_ID; }
    const incomplete = await analytics.api.plant(b.id, { period: 'all' }, signal());
    const incompleteArchive = await analytics.api.history({ plantId: b.id }, null, signal());
    check(incomplete.historyIncomplete === 1 && !incomplete.historyCoverageComplete && incompleteArchive.historyIncomplete === 1 && incompleteArchive.items.length > 0, 'incomplete imported history retains available records and explicit coverage');
    await care.setQuery({ mode: 'all' });
    care.enter();
    await awaitState(() => dashboard.page);
    check(dashboard.page.items.length > 0, 'care store shares the same authenticated domain');
    care.leave();

    a = plants.entity(a.id);
    await plants.lifecycle(a.id, 'sale', { soldAt: day(1), salePrice: '0.10' }, a.revision);
    b = plants.entity(b.id);
    await plants.lifecycle(b.id, 'sale', { soldAt: day(1), salePrice: '0.20' }, b.revision);
    await plants.select('sold');
    check(collection.summary.revenue === '0.30' && collection.summary.missingAcquisitionPrice === 1 && collection.summary.incompleteData, 'all-time finances preserve decimals and distinguish null acquisition price from zero');
    await plants.setSummaryFilter({ period: '30' });
    check(collection.summary.count === 2 && collection.summary.acquiredCount === 1 && collection.summary.acquisitionCost === '0.00', 'finance uses sold dates for sales and acquired dates for acquisition totals');
    await plants.setSummaryFilter({ from: day(1100), to: day(60) });
    check(collection.summary.count === 0 && collection.summary.acquiredCount === 0, 'financial custom range can exceed a year and has an exclusive upper date');

    await restartBackend({ FICUS_STATISTICS_BUDGET_MS: '1' });
    try {
      await assert.rejects(analytics.api.collection({ period: '365' }, signal()), { status: 503, code: 'statistics_budget_exceeded' });
      check(true, 'real PHP statistics deadline returns actionable 503');
    } finally { await restartBackend(); }
    const open = analytics.plant(a.id, { period: 'all' }, state => { stats = state; });
    await awaitState(() => stats.data);
    await session.logout();
    check(auth.status === 'anonymous' && stats.data === null && collection.summary === null, 'logout clears open analytics and financial state');
    open.close();
  } finally { unsub(); analytics.dispose(); care.dispose(); plants.dispose(); session.dispose(); }
};
