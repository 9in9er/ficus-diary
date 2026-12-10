export type SoilCondition = 'ready' | 'slightlyMoist' | 'wet';
export type SoilCheck = { checkedAt: string; wateringAt: string | null; condition: SoilCondition };
export type WateringCheckOverride = { until: string; wateringAt: string | null; reason: 'soilCheck' | 'postponed'; createdAt: string };
export const SOIL_CHECK_LIMIT = 32;
export const CHECK_DELAYS = [1, 2, 3, 5];

export function validCalendarDate(value: unknown): value is string {
  if (typeof value !== 'string' || !/^[1-9]\d{3}-\d{2}-\d{2}$/.test(value)) return false;
  const date = new Date(`${value}T00:00:00.000Z`);
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value;
}
export function validEventDate(value: unknown): value is string {
  return typeof value === 'string' && /^[1-9]\d{3}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/.test(value)
    && Number.isFinite(Date.parse(value)) && new Date(value).toISOString() === value;
}
export function validWateringDate(value: unknown): value is string {
  return validCalendarDate(value) || validEventDate(value);
}
export function calendarDate(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}
export function parseCalendarDate(value: string): Date {
  const [year, month, day] = value.split('-').map(Number);
  return new Date(year, month - 1, day);
}
export function checkDateAfter(now: Date, days: number): string {
  const date = new Date(now); date.setDate(date.getDate() + days); return calendarDate(date);
}
export function validSoilCheck(value: unknown): value is SoilCheck {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return false;
  const v = value as SoilCheck;
  return Object.keys(v).length === 3 && validEventDate(v.checkedAt)
    && (v.wateringAt === null || validWateringDate(v.wateringAt))
    && ['ready', 'slightlyMoist', 'wet'].includes(v.condition);
}
export function validOverride(value: unknown): value is WateringCheckOverride {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return false;
  const v = value as WateringCheckOverride;
  return Object.keys(v).length === 4 && validCalendarDate(v.until) && validEventDate(v.createdAt)
    && (v.wateringAt === null || validWateringDate(v.wateringAt)) && ['soilCheck', 'postponed'].includes(v.reason);
}
export function readSoilChecks(value: unknown): SoilCheck[] {
  return (Array.isArray(value) ? value : []).filter(validSoilCheck).slice(-SOIL_CHECK_LIMIT);
}
export function wateringCycle(log: unknown, now: Date): string | null {
  return (Array.isArray(log) ? log : []).filter(validWateringDate)
    .filter(value => (value.length === 10 ? parseCalendarDate(value).getTime() : Date.parse(value)) <= now.getTime())
    .sort((a, b) => a.localeCompare(b)).at(-1) ?? null;
}

function dayNumber(date: Date): number { return Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()) / 86400000; }
function wateringTime(value: string): number { return value.length === 10 ? parseCalendarDate(value).getTime() : Date.parse(value); }

/** One observation per completed cycle; conflicting or orphaned checks contribute no weight. */
export function soilObservations(log: unknown, checks: unknown, now: Date): { days: number; reliability: number }[] {
  const waterings = [...new Set((Array.isArray(log) ? log : []).filter(validWateringDate))]
    .filter(value => wateringTime(value) <= now.getTime()).sort((a, b) => wateringTime(a) - wateringTime(b));
  const history = readSoilChecks(checks);
  return waterings.slice(0, -1).flatMap((start, index) => {
    const end = waterings[index + 1];
    const startTime = wateringTime(start), endTime = wateringTime(end);
    if (dayNumber(new Date(startTime)) === dayNumber(new Date(endTime))) return [];
    const cycle = history.filter(check => check.wateringAt === start).sort((a, b) => a.checkedAt.localeCompare(b.checkedAt));
    if (!cycle.length || cycle.some(check => Date.parse(check.checkedAt) < startTime || Date.parse(check.checkedAt) > endTime)) return [];
    const readyIndex = cycle.findIndex(check => check.condition === 'ready');
    if (readyIndex >= 0 && cycle.slice(readyIndex + 1).some(check => check.condition !== 'ready')) return [];
    const upper = readyIndex >= 0 ? Date.parse(cycle[readyIndex].checkedAt) : endTime;
    const wet = cycle.filter(check => check.condition !== 'ready');
    const lower = wet.length ? Date.parse(wet[wet.length - 1].checkedAt) : null;
    const upperDays = dayNumber(new Date(upper)) - dayNumber(new Date(startTime));
    const lowerDays = lower === null ? null : dayNumber(new Date(lower)) - dayNumber(new Date(startTime));
    if (upperDays < 1 || (lower !== null && lower >= upper)) return [];
    return [{ days: lowerDays === null ? upperDays : (lowerDays + upperDays) / 2, reliability: readyIndex >= 0 ? 1 : 0.5 }];
  });
}

