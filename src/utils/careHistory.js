import { validWateringDate, validSoilCheck, validOverride, calendarDate, parseCalendarDate } from './soilChecks.ts';

export const CARE_TYPES = ['watering', 'fertilizing', 'soilCheck', 'checkPostponed'];
export const CARE_LABELS = { watering: 'Поливы', fertilizing: 'Удобрения', soilCheck: 'Проверки грунта', checkPostponed: 'Переносы' };
export const eventId = (type, at) => `${type}_${at.replace(/[^0-9]/g, '')}`;
export const eventTime = at => at.length === 10 ? parseCalendarDate(at).getTime() : Date.parse(at);
export const eventDay = at => calendarDate(new Date(eventTime(at)));
export function legacyEvents(plant, plantId) {
  const events = [];
  const add = (type, at, fields = {}) => events.push({ id: eventId(type, at), type, at, plantId, userId: plant.userId, deleted: false, ...fields });
  for (const [field, type] of [['wateringLog', 'watering'], ['fertilizingLog', 'fertilizing']]) {
    for (const at of Array.isArray(plant[field]) ? plant[field] : []) if (validWateringDate(at)) add(type, at);
  }
  for (const check of Array.isArray(plant.soilCheckLog) ? plant.soilCheckLog : []) {
    if (validSoilCheck(check)) add('soilCheck', check.checkedAt, { condition: check.condition, wateringAt: check.wateringAt });
  }
  return [...new Map(events.map(event => [event.id, event])).values()];
}
export function patchEvents(plant, patch, plantId) {
  const before = new Set(legacyEvents(plant, plantId).map(event => event.id));
  const events = legacyEvents({ ...plant, ...patch }, plantId).filter(event => !before.has(event.id));
  const override = patch.wateringCheckOverride;
  if (validOverride(override) && override.reason === 'postponed' && JSON.stringify(override) !== JSON.stringify(plant.wateringCheckOverride)) {
    events.push({ id: eventId('checkPostponed', override.createdAt), type: 'checkPostponed', at: override.createdAt,
      plantId, userId: plant.userId, deleted: false, until: override.until, wateringAt: override.wateringAt });
  }
  return events;
}
export function periodBounds(days, now = new Date()) {
  const end = new Date(now); end.setHours(0, 0, 0, 0); end.setDate(end.getDate() + 1);
  const start = new Date(end); start.setDate(start.getDate() - days);
  return { from: days ? calendarDate(start) : '1000-01-01', to: calendarDate(end) };
}
// Original date-only entries and UTC timestamps share an index. Widen the index
// range to cover both representations, then use local days for exact membership.
export function historyQueryBounds({ from, to }) {
  const start = parseCalendarDate(from).toISOString(), end = parseCalendarDate(to).toISOString();
  return { from: start < from ? start : from, to: end > to ? end : to };
}
const dayNumber = at => { const d = new Date(eventTime(at)); return Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()) / 86400000; };
export function careStatistics(events, { from = '1000-01-01', to = '9999-12-31', activeIds } = {}) {
  const valid = events.filter(e => !e.deleted && CARE_TYPES.includes(e.type) && validWateringDate(e.at) && (!activeIds || activeIds.has(e.plantId)));
  const selected = valid.filter(e => eventDay(e.at) >= from && eventDay(e.at) < to);
  const counts = Object.fromEntries(CARE_TYPES.map(type => [type, 0]));
  const days = {}, conditions = { ready: 0, slightlyMoist: 0, wet: 0 };
  for (const e of selected) {
    counts[e.type]++;
    const day = eventDay(e.at);
    days[day] ||= Object.fromEntries(CARE_TYPES.map(type => [type, 0])); days[day][e.type]++;
    if (e.type === 'soilCheck' && Object.hasOwn(conditions, e.condition)) conditions[e.condition]++;
  }
  const byPlant = new Map(), intervals = [], months = {};
  for (const e of valid.filter(e => e.type === 'watering').sort((a, b) => eventTime(a.at) - eventTime(b.at))) {
    const previous = byPlant.get(e.plantId); byPlant.set(e.plantId, e);
    if (!previous || eventDay(e.at) < from || eventDay(e.at) >= to) continue;
    const days = dayNumber(e.at) - dayNumber(previous.at);
    // Same-day waterings are real events, but not informative completed intervals.
    if (days <= 0) continue;
    intervals.push({ at: e.at, days });
    const month = eventDay(e.at).slice(0, 7); (months[month] ||= []).push(days);
  }
  const values = intervals.map(v => v.days).sort((a, b) => a - b), n = values.length;
  return { counts, days, conditions, intervals, months: Object.entries(months).map(([month, list]) => ({ month, average: list.reduce((a, b) => a + b, 0) / list.length })),
    uniquePlants: new Set(selected.map(e => e.plantId)).size,
    average: n ? values.reduce((a, b) => a + b, 0) / n : null,
    median: n ? (values[Math.floor((n - 1) / 2)] + values[Math.floor(n / 2)]) / 2 : null,
    min: n ? values[0] : null, max: n ? values[n - 1] : null };
}
