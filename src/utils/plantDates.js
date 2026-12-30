export const DAY_IN_MS = 1000 * 60 * 60 * 24;

export function calendarDayNumber(value, timezone) {
  if (timezone) {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return null;
    const day = /^\d{4}-\d{2}-\d{2}$/.test(value) ? value : new Intl.DateTimeFormat('sv-SE', {
      timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
    }).format(date);
    return Date.parse(day) / DAY_IN_MS;
  }
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return null;
  return Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()) / DAY_IN_MS;
}

export function getLocalDate(date = new Date()) {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

export function formatDate(isoString) {
  return new Date(isoString).toLocaleDateString('ru-RU');
}

export function getDaysSinceLastAction(log) {
  if (!Array.isArray(log) || !log.length) return null;
  const last = new Date(log[log.length - 1]);
  const now = new Date();
  // Считаем календарные дни, а не полные 24-часовые отрезки.
  last.setHours(0, 0, 0, 0);
  now.setHours(0, 0, 0, 0);
  return Math.round((now - last) / DAY_IN_MS);
}
