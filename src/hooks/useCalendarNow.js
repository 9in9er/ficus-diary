import { useEffect, useState } from 'react';

// Refresh after midnight, foregrounding, or a timezone/clock change while open.
export default function useCalendarNow() {
  const [, setNow] = useState(() => new Date());
  useEffect(() => {
    let timer;
    const refresh = () => {
      clearTimeout(timer);
      const current = new Date();
      setNow(current);
      const midnight = new Date(current);
      midnight.setHours(24, 0, 0, 0);
      timer = setTimeout(refresh, Math.min(60000, midnight - current + 10));
    };
    refresh();
    window.addEventListener('focus', refresh);
    document.addEventListener('visibilitychange', refresh);
    return () => {
      clearTimeout(timer);
      window.removeEventListener('focus', refresh);
      document.removeEventListener('visibilitychange', refresh);
    };
  }, []);
  // Snapshot updates can arrive between timer ticks; read the clock on every render
  // so a just-saved event is not treated as a future event for up to a minute.
  return new Date();
}
