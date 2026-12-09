import { adaptedInterval, soilObservations, soilActionPatch, removeSoilCheckPatch, wateringCycle, calendarDate,
  validCalendarDate, validEventDate, checkDateAfter, readSoilChecks } from './soilChecks.ts';
import { getWateringForecast, wateringForecastLabel, wateringSettingsChanged } from './smartWatering.ts';

const now = new Date('2026-12-09T12:00:00.000Z');
const log = ['2026-11-01T10:00:00.000Z', '2026-11-11T10:00:00.000Z', '2026-11-21T10:00:00.000Z', '2026-12-01T10:00:00.000Z'];
const plant = { wateringLog: log };
const cycle = log[3];
const check = (wateringAt, checkedAt, condition = 'ready') => ({ wateringAt, checkedAt, condition });
const history = [check(log[0], '2026-11-06T10:00:00.000Z'), check(log[1], '2026-11-16T10:00:00.000Z')];
const action = (extra = {}) => ({ kind: 'check', wateringAt: cycle, condition: 'wet', days: 2, ...extra });
const forecast = (p, date = now) => getWateringForecast(p.wateringLog, date, p.wateringSettings, p.soilCheckLog, p.wateringCheckOverride);

test('old documents keep baseline and are never mutated by reading', () => {
  const before = JSON.stringify(plant);
  expect(forecast(plant).intervalDays).toBe(10); expect(forecast(plant).overrideReason).toBeUndefined();
  expect(JSON.stringify(plant)).toBe(before);
});
test('early wet check uses a local repeat day without changing baseline interval', () => {
  const patch = soilActionPatch(plant, action(), now);
  const result = forecast({ ...plant, ...patch });
  expect(result.intervalDays).toBe(10); expect(calendarDate(result.nextCheck)).toBe('2026-12-11');
  expect(wateringForecastLabel(result)).toBe('Повторная проверка через 2 дня');
  expect(patch.wateringLog).toBeUndefined(); expect(patch.soilCheckLog).toHaveLength(1);
});
test('postponement never adds checks or affects learning and can be repeated', () => {
  const first = soilActionPatch(plant, action({ kind: 'postpone', days: 1 }), now);
  expect(first).not.toHaveProperty('soilCheckLog'); expect(first).not.toHaveProperty('wateringLog');
  const second = soilActionPatch({ ...plant, ...first }, action({ kind: 'postpone', days: 5 }), now);
  const result = forecast({ ...plant, ...second });
  expect(result.intervalDays).toBe(10); expect(result.overrideReason).toBe('postponed');
  expect(calendarDate(result.nextCheck)).toBe('2026-12-14');
  expect(soilObservations(log, undefined, now)).toEqual([]);
});
test('expired override remains the effective due date, never reverting to the old date', () => {
  const patch = soilActionPatch(plant, action(), now);
  const onDay = forecast({ ...plant, ...patch }, new Date('2026-12-11T12:00:00Z'));
  const after = forecast({ ...plant, ...patch }, new Date('2026-12-14T12:00:00Z'));
  expect(onDay.state).toBe('today'); expect(after.daysUntilCheck).toBe(-3);
  expect(wateringForecastLabel(after)).toBe('Пора повторно проверить грунт');
});
test('ready-only makes the check due today and does not invent a watering', () => {
  const patch = soilActionPatch(plant, action({ condition: 'ready' }), now);
  expect(patch).not.toHaveProperty('wateringLog'); expect(forecast({ ...plant, ...patch }).state).toBe('today');
});
test('ready with watering creates one atomic patch, clears override and retains checks', () => {
  const patch = soilActionPatch({ ...plant, soilCheckLog: history }, action({ condition: 'ready', water: true }), now);
  expect(patch.wateringLog.at(-1)).toBe(now.toISOString()); expect(patch.wateringCheckOverride).toBeNull();
  expect(patch.soilCheckLog).toHaveLength(3); expect(patch.soilCheckLog.at(-1).wateringAt).toBe(cycle);
});
test('checks are bounded at 32 while watering stays bounded at 8', () => {
  const soilCheckLog = Array.from({ length: 32 }, (_, i) => check(cycle, `2026-12-02T10:00:${String(i).padStart(2, '0')}.000Z`));
  const patch = soilActionPatch({ ...plant, soilCheckLog }, action(), now);
  expect(patch.soilCheckLog).toHaveLength(32); expect(patch.soilCheckLog[0]).toEqual(soilCheckLog[1]);
});
test('removing a check clears only its own soil-based override', () => {
  const patch = soilActionPatch(plant, action(), now); const p = { ...plant, ...patch };
  expect(removeSoilCheckPatch(p, now.toISOString())).toEqual({ soilCheckLog: [], wateringCheckOverride: null });
  expect(removeSoilCheckPatch(p, 'other')).not.toHaveProperty('wateringCheckOverride');
  p.wateringCheckOverride.reason = 'postponed';
  expect(removeSoilCheckPatch(p, now.toISOString())).not.toHaveProperty('wateringCheckOverride');
});
test('orphaned overrides and checks never apply to a different watering cycle', () => {
  const patch = soilActionPatch(plant, action(), now);
  const changed = { ...plant, ...patch, wateringLog: log.slice(0, -1) };
  expect(forecast(changed).overrideReason).toBeUndefined();
  expect(soilObservations(changed.wateringLog, patch.soilCheckLog, now)).toEqual([]);
  expect(() => soilActionPatch(changed, action(), now)).toThrow('изменилась');
});
test('two completed ready cycles adapt, one cycle is insufficient, current cycle is excluded', () => {
  expect(forecast({ ...plant, soilCheckLog: history.slice(0, 1) }).intervalDays).toBe(10);
  const result = forecast({ ...plant, soilCheckLog: history });
  expect(result.baseIntervalDays).toBe(10); expect(result.intervalDays).toBe(7); expect(result.informativeCycles).toBe(2);
  expect(soilObservations(log, [check(cycle, now.toISOString())], now)).toEqual([]);
});
test('wet lower boundary and first ready upper boundary define one midpoint per cycle', () => {
  const checks = [check(log[0], '2026-11-05T10:00:00.000Z', 'wet'), check(log[0], '2026-11-07T10:00:00.000Z'), check(log[0], '2026-11-08T10:00:00.000Z')];
  expect(soilObservations(log, checks, now)).toEqual([{ days: 5, reliability: 1 }]);
  expect(soilObservations(log, checks.slice(0, 1), now)).toEqual([{ days: 7, reliability: 0.5 }]);
});
test('contradictory sequence, invalid and orphaned dates do not train', () => {
  const checks = [check(log[0], '2026-11-05T10:00:00.000Z'), check(log[0], '2026-11-06T10:00:00.000Z', 'wet'), check('missing', now.toISOString()), check(log[1], '2026-02-30T10:00:00.000Z')];
  expect(soilObservations(log, checks, now)).toEqual([]);
  expect(soilObservations(log, [check(log[0], '2026-11-12T10:00:00.000Z')], now)).toEqual([]);
});
test('duplicating checks in a cycle does not increase its weight', () => {
  const checks = [...Array(5).fill(history[0]), history[1]];
  expect(soilObservations(log, checks, now)).toEqual(soilObservations(log, history, now));
});
test.each([[10, 30, 13], [10, 1, 7], [2, 8, 3], [1, 0, 1]])('bounded correction for base %s and observation %s is %s', (base, days, expected) => {
  expect(adaptedInterval(base, [{ days, reliability: 1 }, { days, reliability: 1 }])).toBe(expected);
});
test('recent cycles have higher deterministic weight', () => {
  expect(adaptedInterval(10, [{ days: 8, reliability: 1 }, { days: 12, reliability: 1 }])).toBe(12);
});
test('fixed mode keeps its interval but uses overrides; off hides the complete forecast', () => {
  const patch = soilActionPatch(plant, action(), now);
  const p = { ...plant, ...patch, soilCheckLog: [...history, ...patch.soilCheckLog], wateringSettings: { mode: 'fixed', fixedIntervalDays: 12 } };
  expect(forecast(p).intervalDays).toBe(12); expect(forecast(p).overrideReason).toBe('soilCheck');
});
test.each([{ mode: 'off' }, { deletedAt: '2026-12-01' }, { soldAt: '2026-12-01' }, { isWishlisted: true }, { _photoDeleting: true }])('inactive actions are rejected: %p', value => {
  const p = value.mode ? { ...plant, wateringSettings: value } : { ...plant, ...value };
  expect(() => soilActionPatch(p, action(), now)).toThrow();
});
test('mode/interval changes reset only on a real change', () => {
  expect(wateringSettingsChanged(undefined, { mode: 'smart' })).toBe(false);
  expect(wateringSettingsChanged({ mode: 'fixed', fixedIntervalDays: 7 }, { mode: 'fixed', fixedIntervalDays: 8 })).toBe(true);
  expect(wateringSettingsChanged({ mode: 'smart' }, { mode: 'off' })).toBe(true);
});
test('calendar-day storage crosses midnight and month/year boundaries without UTC shifting', () => {
  expect(checkDateAfter(new Date(2026, 11, 31, 23, 59), 1)).toBe('2027-01-01');
  expect(checkDateAfter(new Date(2026, 0, 31, 23, 59), 1)).toBe('2026-02-01');
  expect(checkDateAfter(new Date(2026, 2, 7, 23, 59), 1)).toBe('2026-03-08');
  expect(validCalendarDate('2026-02-29')).toBe(false); expect(validCalendarDate('2024-02-29')).toBe(true);
  expect(validEventDate('2026-12-01T24:00:00.000Z')).toBe(false);
  expect(wateringCycle(['invalid', ...log], now)).toBe(cycle);
});
test('null-cycle checks work without watering history and survive serialization', () => {
  const patch = soilActionPatch({}, { kind: 'check', wateringAt: null, condition: 'wet', days: 1 }, now);
  const p = JSON.parse(JSON.stringify(patch));
  expect(readSoilChecks(p.soilCheckLog)).toHaveLength(1); expect(forecast(p).overrideReason).toBe('soilCheck');
  expect(forecast({ ...p, wateringSettings: { mode: 'off' } }).state).toBe('off');
});
