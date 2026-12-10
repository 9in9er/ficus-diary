import { useEffect, useMemo, useRef, useState } from 'react';
import { useAuth } from '../hooks/useAuth';
import { loadCareStatistics, loadHistoryPage, hasCareStatisticsCache } from '../services/careHistory';
import { CARE_LABELS, careStatistics, periodBounds, eventDay } from '../utils/careHistory';
import { isActivePlant, getWateringForecast } from '../utils/smartWatering.ts';
import { parseCalendarDate, calendarDate } from '../utils/soilChecks.ts';
import ModalDialog from './ModalDialog';
import '../styles/CareStatistics.scss';

const number = value => value == null ? 'Недостаточно данных' : `${Number(value.toFixed(1)).toLocaleString('ru-RU')} дн.`;
const dateLabel = value => parseCalendarDate(value.slice(0, 10)).toLocaleDateString('ru-RU');
const conditions = { ready: 'Достаточно просох', slightlyMoist: 'Немного влажный', wet: 'Влажный' };

function Chart({ title, points, bars = false }) {
  if (!points.length) return <section><h3>{title}</h3><p>Недостаточно данных для графика.</p></section>;
  const max = Math.max(...points.map(p => p.value), 1), w = 600, h = 190;
  const x = i => 42 + (i + 0.5) * 542 / points.length, y = value => 145 - value / max * 115;
  return <section className='careChart'><h3>{title}</h3>
    <svg viewBox={`0 0 ${w} ${h}`} role='img' aria-label={title}>
      <path d='M38 20V145H590' fill='none' stroke='currentColor' opacity='.4' />
      <text x='4' y='30'>{Number(max.toFixed(1))}</text><text x='10' y='148'>0</text>
      {!bars && <polyline points={points.map((p, i) => `${x(i)},${y(p.value)}`).join(' ')} fill='none' stroke='#356648' strokeWidth='2' />}
      {points.map((p, i) => bars ? <rect key={p.label} x={x(i) - Math.min(20, 200 / points.length)} y={y(p.value)} width={Math.min(40, 400 / points.length)} height={145 - y(p.value)} fill='#527d5b'><title>{p.label}: {number(p.value)}</title></rect>
        : <circle key={`${p.label}-${i}`} cx={x(i)} cy={y(p.value)} r='3' fill='#356648'><title>{p.label}: {number(p.value)}</title></circle>)}
      <text x='40' y='177'>{points[0].label}</text><text x='585' y='177' textAnchor='end'>{points.at(-1).label}</text>
    </svg>
    <details><summary>Данные графика</summary><table><thead><tr><th>Дата</th><th>Интервал, дней</th></tr></thead><tbody>{points.map((p, i) => <tr key={i}><td>{p.label}</td><td>{Number(p.value.toFixed(1))}</td></tr>)}</tbody></table></details>
  </section>;
}

function Activity({ stats, bounds }) {
  const [selected, setSelected] = useState(null);
  const days = [];
  for (const date = parseCalendarDate(bounds.from); calendarDate(date) < bounds.to; date.setDate(date.getDate() + 1)) days.push(calendarDate(date));
  const total = day => Object.values(stats.days[day] || {}).reduce((a, b) => a + b, 0);
  const max = Math.max(...days.map(total), 1);
  return <section><h3>Календарь активности</h3><p>Чем темнее ячейка, тем больше событий за день.</p>
    <div className='careHeatmap'>{days.map(day => <button key={day} type='button' aria-pressed={selected === day} aria-label={`${dateLabel(day)}: ${total(day)} событий`}
      title={`${dateLabel(day)}: ${total(day)}`} style={{ backgroundColor: `rgba(53,102,72,${total(day) ? .2 + .8 * total(day) / max : .06})` }} onClick={() => setSelected(day)} />)}</div>
    {selected && selected >= bounds.from && selected < bounds.to && <div role='status'><strong>{dateLabel(selected)}</strong><dl className='careMetricGrid'>{Object.entries(CARE_LABELS).map(([type, label]) => <div key={type}><dt>{label}</dt><dd>{stats.days[selected]?.[type] || 0}</dd></div>)}</dl></div>}
  </section>;
}

