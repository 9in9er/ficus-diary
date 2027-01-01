import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { PlantSearch } from '../components/PlantsToolbar';
import CareRow from '../components/CareRow';
import Footer from '../components/Footer';
import ModalDialog from '../components/ModalDialog';
import PlantsPageHeader from '../components/PlantsPageHeader';
import SoilCheckDialog from '../components/SoilCheckDialog';
import { CHECK_DELAYS } from '../utils/soilChecks';
import { pluralizeDays } from '../utils/smartWatering';
import { displayForecast, operativeDelete, useAccountDay } from './carePresentation';
import { plantError, useSqlPlants } from './SqlPlantsPage';
import { SqlHistory, SqlPlantAnalyticsDialog, SqlStatistics } from './SqlAnalytics';
import '../styles/PlantsToolbar.scss';
import '../styles/PlantCard.scss';
import '../styles/CarePage.scss';

const groups = {
  overdue: 'Просроченные проверки', today: 'Проверить сегодня',
  upcoming: 'Предстоящие проверки', unplanned: 'Без рассчитанного прогноза',
};
const tabs = [['tasks', 'Задачи'], ['statistics', 'Статистика'], ['history', 'История']];
const filters = [
  { label: 'Требуют внимания', mode: 'attention', count: 'attention' },
  { label: 'Просрочено', mode: 'attention', filter: 'overdue', count: 'overdue' },
  { label: 'Сегодня', mode: 'attention', filter: 'today', count: 'today' },
  { label: 'Предстоящие', mode: 'upcoming' },
  { label: 'Ближайшие 7 дней', mode: 'upcoming', filter: 'upcoming', count: 'upcoming' },
  { label: 'Полито сегодня', mode: 'all', filter: 'wateredToday', count: 'wateredToday' },
  { label: 'Все растения', mode: 'all', count: 'total' },
];
const skipLabels = { unavailable: 'Недоступны', changed: 'Конфликты', unsupported: 'Без прогноза', later: 'Более поздний срок сохранён' };

function BulkProgress({ care, bulk, actionBusy }) {
  if (!bulk) return null;
  const { result, request, busy, error } = bulk;
  const succeeded = result?.succeeded.length ?? 0;
  const skipped = result?.skipped ?? [];
  const failed = result?.failed.length ?? 0;
  const remaining = request.ids.length - succeeded - skipped.length - failed;
  const expired = result?.error === 'bulk_expired' || error?.status === 410;
  return <section className='careResult' aria-label='Результат массового действия'>
    <p role={error || result?.error ? 'alert' : 'status'}>
      {busy && 'Сохраняем изменения. '}
      {request.kind === 'water' ? 'Полито' : 'Перенесено'}: {succeeded}. Пропущено: {skipped.length}. Ошибки: {failed}. Ожидают обработки: {remaining}.
    </p>
    {Object.entries(skipLabels).map(([reason, label]) => {
      const count = skipped.filter(item => item.reason === reason).length;
      return count > 0 && <p key={reason}>{label}: {count}</p>;
    })}
    {expired ? <p role='alert'>Срок продолжения истёк. Обновите список перед новым действием.</p>
      : (error || result?.error) && <p role='alert'>{error ? plantError(error) : 'Не все группы обработаны. Можно продолжить исходную операцию.'}</p>}
    {!busy && care.canContinue(bulk) && <button className='btn' disabled={actionBusy} onClick={() => { void care.continueBulk(); }}>Продолжить массовое действие</button>}
  </section>;
}

