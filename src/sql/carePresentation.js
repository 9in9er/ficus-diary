import { useEffect } from 'react';
import { ApiError } from '../api/client';

export function displayForecast(plant) {
  if (!plant.forecast) return null;
  const { forecast, nextCheck } = plant;
  const parts = nextCheck?.split('-').map(Number);
  return {
    ...forecast,
    lastWatering: forecast.lastWatering ? new Date(forecast.lastWatering) : null,
    nextCheck: parts ? new Date(parts[0], parts[1] - 1, parts[2], 12) : null,
  };
}

export function operativeDelete(plant, type, at) {
  const entry = plant.careEntries?.find(entry => entry.type === type && entry.at === at);
  if (!entry) throw new ApiError(409, 'care_entry_unavailable');
  return { kind: 'delete', eventId: entry.id, eventRevision: entry.revision };
}

export function calendarFormatter(timezone) {
  return new Intl.DateTimeFormat('sv-SE', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' });
}

export function nextAccountDay(now, timezone) {
  const format = calendarFormatter(timezone);
  const day = format.format(now);
  let low = now, high = now + 30 * 60 * 60 * 1000;
  while (high - low > 1) {
    const midpoint = Math.floor((low + high) / 2);
    if (format.format(midpoint) === day) low = midpoint;
    else high = midpoint;
  }
  return high;
}

export function useAccountDay(timezone, refresh) {
  useEffect(() => {
    if (!timezone) return;
    let timer;
    const schedule = () => {
      const now = Date.now();
      timer = setTimeout(() => { refresh(); schedule(); }, nextAccountDay(now, timezone) - now);
    };
    schedule();
    return () => clearTimeout(timer);
  }, [timezone, refresh]);
}
