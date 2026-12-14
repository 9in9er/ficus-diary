import { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import { useAuth } from '../hooks/useAuth';
import { PlantApi, PlantStore, userFields } from '../api/plants';
import { ApiError, idempotencyKey } from '../api/client';
import { errorText } from './SqlApp';
import PlantCard from '../components/PlantCard';
import PlantForm from '../components/PlantForm';
import PlantsToolbar from '../components/PlantsToolbar';
import ModalDialog from '../components/ModalDialog';
import ScrollToTop from '../components/ScrollToTop';
import Footer from '../components/Footer';
import usePlantGridLayout from '../hooks/usePlantGridLayout';
import { formatDate } from '../utils/plantDates';
import { useLocation } from 'react-router-dom';
import WishlistCard from '../components/WishlistCard';
import WishlistForm from '../components/WishlistForm';
import PlantSaleDialog from '../components/PlantSaleDialog';
import SalesSummary from '../components/SalesSummary';
import { CareApi, CareStore } from '../api/care';
import { displayForecast, operativeDelete, useAccountDay } from './carePresentation';
const Context = createContext(null);
export const useSqlPlants = () => useContext(Context);
export function plantError(error) {
  return ({ pending_mutation: 'Результат предыдущего запроса неизвестен. Повторите его с прежними данными перед изменением формы.', plant_quota: 'Достигнут лимит растений.', note_quota: 'Достигнут лимит заметок. Существующие записи сохранены.', note_budget: 'Достигнут общий лимит текста заметок.', watering_cycle_conflict: 'Цикл полива изменился. Обновите данные и откройте проверку заново.', care_entry_unavailable: 'Запись недоступна для удаления. Обновите историю.', care_history_version_mismatch: 'Обновите приложение перед записью ухода.', revision_conflict: 'Растение изменилось в другой вкладке. Ваши данные сохранены. Загрузите актуальное состояние перед новым сохранением.', unavailable: 'Действие будет подключено на следующем этапе.' })[error?.code] || errorText(error);
}
function Provider({ children, client, identity, initialView = 'collection', initialCare = false }) {
  const [store] = useState(() => new PlantStore(new PlantApi(client), initialView, !initialCare));
  const [startOnMount] = useState(!initialCare);
  const [care] = useState(() => new CareStore(new CareApi(client), () => store.reconcileCare()));
  const [state, setState] = useState(null);
  const [noteTexts, setNoteTexts] = useState({});
  const previous = useRef(identity);
  useEffect(() => {
    const unsubscribe = store.subscribe(setState);
    if (startOnMount) void store.start();
    return () => { unsubscribe(); care.dispose(); store.dispose(); };
  }, [store, care, startOnMount]);
  useEffect(() => client.registerCache(() => setNoteTexts({})), [client]);
  const refresh = useCallback(() => { if (care.active) void care.load(); else void store.refresh(); }, [care, store]);
  useEffect(() => { if (previous.current !== identity) { previous.current = identity; refresh(); } }, [identity, refresh]);
  useAccountDay(state?.settings?.timezone, refresh);
  return <Context.Provider value={{ store, state, care, noteTexts, setNoteTexts }}>{state ? children : <p>Загружаем коллекцию…</p>}</Context.Provider>;
}
export function SqlPlantDomain({ children }) {
  const { apiClient, user } = useAuth();
  const { pathname } = useLocation();
  return apiClient ? <Provider key={user.id} client={apiClient} identity={user}
    initialView={pathname === '/wishlist' ? 'wishlist' : 'collection'} initialCare={pathname === '/care'}>{children}</Provider>
    : <p>Проверяем сессию…</p>;
}
export default function SqlPlantsPage({ isWishlist = false }) { const shared = useContext(Context), { apiClient, user } = useAuth(); const page = <Collection key={isWishlist ? 'wishlist' : 'collection'} isWishlist={isWishlist} />; return shared ? page : apiClient ? <Provider key={user.id} client={apiClient} identity={user} initialView={isWishlist ? 'wishlist' : 'collection'}>{page}</Provider> : <p>Проверяем сессию…</p>; }
const blank = () => ({ name: '', acquiredAt: '', price: '', description: '', links: '', wateringSettings: { mode: 'smart' } });
export function fieldsFromDraft(draft, wishlist = false) { return { name: draft.name, acquiredAt: draft.acquiredAt || null, price: draft.price === '' ? null : draft.price, description: draft.description, links: draft.links.split('\n').map(link => link.trim()).filter(Boolean), ...(!wishlist ? { wateringSettings: draft.wateringSettings } : {}) }; }
const draftFromPlant = plant => ({ name: plant.name, acquiredAt: plant.acquiredAt ?? '', price: plant.price ?? '', description: plant.description ?? '', links: plant.links.join('\n'), wateringSettings: plant.wateringSettings || { mode: 'smart' }, wateringLog: plant.wateringLog, hasSale: !!plant.soldAt, soldAt: plant.soldAt || '', salePrice: plant.salePrice ?? '' });
function useForm(wishlist = false) {
  const { store } = useSqlPlants(); const draftKey = useRef(idempotencyKey());
  const [draft, setDraft] = useState(blank); const base = useRef(null); const [editingId, setEditingId] = useState(null);
  const dirty = useRef(new Set());
  useEffect(() => { const key = draftKey.current; return () => store.holdRefresh(key, false); }, [store]);
  const changes = () => userFields(Object.fromEntries(Object.entries(fieldsFromDraft(draft, wishlist)).filter(([key]) => dirty.current.has(key))), base.current);
  return { draft, editingId, base, isPhotoReady: true, isProcessingPhoto: false, photoError: '',
    setField: (key, value) => { dirty.current.add(key); store.holdRefresh(draftKey.current, true); setDraft(previous => ({ ...previous, [key]: value })); },
    changes,
    rebase: plant => { const changed = Object.fromEntries([...dirty.current].map(key => [key, draft[key]])); base.current = plant; setDraft({ ...draftFromPlant(plant), ...changed }); },
    startEdit: plant => { dirty.current.clear(); store.holdRefresh(draftKey.current, true); base.current = plant; setEditingId(plant.id); setDraft(draftFromPlant(plant)); },
    cancelEdit: () => { dirty.current.clear(); base.current = null; setEditingId(null); setDraft(blank()); store.holdRefresh(draftKey.current, false); },
  };
}
function Notes({ plant, readOnly = false }) {
  const { store, noteTexts, setNoteTexts } = useSqlPlants(); const text = noteTexts[plant.id] || '';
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
    if (lock.current || loading) return; lock.current = true; ++loadVersion.current; setLoading(false); setPending(true); setError('');
    try { await store.note(plant.id, action, action === 'add' ? text : editText, note); if (!alive.current) return; if (action === 'add') setText(''); setEditing(null); if (open) await load(); }
    catch (failure) { if (alive.current) setError(plantError(failure)); }
    finally { lock.current = false; if (alive.current) setPending(false); }
  }
  const editForm = !readOnly && editing && <div className='notesAdd'><textarea aria-label='Текст заметки' value={editText} disabled={pending || uncertain} onChange={event => setEditText(event.target.value)} /><button disabled={pending || loading} onClick={() => mutate('edit', editing)}>Сохранить изменения заметки</button><button disabled={pending || uncertain} onClick={() => setEditing(null)}>Отмена</button></div>;
  const render = (note, full = false) => <li className='notesItem' key={note.id}><div><div className='notesText'>{note.text}</div><div className='notesDate'>{formatDate(note.createdAt)}</div>{!readOnly && (!open || full) && <button disabled={pending} onClick={() => { setEditing(note); setEditText(note.text); }}>Редактировать заметку</button>}</div>{!readOnly && (!open || full) && <button className='btn btnDelete' aria-label='Удалить заметку' disabled={pending} onClick={() => mutate('delete', note)}>✖</button>}</li>;
  const feedback = error && <p className='formError' role='alert'>{error} {uncertain ? 'Повторите исходное действие с прежними данными.' : <button disabled={loading || pending} onClick={() => { void load(false, true); }}>Загрузить актуальные заметки</button>}</p>;
  return <div className='notesBlock'>{!readOnly && <div className='notesAdd'><textarea className='input notesInput' aria-label='Новая заметка' placeholder='Новая заметка...' value={text} disabled={pending || uncertain} onChange={event => setText(event.target.value)} /><button className='btn btnSubmit' aria-label='Сохранить заметку' disabled={pending || !text.trim()} onClick={() => mutate('add')}>↩</button></div>}
    {!plant.notesCount && <p className='notesEmpty'>Пока нет заметок.</p>}<ul className='notesList'>{plant.notes.map(note => render(note))}</ul>
    {plant.notesCount > 0 && <button className='btn' disabled={loading || pending} onClick={() => { setOpen(true); void load(); }}>Все заметки ({plant.notesCount})</button>}
    {!open && <>{editForm}{feedback}</>}
    {open && <ModalDialog labelledBy={'notes-' + plant.id} isBusy={pending} onClose={() => setOpen(false)}><h2 id={'notes-' + plant.id}>Заметки: {plant.name}</h2>{editForm}<ul className='notesList'>{page?.items.map(note => render(note, true))}</ul>{loading && <p>Загружаем заметки…</p>}{feedback}{page && page.items.length < page.total && <button disabled={loading || pending} onClick={() => { void load(true); }}>Показать ещё заметки</button>}<button disabled={pending} onClick={() => setOpen(false)}>Закрыть</button></ModalDialog>}
  </div>;
}
function Collection({ isWishlist = false }) {
  const { store, state } = useSqlPlants(), add = useForm(isWishlist), editor = useForm(isWishlist); const layout = usePlantGridLayout();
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
  const [search, setSearch] = useState(''), [addOpen, setAddOpen] = useState(false), [error, setError] = useState(''), [pending, setPending] = useState(new Set());
  const [conflict, setConflict] = useState(null); const busy = useRef(new Set()), draftId = useRef(idempotencyKey()), queryPatch = useRef(null);
  editor.locked = !!editor.editingId && store.hasPending('plant:' + editor.editingId) && !pending.has(editor.editingId);
  const changeQuery = patch => { if (!queryPatch.current) { queryPatch.current = {}; Promise.resolve().then(() => { const value = queryPatch.current; queryPatch.current = null; void store.setQuery(value, view); }); } Object.assign(queryPatch.current, patch); };
  useEffect(() => { const timer = setTimeout(() => { if (state.view === view && search !== store.query.search) void store.setQuery({ search }); }, 250); return () => clearTimeout(timer); }, [search, store, state.view, view]);
  async function run(slot, work) { if (busy.current.has(slot)) return false; busy.current.add(slot); setPending(new Set(busy.current)); setError(''); setConflict(null); try { await work(); return true; } catch (failure) { setError(plantError(failure)); setConflict(['revision_conflict', 'watering_cycle_conflict'].includes(failure.code) ? slot : null); return false; } finally { busy.current.delete(slot); setPending(new Set(busy.current)); } }
  const unsupported = () => Promise.reject(new ApiError(0, 'unavailable'));
  const revision = id => items.find(plant => plant.id === id).revision;
  const lifecycle = (id, action, body = {}, version = revision(id)) => store.lifecycle(id, action, body, version);
  const record = (id, command, version = revision(id)) => store.care(id, command, version);
  const removeCare = (id, type, at) => record(id, operativeDelete(items.find(plant => plant.id === id), type, at));
  const actions = { handleDeletePlant: id => lifecycle(id, 'trash'), restorePlant: id => lifecycle(id, 'restore'), permanentlyDeletePlant: unsupported,
    handleWaterPlant: id => record(id, { kind: 'water' }),
    handleFertilizePlant: id => record(id, { kind: 'fertilize' }),
    saveSoilCheck: (id, command, version) => record(id, command, version),
    deleteWateringEntry: (id, log, at) => removeCare(id, 'watering', at),
    deleteFertilizingEntry: (id, log, at) => removeCare(id, 'fertilizing', at),
    deleteSoilCheck: (id, at) => removeCare(id, 'soilCheck', at),
    acquireWish: id => lifecycle(id, 'acquire'), cancelSale: (id, version) => lifecycle(id, 'cancel-sale', {}, version ?? revision(id)),
    saveWish: id => store.patch(id, editor.changes(), editor.base.current.revision),
    savePlant: id => editor.draft.hasSale ? lifecycle(id, 'sale', { soldAt: editor.draft.soldAt, salePrice: editor.draft.salePrice, fields: editor.changes() }, editor.base.current.revision) : store.patch(id, editor.changes(), editor.base.current.revision),
    togglePinPlant: (id, current) => store.patch(id, { pinned: !current }, state.items.find(plant => plant.id === id).revision),
    toggleHidePlant: (id, current) => store.patch(id, { hidden: !current }, state.items.find(plant => plant.id === id).revision),
    toggleNeedReplant: (id, current) => store.patch(id, { replanted: !current }, state.items.find(plant => plant.id === id).revision),
  };
  const prefs = state.settings?.preferences || {}, columns = (isWishlist ? prefs.wishlistGridColumns : prefs.plantsGridColumns) || 4, compact = !isWishlist && columns === 8;
  const visible = compact ? layout.compactColumns || 4 : Math.min(Math.max(columns, layout.regularColumns[0]), layout.regularColumns.at(-1));
  const preference = patch => { void run('preferences', () => store.preferences(patch)); };
  return <><div className='mainBlock plantsPage'><PlantsToolbar count={currentView ? state.total : undefined} careDueCount={0} isWishlist={isWishlist} trashCount={showTrash && currentView ? state.total : undefined} showArchive={showArchive} setShowArchive={!isWishlist ? setShowArchive : undefined} showSold={showSold} trashSortOnly={showTrash} onAdd={() => { setError(''); setAddOpen(true); }}
    onShowAll={() => { setShowArchive(false); setWishTrash(false); void store.setQuery({ hidden: 'visible', needsReplant: false, due: false }, isWishlist ? 'wishlist' : 'collection'); }}
    searchQuery={search} setSearchQuery={setSearch} sortMode={query.sort} setSortMode={value => showSold ? changeQuery({ sort: value }) : preference(isWishlist ? { wishlistSortMode: value } : { plantsSortMode: value })}
    showOnlyHidden={query.hidden === 'only'} setShowOnlyHidden={value => { if (!showTrash && !showSold) changeQuery({ hidden: value ? 'only' : 'visible' }); }}
    showOnlyNeedReplant={query.needsReplant} setShowOnlyNeedReplant={value => { if (!showTrash && !showSold) changeQuery({ needsReplant: value }); }} showOnlyCheckDue={query.due} setShowOnlyCheckDue={value => { if (!showTrash && !showSold) changeQuery({ due: value }); }}
    showTrash={showTrash} setShowTrash={value => { if (isWishlist) setWishTrash(value); }}
    gridColumns={compact && layout.compactColumns ? 8 : visible} regularColumns={layout.regularColumns} compactColumns={layout.compactColumns} setGridColumns={value => preference(isWishlist ? { wishlistGridColumns: value } : { plantsGridColumns: value })} mobileCompact={!isWishlist && (prefs.plantsMobileCompact || false)} setMobileCompact={value => preference({ plantsMobileCompact: value })} />
    {!isWishlist && showArchive && <div className='archiveTabs' role='group' aria-label='Разделы архива'><button className='btn filterChip' aria-pressed={archiveTab === 'sold'} onClick={() => setArchiveTab('sold')}>Проданные</button><button className='btn filterChip' aria-pressed={archiveTab === 'trash'} onClick={() => setArchiveTab('trash')}>Корзина</button></div>}
    {showSold && <SalesSummary sqlMode serverSummary={state.summary} loading={state.summaryLoading} error={state.summaryError ? plantError(state.summaryError) : ''} onRetry={() => { void store.loadSummary(); }} />}
    <p className='wishlistHint'>Фото и расширенная статистика будут подключены на следующих этапах. Окончательное удаление недоступно.</p>
    {feedback && <p role='status'>{feedback}</p>}
    {error && <p className='formError' role='alert'>{error}</p>}
    {store.pendingOperations().map(operation => <button key={operation.slot} disabled={pending.has(operation.id || operation.slot)} onClick={async () => { if (await run(operation.id || operation.slot, () => store.replay(operation.slot))) { if (editor.editingId === operation.id) editor.cancelEdit(); if (operation.slot === 'create:' + draftId.current) { add.cancelEdit(); setAddOpen(false); draftId.current = idempotencyKey(); } } }}>Повторить незавершённое {operation.id ? 'действие' : 'создание'}</button>)}
    {conflict && <button onClick={async () => { try { if (conflict === 'preferences') { await store.refreshSettings(); setError('Настройки обновлены. Повторите нужное действие.'); } else { const plant = await store.detail(conflict); if (editor.editingId === conflict) editor.rebase(plant); setError('Актуальная версия загружена. Введённые поля сохранены; проверьте их перед сохранением.'); } setConflict(null); } catch (failure) { setError(plantError(failure)); } }}>Загрузить актуальное состояние</button>}
    {sellingPlant && <PlantSaleDialog sqlMode plant={sellingPlant} formatError={plantError} fieldsDisabled={store.hasPending('plant:' + sellingPlant.id) && !pending.has(sellingPlant.id)} onClose={() => setSellingPlant(null)} onReload={async () => { setSellingPlant(await store.detail(sellingPlant.id)); }} onSave={async fields => { let failure; const saved = await run(sellingPlant.id, async () => { try { await lifecycle(sellingPlant.id, 'sale', fields, sellingPlant.revision); } catch (error) { failure = error; throw error; } }); if (failure) throw failure; return saved; }} />}
    {addOpen && <ModalDialog labelledBy='addPlantTitle' isBusy={pending.has('create')} onClose={() => setAddOpen(false)}><h2 id='addPlantTitle'>{isWishlist ? 'Добавить в вишлист' : 'Добавить растение'}</h2>{(() => { const props = { onSubmit: async event => { event.preventDefault(); if (await run('create', () => store.create(fieldsFromDraft(add.draft, isWishlist), draftId.current, isWishlist))) { add.cancelEdit(); draftId.current = idempotencyKey(); setAddOpen(false); } }, onCancel: () => setAddOpen(false), photosEnabled: false, fieldsDisabled: store.hasPending('create:' + draftId.current) && !pending.has('create'), isSubmitting: pending.has('create'), error }; return isWishlist ? <WishlistForm form={add} {...props} /> : <PlantForm photoForm={add} name={add.draft.name} acquiredAt={add.draft.acquiredAt} onNameChange={value => add.setField('name', value)} onDateChange={value => add.setField('acquiredAt', value)} showDetails showWateringSettings {...props} />; })()}</ModalDialog>}
    {state.loading && <p className='startMessage'>Загружаем ваши растения…</p>}
    {state.error && <p className='formError' role='alert'>{plantError(state.error)} <button onClick={() => { void store.start(); }}>Повторить загрузку</button></p>}
    {currentView && !state.loading && !state.error && !items.length && <p className='startMessage' role='status'>{showTrash ? 'Корзина пуста.' : showSold ? 'Здесь будут отображаться проданные растения' : search || query.hidden === 'only' || query.needsReplant || query.due ? 'Нет растений с учётом выбранных фильтров.' : isWishlist ? 'Добавьте первое растение в вишлист!' : 'Добавьте первое растение!'}</p>}
    <div className={`plantListWrap plantListWrap--columns-${visible} ${compact ? 'plantListWrap--compact' : ''} ${!isWishlist && prefs.plantsMobileCompact ? 'plantListWrap--mobile-compact' : ''}`} role='list' aria-label={isWishlist ? 'Вишлист' : 'Растения'}>
      {items.map(plant => isWishlist ? <WishlistCard key={plant.id} plant={plant} actions={actions} editor={editor} sqlMode isTrash={showTrash} isPending={pending.has(plant.id)} onAcquired={() => setFeedback('Перемещение выполнено.')} runAction={work => run(plant.id, work)} /> : <PlantCard key={plant.id} plant={plant} actions={actions} editor={editor} sqlMode wateringForecast={displayForecast(plant)} timezone={state.settings?.timezone} notesPanel={<Notes plant={plant} readOnly={showSold || showTrash} />} isTrash={showTrash} noteText='' onNoteTextChange={() => {}} isPending={pending.has(plant.id)} onSale={() => { if (store.hasPending('plant:' + plant.id)) setError('Сначала повторите незавершённое действие.'); else setSellingPlant(plant); }} runAction={work => run(plant.id, work)} />)}
    </div>
    {state.moreError && <p className='formError' role='alert'>{plantError(state.moreError)}</p>}
    {!state.loading && state.nextOffset < state.total && <button className='btn' disabled={state.loadingMore} onClick={() => { void store.load(true); }}>{state.loadingMore ? 'Загружаем…' : state.moreError ? 'Повторить дозагрузку' : 'Показать ещё'}</button>}
  </div><ScrollToTop /><Footer /></>;
}
