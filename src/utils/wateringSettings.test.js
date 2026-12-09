import { calculateWateringForecast, getWateringForecast, readWateringSettings, validateWateringSettings } from './smartWatering';
const now = new Date(2026, 9, 29, 12);
const log = ['2026-10-01', '2026-10-08', '2026-10-15', '2026-10-22'];
test('missing settings retain the unchanged smart algorithm', () => {
  expect(getWateringForecast(log, now)).toEqual({ ...calculateWateringForecast(log, now), mode: 'smart' });
  expect(readWateringSettings(undefined)).toEqual({ mode: 'smart' });
});
test('fixed forecasts need one valid day, use the shared calendar and have no learning statistics', () => {
  expect(getWateringForecast(['invalid', '2026-10-22', '2027-01-01'], now, { mode: 'fixed', fixedIntervalDays: 7 }))
    .toMatchObject({ mode: 'fixed', state: 'today', intervalDays: 7, intervals: [], minDays: null, maxDays: null, progress: 100 });
  expect(getWateringForecast([], now, { mode: 'fixed', fixedIntervalDays: 7 }))
    .toMatchObject({ state: 'empty', nextCheck: null, progress: null });
});
test.each([[1, 'overdue', -6], [7, 'today', 0], [8, 'soon', 1], [10, 'waiting', 3], [365, 'waiting', 358]])('fixed interval %s has state %s', (fixedIntervalDays, state, daysUntilCheck) => {
  expect(getWateringForecast(log, now, { mode: 'fixed', fixedIntervalDays })).toMatchObject({ state, daysUntilCheck });
});
test('off retains valid last-watering information and suppresses forecast data', () => {
  expect(getWateringForecast(log, now, { mode: 'off', fixedIntervalDays: 14 }))
    .toMatchObject({ state: 'off', mode: 'off', count: 4, elapsedDays: 7, intervalDays: null, progress: null, nextCheck: null });
});
test.each(['smart', 'fixed', 'off'])('history additions and removals are respected in %s mode', (mode) => {
  const settings = { mode, fixedIntervalDays: 7 };
  const after = getWateringForecast([...log, '2026-10-29'], now, settings);
  expect(after.elapsedDays).toBe(0);
  const removed = getWateringForecast(log.slice(0, -1), now, settings);
  expect(removed.count).toBe(3);
  expect(removed.state).toBe(mode === 'smart' ? 'learning' : mode === 'off' ? 'off' : 'overdue');
  expect(getWateringForecast([...log, '2026-10-29'], now, { mode: 'smart' }).count).toBe(5);
});
test('read validation safely falls back without mutating malformed records', () => {
  for (const raw of [null, [], 'fixed', { mode: 'wrong' }, { mode: 'fixed' }, { mode: 'fixed', fixedIntervalDays: 0 }]) {
    expect(readWateringSettings(raw)).toEqual({ mode: 'smart' });
    expect(() => getWateringForecast(log, now, raw)).not.toThrow();
  }
});
test.each([
  null, [], {}, 'off', { mode: 'invalid' }, { mode: true }, { mode: 'fixed' },
  ...[0, 366, 1.5, '7', null, false, NaN, Infinity, {}, []].map(fixedIntervalDays => ({ mode: 'fixed', fixedIntervalDays })),
  { mode: 'smart', fixedIntervalDays: 0 }, { mode: 'off', fixedIntervalDays: '7' }, { mode: 'smart', extra: true },
])('write validation rejects malformed settings %p', (raw) => expect(() => validateWateringSettings(raw)).toThrow());
test.each(['smart', 'fixed', 'off'])('retains the saved interval in %s', (mode) => {
  expect(validateWateringSettings({ mode, fixedIntervalDays: 365 })).toEqual({ mode, fixedIntervalDays: 365 });
});
test('fixed calendars cross a month boundary and a DST transition', () => {
  const result = getWateringForecast(['2026-10-31T23:59:00'], new Date(2026, 10, 1, 0, 1), { mode: 'fixed', fixedIntervalDays: 1 });
  expect(result).toMatchObject({ state: 'today', elapsedDays: 1, progress: 100 });
  expect(result.nextCheck).toEqual(new Date(2026, 10, 1));
});
