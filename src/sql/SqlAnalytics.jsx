import { useEffect, useId, useRef, useState } from 'react';
import { CARE_LABELS } from '../utils/careHistory';
import CareChart from '../components/CareChart';
import ModalDialog from '../components/ModalDialog';
import '../styles/CareStatistics.scss';

const states = {
  all: 'Все состояния', active: 'Активные', visible: 'Видимые', hidden: 'Скрытые',
  sold: 'Проданные', wishlist: 'Вишлист', trash: 'Корзина',
};
const periods = { 7: '7 дней', 30: '30 дней', 90: '90 дней', 365: 'Год', all: 'Всё время' };
const conditionLabels = { ready: 'Достаточно просох', slightlyMoist: 'Немного влажный', wet: 'Влажный' };
const dateLabel = day => day.slice(0, 10).split('-').reverse().join('.');
const formatInterval = value => value == null ? 'Недостаточно данных' : value.toLocaleString('ru-RU', { maximumFractionDigits: 1 }) + ' дн.';
const intervalLabels = { average: 'Средний интервал полива', median: 'Медианный интервал полива', min: 'Минимальный интервал полива', max: 'Максимальный интервал полива' };

export function analyticsError(error) {
  if (['statistics_budget_exceeded', 'statistics_response_budget'].includes(error?.code)) return 'Достигнут лимит расчёта. Выберите меньший период или повторите запрос.';
  if (error?.code === 'invalid_cursor') return 'Страница истории устарела. Обновите выборку.';
  if (error?.status === 422) return 'Проверьте фильтры и даты.';
  if (error?.status === 429) return 'Слишком много запросов. Повторите позже.';
  if (error?.status === 401 || error?.status === 403) return 'Действие недоступно. Проверьте сессию.';
  if (error?.status === 409) return 'Запись или растение изменились. Обновите историю перед повтором.';
  return 'Не удалось выполнить запрос. Повторите попытку.';
}

export function PeriodSelect({ value, options, onChange, label = 'Период', custom }) {
  return <label>{label} <select value={value} onChange={event => onChange(event.target.value)}>
    {options.map(period => <option key={period} value={period}>{periods[period]}</option>)}
    {custom && <option value='custom'>Диапазон дат</option>}
  </select></label>;
}
function StateSelect({ value, onChange }) {
  return <label>Состояние растений <select value={value} onChange={event => onChange(event.target.value)}>
    {Object.entries(states).map(([state, name]) => <option key={state} value={state}>{name}</option>)}
  </select></label>;
}
export function DateRange({ onApply, initial }) {
  const [from, setFrom] = useState(initial?.from ?? ''), [to, setTo] = useState(initial?.to ?? '');
  return <form className='careAnalyticsFilters' onSubmit={event => { event.preventDefault(); if (from < to) onApply({ from, to }); }}>
    <label>С <input type='date' required value={from} onChange={event => setFrom(event.target.value)} /></label>
    <label>До (не включая) <input type='date' required value={to} min={from || undefined} onChange={event => setTo(event.target.value)} /></label>
    <button className='btn' disabled={!from || !to || from >= to}>Применить</button>
  </form>;
}
function useAnalyticsRead(analytics, mode, filter) {
  const key = JSON.stringify(filter);
  const [reading, setReading] = useState(null);
  const control = useRef(null);
  useEffect(() => {
    if (key === 'null') return undefined;
    const { plantId, ...options } = JSON.parse(key);
    const publish = state => setReading({ key, mode, ...state });
    const read = mode === 'history' ? analytics.history({ ...options, plantId }, publish)
      : mode === 'plant' ? analytics.plant(plantId, options, publish)
        : analytics.collection(options, publish);
    control.current = read;
    return () => { control.current = null; read.close(); };
  }, [analytics, key, mode]);
  return {
    ...(reading?.key === key && reading.mode === mode ? reading : { loading: key !== 'null' }),
    retry: () => control.current?.retry(),
    more: () => control.current?.more(),
  };
}

