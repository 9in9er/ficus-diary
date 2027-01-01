import { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import { useAuth } from '../hooks/useAuth';
import { defaultDirection, PlantApi, PlantStore, userFields } from '../api/plants';
import { ApiError, idempotencyKey } from '../api/client';
import { errorText } from './SqlApp';
import PlantCard from '../components/PlantCard';
import PlantForm from '../components/PlantForm';
import PlantsToolbar from '../components/PlantsToolbar';
import ModalDialog from '../components/ModalDialog';
import ScrollToTop from '../components/ScrollToTop';
import Footer from '../components/Footer';
import usePlantGridLayout from '../hooks/usePlantGridLayout';
import PlantNotes from '../components/PlantNotes';
import { useLocation } from 'react-router-dom';
import WishlistCard from '../components/WishlistCard';
import WishlistForm from '../components/WishlistForm';
import PlantSaleDialog from '../components/PlantSaleDialog';
import SalesSummary from '../components/SalesSummary';
import { DateRange, PeriodSelect, SqlPlantAnalyticsDialog, analyticsError } from './SqlAnalytics';
import { PhotoApi } from '../api/photos';
import { AnalyticsApi, AnalyticsStore } from '../api/analytics';
import { SqlPhotos } from '../api/photoOperations';
import { SqlPhotoContext } from './SqlPlantPhoto';
import usePlantDraft from '../hooks/usePlantDraft';
import { isHttpsPhotoUrl } from '../utils/photoUrl';
import { CareApi, CareStore } from '../api/care';
import { displayForecast, operativeDelete, useAccountDay } from './carePresentation';
const Context = createContext(null);
export const useSqlPlants = () => useContext(Context);
export function plantError(error) {
  if (error?.code === 'collection_page_changed') return 'Список растений изменился. Повторите загрузку, чтобы обновить его.';
  return ({ photo_result_pending: 'Сервер мог уже сохранить фото. Продолжите сохранение, чтобы уточнить результат.', invalid_external_photo: 'Ссылка должна вести на изображение по HTTPS.', invalid_photo_size: 'Подготовленное фото должно быть в формате WebP и не больше 5 МБ.', request_too_large: 'Файл превышает допустимый размер 5 МБ.', invalid_photo_upload: 'Не удалось прочитать изображение. Выберите другой файл.', photo_upload_quota: 'Достигнут лимит загрузок фотографий. Повторите позже.', photo_draft_unavailable: 'Срок действия черновика истёк. Отмените загрузку и сохраните форму заново.', pending_mutation: 'Результат предыдущего запроса неизвестен. Повторите его с прежними данными перед изменением формы.', plant_quota: 'Достигнут лимит растений.', note_quota: 'Достигнут лимит заметок. Существующие записи сохранены.', note_budget: 'Достигнут общий лимит текста заметок.', watering_cycle_conflict: 'Цикл полива изменился. Обновите данные и откройте проверку заново.', care_entry_unavailable: 'Запись недоступна для удаления. Обновите историю.', care_history_version_mismatch: 'Обновите приложение перед записью ухода.', revision_conflict: 'Растение изменилось в другой вкладке. Ваши данные сохранены. Загрузите актуальное состояние перед новым сохранением.', unavailable: 'Действие будет подключено на следующем этапе.' })[error?.code] || errorText(error);
}
function Provider({ children, client, identity, verified, initialView = 'collection', initialCare = false }) {
  const [store] = useState(() => new PlantStore(new PlantApi(client), initialView, !initialCare));
  const [photos] = useState(() => new SqlPhotos(new PhotoApi(client, store.api), store, identity.id));
  const [startOnMount] = useState(!initialCare);
  const [care] = useState(() => new CareStore(new CareApi(client), ids => store.reconcileCare(ids)));
  const [analytics] = useState(() => new AnalyticsStore(new AnalyticsApi(client, store.api)));
  const [state, setState] = useState(null);
  const [noteTexts, setNoteTexts] = useState({});
  const [accountGeneration, setAccountGeneration] = useState(0);
  const lastCheck = useRef(verified);
  useEffect(() => {
    const unsubscribe = store.subscribe(setState);
    const unsubscribeChanges = store.onChange(change => analytics.invalidate(change));
    if (startOnMount) void store.start();
    return () => { unsubscribe(); unsubscribeChanges(); analytics.dispose(); photos.dispose(); care.dispose(); store.dispose(); };
  }, [store, photos, care, analytics, startOnMount]);
  useEffect(() => client.registerCache(() => { setNoteTexts({}); setAccountGeneration(value => value + 1); }), [client]);
  useEffect(() => {
    const forget = photos.links.forgetRecent;
    window.addEventListener('blur', forget);
    window.addEventListener('focus', forget);
    window.addEventListener('pagehide', forget);
    window.addEventListener('offline', forget);
    document.addEventListener('visibilitychange', forget);
    return () => {
      window.removeEventListener('blur', forget);
      window.removeEventListener('focus', forget);
      window.removeEventListener('pagehide', forget);
      window.removeEventListener('offline', forget);
      document.removeEventListener('visibilitychange', forget);
    };
  }, [photos]);
  const refresh = useCallback(() => { if (care.active) void care.load(); else void store.refresh(); }, [care, store]);
  useEffect(() => {
    if (!verified || lastCheck.current === verified) return;
    lastCheck.current = verified;
    if (verified.focus && !care.active) store.onFocus();
    else refresh();
  }, [verified, care, store, refresh]);
  const refreshDay = useCallback(() => { analytics.invalidate({ kind: 'care' }); refresh(); }, [analytics, refresh]);
  useAccountDay(state?.settings?.timezone, refreshDay);
  return <Context.Provider value={{ store, state, care, photos, analytics, noteTexts, setNoteTexts }}><SqlPhotoContext.Provider key={accountGeneration} value={photos.links}>{state ? children : <p>Загружаем коллекцию…</p>}</SqlPhotoContext.Provider></Context.Provider>;
}
export function SqlPlantDomain({ children }) {
  const { apiClient, user, verified } = useAuth();
  const { pathname } = useLocation();
  return apiClient ? <Provider key={user.id} client={apiClient} identity={user} verified={verified}
    initialView={pathname === '/wishlist' ? 'wishlist' : 'collection'} initialCare={pathname === '/care'}>{children}</Provider>
    : <p>Проверяем сессию…</p>;
}
export default function SqlPlantsPage({ isWishlist = false }) { const shared = useContext(Context), { apiClient, user, verified } = useAuth(); const page = <Collection key={isWishlist ? 'wishlist' : 'collection'} isWishlist={isWishlist} />; return shared ? page : apiClient ? <Provider key={user.id} client={apiClient} identity={user} verified={verified} initialView={isWishlist ? 'wishlist' : 'collection'}>{page}</Provider> : <p>Проверяем сессию…</p>; }
const blank = () => ({ name: '', acquiredAt: '', price: '', description: '', links: '', wateringSettings: { mode: 'smart' } });
export function fieldsFromDraft(draft, wishlist = false) { return { name: draft.name, acquiredAt: draft.acquiredAt || null, price: draft.price === '' ? null : draft.price, description: draft.description, links: draft.links.split('\n').map(link => link.trim()).filter(Boolean), ...(!wishlist ? { wateringSettings: draft.wateringSettings } : {}) }; }
const draftFromPlant = plant => ({ name: plant.name, acquiredAt: plant.acquiredAt ?? '', price: plant.price ?? '', description: plant.description ?? '', links: plant.links.join('\n'), wateringSettings: plant.wateringSettings || { mode: 'smart' }, wateringLog: plant.wateringLog, hasSale: !!plant.soldAt, soldAt: plant.soldAt || '', salePrice: plant.salePrice ?? '' });
const photoStages = {
  draft: 'Сохраняем…', ticket: 'Готовим загрузку…', upload: 'Загружаем фото…',
  prepare: 'Обрабатываем фото…', commit: 'Сохраняем фото…', refresh: 'Обновляем данные…',
};
function useForm(wishlist = false) {
  const { store } = useSqlPlants(); const draftKey = useRef(idempotencyKey());
  const [draft, setDraft] = useState(blank); const base = useRef(null); const [editingId, setEditingId] = useState(null);
  const dirty = useRef(new Set());
  const photo = usePlantDraft(isHttpsPhotoUrl);
  const [removed, setRemoved] = useState(false);
  const [progress, setProgress] = useState('');
  useEffect(() => { const key = draftKey.current; return () => store.holdRefresh(key, false); }, [store]);
  const changes = () => userFields(Object.fromEntries(Object.entries(fieldsFromDraft(draft, wishlist)).filter(([key]) => dirty.current.has(key))), base.current);
  const { id, photoKey, photoThumbKey, photoGeneration, photo: external, photoBlob, photoSource, photoUrl, photoUrlStatus } = photo.draft;
  let photoInput = null;
  if (photoSource === 'url' && photoUrl.trim() !== base.current?.photo) photoInput = { url: photoUrl.trim() };
  if (photoSource === 'file' && photoBlob) photoInput = { file: photoBlob };
  if (removed && !photoInput) photoInput = { url: null };
  return {
    ...photo, clearPhoto: () => { photo.resetDraft(base.current); setRemoved(false); setProgress(''); }, draft: { ...draft, id, photoKey, photoThumbKey, photoGeneration, photo: external, photoBlob, photoSource, photoUrl, photoUrlStatus },
    editingId, base, photoInput, validPhotoUrl: isHttpsPhotoUrl, progress,
    showProgress: stage => setProgress(photoStages[stage] || ''),
    isPhotoReady: !photo.photoError && (photo.isPhotoReady || (!photoInput && !!base.current?.photo)),
    removePhoto: (photoKey || external || photoBlob) ? () => { setRemoved(!!(base.current?.photoKey || base.current?.photo)); photo.resetDraft(); } : null,
    acceptPhoto: plant => {
      if (!base.current) return;
      base.current = { ...base.current, revision: plant.revision, photo: plant.photo, photoKey: plant.photoKey, photoThumbKey: plant.photoThumbKey, photoGeneration: plant.photoGeneration };
      photo.resetDraft(plant);
      setRemoved(false);
    },
    setField: (key, value) => { dirty.current.add(key); store.holdRefresh(draftKey.current, true); setDraft(previous => ({ ...previous, [key]: value })); },
    changes,
    rebase: plant => { if (!photoInput) photo.resetDraft(plant); const changed = Object.fromEntries([...dirty.current].map(key => [key, draft[key]])); base.current = plant; setDraft({ ...draftFromPlant(plant), ...changed }); },
    startEdit: plant => { photo.resetDraft(plant); setRemoved(false); setProgress(''); dirty.current.clear(); store.holdRefresh(draftKey.current, true); base.current = plant; setEditingId(plant.id); setDraft(draftFromPlant(plant)); },
    cancelEdit: () => { photo.resetDraft(); setRemoved(false); setProgress(''); dirty.current.clear(); base.current = null; setEditingId(null); setDraft(blank()); store.holdRefresh(draftKey.current, false); },
  };
}
function Notes({ plant, readOnly = false }) {
  const { store, state, noteTexts, setNoteTexts } = useSqlPlants(); const text = noteTexts[plant.id] || '';
  const setText = value => setNoteTexts(previous => ({ ...previous, [plant.id]: value }));
  const [editing, setEditing] = useState(null), [editText, setEditText] = useState('');
  const [page, setPage] = useState(null), [error, setError] = useState(''), [pending, setPending] = useState(false), [open, setOpen] = useState(false); const lock = useRef(false), alive = useRef(true);
  const [loading, setLoading] = useState(false); const loadVersion = useRef(0);
  const uncertain = store.hasPending('notes:' + plant.id);
  useEffect(() => { store.holdRefresh('notes-' + plant.id, !!text || !!editing); }, [store, plant.id, text, editing]);
  useEffect(() => () => store.holdRefresh('notes-' + plant.id, false), [store, plant.id]);
  useEffect(() => () => { alive.current = false; }, []);
  const load = async (more = false, rebase = false) => {
    const version = ++loadVersion.current; setLoading(true); setError('');
    const index = rebase && editing ? page?.items.findIndex(note => note.id === editing.id) ?? -1 : -1;
    const offset = rebase && index >= 100 ? Math.floor(index / 100) * 100 : more ? page.items.length : 0;
    try { const result = await store.notes(plant.id, offset); if (alive.current && version === loadVersion.current) {
      setPage(previous => rebase && offset ? { ...previous, total: result.total, items: previous.items.map(note => result.items.find(current => current.id === note.id) || note) } : ({ ...result, items: more ? Array.from(new Map([...previous.items, ...result.items].map(note => [note.id, note])).values()) : result.items }));
      if (rebase && editing) { const current = result.items.find(note => note.id === editing.id); if (current) setEditing(current); else setError('Заметка отсутствует на этой странице или удалена. Текст сохранён в форме.'); }
    } } catch (failure) { if (alive.current && version === loadVersion.current) setError(plantError(failure)); }
    finally { if (alive.current && version === loadVersion.current) setLoading(false); }
  };
  async function mutate(action, note) {
    if (lock.current || loading || (action === 'add' && !text.trim())) return; lock.current = true; ++loadVersion.current; setLoading(false); setPending(true); setError('');
    try {
      await store.note(plant.id, action, action === 'add' ? text : editText, note);
      if (!alive.current) return;
      if (action === 'add') setText('');
      setEditing(null);
      if (open && !(action === 'delete' && plant.notesCount <= 4)) await load();
      else { setPage(null); setOpen(false); }
    }
    catch (failure) { if (alive.current) setError(plantError(failure)); }
    finally { lock.current = false; if (alive.current) setPending(false); }
  }
  return <PlantNotes notes={open && page ? page.items : plant.notes} total={open && page ? page.total : plant.notesCount}
    timezone={state.settings?.timezone} pending={pending || loading} locked={uncertain}
    text={text} setText={setText} onAdd={!readOnly && !editing && (() => mutate('add'))}
    onEdit={!readOnly && !editing && (note => { setEditing(note); setEditText(note.text); })}
    onDelete={!readOnly && !editing && (note => mutate('delete', note))}
    onExpand={expanded => { setOpen(expanded); if (expanded && !loading) void load(); }}>
    {loading && <p role='status'>Загружаем заметки…</p>}
    {open && page && page.items.length < page.total && <button className='btn btnToggle' disabled={loading || pending}
      onClick={() => void load(true)}>Показать ещё заметки</button>}
    {editing && <div className='notesAdd'>
      <textarea autoFocus className='input' aria-label='Текст заметки' value={editText} disabled={pending || uncertain} onChange={event => setEditText(event.target.value)} />
      <button className='btn btnSubmit' disabled={pending || loading || !editText.trim()} onClick={() => mutate('edit', editing)}>Сохранить изменения заметки</button>
      <button className='btn btnToggle' disabled={pending || uncertain} onClick={() => setEditing(null)}>Отмена</button>
    </div>}
    {error && <p className='formError' role='alert'>{error} {uncertain ? 'Повторите исходное действие с прежними данными.' :
      <button className='btn btnToggle' disabled={loading || pending} onClick={() => void load(false, true)}>Загрузить актуальные заметки</button>}</p>}
  </PlantNotes>;
}
function CollectionPagination({ store, state }) {
  const sentinel = useRef(null);
  const automatic = typeof IntersectionObserver === 'function';
  const available = !state.loading && state.nextOffset < state.total;
  const observe = automatic && available && !state.loadingMore && !state.moreError;
  useEffect(() => {
    if (!observe || !sentinel.current) return;
    let active = true;
    const observer = new IntersectionObserver(entries => {
      if (active && entries.some(entry => entry.isIntersecting)) void store.load(true);
    }, { rootMargin: '600px 0px' });
    observer.observe(sentinel.current);
    return () => { active = false; observer.disconnect(); };
  }, [store, observe, state.nextOffset, state.view]);
  if (state.loadingMore) return <p className='startMessage' role='status'>Загружаем…</p>;
  if (state.moreError) return <div>
    <p className='formError' role='alert'>{plantError(state.moreError)}</p>
    <button className='btn btnToggle' onClick={() => { void store.load(true); }}>Повторить дозагрузку</button>
  </div>;
  if (!available) return null;
  return automatic ? <div ref={sentinel} style={{ height: 1 }} aria-hidden='true' />
    : <button className='btn btnToggle' onClick={() => { void store.load(true); }}>Показать ещё</button>;
}

function Collection({ isWishlist = false }) {
  const { store, state, photos, care, analytics } = useSqlPlants(), add = useForm(isWishlist), editor = useForm(isWishlist); const layout = usePlantGridLayout();
  const [showArchive, setShowArchive] = useState(false), [archiveTab, setArchiveTab] = useState('sold'), [wishTrash, setWishTrash] = useState(false), [sellingPlant, setSellingPlant] = useState(null), [feedback, setFeedback] = useState('');
  const view = isWishlist ? wishTrash ? 'wishlistTrash' : 'wishlist' : showArchive ? archiveTab === 'sold' ? 'sold' : 'trash' : 'collection';
  const showTrash = view === 'trash' || view === 'wishlistTrash', showSold = view === 'sold', query = store.queryFor(view), currentView = state.view === view;
  const items = currentView ? state.items : [];
  useEffect(() => {
    setSearch(store.queryFor(view).search);
    const resumed = store.resumeCollection();
    void store.select(view).then(() => { if (resumed && !state.settings) void store.start(); });
  // Settings may arrive during the first list request; they do not switch sections.
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [view, store]);
  const [statisticsPlant, setStatisticsPlant] = useState(null);
  const [salesPeriod, setSalesPeriod] = useState(() => store.summaryDateFilter.period || (store.summaryDateFilter.from ? 'custom' : 'all'));
  const [salesRange, setSalesRange] = useState(() => store.summaryDateFilter.from ? store.summaryDateFilter : null);
  const [search, setSearch] = useState(''), [addOpen, setAddOpen] = useState(false), [error, setError] = useState(''), [pending, setPending] = useState(new Set());
  const [conflict, setConflict] = useState(null); const busy = useRef(new Set()), draftId = useRef(idempotencyKey()), queryPatch = useRef(null);
  const createPhotoSlot = 'create-photo:' + (isWishlist ? 'wishlist' : 'collection');
  editor.locked = !!editor.editingId && (store.hasPending('plant:' + editor.editingId) || photos.has(editor.editingId)) && !pending.has(editor.editingId);
  const changeQuery = (patch, target = view) => { if (!queryPatch.current) { queryPatch.current = {}; Promise.resolve().then(() => { const value = queryPatch.current; queryPatch.current = null; void store.setQuery(value, target); }); } Object.assign(queryPatch.current, patch); };
  useEffect(() => { const timer = setTimeout(() => { if (state.view === view && search !== store.query.search) void store.setQuery({ search }); }, 250); return () => clearTimeout(timer); }, [search, store, state.view, view]);
  async function run(slot, work) { if (busy.current.has(slot)) return false; busy.current.add(slot); setPending(new Set(busy.current)); setError(''); setConflict(null); try { await work(); return true; } catch (failure) { if (failure.code !== 'photo_paused') { setError(plantError(failure)); setConflict(['revision_conflict', 'watering_cycle_conflict'].includes(failure.code) && slot !== 'create' ? slot : null); } return false; } finally { busy.current.delete(slot); setPending(new Set(busy.current)); } }
  const unsupported = () => Promise.reject(new ApiError(0, 'unavailable'));
  const revision = id => items.find(plant => plant.id === id).revision;
  const lifecycle = (id, action, body = {}, version = revision(id)) => store.lifecycle(id, action, body, version);
  const record = (id, command, version = revision(id)) => store.care(id, command, version);
  const removeCare = (id, type, at) => record(id, operativeDelete(items.find(plant => plant.id === id), type, at));
  const finishAdd = () => { add.cancelEdit(); draftId.current = idempotencyKey(); setAddOpen(false); };
  const cancelAdd = async () => {
    if (!photos.has(createPhotoSlot) || await run('create', () => photos.cancel(createPhotoSlot))) finishAdd();
  };
  const submitAdd = async event => {
    event.preventDefault();
    const fields = fieldsFromDraft(add.draft, isWishlist);
    const saved = await run('create', () => {
      if (photos.has(createPhotoSlot)) return photos.resume(createPhotoSlot, add.showProgress);
      if (add.photoInput) return photos.save(createPhotoSlot, add.photoInput, { fields: { ...fields, isWishlisted: isWishlist } }, add.showProgress);
      return store.create(fields, draftId.current, isWishlist);
    });
    if (saved) finishAdd();
  };
  if (photos.has(createPhotoSlot)) add.cancelUpload = () => run('cancel-photo:' + createPhotoSlot, async () => { await photos.cancel(createPhotoSlot); add.clearPhoto(); });
  add.cancellingUpload = pending.has('cancel-photo:' + createPhotoSlot);
  if (editor.editingId && photos.has(editor.editingId)) editor.cancelUpload = () => run('cancel-photo:' + editor.editingId, async () => { await photos.cancel(editor.editingId); editor.clearPhoto(); });
  editor.cancellingUpload = pending.has('cancel-photo:' + editor.editingId);
  editor.discard = async () => {
    const id = editor.editingId;
    if (!photos.has(id) || await run(id, () => photos.cancel(id))) editor.cancelEdit();
  };
  const saveEdit = async (id, wishlist) => {
    const base = editor.base.current;
    const changes = editor.changes();
    let version = base.revision;
    if (editor.photoInput || photos.has(id)) {
      if (store.hasPending('plant:' + id)) throw new ApiError(409, 'pending_mutation');
      const plant = await photos.save(id, editor.photoInput, { parent: base }, editor.showProgress);
      editor.acceptPhoto(plant);
      version = base.revision + 1;
    }
    if (!wishlist && editor.draft.hasSale) {
      await lifecycle(id, 'sale', { soldAt: editor.draft.soldAt, salePrice: editor.draft.salePrice, fields: changes }, version);
    } else await store.patch(id, changes, version);
  };
  const actions = { handleDeletePlant: id => lifecycle(id, 'trash'), restorePlant: id => lifecycle(id, 'restore'), permanentlyDeletePlant: unsupported,
    handleWaterPlant: id => record(id, { kind: 'water' }),
    handleFertilizePlant: record,
    saveSoilCheck: (id, command, version) => record(id, command, version),
    deleteWateringEntry: (id, log, at) => removeCare(id, 'watering', at),
    deleteFertilizingEntry: (id, log, at) => removeCare(id, 'fertilizing', at),
    deleteSoilCheck: (id, at) => removeCare(id, 'soilCheck', at),
    acquireWish: id => lifecycle(id, 'acquire'), cancelSale: (id, version) => lifecycle(id, 'cancel-sale', {}, version ?? revision(id)),
    saveWish: id => saveEdit(id, true),
    savePlant: id => saveEdit(id, false),
    togglePinPlant: (id, current) => store.patch(id, { pinned: !current }, state.items.find(plant => plant.id === id).revision),
    toggleHidePlant: (id, current) => store.patch(id, { hidden: !current }, state.items.find(plant => plant.id === id).revision),
    toggleNeedReplant: (id, current) => store.patch(id, { replanted: !current }, state.items.find(plant => plant.id === id).revision),
  };
  const prefs = state.settings?.preferences || {}, columns = (isWishlist ? prefs.wishlistGridColumns : prefs.plantsGridColumns) || 4, compact = !isWishlist && columns === 8;
  const visible = compact ? layout.compactColumns || 4 : Math.min(Math.max(columns, layout.regularColumns[0]), layout.regularColumns.at(-1));
  const preference = patch => { void run('preferences', () => store.preferences(patch)); };
  return <><div className='mainBlock plantsPage'><PlantsToolbar count={currentView ? state.total : undefined} careDueCount={state.navigation?.attention} isWishlist={isWishlist} trashCount={state.navigation?.wishlistTrash ?? (showTrash && currentView ? state.total : undefined)} showArchive={showArchive} setShowArchive={!isWishlist ? value => { setShowArchive(value); if (value) setArchiveTab('sold'); } : undefined} showSold={showSold} trashSortOnly={showTrash} onAdd={() => { setError(''); setAddOpen(true); }}
    onShowAll={() => { setShowArchive(false); setWishTrash(false); void store.setQuery({ hidden: 'visible', needsReplant: false, due: false }, isWishlist ? 'wishlist' : 'collection'); }}
    searchQuery={search} setSearchQuery={setSearch} sortMode={query.sort} sortPending={!showSold && !showTrash && pending.has('preferences')} sortDirection={query.direction || defaultDirection(query.sort)}
    setSortMode={(sort, direction = defaultDirection(sort)) => {
      if (showSold || showTrash) changeQuery({ sort, direction });
      else preference(isWishlist ? { wishlistSortMode: sort, wishlistSortDirection: direction } : { plantsSortMode: sort, plantsSortDirection: direction });
    }}
    showOnlyHidden={query.hidden === 'only'} setShowOnlyHidden={value => changeQuery({ hidden: value ? 'only' : 'visible' }, 'collection')}
    showOnlyNeedReplant={query.needsReplant} setShowOnlyNeedReplant={value => changeQuery({ needsReplant: value }, 'collection')} showOnlyCheckDue={query.due} setShowOnlyCheckDue={value => changeQuery({ due: value }, 'collection')}
    showTrash={showTrash} setShowTrash={value => { if (isWishlist) setWishTrash(value); }}
    gridColumns={compact && layout.compactColumns ? 8 : visible} regularColumns={layout.regularColumns} compactColumns={layout.compactColumns} setGridColumns={value => preference(isWishlist ? { wishlistGridColumns: value } : { plantsGridColumns: value })} mobileCompact={!isWishlist && (prefs.plantsMobileCompact || false)} setMobileCompact={value => preference({ plantsMobileCompact: value })} />
    {!isWishlist && showArchive && <div className='archiveTabs' role='group' aria-label='Разделы архива'><button className='btn filterChip' aria-pressed={archiveTab === 'sold'} onClick={() => setArchiveTab('sold')}>Проданные{state.navigation && ' (' + state.navigation.sold + ')'}</button><button className='btn filterChip' aria-pressed={archiveTab === 'trash'} onClick={() => setArchiveTab('trash')}>Корзина{state.navigation && ' (' + state.navigation.trash + ')'}</button></div>}
    {showSold && <>
      <div className='careAnalyticsFilters'>
        <PeriodSelect label='Период финансов' value={salesPeriod} options={['7', '30', '90', '365', 'all']} custom
          onChange={value => {
            setSalesPeriod(value);
            if (value !== 'custom') { setSalesRange(null); void store.setSummaryFilter(value === 'all' ? {} : { period: value }); }
          }} />
        {salesPeriod === 'custom' && <DateRange initial={salesRange} onApply={range => { setSalesRange(range); void store.setSummaryFilter(range); }} />}
      </div>
      {(salesPeriod !== 'custom' || salesRange) && <SalesSummary serverSummary={state.summary} loading={state.summaryLoading}
        error={state.summaryError ? analyticsError(state.summaryError) : ''} onRetry={() => { void store.loadSummary(); }} />}
    </>}
    {statisticsPlant && <SqlPlantAnalyticsDialog plant={store.entity(statisticsPlant.plant.id) || statisticsPlant.plant} initialTab={statisticsPlant.tab}
      analytics={analytics} store={store} care={care} timezone={state.settings?.timezone} onClose={() => setStatisticsPlant(null)} />}
    {feedback && <p role='status'>{feedback}</p>}
    {error && <p className='formError' role='alert'>{error}</p>}
    {store.pendingOperations().map(operation => <button className='btn btnToggle' key={operation.slot} disabled={pending.has(operation.id || operation.slot)} onClick={async () => { if (await run(operation.id || operation.slot, () => store.replay(operation.slot))) { if (editor.editingId === operation.id) editor.cancelEdit(); if (operation.slot === 'create:' + draftId.current) { add.cancelEdit(); setAddOpen(false); draftId.current = idempotencyKey(); } } }}>Повторить незавершённое {operation.id ? 'действие' : 'создание'}</button>)}
    {photos.slots().filter(slot => !(slot === createPhotoSlot && addOpen) && slot !== editor.editingId).map(slot => <div key={slot}>
      <button className='btn btnToggle' type='button' disabled={pending.has(slot)} onClick={() => { void run(slot, () => photos.resume(slot)); }}>Продолжить сохранение фотографии</button>
      <button className='btn btnToggle' type='button' disabled={pending.has(slot)} onClick={() => { void run(slot, () => photos.cancel(slot)); }}>Отменить загрузку</button>
    </div>)}
    {conflict && <button className='btn btnToggle' onClick={async () => { try { if (conflict === 'preferences') { await store.refreshSettings(); setError('Настройки обновлены. Повторите нужное действие.'); } else { const plant = await store.detail(conflict); if (editor.editingId === conflict) editor.rebase(plant); setError('Актуальная версия загружена. Введённые поля сохранены; проверьте их перед сохранением.'); } setConflict(null); } catch (failure) { setError(plantError(failure)); } }}>Загрузить актуальное состояние</button>}
    {sellingPlant && <PlantSaleDialog plant={sellingPlant} formatError={plantError} fieldsDisabled={store.hasPending('plant:' + sellingPlant.id) && !pending.has(sellingPlant.id)} onClose={() => setSellingPlant(null)} onReload={async () => { setSellingPlant(await store.detail(sellingPlant.id)); }} onSave={async fields => { let failure; const saved = await run(sellingPlant.id, async () => { try { await lifecycle(sellingPlant.id, 'sale', fields, sellingPlant.revision); } catch (error) { failure = error; throw error; } }); if (failure) throw failure; return saved; }} />}
    {addOpen && <ModalDialog labelledBy='addPlantTitle' isBusy={pending.has('create')} onClose={cancelAdd}>
      <h2 id='addPlantTitle'>{isWishlist ? 'Добавить в вишлист' : 'Добавить растение'}</h2>
      {photos.has(createPhotoSlot) && !add.draft.name ? <div>
        {error && <p className='formError' role='alert'>{error}</p>}
        <button className='btn btnToggle' disabled={pending.has('create')} onClick={submitAdd}>Продолжить создание с фотографией</button>
        <button className='btn btnToggle' disabled={pending.has('create')} onClick={cancelAdd}>Отмена</button>
      </div> : (() => {
        const props = { onSubmit: submitAdd, onCancel: cancelAdd, fieldsDisabled: photos.has(createPhotoSlot) || store.hasPending('create:' + draftId.current), isSubmitting: pending.has('create') || add.cancellingUpload, error };
        return isWishlist ? <WishlistForm form={add} {...props} /> : <PlantForm photoForm={add} name={add.draft.name} acquiredAt={add.draft.acquiredAt} onNameChange={value => add.setField('name', value)} onDateChange={value => add.setField('acquiredAt', value)} isProcessingPhoto={add.isProcessingPhoto} showWateringSettings {...props} />;
      })()}
    </ModalDialog>}
    {state.loading && <p className='startMessage'>Загружаем ваши растения…</p>}
    {state.error && <p className='formError' role='alert'>{plantError(state.error)} <button className='btn btnToggle' onClick={() => { void store.start(); }}>Повторить загрузку</button></p>}
    {currentView && !state.loading && !state.error && !items.length && <p className='startMessage' role='status'>{showTrash ? 'Корзина пуста.' : showSold ? 'Здесь будут отображаться проданные растения' : search || query.hidden === 'only' || query.needsReplant || query.due ? 'Нет растений с учётом выбранных фильтров.' : isWishlist ? 'Добавьте первое растение в вишлист!' : 'Добавьте первое растение!'}</p>}
    {showTrash && isWishlist && <p className='wishlistHint'>Удалённые желания остаются в корзине до окончательного удаления. Их можно восстановить.</p>}
    <div className={`plantListWrap plantListWrap--columns-${visible} ${compact ? 'plantListWrap--compact' : ''} ${!isWishlist && prefs.plantsMobileCompact ? 'plantListWrap--mobile-compact' : ''}`} role='list' aria-label={isWishlist ? 'Вишлист' : 'Растения'}>
      {items.map(plant => isWishlist ? <WishlistCard key={plant.id} plant={plant} actions={actions} editor={editor} isTrash={showTrash} isPending={pending.has(plant.id)} onAcquired={() => setFeedback('Перемещение выполнено.')} runAction={work => run(plant.id, work)} /> : <PlantCard key={plant.id} plant={plant} actions={actions} editor={editor} onStatistics={plant => setStatisticsPlant({ plant, tab: 'statistics' })} onArchive={plant => setStatisticsPlant({ plant, tab: 'history' })} wateringForecast={displayForecast(plant)} timezone={state.settings?.timezone} notesPanel={<Notes plant={plant} readOnly={showSold || showTrash} />} isTrash={showTrash} isPending={pending.has(plant.id)} onSale={() => { if (store.hasPending('plant:' + plant.id)) setError('Сначала повторите незавершённое действие.'); else setSellingPlant(plant); }} runAction={work => run(plant.id, work)} />)}
    </div>
    {currentView && <CollectionPagination store={store} state={state} />}
  </div><ScrollToTop /><Footer /></>;
}
