import { adaptedInterval, soilObservations, validOverride, wateringCycle, parseCalendarDate, readSoilChecks } from './soilChecks';

export type WateringState = 'empty' | 'learning' | 'waiting' | 'soon' | 'today' | 'overdue' | 'off';

export type WateringSettings = { mode: 'smart' | 'fixed' | 'off'; fixedIntervalDays?: number };

export function validFixedInterval(value: unknown): value is number {
  return typeof value === 'number' && Number.isInteger(value) && value >= 1 && value <= 365;
}

/** Safe read for old or malformed documents; never writes a repair to storage. */
export function readWateringSettings(value: unknown): WateringSettings {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return { mode: 'smart' };
  const raw = value as Record<string, unknown>;
  const interval = validFixedInterval(raw.fixedIntervalDays) ? { fixedIntervalDays: raw.fixedIntervalDays } : {};
  const mode = raw.mode === 'off' || raw.mode === 'fixed' || raw.mode === 'smart' ? raw.mode : 'smart';
  return { mode: mode === 'fixed' && !interval.fixedIntervalDays ? 'smart' : mode, ...interval };
}

/** Strict write validation, including optional intervals retained in smart/off modes. */
export function validateWateringSettings(value: unknown): WateringSettings {
  if (!value || typeof value !== 'object' || Array.isArray(value)) throw new Error('Некорректный режим полива.');
  const raw = value as Record<string, unknown>;
  if (!['smart', 'fixed', 'off'].includes(raw.mode as string)
    || Object.keys(raw).some((key) => !['mode', 'fixedIntervalDays'].includes(key))) throw new Error('Некорректный режим полива.');
  if (('fixedIntervalDays' in raw && !validFixedInterval(raw.fixedIntervalDays))
    || (raw.mode === 'fixed' && !validFixedInterval(raw.fixedIntervalDays))) throw new Error('Укажите целый интервал от 1 до 365 дней.');
  return readWateringSettings(raw);
}

export function wateringSettingsChanged(before: unknown, after: unknown): boolean {
  const a = readWateringSettings(before), b = readWateringSettings(after);
  return a.mode !== b.mode || a.fixedIntervalDays !== b.fixedIntervalDays;
}

export interface WateringForecast {
  state: WateringState;
  count: number;
  lastWatering: Date | null;
  elapsedDays: number | null;
  intervalDays: number | null;
  intervals: number[];
  minDays: number | null;
  maxDays: number | null;
  nextCheck: Date | null;
  daysUntilCheck: number | null;
  progress: number | null;
  mode?: WateringSettings['mode'];
  baseIntervalDays?: number | null;
  informativeCycles?: number;
  overrideReason?: 'soilCheck' | 'postponed';
}

const DAY = 86400000;

// UTC is used only to number local calendar dates, never to measure elapsed hours.
export function localDayNumber(date: Date): number {
  const calendar = new Date(0);
  calendar.setUTCFullYear(date.getFullYear(), date.getMonth(), date.getDate());
  return calendar.getTime() / DAY;
}

function parseEntry(value: unknown): Date | null {
  if (typeof value !== 'string' || !value.trim()) return null;
  // Date-only values belong to the viewer's local calendar, not UTC midnight.
  const parts = /^(\d{4})-(\d{2})-(\d{2})(?:$|T)/.exec(value);
  if (!parts) return null;
  const [, year, month, day] = parts.map(Number);
  const calendar = new Date(0);
  calendar.setFullYear(year, month - 1, day);
  calendar.setHours(0, 0, 0, 0);
  if (calendar.getFullYear() !== year || calendar.getMonth() !== month - 1 || calendar.getDate() !== day) return null;
  const date = value.length === 10 ? calendar : new Date(value);
  return Number.isFinite(date.getTime()) ? date : null;
}

/** Derives a forecast without changing or persisting the supplied history. */
export function calculateWateringForecast(log: readonly unknown[] | null | undefined, now: Date): WateringForecast {
  if (!Number.isFinite(now.getTime())) throw new RangeError('Invalid reference date');
  const entries = (Array.isArray(log) ? log : [])
    .map(parseEntry)
    .filter((date): date is Date => date !== null && date.getTime() <= now.getTime())
    .sort((a, b) => a.getTime() - b.getTime());
  const days = new Map<number, Date>();
  entries.forEach((date) => days.set(localDayNumber(date), date));
  const unique = [...days.entries()];
  const last = unique[unique.length - 1];
  const intervals = unique.slice(1).map(([day], index) => day - unique[index][0]).slice(-7);
  const result: WateringForecast = {
    state: last ? 'learning' : 'empty', count: unique.length,
    lastWatering: last ? new Date(last[1]) : null,
    elapsedDays: last ? localDayNumber(now) - last[0] : null,
    intervalDays: null, intervals,
    minDays: intervals.length ? Math.min(...intervals) : null,
    maxDays: intervals.length ? Math.max(...intervals) : null,
    nextCheck: null, daysUntilCheck: null, progress: null,
  };
  if (unique.length < 4) return result;

  const weighted = intervals.map((value, index) => ({ value, weight: index + 1 }))
    .sort((a, b) => a.value - b.value);
  const half = weighted.reduce((sum, item) => sum + item.weight, 0) / 2;
  let cumulative = 0;
  let median = weighted[0].value;
  for (let index = 0; index < weighted.length; index += 1) {
    cumulative += weighted[index].weight;
    if (cumulative >= half) {
      // At an exact half, use the midpoint of the two bounding values.
      median = cumulative === half && weighted[index + 1]
        ? (weighted[index].value + weighted[index + 1].value) / 2 : weighted[index].value;
      break;
    }
  }
  const intervalDays = Math.max(1, Math.round(median));
  return applyInterval(result, intervalDays, now);
}

