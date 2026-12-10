import { careStatistics, legacyEvents, periodBounds, patchEvents, eventDay, historyQueryBounds } from './careHistory';

const event = (at, type = 'watering', extra = {}) => ({ at, type, plantId: 'p', userId: 'owner', deleted: false, ...extra });
test('completed calendar intervals belong to their ending month, with a preceding watering outside the period', () => {
  const stats = careStatistics([event('2025-12-28'), event('2026-01-04'), event('2026-01-12'), event('2026-02-01')], { from: '2026-01-01', to: '2026-02-01' });
  expect(stats.counts.watering).toBe(2); expect(stats.average).toBe(7.5); expect(stats.median).toBe(7.5);
  expect(stats.min).toBe(7); expect(stats.max).toBe(8); expect(stats.months).toEqual([{ month: '2026-01', average: 7.5 }]);
});
test('empty and same-day history never invent intervals; deleted and inactive events do not count', () => {
  const stats = careStatistics([event('2026-01-01T10:00:00.000Z'), event('2026-01-01T11:00:00.000Z'), event('2026-01-05', 'watering', { deleted: true }), event('2026-01-08', 'fertilizing', { plantId: 'hidden' })], { activeIds: new Set(['p']) });
  expect(stats.average).toBeNull(); expect(stats.median).toBeNull(); expect(stats.uniquePlants).toBe(1); expect(stats.counts.watering).toBe(2); expect(stats.counts.fertilizing).toBe(0);
});
test('seed preserves dates and soil cycle links, deduplicates and omits malformed entries and current override', () => {
  const plant = { userId: 'owner', wateringLog: ['2026-01-01', 'bad', '2026-01-01'], fertilizingLog: ['2026-01-03'], soilCheckLog: [{ checkedAt: '2026-01-04T10:00:00.000Z', wateringAt: '2026-01-01', condition: 'wet' }], wateringCheckOverride: { until: '2026-01-08', reason: 'postponed', wateringAt: '2026-01-01', createdAt: '2026-01-04T10:00:00.000Z' } };
  const events = legacyEvents(plant, 'p');
  expect(events).toHaveLength(3); expect(events[0].at).toBe('2026-01-01'); expect(events[2].wateringAt).toBe('2026-01-01');
  expect(patchEvents(plant, { wateringCheckOverride: { ...plant.wateringCheckOverride, createdAt: '2026-01-05T10:00:00.000Z' } }, 'p')[0].type).toBe('checkPostponed');
});
test('periods include today as a local calendar day across a year boundary', () => {
  expect(periodBounds(7, new Date(2026, 0, 3, 10))).toEqual({ from: '2025-12-28', to: '2026-01-04' });
  expect(eventDay('2026-01-01')).toBe('2026-01-01');
});
test('UTC instants around local midnight use the local day while historical date-only entries retain their calendar day', () => {
  const localStart = new Date(2026, 0, 1, 0, 0, 0), justBefore = new Date(localStart.getTime() - 1);
  const bounds = { from: '2026-01-01', to: '2026-01-02' }, query = historyQueryBounds(bounds);
  expect(query.from <= localStart.toISOString()).toBe(true);
  const stats = careStatistics([event(localStart.toISOString()), event(justBefore.toISOString()), event('2026-01-01')], bounds);
  expect(stats.counts.watering).toBe(2); expect(stats.days['2026-01-01'].watering).toBe(2);
});