function History({ options, revision }) {
  const [type, setType] = useState('all'), [state, setState] = useState({ events: [], loading: true });
  const [retry, setRetry] = useState(0);
  const generation = useRef(null);
  const key = JSON.stringify(options);
  useEffect(() => {
    let active = true; generation.current = {}; setState({ events: [], loading: true });
    loadHistoryPage({ ...JSON.parse(key), type, revision }).then(page => { if (active) setState({ ...page, loading: false }); }, () => { if (active) setState({ events: [], error: 'Не удалось загрузить историю.', loading: false }); });
    return () => { active = false; generation.current = null; };
  }, [key, type, revision, retry]);
  const more = async () => {
    const requestGeneration = generation.current;
    setState(s => ({ ...s, loading: true, error: '' }));
    try { const page = await loadHistoryPage({ ...options, type, revision, cursor: state.cursor }); if (generation.current === requestGeneration) setState(s => ({ ...page, events: [...s.events, ...page.events], loading: false })); }
    catch { if (generation.current === requestGeneration) setState(s => ({ ...s, loading: false, error: 'Не удалось загрузить следующую страницу.' })); }
  };
  const groups = new Map();
  for (const event of state.events) { const day = eventDay(event.at); if (!groups.has(day)) groups.set(day, []); groups.get(day).push(event); }
  return <section><h3>Полная история ухода</h3><label>Тип события <select value={type} onChange={e => setType(e.target.value)} disabled={state.loading}><option value='all'>Все события</option>{Object.entries(CARE_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label>
    {state.error && <p role='alert'>{state.error} <button className='btn' onClick={() => state.cursor ? more() : setRetry(v => v + 1)}>Повторить</button></p>}
    {[...groups].map(([day, events]) => <div key={day} className='careHistoryDay'><h4>{dateLabel(day)}</h4><ul>{events.map(e => <li key={e.id}><time>{e.at.length === 10 ? 'Дата без времени' : new Date(e.at).toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' })}</time> — {CARE_LABELS[e.type]}{e.condition && `: ${conditions[e.condition]}`}{e.until && `: до ${dateLabel(e.until)}`}</li>)}</ul></div>)}
    {state.loading && <p role='status'>Загрузка истории…</p>}
    {!state.loading && !state.error && !state.events.length && <p>За выбранный период событий нет.</p>}
    {state.more && <button className='btn' disabled={state.loading} onClick={more}>Показать ещё</button>}
  </section>;
}

export function CareStatistics({ plant, plants = [], now = new Date() }) {
  const { user } = useAuth();
  const [period, setPeriod] = useState(plant ? 90 : 30), [retry, setRetry] = useState(0);
  const [state, setState] = useState({ loading: true });
  const [approvedYear, setApprovedYear] = useState(null);
  const bounds = periodBounds(period, now);
  const options = { uid: user?.uid, ...(plant ? { plantId: plant.id } : {}), ...bounds };
  const revision = plant ? JSON.stringify([plant.careHistoryRevision, plant.wateringLog, plant.soilCheckLog]) : JSON.stringify(plants.map(p => [p.id, p.careHistoryRevision]).sort((a, b) => a[0].localeCompare(b[0])));
  const requestKey = JSON.stringify({ ...options, revision });
  const needsConfirmation = !plant && period === 365 && approvedYear !== requestKey && !hasCareStatisticsCache(JSON.parse(requestKey));
  useEffect(() => {
    if (needsConfirmation) { setState({ waiting: true }); return undefined; }
    let active = true; setState({ loading: true });
    const controller = new AbortController();
    const timer = setTimeout(() => loadCareStatistics(JSON.parse(requestKey), { signal: controller.signal }).then(events => { if (active) setState({ events, loading: false }); }, error => { if (active && error.name !== 'AbortError') setState({ error: error.message || 'Не удалось загрузить статистику.', loading: false }); }), 150);
    return () => { active = false; clearTimeout(timer); controller.abort(); };
  }, [requestKey, needsConfirmation, retry]);
  const activeIds = useMemo(() => new Set(plants.filter(p => isActivePlant(p) && !p.hidden && !p._photoDeleting).map(p => p.id)), [plants]);
  const stats = careStatistics(state.events || [], { ...bounds, ...(!plant ? { activeIds } : {}) });
  const forecast = plant && getWateringForecast(plant.wateringLog, now, plant.wateringSettings, plant.soilCheckLog, plant.wateringCheckOverride);
  return <div className='careAnalytics'>
    {!plant && <p>Статистика активных растений основной коллекции. Скрытые, проданные растения, корзина и вишлист исключены.</p>}
    <p className='careHistoryNotice'>Долгосрочная история содержит события, сохранённые после её включения, и доступные записи прежней истории. Более ранние утраченные записи не восстанавливаются.</p>
    {plant && plant.careHistoryVersion !== 1 && <p>Долгосрочная история этого растения ещё не инициализирована. Статистика может быть неполной.</p>}
    {!plant && plants.some(p => activeIds.has(p.id) && p.careHistoryVersion !== 1) && <p>История части растений ещё не инициализирована. Итоги могут быть неполными.</p>}
    <label>Период <select value={period} onChange={e => setPeriod(Number(e.target.value))}>{(plant ? [30, 90, 365, 0] : [7, 30, 90, 365]).map(days => <option key={days} value={days}>{days === 0 ? 'Всё время' : days === 365 ? 'Год' : `${days} дней`}</option>)}</select></label>
    {!plant && period === 365 && <p>Расчёт за длительный период может занять больше времени.</p>}
    {needsConfirmation || state.waiting ? <button className='btn' onClick={() => setApprovedYear(requestKey)}>Загрузить статистику за год</button> : state.loading ? <p role='status'>Загрузка статистики…</p> : state.error ? <p role='alert'>{state.error} <button className='btn' onClick={() => setRetry(v => v + 1)}>Повторить</button></p> : <>
      <dl className='careMetricGrid'>{Object.entries(CARE_LABELS).map(([type, label]) => <div key={type}><dt>{label}</dt><dd>{stats.counts[type]}</dd></div>)}
        {!plant && <div><dt>Растений с уходом</dt><dd>{stats.uniquePlants}</dd></div>}
      </dl>
      {plant ? <>
        <dl className='careMetricGrid'>{[['Средний интервал', stats.average], ['Медианный интервал', stats.median], ['Минимальный интервал', stats.min], ['Максимальный интервал', stats.max], ['Расчётный интервал умного полива', forecast.mode === 'smart' ? forecast.baseIntervalDays ?? forecast.intervalDays : null], ['Адаптированный интервал', forecast.mode === 'smart' && forecast.informativeCycles ? forecast.intervalDays : null]].map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{number(value)}</dd></div>)}</dl>
        <Chart title='Динамика интервалов полива' points={stats.intervals.map(v => ({ label: dateLabel(v.at), value: v.days }))} />
        <Chart title='Интервалы по месяцам' bars points={stats.months.map(v => ({ label: v.month, value: v.average }))} />
        <section><h3>Результаты проверок грунта</h3>{Object.entries(conditions).map(([value, label]) => <div className='careCondition' key={value}><span>{label}</span><meter min='0' max={Math.max(stats.counts.soilCheck, 1)} value={stats.conditions[value]} /> <strong>{stats.conditions[value]}</strong></div>)}</section>
      </> : <Activity stats={stats} bounds={bounds} />}
    </>}
    {plant && <History options={options} revision={revision} />}
  </div>;
}

export default function PlantCareStatistics({ plant, onClose }) {
  return <ModalDialog labelledBy={`care-statistics-${plant.id}`} className='careStatisticsDialog' onClose={onClose}>
    <div className='careAnalyticsHeading'><h2 id={`care-statistics-${plant.id}`}>Статистика ухода: {plant.name}</h2><button className='btn' onClick={onClose}>Закрыть</button></div>
    <CareStatistics plant={plant} />
  </ModalDialog>;
}