export function adaptedInterval(base: number, observations: { days: number; reliability: number }[]): number {
  if (observations.length < 2) return base;
  const weighted = observations.slice(-7).map((v, i) => ({ ...v, weight: (i + 1) * v.reliability })).sort((a, b) => a.days - b.days);
  const half = weighted.reduce((sum, v) => sum + v.weight, 0) / 2;
  let cumulative = 0, target = base;
  for (let i = 0; i < weighted.length; i++) {
    cumulative += weighted[i].weight;
    if (cumulative >= half) { target = cumulative === half && weighted[i + 1] ? (weighted[i].days + weighted[i + 1].days) / 2 : weighted[i].days; break; }
  }
  const limit = Math.max(1, Math.floor(base * 0.3));
  return Math.max(1, Math.min(base + limit, Math.max(base - limit, Math.round(target))));
}

type FeedbackPlant = { wateringLog?: unknown; soilCheckLog?: unknown; wateringCheckOverride?: unknown; wateringSettings?: unknown; deletedAt?: unknown; soldAt?: unknown; isWishlisted?: unknown; _photoDeleting?: unknown };
export function wateringPatch(plant: FeedbackPlant, at: Date): Record<string, unknown> {
  return { wateringLog: [...new Set([...(Array.isArray(plant.wateringLog) ? plant.wateringLog : []), at.toISOString()])].sort().slice(-8), wateringCheckOverride: null };
}
export type SoilAction = { kind: 'check' | 'postpone'; wateringAt: string | null; condition?: SoilCondition; days?: number; water?: boolean };
export function soilActionPatch(plant: FeedbackPlant, action: SoilAction, now: Date): Record<string, unknown> {
  const settings = plant.wateringSettings as { mode?: string } | undefined;
  if (plant.deletedAt || plant.soldAt || plant.isWishlisted || plant._photoDeleting || settings?.mode === 'off') throw new Error('Проверка недоступна для этого растения.');
  const cycle = wateringCycle(plant.wateringLog, now);
  if (cycle !== action.wateringAt) throw new Error('История полива изменилась. Откройте проверку заново.');
  const createdAt = now.toISOString();
  if (action.kind === 'postpone') {
    if (!CHECK_DELAYS.includes(action.days!)) throw new Error('Выберите срок повторной проверки.');
    return { wateringCheckOverride: { until: checkDateAfter(now, action.days!), wateringAt: cycle, reason: 'postponed', createdAt } };
  }
  if (action.kind !== 'check' || !['ready', 'slightlyMoist', 'wet'].includes(action.condition!)) throw new Error('Выберите состояние грунта.');
  if (action.water && action.condition !== 'ready') throw new Error('Полив доступен после подтверждения готовности грунта.');
  if (action.condition !== 'ready' && !CHECK_DELAYS.includes(action.days!)) throw new Error('Выберите срок повторной проверки.');
  const check: SoilCheck = { checkedAt: createdAt, wateringAt: cycle, condition: action.condition! };
  const patch: Record<string, unknown> = {
    soilCheckLog: [...readSoilChecks(plant.soilCheckLog), check].slice(-SOIL_CHECK_LIMIT),
    wateringCheckOverride: action.water ? null : { until: checkDateAfter(now, action.condition === 'ready' ? 0 : action.days!), wateringAt: cycle, reason: 'soilCheck', createdAt },
  };
  if (action.water) Object.assign(patch, wateringPatch(plant, now));
  return patch;
}

export function removeSoilCheckPatch(plant: FeedbackPlant, checkedAt: string): Record<string, unknown> {
  if (plant.deletedAt || plant.soldAt || plant.isWishlisted || plant._photoDeleting || (plant.wateringSettings as { mode?: string } | undefined)?.mode === 'off') throw new Error('Проверка недоступна для этого растения.');
  const override = plant.wateringCheckOverride;
  return { soilCheckLog: readSoilChecks(plant.soilCheckLog).filter(check => check.checkedAt !== checkedAt),
    ...(validOverride(override) && override.reason === 'soilCheck' && override.createdAt === checkedAt ? { wateringCheckOverride: null } : {}) };
}