function Coverage({ data }) {
  return <>
    {data.historyIncomplete > 0 && <p className='careHistoryNotice'>История ухода неполная. Часть событий недоступна, поэтому итоговые значения могут быть ниже фактических.</p>}
    {data.limitedHistory && <p className='careHistoryNotice'>
      Поливы и удобрения хранятся бессрочно. Проверки грунта хранятся {data.limitedHistory.soilCheck.days} дней,
      переносы — {data.limitedHistory.checkPostponed.days} дней.
      {data.limitedHistory.operativeExceptions && ' Последние необходимые проверки и действующий перенос могут храниться дольше.'}
    </p>}
  </>;
}
function ReadError({ error, retry, children }) {
  return <p role='alert'>{children || analyticsError(error)}{' '}<button className='btn' type='button' onClick={retry}>Повторить</button></p>;
}
function Activity({ data }) {
  const grouping = { day: 'по дням', month: 'по месяцам', year: 'по годам' }[data.activityGrouping];
  const series = ['watering', 'fertilizing'];
  return <section><h3>Активность {grouping}</h3>
    {!data.activity.length && <p>{data.historyIncomplete ? 'За период нет доступных событий.' : 'За период событий нет.'}</p>}
    {data.activity.length > 0 && series.map(type => <CareChart key={type} title={CARE_LABELS[type]} bars unit='Количество событий'
      points={data.activity.map(row => ({ label: data.activityGrouping === 'day' ? dateLabel(row.bucket) : row.bucket, value: row[type] }))} />)}
  </section>;
}
export function SqlStatistics({ analytics, plant }) {
  const [period, setPeriod] = useState(plant ? '90' : '30');
  const [state, setState] = useState('visible');
  const read = useAnalyticsRead(analytics, plant ? 'plant' : 'collection', plant ? { plantId: plant.id, period } : { period, state });
  const data = read.data;
  const forecast = data?.forecast;
  return <div className='careAnalytics'>
    <div className='careAnalyticsFilters'>
      <PeriodSelect value={period} onChange={setPeriod} options={plant ? ['30', '90', '365', 'all'] : ['7', '30', '90', '365']} />
      {!plant && <StateSelect value={state} onChange={setState} />}
    </div>
    {read.loading && <p role='status'>Загрузка статистики…</p>}
    {read.error && <ReadError error={read.error} retry={read.retry} />}
    {data && <>
      <Coverage data={data} />
      <dl className='careMetricGrid'>
        {Object.keys(data.counts).map(type => <div key={type}><dt>{CARE_LABELS[type]}</dt><dd>{data.historyIncomplete && !data.counts[type] ? 'Нет доступных данных' : data.counts[type]}</dd></div>)}
        {!plant && <div><dt>Растений с уходом</dt><dd>{data.historyIncomplete && !data.uniquePlants ? 'Нет доступных данных' : data.uniquePlants}</dd></div>}
      </dl>
      <Activity data={data} />
      {plant && <>
        <dl className='careMetricGrid'>
          {Object.entries(intervalLabels).map(([key, label]) => <div key={key}><dt>{label}</dt><dd>{formatInterval(data[key])}</dd></div>)}
          {forecast?.intervalDays != null && <div><dt>Расчётный интервал ухода</dt><dd>{formatInterval(forecast.baseIntervalDays ?? forecast.intervalDays)}</dd></div>}
          {forecast?.informativeCycles > 0 && <div><dt>Адаптированный интервал</dt><dd>{formatInterval(forecast.intervalDays)}</dd></div>}
        </dl>
        {data.intervalsComplete ? <CareChart title='Динамика интервалов полива' points={data.intervalChart.map(point => ({ ...point, label: dateLabel(point.label) }))} />
          : <p className='careHistoryNotice'>Детальные интервалы за этот период сгруппированы по месяцам.</p>}
        <CareChart title='Средние интервалы полива по месяцам' bars points={data.intervalsComplete
          ? data.months.map(row => ({ label: row.month, value: row.average })) : data.intervalChart} />
        <section><h3>Результаты проверок грунта</h3>{Object.entries(conditionLabels).map(([value, label]) =>
          <div className='careCondition' key={value}><span>{label}</span><meter min='0' max={Math.max(data.counts.soilCheck ?? 0, 1)} value={data.conditions[value]} /> <strong>{data.historyIncomplete && !data.conditions[value] ? 'Нет доступных данных' : data.conditions[value]}</strong></div>)}</section>
      </>}
    </>}
  </div>;
}

