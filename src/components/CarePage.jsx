import { useEffect, useMemo, useRef, useState } from 'react';
import { usePlants } from '../hooks/usePlants';
import { useAuth } from '../hooks/useAuth';
import usePlantActions from '../hooks/usePlantActions';
import { buildCareModel, visibleCareGroups } from '../utils/careDashboard';
import { wateringCycle, CHECK_DELAYS, calendarDate, validWateringDate } from '../utils/soilChecks.ts';
import { pluralizeDays } from '../utils/smartWatering.ts';
import { executeBulkCare } from '../services/bulkCare';
import Footer from './Footer';
import PlantsPageHeader from './PlantsPageHeader';
import PlantPhoto from './PlantPhoto';
import PlantCareHistory from './PlantCareHistory';
import SoilCheckDialog from './SoilCheckDialog';
import ModalDialog from './ModalDialog';
import PlantCareStatistics, { CareStatistics } from './CareStatistics';
import waterIcon from '../i/icons/droplet.svg';
import checkIcon from '../i/icons/check.svg';
import clockIcon from '../i/icons/clock.svg';
import sproutIcon from '../i/icons/sprout.svg';
import statisticsIcon from '../i/icons/chart-column.svg';
import '../styles/PlantsToolbar.scss';
import '../styles/PlantCard.scss';
import '../styles/CarePage.scss';

const titles = { overdue: 'Просроченные проверки', today: 'Проверить сегодня', upcoming: 'Предстоящие проверки', unplanned: 'Без рассчитанного прогноза' };

function matchesQuickFilter({ plant, forecast }, group, filter, now) {
  if (!filter) return true;
  if (filter === 'overdue' || filter === 'today') return group === filter;
  if (filter === 'upcoming') return forecast.daysUntilCheck > 0 && forecast.daysUntilCheck <= 7;
  const today = calendarDate(now);
  return (Array.isArray(plant.wateringLog) ? plant.wateringLog : []).some(value => validWateringDate(value)
    && (value.length === 10 ? value === today : Date.parse(value) <= now.getTime() && calendarDate(new Date(value)) === today));
}

function CareRow({ row, selected, onSelect, busy, run, actions, onDialog }) {
  const { plant, forecast } = row;
  const [statisticsOpen, setStatisticsOpen] = useState(false);
  return <article className='careRow' role='listitem' aria-label={plant.name} aria-busy={busy}>
    {statisticsOpen && <PlantCareStatistics plant={plant} onClose={() => setStatisticsOpen(false)} />}
    <input type='checkbox' aria-label={`Выбрать: ${plant.name}`} checked={selected} disabled={busy} onChange={onSelect} />
    <div className='carePhoto'>
      {plant.photoKey && plant.photoThumbKey ? <PlantPhoto plant={plant} className='careThumbnail' variant='thumbnail' zoomable={false} /> : <img src={sproutIcon} alt='' />}
    </div>
    <div className='careName'><strong title={plant.name}>{plant.name}</strong></div>
    <PlantCareHistory plantId={plant.id} log={Array.isArray(plant.wateringLog) ? plant.wateringLog : []} forecast={forecast}
      soilCheckLog={plant.soilCheckLog} title='Полив' historyTitle='История полива' emptyMessage='Ещё не поливали'
      icon={waterIcon} iconAlt='Полить' actionLabel='Полить' actionClassName='btnWatering' listClassName='wateringList' isTrash={false} isPending={busy}
      onAction={() => run(plant, () => actions.handleWaterPlant(plant.id, undefined, true), 'Не удалось сохранить полив.')}
      onDelete={(id, log, entry) => run(plant, () => actions.deleteWateringEntry(id, log, entry, true), 'Не удалось удалить полив.')}
      onDeleteSoilCheck={forecast.mode !== 'off' ? checkedAt => run(plant, () => actions.deleteSoilCheck(plant.id, checkedAt, true), 'Не удалось удалить проверку.') : undefined} />
    {forecast.mode === 'off' && <small className='careOff'>Прогнозирование отключено</small>}
    <button className='btn careStatisticsButton' aria-label='Статистика ухода' title='Статистика ухода' disabled={busy} onClick={() => setStatisticsOpen(true)}>
      <img src={statisticsIcon} alt='' />
    </button>
    {forecast.mode !== 'off' && <div className='careCheckActions' role='group' aria-label={`Проверка грунта: ${plant.name}`}>
      <button className='btn' disabled={busy} onClick={() => onDialog(plant, 'check')}><img src={checkIcon} alt='' />Проверить грунт</button>
      <button className='btn' title='Отложить проверку' disabled={busy} onClick={() => onDialog(plant, 'postpone')}><img src={clockIcon} alt='' />Отложить</button>
    </div>}
  </article>;
}