export default function SqlCarePage() {
  const { store, care, analytics, state: plantState } = useSqlPlants();
  const subscribe = useCallback(listener => care.subscribe(listener), [care]);
  const state = useSyncExternalStore(subscribe, care.getSnapshot);
  const [tab, setTab] = useState('tasks');
  const [statisticsPlant, setStatisticsPlant] = useState(null);
  const [search, setSearch] = useState(care.query.search);
  const [selected, setSelected] = useState(new Set());
  const [dialog, setDialog] = useState(null);
  const [confirmation, setConfirmation] = useState(null);
  const [days, setDays] = useState(1);
  const [pending, setPending] = useState(null);
  const [error, setError] = useState(null);
  const lock = useRef(false);
  const selectAll = useRef(null);
  useEffect(() => {
    store.pauseCollection();
    if (tab === 'tasks') care.enter();
    return () => care.leave();
  }, [store, care, tab]);
  const dayRefresh = useCallback(() => { analytics.invalidate({ kind: 'care' }); void care.load(); }, [analytics, care]);
  useAccountDay(plantState.settings ? null : state?.page?.timezone, dayRefresh);
  useEffect(() => {
    const timer = setTimeout(() => {
      if (search !== care.query.search) void care.setQuery({ search });
    }, 250);
    return () => clearTimeout(timer);
  }, [care, search]);

  const page = state?.page;
  const tasks = page?.items ?? [];
  const selectedTasks = tasks.filter(task => selected.has(task.id));
  const allSelected = tasks.length > 0 && selectedTasks.length === tasks.length;
  useEffect(() => {
    if (selectAll.current) selectAll.current.indeterminate = selectedTasks.length > 0 && !allSelected;
  }, [selectedTasks.length, allSelected]);
  const bulk = state?.bulk;
  const busy = pending !== null || !!bulk?.busy;
  const bulkUnfinished = bulk && care.canContinue(bulk);
  const postponeCount = selectedTasks.filter(task => task.actions.bulkPostpone).length;

  const changeQuery = patch => {
    setSelected(new Set());
    setError(null);
    void care.setQuery({ search, ...patch });
  };
  const toggle = id => setSelected(previous => {
    const next = new Set(previous);
    if (next.has(id)) next.delete(id);
    else next.add(id);
    return next;
  });
  async function run(plant, action) {
    if (lock.current || bulk?.busy) return false;
    lock.current = true;
    setPending(plant?.id || 'replay');
    setError(null);
    try {
      await action();
      await care.load();
      return true;
    } catch (failure) {
      setError(failure);
      return false;
    } finally {
      lock.current = false;
      setPending(null);
    }
  }
  const record = (plant, command, revision = plant.revision) => store.care(plant.id, command, revision);
  const actionsFor = plant => ({
    handleFertilizePlant: (id, command, revision) => record(plant, command, revision),
    handleWaterPlant: () => record(plant, { kind: 'water' }),
    deleteWateringEntry: (id, log, at) => record(plant, operativeDelete(plant, 'watering', at)),
    deleteSoilCheck: (id, at) => record(plant, operativeDelete(plant, 'soilCheck', at)),
  });
  const confirmBulk = async () => {
    if (lock.current || busy || bulkUnfinished) return;
    setConfirmation(null);
    setError(null);
    setSelected(new Set());
    try { await care.startBulk(confirmation.kind, confirmation.tasks, days); }
    catch (failure) { setError(failure); }
  };
  const reload = () => {
    setError(null);
    setDialog(null);
    void care.load();
  };
  const date = page && new Date(page.asOf);

  return <><main className='mainBlock plantsPage carePage'>
    <section className='plantsToolbar'>
      <PlantsPageHeader careDueCount={page?.counts.attention} />
      <div className='careHeading'>
        <div className='careTabs' role='group' aria-label='Раздел ухода'>
          {tabs.map(([key, label]) => <button key={key} className='btn' aria-pressed={tab === key}
            disabled={busy && key !== 'tasks'} onClick={() => setTab(key)}>{label}</button>)}
        </div>
        {date && <time dateTime={page.asOf}>{date.toLocaleDateString('ru-RU', {
          timeZone: page.timezone, weekday: 'short', day: 'numeric', month: 'long',
        })}</time>}
      </div>
      {tab === 'tasks' && <>
        <PlantSearch value={search} disabled={busy} onChange={value => { setSelected(new Set()); setSearch(value); }} />
        <div className='plantsToolbarFilters' role='group' aria-label='Фильтры ухода'>
          {filters.map(({ label, mode, filter = '', count }) => {
            const active = care.query.mode === mode && care.query.filter === filter;
            return <button key={label} className={`btn filterChip${active ? ' filterChip--active' : ''}`}
              aria-pressed={active} disabled={busy} onClick={() => changeQuery({ mode, filter: active ? '' : filter })}>
              {label}{count && page && <span>{page.counts[count]}</span>}
            </button>;
          })}
        </div>
      </>}
    </section>
    {tab === 'statistics' && <SqlStatistics analytics={analytics} />}
    {tab === 'history' && <SqlHistory analytics={analytics} store={store} care={care} timezone={page?.timezone || plantState.settings?.timezone} />}
    {tab === 'tasks' && <>
    {(!state || state.loading) && <p role='status'>Загрузка растений…</p>}
    {state?.error && <p role='alert'>{plantError(state.error)} <button onClick={reload}>Повторить загрузку</button></p>}
    {error && <p className='careResult' role='alert'>{plantError(error)}{' '}
      {error.status === 409 && <button onClick={reload}>Загрузить актуальное состояние</button>}
    </p>}
    {store.pendingOperations().map(operation => <button key={operation.slot} disabled={busy}
      onClick={() => { void run(null, () => store.replay(operation.slot)); }}>Повторить незавершённое действие</button>)}
    <BulkProgress care={care} bulk={bulk} actionBusy={pending !== null} />
    {page && !state.loading && !state.error && !tasks.length && <p className='careEmpty'>Нет растений по выбранному фильтру.</p>}
    {tasks.length > 0 && <label className='careSelectAll'><input ref={selectAll} type='checkbox' checked={allSelected} disabled={busy || state.loading}
      onChange={() => setSelected(new Set(allSelected ? [] : tasks.map(task => task.id)))} />Выбрать показанные ({tasks.length})</label>}
    {Object.entries(groups).map(([key, title]) => {
      const rows = tasks.filter(task => task.group === key);
      return rows.length > 0 && <section key={key} className='careGroup' aria-label={title}>
        <h3>{title} <span>{page.groups[key]}</span></h3>
        <div className='careGrid' role='list'>{rows.map(plant => <CareRow key={plant.id}
          row={{ plant, forecast: displayForecast(plant) }} timezone={page.timezone} onStatistics={plant => setStatisticsPlant({ plant, tab: 'statistics' })} onArchive={plant => setStatisticsPlant({ plant, tab: 'history' })}
          selected={selected.has(plant.id)} onSelect={() => toggle(plant.id)}
          busy={busy || state.loading} run={run} actions={actionsFor(plant)}
          onDialog={(target, kind) => setDialog({ plant: target, kind })} />)}</div>
      </section>;
    })}
    {state?.moreError && <p role='alert'>{plantError(state.moreError)}</p>}
    {care.hasMore() && <button className='btn' disabled={state.loading || state.moreLoading || busy} onClick={() => { void care.load(true); }}>
      {state.moreLoading ? 'Загружаем…' : state.moreError ? 'Повторить дозагрузку' : 'Показать ещё'}
    </button>}
    {selectedTasks.length > 0 && <div className='careBulkBar' role='region' aria-label='Массовые действия'>
      <strong>Выбрано: {selectedTasks.length}</strong>
      <button className='btn btnSubmit' disabled={busy || bulkUnfinished || state.loading}
        onClick={() => setConfirmation({ kind: 'water', tasks: selectedTasks })}>Полить выбранные ({selectedTasks.length})</button>
      <button className='btn' disabled={busy || bulkUnfinished || !postponeCount || state.loading}
        onClick={() => { setDays(1); setConfirmation({ kind: 'postpone', tasks: selectedTasks, postponeCount }); }}>Отложить выбранные ({postponeCount})</button>
      <button className='btn' disabled={busy} onClick={() => setSelected(new Set())}>Снять выбор</button>
    </div>}
    {statisticsPlant && <SqlPlantAnalyticsDialog plant={statisticsPlant.plant} initialTab={statisticsPlant.tab} analytics={analytics} store={store} care={care} timezone={page?.timezone} onClose={() => setStatisticsPlant(null)} />}
    {dialog && <SoilCheckDialog plant={dialog.plant} postpone={dialog.kind === 'postpone'}
      isPending={busy} onClose={() => setDialog(null)}
      onSave={(action, revision) => run(dialog.plant, () => record(dialog.plant, action, revision))} />}
    {confirmation && <ModalDialog labelledBy='care-bulk-title' onClose={() => setConfirmation(null)} isBusy={busy}>
      <h2 id='care-bulk-title'>{confirmation.kind === 'water' ? 'Полить выбранные растения?' : 'Отложить выбранные проверки?'}</h2>
      <p>{confirmation.kind === 'water' ? `Будет зарегистрирован полив для ${confirmation.tasks.length} растений.`
        : `Перенос доступен для ${confirmation.postponeCount} из ${confirmation.tasks.length} растений. Более поздние сроки сохранятся.`}</p>
      {confirmation.kind === 'postpone' && <label className='soilCheckDelay'>Перенести на<select value={days}
        onChange={event => setDays(Number(event.target.value))}>{CHECK_DELAYS.map(value =>
          <option key={value} value={value}>{value} {pluralizeDays(value)}</option>)}</select></label>}
      <div className='modalButtons'>
        <button className='btn btnCancel' onClick={() => setConfirmation(null)}>Отмена</button>
        <button className='btn btnSubmit' disabled={busy} onClick={confirmBulk}>
          {confirmation.kind === 'water' ? 'Подтвердить полив' : 'Подтвердить перенос'}
        </button>
      </div>
    </ModalDialog>}
    </>}
  </main><Footer /></>;
}
