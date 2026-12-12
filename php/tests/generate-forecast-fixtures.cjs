// Synthetic parity fixtures from the existing pure TS functions, not a second model.
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const ts = require('typescript');
const cache = new Map();
function load(name) {
  if (!['smartWatering', 'soilChecks'].includes(name)) throw new Error('Unexpected module');
  if (cache.has(name)) return cache.get(name);
  const source = fs.readFileSync(path.join(__dirname, '../../src/utils', `${name}.ts`), 'utf8');
  const output = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2020 } }).outputText;
  const module = { exports: {} };
  vm.runInNewContext(output, { module, exports: module.exports, require: ref => load(ref.replace('./', '')), Date, Map, Set, Number, Math });
  cache.set(name, module.exports);
  return module.exports;
}
const { getWateringForecast } = load('smartWatering');
function generate() {
const previousZone = process.env.TZ;
const history = ['2026-11-01', '2026-11-08', '2026-11-15', '2026-11-22'];
const cases = [
  {}, { wateringLog: ['2026-12-10'] }, { wateringLog: history },
  { wateringLog: history, wateringSettings: { mode: 'off' } },
  { wateringLog: ['2026-12-10'], wateringSettings: { mode: 'fixed', fixedIntervalDays: 2 } },
  { wateringLog: history, wateringSettings: { mode: 'fixed', fixedIntervalDays: 0 } },
  { wateringLog: [...history, 'invalid', '2026-12-31', '2026-11-22T23:59:00.000Z'] },
  { wateringLog: history, wateringCheckOverride: { until: '2026-12-13', wateringAt: history.at(-1), reason: 'postponed', createdAt: '2026-12-11T12:00:00.000Z' } },
  { wateringLog: history, wateringCheckOverride: { until: '2026-12-13', wateringAt: history.at(-2), reason: 'postponed', createdAt: '2026-12-11T12:00:00.000Z' } },
  { wateringLog: [], wateringCheckOverride: { until: '2026-12-12', wateringAt: null, reason: 'postponed', createdAt: '2026-12-11T12:00:00.000Z' } },
  { wateringLog: history, soilCheckLog: [
    { checkedAt: '2026-11-05T12:00:00.000Z', wateringAt: history[0], condition: 'wet' },
    { checkedAt: '2026-11-07T12:00:00.000Z', wateringAt: history[0], condition: 'ready' },
    { checkedAt: '2026-11-11T12:00:00.000Z', wateringAt: history[1], condition: 'slightlyMoist' },
    { checkedAt: '2026-11-13T12:00:00.000Z', wateringAt: history[1], condition: 'ready' },
  ] },
  { wateringLog: ['2026-03-01T23:30:00.000Z', '2026-03-08T23:30:00.000Z', '2026-03-15T23:30:00.000Z', '2026-03-22T23:30:00.000Z'], wateringSettings: { mode: 'smart' } },
];
let seed = 41;
for (let n = 0; n < 20; n++) {
  const log = []; let day = 1;
  for (let i = 0; i < 8; i++) { seed = (seed * 1664525 + 1013904223) >>> 0; day += seed % 9 + 1; log.push(new Date(Date.UTC(2026, 8, day)).toISOString().slice(0, 10)); }
  cases.push({ wateringLog: log });
}
const fixtures = [];
for (const zone of ['UTC', 'Europe/Moscow', 'America/Los_Angeles']) {
  process.env.TZ = zone;
  cases.forEach((plant, index) => {
    const now = index === 11 ? '2026-03-29T00:30:00.000Z' : '2026-12-12T00:30:00.000Z';
    const value = getWateringForecast(plant.wateringLog, new Date(now), plant.wateringSettings, plant.soilCheckLog, plant.wateringCheckOverride);
    fixtures.push({ zone, now, plant, expected: { state: value.state, daysUntilCheck: value.daysUntilCheck, intervalDays: value.intervalDays } });
  });
}
if (previousZone === undefined) delete process.env.TZ; else process.env.TZ = previousZone;
return fixtures;
}
module.exports = { generate };
if (require.main === module) {
  const fixtures = generate();
  fs.writeFileSync(path.join(__dirname, 'fixtures/forecast-sort.json'), JSON.stringify(fixtures, null, 2) + '\n');
  console.log(`Generated ${fixtures.length} synthetic read-only forecast fixtures.`);
}
