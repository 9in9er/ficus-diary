import { useCallback, useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { formatDate, getDaysSinceLastAction } from '../utils/plantDates';
import WateringForecast, { WateringForecastDetails } from './WateringForecast';
import { pluralizeDays as forecastDays } from '../utils/smartWatering.ts';
import closeIcon from '../i/icons/close.svg';
import deleteIcon from '../i/icons/trash.svg';
import { readSoilChecks } from '../utils/soilChecks.ts';
import { soilConditionLabel } from './SoilCheckDialog';

const HISTORY_OPEN_EVENT = 'plant-care-history-open';
const DAY_IN_MS = 24 * 60 * 60 * 1000;
const POPOVER_GAP = 8;
const VIEWPORT_MARGIN = 8;

function calendarDayNumber(value, timezone) {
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

export function getCareHistoryStats(log, timezone) {
  const entries = (Array.isArray(log) ? log : [])
    .map((value) => ({ value, day: calendarDayNumber(value, timezone) }))
    .filter(({ day }) => day !== null)
    .sort((a, b) => b.day - a.day);

  const rows = entries.map((entry, index) => ({
    ...entry,
    interval: index === entries.length - 1 ? null : entry.day - entries[index + 1].day,
  }));
  const intervals = rows.map(({ interval }) => interval).filter((interval) => interval !== null);

  return {
    rows,
    average: intervals.length
      ? intervals.reduce((sum, interval) => sum + interval, 0) / intervals.length
      : null,
  };
}

function formatAverage(value) {
  return Number(value.toFixed(1)).toLocaleString('ru-RU', { maximumFractionDigits: 1 });
}

function pluralizeDays(value) {
  if (!Number.isInteger(value)) return 'дня';
  const lastTwo = Math.abs(value) % 100;
  const last = lastTwo % 10;
  if (lastTwo >= 11 && lastTwo <= 14) return 'дней';
  if (last === 1) return 'день';
  if (last >= 2 && last <= 4) return 'дня';
  return 'дней';
}

export default function PlantCareHistory({
  plantId, log, title, historyTitle, emptyMessage, icon, iconAlt,
  actionClassName, actionLabel, listClassName, isTrash, isPending, onAction, onDelete, forecast,
  soilCheckLog, onDeleteSoilCheck, onCheck, onPostpone, forecastVariant, timezone, onArchive,
}) {
  const popupId = useId();
  const anchorRef = useRef(null);
  const popupRef = useRef(null);
  const [isOpen, setIsOpen] = useState(false);
  const [position, setPosition] = useState({ top: 0, left: 0, width: 300, visibility: 'hidden' });
  const { rows, average } = getCareHistoryStats(log, timezone);
  const daysSinceLast = forecast ? forecast.elapsedDays : timezone && rows.length
    ? calendarDayNumber(new Date().toISOString(), timezone) - rows[0].day : getDaysSinceLastAction(log);
  const elapsed = daysSinceLast === null ? '' : daysSinceLast === 0 ? 'сегодня' : forecast ? `${daysSinceLast} ${forecastDays(daysSinceLast)} назад` : `${daysSinceLast} дн. назад`;
  const careDate = value => timezone
    ? new Intl.DateTimeFormat('ru-RU', { timeZone: value.length === 10 ? 'UTC' : timezone }).format(new Date(value))
    : formatDate(value);
  const checks = readSoilChecks(soilCheckLog).slice().reverse();
  const careType = actionClassName === 'btnWatering' ? 'watering' : 'fertilizing';

  const close = useCallback(() => setIsOpen(false), []);

  const updatePosition = useCallback(() => {
    if (!anchorRef.current || !popupRef.current) return;
    const anchorRect = anchorRef.current.getBoundingClientRect();
    const popupRect = popupRef.current.getBoundingClientRect();
    const width = Math.min(300, window.innerWidth - VIEWPORT_MARGIN * 2);
    const left = Math.min(
      Math.max(VIEWPORT_MARGIN, anchorRect.left),
      window.innerWidth - width - VIEWPORT_MARGIN
    );
    const below = anchorRect.bottom + POPOVER_GAP;
    const above = anchorRect.top - popupRect.height - POPOVER_GAP;
    const top = below + popupRect.height <= window.innerHeight - VIEWPORT_MARGIN
      ? below
      : Math.max(VIEWPORT_MARGIN, above);

    setPosition({ top, left, width, visibility: 'visible' });
  }, []);

  useLayoutEffect(() => {
    if (isOpen) updatePosition();
  }, [isOpen, rows.length, checks.length, forecast?.intervalDays, updatePosition]);

  useEffect(() => {
    if (!isOpen) return undefined;

    const handlePointerDown = (event) => {
      if (!popupRef.current?.contains(event.target) && !anchorRef.current?.contains(event.target)) close();
    };
    const handleKeyDown = (event) => {
      if (event.key === 'Escape') close();
    };
    const handleOtherPopup = (event) => {
      if (event.detail !== popupId) close();
    };

    document.addEventListener('pointerdown', handlePointerDown);
    document.addEventListener('keydown', handleKeyDown);
    document.addEventListener(HISTORY_OPEN_EVENT, handleOtherPopup);
    window.addEventListener('resize', updatePosition);
    window.addEventListener('scroll', updatePosition, true);
    return () => {
      document.removeEventListener('pointerdown', handlePointerDown);
      document.removeEventListener('keydown', handleKeyDown);
      document.removeEventListener(HISTORY_OPEN_EVENT, handleOtherPopup);
      window.removeEventListener('resize', updatePosition);
      window.removeEventListener('scroll', updatePosition, true);
    };
  }, [close, isOpen, popupId, updatePosition]);

  const toggleHistory = () => {
    if (isOpen) {
      close();
      return;
    }
    document.dispatchEvent(new CustomEvent(HISTORY_OPEN_EVENT, { detail: popupId }));
    setPosition((current) => ({ ...current, visibility: 'hidden' }));
    setIsOpen(true);
  };

  const popup = isOpen && createPortal(
    <div
      ref={popupRef}
      className={`plantCarePopover plantCarePopover--${careType}`}
      style={position}
      role='dialog'
      aria-label={historyTitle}
    >
      <div className='plantCarePopoverHeader'>
        <strong>{historyTitle}</strong>
        <button className='plantCarePopoverClose' type='button' aria-label='Закрыть историю' onClick={close}>
          <img src={closeIcon} alt='' />
        </button>
      </div>
      <WateringForecastDetails forecast={forecast} />
      {checks.length > 0 && <details className='soilCheckHistory'>
        <summary>Проверки грунта ({checks.length})</summary>
        <ul>{checks.map(check => <li key={check.checkedAt}>
          <span><time dateTime={check.checkedAt}>{careDate(check.checkedAt)}</time> · {soilConditionLabel[check.condition]}</span>
          {!isTrash && onDeleteSoilCheck && <button className='plantCareDelete' type='button' disabled={isPending}
            aria-label={`Удалить проверку грунта: ${careDate(check.checkedAt)}`} onClick={() => onDeleteSoilCheck(check.checkedAt)}><img src={deleteIcon} alt='' /></button>}
        </li>)}</ul>
      </details>}
      <ul className={`plantCarePopoverList ${listClassName}`}>
        {rows.map(({ value, interval }, index) => (
          <li key={`${value}-${index}`}>
            <span className='plantCareDot' aria-hidden='true' />
            <time dateTime={value}>{careDate(value)}</time>
            <span className='plantCareInterval'>{interval === null ? '—' : `+${interval} дн.`}</span>
            {!isTrash && onDelete && (
              <button
                className='plantCareDelete'
                type='button'
                disabled={isPending}
                aria-label={`Удалить запись: ${historyTitle.toLowerCase()}, ${careDate(value)}`}
                onClick={() => onDelete(plantId, log, value)}
              >
                <img src={deleteIcon} alt='' />
              </button>
            )}
          </li>
        ))}
      </ul>
      {average !== null && (
        <div className='plantCareAverage'>
          <span>Средний интервал между {careType === 'watering' ? 'поливами' : 'удобрениями'}</span>
          <strong>{formatAverage(average)} {pluralizeDays(Number(average.toFixed(1)))}</strong>
          <small>По последним {rows.length} записям</small>
        </div>
      )}
      {onArchive && <button className='btn btnToggle' type='button' onClick={() => { close(); onArchive(); }}>Полная история ухода</button>}
    </div>,
    document.body
  );

  const forecastView = <WateringForecast forecast={forecast} onCheck={onCheck} onPostpone={onPostpone}
    isPending={isPending} variant={forecastVariant} />;

  return (
    <>
      {forecastVariant === 'card' && forecastView}
      <div className={`plantCareRow${forecast ? ' plantCareRow--forecast' : ''}`}>
        {!isTrash && (
          <button className={`btn plantCareAction ${actionClassName}`} type='button' disabled={isPending} aria-label={iconAlt} title={iconAlt} onClick={onAction}>
            <img src={icon} alt='' />
            {actionLabel && <span>{actionLabel}</span>}
          </button>
        )}
        <div className='plantCareContent'>
          {(checks.length > 0 || (forecast ? forecast.count > 0 : log.length > 0)) ? (
            <button
              ref={anchorRef}
              className='plantCareSummary plantCareSummary--interactive'
              type='button'
              aria-haspopup='dialog'
              aria-expanded={isOpen}
              disabled={isPending}
              onClick={toggleHistory}
            >
              <span className='plantCareTitle'>{title}</span>
              <span className='plantCareElapsed'>{elapsed}</span>
            </button>
          ) : (
            <div className='plantCareSummary plantCareSummary--empty'>
              <span className='plantCareTitle'>{title}</span>
              <span className='plantCareElapsed'>{emptyMessage}</span>
            </div>
          )}
        </div>
        {forecastVariant !== 'card' && forecastView}
        {popup}
      </div>
    </>
  );
}
