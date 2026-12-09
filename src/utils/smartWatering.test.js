import { calculateWateringForecast as forecast, wateringForecastLabel, pluralizeDays, isActivePlant } from './smartWatering';

const now = new Date(2026, 9, 29, 12);
const weekly = ['2026-10-01', '2026-10-08', '2026-10-15', '2026-10-22'];
const at = (day) => new Date(2026, 9, day, 12);
const history = (intervals) => {
  const date = new Date(2025, 0, 1, 12);
  return [date.toISOString(), ...intervals.map((days) => {
    date.setDate(date.getDate() + days);
    return date.toISOString();
  })];
};

test('empty and invalid histories have no forecast', () => {
  for (const log of [[], null, undefined, ['bad', null, 123, '', '2026-02-30', '2026-13-01']]) {
    expect(forecast(log, now)).toMatchObject({ state: 'empty', count: 0, progress: null });
  }
});
test.each([1, 2, 3])('learns from %i unique days', (count) => {
  const result = forecast(weekly.slice(0, count), now);
  expect(result).toMatchObject({ state: 'learning', count, intervalDays: null });
  expect(wateringForecastLabel(result)).toBe(`Изучаем интервалы · ${count}/4`);
});
test('four weekly events predict seven days and expose the sample range', () => {
  expect(forecast(weekly, now)).toMatchObject({ state: 'today', intervalDays: 7, minDays: 7, maxDays: 7, intervals: [7, 7, 7], daysUntilCheck: 0, progress: 100 });
});
test.each([
  [25, 'waiting', 4, 'Проверка грунта через 4 дня'],
  [28, 'soon', 1, 'Проверка грунта завтра'],
  [29, 'today', 0, 'Пора проверить грунт'],
  [31, 'overdue', -2, 'Проверка просрочена на 2 дня'],
])('calendar day %s produces %s', (day, state, daysUntilCheck, label) => {
  const result = forecast(weekly, at(day));
  expect(result).toMatchObject({ state, daysUntilCheck });
  expect(wateringForecastLabel(result)).toBe(label);
  expect(result.progress).toBeLessThanOrEqual(100);
});
test('uses recent weights, retains long intervals, and uses only the last seven', () => {
  expect(forecast(history([7, 7, 60, 7, 7, 7]), now)).toMatchObject({ intervalDays: 7, maxDays: 60 });
  expect(forecast(history([14, 12, 10, 8, 6, 4, 2]), now).intervalDays).toBe(6);
  expect(forecast(history([90, 8, 8, 8, 8, 8, 8, 8]), now)).toMatchObject({ intervalDays: 8, maxDays: 8, intervals: Array(7).fill(8) });
  expect(forecast(history([3, 5, 8]), now).intervalDays).toBe(7);
});
test('sorts without mutation, deduplicates days and ignores future entries', () => {
  const log = Object.freeze([...weekly].reverse().concat(['2026-10-22T09:00:00', '2026-10-22', '2026-10-29T23:00:00', '2027-01-01', 'bad']));
  expect(forecast(log, now)).toMatchObject({ count: 4, intervalDays: 7 });
  expect(log[0]).toBe('2026-10-22');
  expect(forecast(Array(5).fill('2026-10-22'), now)).toMatchObject({ count: 1, state: 'learning' });
});
test('recalculates after deleting or editing the last event', () => {
  expect(forecast(weekly.slice(0, -1), now).state).toBe('learning');
  expect(forecast([...weekly.slice(0, -1), '2026-10-25'], now).nextCheck).toEqual(new Date(2026, 10, 3));
});
test('crosses midnight, month and year boundaries in local calendar days', () => {
  const log = ['2025-12-10', '2025-12-17', '2025-12-24', '2025-12-31T23:59:00'];
  expect(forecast(log, new Date(2026, 0, 6, 23, 59)).state).toBe('soon');
  expect(forecast(log, new Date(2026, 0, 7, 0, 1)).state).toBe('today');
  expect(forecast(log, new Date(2026, 0, 8)).state).toBe('overdue');
});
test.each([
  ['2026-03-01', '2026-03-08', '2026-03-15', '2026-03-22'],
  ['2026-10-18', '2026-10-25', '2026-11-01', '2026-11-08'],
])('uses calendar intervals across DST: %s', (...log) => {
  expect(forecast(log, new Date(2026, 11, 1)).intervals).toEqual([7, 7, 7]);
});
test('local timestamps and date-only entries resolve to the same local calendar day', () => {
  expect(forecast([...weekly, new Date(2026, 9, 22, 23).toISOString()], now).count).toBe(4);
});
test('daily watering has a one-day minimum and starts at zero progress', () => {
  expect(forecast(['2026-10-19', '2026-10-20', '2026-10-21', '2026-10-22'], at(22)))
    .toMatchObject({ intervalDays: 1, elapsedDays: 0, progress: 0, state: 'soon' });
});
test('long but consistent intervals are preserved', () => {
  expect(forecast(history([60, 60, 60]), now).intervalDays).toBe(60);
});
test.each([[1, 'день'], [2, 'дня'], [5, 'дней'], [11, 'дней'], [21, 'день'], [22, 'дня'], [114, 'дней']])('declines %s', (value, word) => expect(pluralizeDays(value)).toBe(word));
test('limits scope to active collection', () => {
  expect(isActivePlant({})).toBe(true);
  for (const plant of [{ deletedAt: '2026-01-01' }, { soldAt: '2026-01-01' }, { isWishlisted: true }]) expect(isActivePlant(plant)).toBe(false);
});