export function SqlHistory({ analytics, store, care, plant, timezone }) {
  const [target, setTarget] = useState(null);
  const [type, setType] = useState('all'), [state, setState] = useState('all');
  const [period, setPeriod] = useState('all'), [range, setRange] = useState(null);
  const [deleteState, setDeleteState] = useState(null);
  const deleting = useRef(false);
  const plantId = plant?.id ?? target?.id;
  const read = useAnalyticsRead(analytics, 'history', period === 'custom' && !range ? null : {
    ...(period === 'custom' ? range : period === 'all' ? {} : { period }), plantId, type, state,
  });
  const groups = new Map();
  for (const event of read.data?.items ?? []) {
    if (!groups.has(event.day)) groups.set(event.day, []);
    groups.get(event.day).push(event);
  }
  async function remove(event) {
    if (deleting.current) return;
    deleting.current = true;
    setDeleteState({ event, busy: true });
    try {
      await store.care(event.plantId, { kind: 'delete', eventId: event.id, eventRevision: event.revision }, event.plantRevision);
      setDeleteState(null);
      if (care.active) void care.load();
    } catch (error) { setDeleteState({ event, error }); }
    finally { deleting.current = false; }
  }
  const time = at => at.length === 10 ? 'Дата без времени' : new Intl.DateTimeFormat('ru-RU', { timeZone: timezone || 'UTC', hour: '2-digit', minute: '2-digit' }).format(new Date(at));
  return <section className='careAnalytics' aria-label='Полная история ухода'>
    <div className='careAnalyticsFilters'>
      <label>Тип события <select value={type} onChange={event => setType(event.target.value)}>
        <option value='all'>Все события</option>{Object.entries(CARE_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
      </select></label>
      <PeriodSelect value={period} onChange={value => { setPeriod(value); if (value !== 'custom') setRange(null); }} options={['7', '30', '90', '365', 'all']} custom />
      {!plant && <StateSelect value={state} onChange={setState} />}
    </div>
    {period === 'custom' && <DateRange onApply={setRange} />}
    {target && <p>Растение: {target.name}{' '}<button className='btn' onClick={() => setTarget(null)}>Все растения</button></p>}
    {read.loading && <p role='status'>Загрузка истории…</p>}
    {read.error && <ReadError error={read.error} retry={read.retry} />}
    {deleteState?.busy && <p role='status'>Удаляем запись…</p>}
    {deleteState?.error && <ReadError error={deleteState.error} retry={() => {
      if (store.hasPending('plant:' + deleteState.event.plantId) && deleteState.error.status !== 409) void remove(deleteState.event);
      else { setDeleteState(null); read.retry(); }
    }} />}
    {read.data && <>
      <Coverage data={read.data} />
      {!read.data.items.length && <p>{read.data.historyIncomplete ? 'За период нет доступных событий.' : 'За выбранный период событий нет.'}</p>}
      {[...groups].map(([day, events]) => <div className='careHistoryDay' key={day}>
        <h4><time dateTime={day}>{dateLabel(day)}</time></h4>
        <ul>{events.map(event => <li key={JSON.stringify([event.plantId, event.id])}>
          <time dateTime={event.at}>{time(event.at)}</time>{' · '}{CARE_LABELS[event.type]}
          {event.payload?.condition && ' · ' + conditionLabels[event.payload.condition]}
          {event.payload?.until && ' · до ' + dateLabel(event.payload.until)}
          {!plant && !target && <> · <button className='btn' type='button' onClick={() => setTarget({ id: event.plantId, name: event.plantName })}>{event.plantName}</button></>}
          {event.canDelete && <button className='btn' type='button' disabled={!!deleteState}
            aria-label={'Удалить запись: ' + CARE_LABELS[event.type] + ', ' + dateLabel(day)} onClick={() => void remove(event)}>Удалить</button>}
        </li>)}</ul>
      </div>)}
      {read.moreError && <ReadError error={read.moreError} retry={read.moreError.code === 'invalid_cursor' ? read.retry : read.more} />}
      {read.data.cursor && !read.moreError && <button className='btn' disabled={read.moreLoading} onClick={read.more}>{read.moreLoading ? 'Загрузка…' : 'Показать ещё'}</button>}
    </>}
  </section>;
}
export function SqlPlantAnalyticsDialog({ plant, analytics, store, care, timezone, onClose, initialTab = 'statistics' }) {
  const [tab, setTab] = useState(initialTab);
  const titleId = useId();
  return <ModalDialog labelledBy={titleId} className='careStatisticsDialog' onClose={onClose}>
    <div className='careAnalyticsHeading'><h2 id={titleId}>Уход за растением: {plant.name}</h2><button className='btn' onClick={onClose}>Закрыть</button></div>
    <div className='careTabs' role='group' aria-label='Раздел ухода за растением'>
      <button className='btn' aria-pressed={tab === 'statistics'} onClick={() => setTab('statistics')}>Статистика</button>
      <button className='btn' aria-pressed={tab === 'history'} onClick={() => setTab('history')}>История</button>
    </div>
    {tab === 'statistics' ? <SqlStatistics analytics={analytics} plant={plant} />
      : <SqlHistory analytics={analytics} store={store} care={care} plant={plant} timezone={timezone} />}
  </ModalDialog>;
}