function applyInterval(result: WateringForecast, intervalDays: number, now: Date): WateringForecast {
  const nextCheck = new Date(result.lastWatering!);
  nextCheck.setHours(0, 0, 0, 0);
  nextCheck.setDate(nextCheck.getDate() + intervalDays);
  const daysUntilCheck = localDayNumber(nextCheck) - localDayNumber(now);
  return {
    ...result, intervalDays, nextCheck, daysUntilCheck,
    progress: Math.max(0, Math.min(100, result.elapsedDays! / intervalDays * 100)),
    state: daysUntilCheck < 0 ? 'overdue' : daysUntilCheck === 0 ? 'today' : daysUntilCheck === 1 ? 'soon' : 'waiting',
  };
}

/** One entry point for cards, filters and sorting; calendar logic stays shared. */
export function getWateringForecast(log: readonly unknown[] | null | undefined, now: Date, settings?: unknown, checks?: unknown, override?: unknown): WateringForecast {
  const stored = readWateringSettings(settings);
  const smart = calculateWateringForecast(log, now);
  if (stored.mode === 'off') return {
    ...smart, mode: 'off', state: 'off', intervalDays: null, nextCheck: null,
    daysUntilCheck: null, progress: null, intervals: [], minDays: null, maxDays: null,
  };
  if (stored.mode === 'fixed') {
    const base = { ...smart, mode: 'fixed' as const, intervals: [], minDays: null, maxDays: null };
    return applyCheckOverride(base.lastWatering ? applyInterval(base, stored.fixedIntervalDays!, now) : base, log, now, checks, override);
  }
  const observations = soilObservations(log, checks, now);
  const interval = smart.intervalDays === null ? null : adaptedInterval(smart.intervalDays, observations);
  const forecast = interval === null ? smart : applyInterval(smart, interval, now);
  return applyCheckOverride({ ...forecast, mode: 'smart', ...(observations.length ? { baseIntervalDays: smart.intervalDays, informativeCycles: observations.length } : {}) }, log, now, checks, override);
}

function applyCheckOverride(forecast: WateringForecast, log: unknown, now: Date, checks: unknown, override: unknown): WateringForecast {
  if (!validOverride(override) || override.wateringAt !== wateringCycle(log, now) || Date.parse(override.createdAt) > now.getTime()) return forecast;
  if (override.wateringAt !== null && Date.parse(override.createdAt) < (override.wateringAt.length === 10 ? parseCalendarDate(override.wateringAt).getTime() : Date.parse(override.wateringAt))) return forecast;
  if (override.reason === 'soilCheck' && !readSoilChecks(checks).some(check => check.checkedAt === override.createdAt && check.wateringAt === override.wateringAt)) return forecast;
  const nextCheck = parseCalendarDate(override.until);
  const daysUntilCheck = localDayNumber(nextCheck) - localDayNumber(now);
  const start = forecast.lastWatering ?? new Date(override.createdAt);
  const total = localDayNumber(nextCheck) - localDayNumber(start);
  return { ...forecast, nextCheck, daysUntilCheck, overrideReason: override.reason,
    progress: total <= 0 ? 100 : Math.max(0, Math.min(100, (localDayNumber(now) - localDayNumber(start)) / total * 100)),
    state: daysUntilCheck < 0 ? 'overdue' : daysUntilCheck === 0 ? 'today' : daysUntilCheck === 1 ? 'soon' : 'waiting' };
}

export function pluralizeDays(value: number): string {
  const lastTwo = Math.abs(value) % 100;
  const last = lastTwo % 10;
  if (lastTwo >= 11 && lastTwo <= 14) return 'дней';
  return last === 1 ? 'день' : last >= 2 && last <= 4 ? 'дня' : 'дней';
}

export function wateringForecastLabel(forecast: WateringForecast): string {
  const days = forecast.daysUntilCheck ?? 0;
  if (forecast.overrideReason) {
    if (days <= 0) return 'Пора повторно проверить грунт';
    if (forecast.overrideReason === 'postponed') return `Проверка отложена до ${forecast.nextCheck!.toLocaleDateString('ru-RU', { day: 'numeric', month: 'long' })}`;
    return days === 1 ? 'Повторная проверка завтра' : `Повторная проверка через ${days} ${pluralizeDays(days)}`;
  }
  switch (forecast.state) {
    case 'empty': case 'off': return '';
    case 'learning': return `Изучаем интервалы · ${forecast.count}/4`;
    case 'waiting': return `Проверка грунта через ${days} ${pluralizeDays(days)}`;
    case 'soon': return 'Проверка грунта завтра';
    case 'today': return 'Пора проверить грунт';
    case 'overdue': return `Проверка просрочена на ${-days} ${pluralizeDays(-days)}`;
  }
}

export function isActivePlant(plant: { deletedAt?: unknown; soldAt?: unknown; isWishlisted?: unknown }): boolean {
  return !plant.deletedAt && !plant.soldAt && !plant.isWishlisted;
}