export default function CarePage() {
  const { user } = useAuth();
  const { plants, loadingPlants, plantsError, actions, care, now = new Date() } = usePlants(user);
  const model = care || buildCareModel(plants, now);
  const [mode, setMode] = useState('attention');
  const [quickFilter, setQuickFilter] = useState(null);
  const [tab, setTab] = useState('tasks');
  const [search, setSearch] = useState('');
  const [selected, setSelected] = useState(new Set());
  const [dialog, setDialog] = useState(null);
  const [confirmation, setConfirmation] = useState(null);
  const [days, setDays] = useState(1);
  const [bulkBusy, setBulkBusy] = useState(false);
  const bulkLock = useRef(false);
  const [message, setMessage] = useState(null);
  const [retry, setRetry] = useState(null);
  const selectAllRef = useRef(null);
  const { runAction, pendingPlantIds, actionError } = usePlantActions();
  const groups = useMemo(() => visibleCareGroups(model, mode, search).map(group => ({ ...group,
    rows: group.rows.filter(row => matchesQuickFilter(row, group.key, quickFilter, now))
  })), [model, mode, search, quickFilter, now]);
  const rows = groups.flatMap(group => group.rows);
  const visibleIds = rows.map(row => row.plant.id);
  const idsKey = JSON.stringify(visibleIds);
  const selectedIds = visibleIds.filter(id => selected.has(id));
  const allSelected = selectedIds.length > 0 && selectedIds.length === visibleIds.length;
  const anyPending = bulkBusy || pendingPlantIds.size > 0;
  useEffect(() => {
    const available = new Set(JSON.parse(idsKey));
    setSelected(previous => new Set([...previous].filter(id => available.has(id))));
  }, [idsKey]);
  useEffect(() => { if (selectAllRef.current) selectAllRef.current.indeterminate = selectedIds.length > 0 && !allSelected; }, [selectedIds.length, allSelected]);
  const changeView = change => { change(); setSelected(new Set()); setRetry(null); setMessage(null); };
  const toggle = id => { setSelected(previous => { const next = new Set(previous); if (next.has(id)) next.delete(id); else next.add(id); return next; }); setRetry(null); };
  const dialogPlant = dialog && plants.find(plant => plant.id === dialog.id);
  const canCheck = dialogPlant && model.forecasts.has(dialogPlant.id) && !dialogPlant.hidden && !dialogPlant._photoDeleting && model.forecasts.get(dialogPlant.id).mode !== 'off';
  const selectedRows = rows.filter(row => selected.has(row.plant.id));
  const postponeCount = selectedRows.filter(row => row.forecast.mode !== 'off' && row.forecast.nextCheck).length;

  const performBulk = async request => {
    if (bulkLock.current || pendingPlantIds.size) return;
    bulkLock.current = true; setBulkBusy(true); setMessage(null); setConfirmation(null);
    try {
      const result = await executeBulkCare(user.uid, request);
      const failed = new Set(result.failed);
      setSelected(previous => new Set([...previous].filter(id => failed.has(id))));
      setRetry(result.failed.length ? { ...request, ids: result.failed } : null);
      const later = result.skipped.filter(item => item.reason === 'later').length;
      const unsupported = result.skipped.filter(item => item.reason === 'unsupported').length;
      const changed = result.skipped.filter(item => ['changed', 'unavailable'].includes(item.reason)).length;
      const reasons = [later ? `более поздний срок сохранён: ${later}` : '', unsupported ? `без доступного прогноза: ${unsupported}` : '', changed ? `данные изменились или растение недоступно: ${changed}` : ''].filter(Boolean).join('; ');
      setMessage({ error: result.failed.length > 0, text: result.versionMessage || `${request.kind === 'water' ? 'Полито' : 'Перенесено'}: ${result.succeeded.length}. Пропущено: ${result.skipped.length}${reasons ? ` (${reasons})` : ''}. Не сохранено: ${result.failed.length}.` });
    } catch {
      setRetry(request); setMessage({ error: true, text: 'Не удалось сохранить изменения. Выбор сохранён для повторной попытки.' });
    } finally { bulkLock.current = false; setBulkBusy(false); }
  };
  const confirmBulk = () => {
    const at = new Date();
    performBulk({ kind: confirmation, ids: selectedIds, at: at.toISOString(), days,
      cycles: Object.fromEntries(selectedRows.map(({ plant }) => [plant.id, wateringCycle(plant.wateringLog, at)])) });
  };

  let emptyMessage = '';
  if (!loadingPlants && !plantsError && !rows.length) emptyMessage = search.trim() ? 'По вашему запросу растения не найдены.'
    : !model.counts.total ? 'В коллекции пока нет доступных растений.' : mode === 'attention' ? 'Нет актуальных проверок на сегодня.'
      : mode === 'upcoming' ? 'Нет предстоящих проверок.' : 'Нет растений в коллекции.';
  if (emptyMessage && quickFilter && !search.trim() && model.counts.total) emptyMessage = 'Нет растений по выбранному фильтру.';

  return <>
    <main className='mainBlock plantsPage carePage'>
      <section className='plantsToolbar'>
        <PlantsPageHeader careDueCount={!loadingPlants && !plantsError ? model.counts.attention : 0} />
      </section>
      <div className='careHeading'><h2>Уход</h2><time dateTime={now.toISOString()}>{now.toLocaleDateString('ru-RU', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}</time></div>
      <div className='careTabs' role='group' aria-label='Раздел ухода'>{[['tasks', 'Задачи'], ['statistics', 'Статистика']].map(([value, label]) => <button key={value} className='btn' aria-pressed={tab === value} disabled={anyPending} onClick={() => setTab(value)}>{label}</button>)}</div>
      {tab === 'statistics' ? (loadingPlants ? <p role='status'>Загрузка растений…</p> : plantsError ? <p role='alert'>{plantsError}</p> : <CareStatistics plants={plants} now={now} />) : <>
      {!loadingPlants && !plantsError && <div className='careStats' role='group' aria-label='Быстрые фильтры'>
        {[['overdue', 'Просрочено', model.counts.overdue, 'attention'], ['today', 'Сегодня', model.counts.today, 'attention'], ['upcoming', 'В ближайшие 7 дней', model.counts.upcoming, 'upcoming'], ['wateredToday', 'Полито сегодня', model.counts.wateredToday, 'all']].map(([key, label, count, parentMode]) =>
          <button key={key} className='btn careStat' aria-pressed={quickFilter === key} disabled={anyPending} onClick={() => changeView(() => { setMode(parentMode); setQuickFilter(quickFilter === key ? null : key); })}><span>{label}</span><strong>{count}</strong></button>)}
      </div>}
      <div className='careControls'>
        <div role='group' aria-label='Показать растения'>{[['attention', 'Требуют внимания'], ['upcoming', 'Предстоящие'], ['all', 'Все растения']].map(([value, label]) =>
          <button key={value} className='btn' aria-pressed={mode === value} disabled={anyPending} onClick={() => changeView(() => { setMode(value); setQuickFilter(null); })}>{label}</button>)}</div>
        <input type='search' className='input' aria-label='Поиск растений по названию' placeholder='Поиск по названию…' value={search} disabled={anyPending} onChange={event => changeView(() => setSearch(event.target.value))} />
      </div>
      {loadingPlants && <p role='status'>Загрузка растений…</p>}
      {plantsError && <p role='alert'>{plantsError}</p>}
      {(actionError || message) && <p className='careResult' role={actionError || message?.error ? 'alert' : 'status'}>{actionError || message.text}</p>}
      {bulkBusy && <p role='status'>Сохраняем изменения выбранных растений…</p>}
      {retry && !bulkBusy && <button className='btn' disabled={anyPending} onClick={() => performBulk(retry)}>Повторить для {retry.ids.length}</button>}
      {emptyMessage && <p className='careEmpty'>{emptyMessage}</p>}
      {!loadingPlants && !plantsError && rows.length > 0 && <>
        <label className='careSelectAll'><input ref={selectAllRef} type='checkbox' checked={allSelected} disabled={anyPending} onChange={() => { setSelected(allSelected ? new Set() : new Set(visibleIds)); setRetry(null); }} />Выбрать все ({rows.length})</label>
        {groups.filter(group => group.rows.length).map(group => <section key={group.key} className='careGroup' aria-label={titles[group.key]}>
          <h3>{titles[group.key]} <span>{group.rows.length}</span></h3>
          <div className='careGrid' role='list'>{group.rows.map(row => <CareRow key={row.plant.id} row={row} selected={selected.has(row.plant.id)} onSelect={() => toggle(row.plant.id)}
            busy={bulkBusy || pendingPlantIds.has(row.plant.id)} run={runAction} actions={actions} onDialog={(plant, kind) => setDialog({ id: plant.id, kind })} />)}</div>
        </section>)}
      </>}
      {selectedIds.length > 0 && !loadingPlants && !plantsError && <div className='careBulkBar' role='region' aria-label='Массовые действия'>
        <strong>Выбрано: {selectedIds.length}</strong>
        <button className='btn btnSubmit' disabled={anyPending} onClick={() => setConfirmation('water')}>Полить выбранные ({selectedIds.length})</button>
        <button className='btn' disabled={anyPending || !postponeCount} onClick={() => { setDays(1); setConfirmation('postpone'); }}>Отложить выбранные ({postponeCount})</button>
        <button className='btn' disabled={anyPending} onClick={() => { setSelected(new Set()); setRetry(null); }}>Снять выбор</button>
      </div>}
      {canCheck && <SoilCheckDialog key={`${dialog.id}-${dialog.kind}`} plant={dialogPlant} postpone={dialog.kind === 'postpone'}
        isPending={pendingPlantIds.has(dialogPlant.id)} onClose={() => setDialog(null)}
        onSave={action => runAction(dialogPlant, () => actions.saveSoilCheck(dialogPlant.id, action, true), 'Не удалось сохранить проверку.')} />}
      {confirmation && <ModalDialog labelledBy='care-bulk-title' onClose={() => setConfirmation(null)} isBusy={bulkBusy}>
        <h2 id='care-bulk-title'>{confirmation === 'water' ? 'Полить выбранные растения?' : 'Отложить выбранные проверки?'}</h2>
        <p>{confirmation === 'water' ? `Будет зарегистрирован полив для ${selectedIds.length} растений.` : `Перенос доступен для ${postponeCount} из ${selectedIds.length} растений. Более поздние сроки сохранятся.`}</p>
        {confirmation === 'postpone' && <label className='soilCheckDelay'>Перенести на<select value={days} onChange={event => setDays(Number(event.target.value))}>{CHECK_DELAYS.map(value => <option key={value} value={value}>{value} {pluralizeDays(value)}</option>)}</select></label>}
        <div className='modalButtons'><button className='btn btnCancel' onClick={() => setConfirmation(null)}>Отмена</button><button className='btn btnSubmit' disabled={!selectedIds.length || anyPending || (confirmation === 'postpone' && !postponeCount)} onClick={confirmBulk}>{confirmation === 'water' ? 'Подтвердить полив' : 'Подтвердить перенос'}</button></div>
      </ModalDialog>}
      </>}
    </main>
    <Footer />
  </>;
}
