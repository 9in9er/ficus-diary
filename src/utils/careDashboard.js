import { getWateringForecast, isActivePlant } from './smartWatering.ts';
import { calendarDate, wateringCycle, wateringPatch, soilActionPatch, checkDateAfter, validWateringDate, parseCalendarDate, CHECK_DELAYS } from './soilChecks.ts';

export const isCarePlant = plant => isActivePlant(plant) && !plant.hidden && !plant._photoDeleting;

export function buildCareModel(plants, now) {
  const forecasts = new Map(plants.filter(isActivePlant).map(plant => [plant.id,
    getWateringForecast(plant.wateringLog, now, plant.wateringSettings, plant.soilCheckLog, plant.wateringCheckOverride)]));
  const groups = { overdue: [], today: [], upcoming: [], unplanned: [] };
  const today = calendarDate(now);
  const wateredToday = plants.filter(isActivePlant).filter(plant => !plant._photoDeleting).filter(plant =>
    (Array.isArray(plant.wateringLog) ? plant.wateringLog : []).some(value => validWateringDate(value)
      && (value.length === 10 ? value === today : Date.parse(value) <= now.getTime() && calendarDate(new Date(value)) === today))).length;
  plants.filter(isCarePlant).forEach(plant => {
    const forecast = forecasts.get(plant.id);
    const days = forecast.daysUntilCheck;
    const group = days === null ? 'unplanned' : days < 0 ? 'overdue' : days === 0 ? 'today' : 'upcoming';
    groups[group].push({ plant, forecast });
  });
  Object.values(groups).forEach(rows => rows.sort((a, b) => (a.forecast.daysUntilCheck ?? Infinity) - (b.forecast.daysUntilCheck ?? Infinity)
    || (a.plant.name || '').localeCompare(b.plant.name || '', 'ru')));
  return { forecasts, groups, counts: { overdue: groups.overdue.length, today: groups.today.length,
    upcoming: groups.upcoming.filter(row => row.forecast.daysUntilCheck <= 7).length, wateredToday,
    attention: groups.overdue.length + groups.today.length, total: Object.values(groups).reduce((sum, rows) => sum + rows.length, 0) } };
}

export function visibleCareGroups(model, mode, search = '') {
  const keys = mode === 'all' ? ['overdue', 'today', 'upcoming', 'unplanned'] : mode === 'upcoming' ? ['upcoming'] : ['overdue', 'today'];
  const query = search.trim().toLocaleLowerCase('ru');
  return keys.map(key => ({ key, rows: model.groups[key].filter(({ plant }) => (plant.name || '').toLocaleLowerCase('ru').includes(query)) }));
}

/** Called inside transactions against fresh snapshots, also used to preview a confirmation. */
export function planBulkCare(plant, request) {
  const at = new Date(request.at);
  if (!Number.isFinite(at.getTime()) || !['water', 'postpone'].includes(request.kind)) throw new Error('Некорректная операция ухода.');
  if (request.kind === 'postpone' && !CHECK_DELAYS.includes(request.days)) throw new Error('Выберите срок переноса.');
  if (request.kind === 'water' && Array.isArray(plant.wateringLog) && plant.wateringLog.includes(request.at)) return { status: 'succeeded' };
  if (!isCarePlant(plant)) return { status: 'unavailable' };
  if ((Array.isArray(plant.wateringLog) ? plant.wateringLog : []).some(value => validWateringDate(value) && (value.length === 10 ? parseCalendarDate(value).getTime() : Date.parse(value)) > at.getTime())
    || Date.parse(plant.wateringCheckOverride?.createdAt) > at.getTime()) return { status: 'changed' };
  const cycle = wateringCycle(plant.wateringLog, at);
  if (request.kind === 'postpone' && plant.wateringCheckOverride?.reason === 'postponed'
    && plant.wateringCheckOverride.createdAt === request.at && plant.wateringCheckOverride.wateringAt === cycle) return { status: 'succeeded' };
  if (Object.hasOwn(request.cycles || {}, plant.id) && request.cycles[plant.id] !== cycle) return { status: 'changed' };
  if (request.kind === 'water') return { status: 'write', patch: wateringPatch(plant, at) };
  const forecast = getWateringForecast(plant.wateringLog, at, plant.wateringSettings, plant.soilCheckLog, plant.wateringCheckOverride);
  if (forecast.mode === 'off' || !forecast.nextCheck) return { status: 'unsupported' };
  const until = checkDateAfter(at, request.days);
  if (forecast.nextCheck.getTime() > parseCalendarDate(until).getTime()) return { status: 'later' };
  return { status: 'write', patch: soilActionPatch(plant, { kind: 'postpone', wateringAt: cycle, days: request.days }, at) };
}
