import { wateringForecastLabel, pluralizeDays } from '../utils/smartWatering.ts';
import checkIcon from '../i/icons/check.svg';
import postponeIcon from '../i/icons/clock.svg';

function cardDeadline(forecast) {
  if (forecast.state === 'empty') return 'Ещё не поливали';
  if (forecast.state === 'learning') return `Изучаем интервалы · ${forecast.count}/4`;
  const days = forecast.daysUntilCheck;
  if (days < 0) return `Просрочена на ${-days} д.`;
  if (days === 0) return 'Сегодня';
  if (days === 1) return 'Завтра';
  return `Через ${days} ${pluralizeDays(days)}`;
}

export default function WateringForecast({ forecast, onCheck, onPostpone, isPending, variant }) {
  if (!forecast || forecast.state === 'off') return null;
  const label = wateringForecastLabel(forecast);
  const card = variant === 'card';
  const title = forecast.overrideReason ? 'Повторная проверка' : 'Проверка грунта';
  const deadline = card ? cardDeadline(forecast) : label;
  return <div className={`wateringForecast wateringForecast--${forecast.state}${card ? ' wateringForecast--card' : ''}`}>
    {card ? <>
      <span className='wateringForecastTitle'>{title}</span>
      <strong className='wateringForecastDeadline' title={label || undefined}>{deadline}</strong>
    </> : <span>{label}</span>}
    {onCheck && <div className='soilCheckActions'>
      <button type='button' aria-label='Проверить грунт' title='Проверить грунт' disabled={isPending} onClick={onCheck}><img src={checkIcon} alt='' /></button>
      <button type='button' aria-label='Отложить проверку' title='Отложить проверку' disabled={isPending} onClick={onPostpone}><img src={postponeIcon} alt='' /></button>
    </div>}
    {forecast.progress !== null && <div className='wateringForecastTrack' role='progressbar'
      aria-label='До расчётной проверки грунта' aria-valuemin={0} aria-valuemax={100}
      aria-valuenow={Math.round(forecast.progress)} aria-valuetext={card ? `${title}: ${deadline}` : label}>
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
      {forecast.baseIntervalDays !== undefined && forecast.baseIntervalDays !== forecast.intervalDays && <>
        <div><dt>Базовый интервал</dt><dd>{forecast.baseIntervalDays} дн.</dd></div>
        <div><dt>Информативных циклов</dt><dd>{forecast.informativeCycles}</dd></div>
      </>}
      {forecast.mode !== 'fixed' && <div><dt>Наблюдаемые интервалы (мин. / макс.)</dt><dd>{forecast.minDays} / {forecast.maxDays} дн.</dd></div>}
      <div><dt>Актуальная проверка</dt><dd>{forecast.nextCheck?.toLocaleDateString('ru-RU')}</dd></div>
      {forecast.mode !== 'fixed' && <div><dt>Интервалов в расчёте</dt><dd>{forecast.intervals.length}</dd></div>}
    </dl>
    {forecast.baseIntervalDays !== undefined && forecast.baseIntervalDays !== forecast.intervalDays && <p>Интервал скорректирован с учётом предыдущих проверок грунта.</p>}
    <p>{forecast.mode === 'fixed' ? 'Проверка рассчитана по установленному интервалу.' : 'Прогноз основан на истории поливов.'} Перед поливом проверяйте состояние грунта.</p>
  </div>;
}
