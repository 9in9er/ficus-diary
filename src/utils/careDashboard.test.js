import { buildCareModel, visibleCareGroups, planBulkCare } from './careDashboard';
import { calendarDate } from './soilChecks.ts';

const now = new Date(2026, 11, 9, 12);
const at = now.toISOString();
const log = ['2026-11-01', '2026-11-11', '2026-11-21', '2026-12-01'];
const fixed = (id, last, days) => ({ id, name: id, wateringLog: [last], wateringSettings: { mode: 'fixed', fixedIntervalDays: days } });
const plants = [fixed('overdue', '2026-12-01', 5), fixed('today', '2026-12-01', 8), fixed('soon', '2026-12-01', 10), fixed('far', '2026-12-01', 20),
  { id: 'learning', wateringLog: ['2026-12-01'] }, { id: 'off', wateringLog: [at, at], wateringSettings: { mode: 'off' } },
  ...[{ hidden: true }, { deletedAt: at }, { soldAt: '2026-12-01' }, { isWishlisted: true }, { _photoDeleting: true }].map((extra, i) => ({ ...fixed(`excluded${i}`, '2026-12-01', 1), ...extra }))];

test('groups and counters use effective dates, exclude inactive/hidden, count unique plants watered today', () => {
  const model = buildCareModel(plants, now);
  expect(model.counts).toEqual({ overdue: 1, today: 1, upcoming: 1, wateredToday: 1, attention: 2, total: 6 });
  expect(model.groups.unplanned.map(row => row.plant.id)).toEqual(['learning', 'off']);
  expect(model.groups.upcoming.map(row => row.plant.id)).toEqual(['soon', 'far']);
  expect(visibleCareGroups(model, 'attention').flatMap(group => group.rows).map(row => row.plant.id)).toEqual(['overdue', 'today']);
  expect(visibleCareGroups(model, 'upcoming', 'SOON').flatMap(group => group.rows)).toHaveLength(1);
  expect(visibleCareGroups(model, 'all').flatMap(group => group.rows)).toHaveLength(6);
});

test('adapted intervals and postponed checks drive the same shared dashboard model', () => {
  const soilCheckLog = [{ wateringAt: log[0], checkedAt: '2026-11-06T10:00:00.000Z', condition: 'ready' }, { wateringAt: log[1], checkedAt: '2026-11-16T10:00:00.000Z', condition: 'ready' }];
  const model = buildCareModel([{ id: 'adapted', wateringLog: log, soilCheckLog }, { id: 'postponed', wateringLog: log, wateringCheckOverride: { until: '2026-12-12', wateringAt: log[3], createdAt: at, reason: 'postponed' } }], now);
  expect(model.groups.overdue[0].forecast.intervalDays).toBe(7);
  expect(model.groups.upcoming[0].plant.id).toBe('postponed');
  expect(calendarDate(model.groups.upcoming[0].forecast.nextCheck)).toBe('2026-12-12');
});

test('bulk watering is a bounded partial patch, keeps unrelated data and is idempotent by operation time', () => {
  const plant = { id: 'plant', wateringLog: log, fertilizingLog: ['keep'], wateringSettings: { mode: 'off' } };
  const request = { kind: 'water', at, cycles: { plant: log[3] } };
  const plan = planBulkCare(plant, request);
  expect(plan.status).toBe('write'); expect(plan.patch.wateringLog).toEqual([...log, at]); expect(plan.patch.wateringCheckOverride).toBeNull();
  expect(Object.keys(plan.patch).sort()).toEqual(['wateringCheckOverride', 'wateringLog']);
  expect(planBulkCare({ ...plant, ...plan.patch }, request).status).toBe('succeeded');
  const eightDates = Array.from({ length: 8 }, (_, i) => new Date(Date.parse(log[3]) - (7 - i) * 86400000).toISOString().slice(0, 10));
  expect(planBulkCare({ ...plant, wateringLog: eightDates }, request).patch.wateringLog).toHaveLength(8);
});

test('bulk postponement only changes overrides and never shortens a later effective deadline', () => {
  const plant = fixed('plant', '2026-12-01', 8);
  const request = { kind: 'postpone', at, days: 2, cycles: { plant: '2026-12-01' } };
  const plan = planBulkCare(plant, request);
  expect(Object.keys(plan.patch)).toEqual(['wateringCheckOverride']);
  expect(plan.patch.wateringCheckOverride.until).toBe('2026-12-11');
  expect(planBulkCare({ ...plant, ...plan.patch }, request).status).toBe('succeeded');
  expect(planBulkCare({ ...plant, wateringCheckOverride: { ...plan.patch.wateringCheckOverride, until: '2026-12-20', createdAt: '2026-12-08T10:00:00.000Z' } }, request).status).toBe('later');
  expect(planBulkCare({ ...plant, wateringSettings: { mode: 'off' } }, request).status).toBe('unsupported');
  expect(planBulkCare({ ...plant, wateringSettings: { mode: 'smart' } }, request).status).toBe('unsupported');
});

test.each([{ hidden: true }, { isWishlisted: true }, { deletedAt: at }, { soldAt: '2026-12-01' }, { _photoDeleting: true }])('bulk actions skip newly unavailable plants: %p', extra => {
  expect(planBulkCare({ ...plants[0], ...extra }, { kind: 'water', at }).status).toBe('unavailable');
});

test('concurrent watering and newer checks cause a safe skip instead of a stale update', () => {
  const plant = { id: 'plant', wateringLog: [...log, '2026-12-08'] };
  expect(planBulkCare(plant, { kind: 'water', at, cycles: { plant: log[3] } }).status).toBe('changed');
  expect(planBulkCare({ ...plant, wateringLog: [...log, new Date(now.getTime() + 1000).toISOString()] }, { kind: 'water', at }).status).toBe('changed');
  expect(planBulkCare({ ...plant, wateringCheckOverride: { createdAt: new Date(now.getTime() + 1000).toISOString() } }, { kind: 'water', at }).status).toBe('changed');
});

test('calendar midnight moves an upcoming check to today and a today check to overdue', () => {
  const model = buildCareModel(plants, new Date(2026, 11, 11, 0));
  expect(model.groups.today.map(row => row.plant.id)).toEqual(['soon']);
  expect(model.counts.overdue).toBe(2); expect(model.counts.wateredToday).toBe(0);
});

test('watered today counts a hidden active plant once without exposing it in task groups', () => {
  const model = buildCareModel([{ id: 'hidden', hidden: true, wateringLog: [at, at] }, { id: 'sold', soldAt: '2026-12-01', wateringLog: [at] }], now);
  expect(model.counts.wateredToday).toBe(1); expect(model.counts.total).toBe(0); expect(model.counts.attention).toBe(0);
});
