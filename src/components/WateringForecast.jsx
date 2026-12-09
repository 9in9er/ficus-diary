import { wateringForecastLabel, pluralizeDays } from '../utils/smartWatering.ts';

export default function WateringForecast({ forecast }) {
  if (!forecast || forecast.state === 'empty' || forecast.state === 'off') return null;
  const label = wateringForecastLabel(forecast);
  return <div className={`wateringForecast wateringForecast--${forecast.state}`}>
    <span>{label}</span>
    {forecast.progress !== null && <div className='wateringForecastTrack' role='progressbar'
      aria-label='До расчётной проверки грунта' aria-valuemin={0} aria-valuemax={100}
      aria-valuenow={Math.round(forecast.progress)} aria-valuetext={label}>
      <span style={{ width: `${forecast.progress}%` }} />
    </div>}
  </div>;
}

export function WateringForecastDetails({ forecast }) {
  if (!forecast || forecast.intervalDays === null) return null;
  return <div className='wateringForecastDetails'>
    <strong>{forecast.mode === 'fixed' ? 'Фиксированный интервал' : 'Умный полив'}</strong>
    <dl>
      <div><dt>{forecast.mode === 'fixed' ? 'Установленный интервал' : 'Расчётный интервал полива'}</dt><dd>{forecast.intervalDays} {pluralizeDays(forecast.intervalDays)}</dd></div>
      {forecast.mode !== 'fixed' && <div><dt>Наблюдаемые интервалы (мин. / макс.)</dt><dd>{forecast.minDays} / {forecast.maxDays} дн.</dd></div>}
      <div><dt>Следующая проверка (прогноз)</dt><dd>{forecast.nextCheck.toLocaleDateString('ru-RU')}</dd></div>
      {forecast.mode !== 'fixed' && <div><dt>Интервалов в расчёте</dt><dd>{forecast.intervals.length}</dd></div>}
    </dl>
    <p>{forecast.mode === 'fixed' ? 'Проверка рассчитана по установленному интервалу.' : 'Прогноз основан на истории поливов.'} Перед поливом проверяйте состояние грунта.</p>
  </div>;
}
