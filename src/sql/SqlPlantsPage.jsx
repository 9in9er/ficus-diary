import { createContext, useContext, useEffect, useRef, useState } from 'react';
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
const Context = createContext(null);
export const useSqlPlants = () => useContext(Context);
export function plantError(error) {
  return ({ pending_mutation: 'Результат предыдущего запроса неизвестен. Повторите его с прежними данными перед изменением формы.', plant_quota: 'Достигнут лимит растений.', note_quota: 'Достигнут лимит заметок. Существующие записи сохранены.', note_budget: 'Достигнут общий лимит текста заметок.', revision_conflict: 'Растение изменилось в другой вкладке. Ваши данные сохранены. Загрузите актуальное состояние перед новым сохранением.', unavailable: 'Действие будет подключено на следующем этапе.' })[error?.code] || errorText(error);
}
function Provider({ children, client, identity }) {
  const [store] = useState(() => new PlantStore(new PlantApi(client)));
  const [state, setState] = useState(null);
  const [noteTexts, setNoteTexts] = useState({});
  const previous = useRef(identity);
  useEffect(() => { const unsubscribe = store.subscribe(setState); void store.start(); return () => { unsubscribe(); store.dispose(); }; }, [store]);
  useEffect(() => client.registerCache(() => setNoteTexts({})), [client]);
  useEffect(() => { if (previous.current !== identity) { previous.current = identity; void store.refresh(); } }, [identity, store]);
  return <Context.Provider value={{ store, state, noteTexts, setNoteTexts }}>{state ? children : <p>Загружаем коллекцию…</p>}</Context.Provider>;
}
export default function SqlPlantsPage() { const { apiClient, user } = useAuth(); return apiClient ? <Provider key={user.id} client={apiClient} identity={user}><Collection /></Provider> : <p>Проверяем сессию…</p>; }
const blank = () => ({ name: '', acquiredAt: '', price: '', description: '', links: '', wateringSettings: { mode: 'smart' } });
export function fieldsFromDraft(draft) { return { name: draft.name, acquiredAt: draft.acquiredAt || null, price: draft.price === '' ? null : draft.price, description: draft.description, links: draft.links.split('\n').map(link => link.trim()).filter(Boolean), wateringSettings: draft.wateringSettings }; }
const draftFromPlant = plant => ({ name: plant.name, acquiredAt: plant.acquiredAt ?? '', price: plant.price ?? '', description: plant.description ?? '', links: plant.links.join('\n'), wateringSettings: plant.wateringSettings || { mode: 'smart' }, wateringLog: plant.wateringLog });
function useForm() {
  const { store } = useSqlPlants(); const draftKey = useRef(idempotencyKey());
  const [draft, setDraft] = useState(blank); const base = useRef(null); const [editingId, setEditingId] = useState(null);
  const dirty = useRef(new Set());
  useEffect(() => { const key = draftKey.current; return () => store.holdRefresh(key, false); }, [store]);
  const changes = () => userFields(Object.fromEntries(Object.entries(fieldsFromDraft(draft)).filter(([key]) => dirty.current.has(key))), base.current);
  return { draft, editingId, base, isPhotoReady: true, isProcessingPhoto: false, photoError: '',
    setField: (key, value) => { dirty.current.add(key); store.holdRefresh(draftKey.current, true); setDraft(previous => ({ ...previous, [key]: value })); },
    changes,
    rebase: plant => { const changed = Object.fromEntries([...dirty.current].map(key => [key, draft[key]])); base.current = plant; setDraft({ ...draftFromPlant(plant), ...changed }); },
    startEdit: plant => { dirty.current.clear(); store.holdRefresh(draftKey.current, true); base.current = plant; setEditingId(plant.id); setDraft(draftFromPlant(plant)); },
    cancelEdit: () => { dirty.current.clear(); base.current = null; setEditingId(null); setDraft(blank()); store.holdRefresh(draftKey.current, false); },
  };
}
function Notes({ plant }) {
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
  const editForm = editing && <div className='notesAdd'><textarea aria-label='Текст заметки' value={editText} disabled={pending || uncertain} onChange={event => setEditText(event.target.value)} /><button disabled={pending || loading} onClick={() => mutate('edit', editing)}>Сохранить изменения заметки</button><button disabled={pending || uncertain} onClick={() => setEditing(null)}>Отмена</button></div>;
  const render = (note, full = false) => <li className='notesItem' key={note.id}><div><div className='notesText'>{note.text}</div><div className='notesDate'>{formatDate(note.createdAt)}</div>{(!open || full) && <button disabled={pending} onClick={() => { setEditing(note); setEditText(note.text); }}>Редактировать заметку</button>}</div>{(!open || full) && <button className='btn btnDelete' aria-label='Удалить заметку' disabled={pending} onClick={() => mutate('delete', note)}>✖</button>}</li>;
  const feedback = error && <p className='formError' role='alert'>{error} {uncertain ? 'Повторите исходное действие с прежними данными.' : <button disabled={loading || pending} onClick={() => { void load(false, true); }}>Загрузить актуальные заметки</button>}</p>;
  return <div className='notesBlock'><div className='notesAdd'><textarea className='input notesInput' aria-label='Новая заметка' placeholder='Новая заметка...' value={text} disabled={pending || uncertain} onChange={event => setText(event.target.value)} /><button className='btn btnSubmit' aria-label='Сохранить заметку' disabled={pending || !text.trim()} onClick={() => mutate('add')}>↩</button></div>
    {!plant.notesCount && <p className='notesEmpty'>Пока нет заметок.</p>}<ul className='notesList'>{plant.notes.map(note => render(note))}</ul>
    {plant.notesCount > 0 && <button className='btn' disabled={loading || pending} onClick={() => { setOpen(true); void load(); }}>Все заметки ({plant.notesCount})</button>}
    {!open && <>{editForm}{feedback}</>}
    {open && <ModalDialog labelledBy={'notes-' + plant.id} isBusy={pending} onClose={() => setOpen(false)}><h2 id={'notes-' + plant.id}>Заметки: {plant.name}</h2>{editForm}<ul className='notesList'>{page?.items.map(note => render(note, true))}</ul>{loading && <p>Загружаем заметки…</p>}{feedback}{page && page.items.length < page.total && <button disabled={loading || pending} onClick={() => { void load(true); }}>Показать ещё заметки</button>}<button disabled={pending} onClick={() => setOpen(false)}>Закрыть</button></ModalDialog>}
  </div>;
}
function Collection() {
  const { store, state } = useSqlPlants(), add = useForm(), editor = useForm(); const layout = usePlantGridLayout();
  const [search, setSearch] = useState(''), [addOpen, setAddOpen] = useState(false), [error, setError] = useState(''), [pending, setPending] = useState(new Set());
  const [conflict, setConflict] = useState(null); const busy = useRef(new Set()), draftId = useRef(idempotencyKey()), queryPatch = useRef(null);
  editor.locked = !!editor.editingId && store.hasPending('plant:' + editor.editingId) && !pending.has(editor.editingId);
  const changeQuery = patch => { if (!queryPatch.current) { queryPatch.current = {}; Promise.resolve().then(() => { const value = queryPatch.current; queryPatch.current = null; void store.setQuery(value); }); } Object.assign(queryPatch.current, patch); };
  useEffect(() => { const timer = setTimeout(() => { if (search !== store.query.search) void store.setQuery({ search }); }, 250); return () => clearTimeout(timer); }, [search, store]);
  async function run(slot, work) { if (busy.current.has(slot)) return false; busy.current.add(slot); setPending(new Set(busy.current)); setError(''); setConflict(null); try { await work(); return true; } catch (failure) { setError(plantError(failure)); setConflict(failure.code === 'revision_conflict' ? slot : null); return false; } finally { busy.current.delete(slot); setPending(new Set(busy.current)); } }
  const unsupported = () => Promise.reject(new ApiError(0, 'unavailable'));
  const actions = { handleDeletePlant: unsupported, handleWaterPlant: unsupported, handleFertilizePlant: unsupported,
    savePlant: id => store.patch(id, editor.changes(), editor.base.current.revision),
    togglePinPlant: (id, current) => store.patch(id, { pinned: !current }, state.items.find(plant => plant.id === id).revision),
    toggleHidePlant: (id, current) => store.patch(id, { hidden: !current }, state.items.find(plant => plant.id === id).revision),
    toggleNeedReplant: (id, current) => store.patch(id, { replanted: !current }, state.items.find(plant => plant.id === id).revision),
  };
  const prefs = state.settings?.preferences || {}, columns = prefs.plantsGridColumns || 4, compact = columns === 8;
  const visible = compact ? layout.compactColumns || 4 : Math.min(Math.max(columns, layout.regularColumns[0]), layout.regularColumns.at(-1));
  const preference = patch => { void run('preferences', () => store.preferences(patch)); };
  return <><div className='mainBlock plantsPage'><PlantsToolbar count={state.total} careDueCount={0} archiveAvailable={false} onAdd={() => { setError(''); setAddOpen(true); }}
    searchQuery={search} setSearchQuery={setSearch} sortMode={state.settings?.preferences.plantsSortMode || store.query.sort} setSortMode={value => preference({ plantsSortMode: value })}
    showOnlyHidden={store.query.hidden === 'only'} setShowOnlyHidden={value => changeQuery({ hidden: value ? 'only' : 'visible' })}
    showOnlyNeedReplant={store.query.needsReplant} setShowOnlyNeedReplant={value => changeQuery({ needsReplant: value })} showOnlyCheckDue={store.query.due} setShowOnlyCheckDue={value => changeQuery({ due: value })}
    showTrash={false} setShowTrash={value => { if (value) setError('Корзина будет подключена на следующем этапе.'); }}
    gridColumns={compact && layout.compactColumns ? 8 : visible} regularColumns={layout.regularColumns} compactColumns={layout.compactColumns} setGridColumns={value => preference({ plantsGridColumns: value })} mobileCompact={prefs.plantsMobileCompact || false} setMobileCompact={value => preference({ plantsMobileCompact: value })} />
    <p className='wishlistHint'>Фото, запись ухода, статистика, продажи и корзина будут подключены на следующих этапах.</p>
    {error && <p className='formError' role='alert'>{error}</p>}
    {conflict && <button onClick={async () => { try { if (conflict === 'preferences') { await store.refreshSettings(); setError('Настройки обновлены. Повторите нужное действие.'); } else { const plant = await store.detail(conflict); if (editor.editingId === conflict) editor.rebase(plant); setError('Актуальная версия загружена. Введённые поля сохранены; проверьте их перед сохранением.'); } setConflict(null); } catch (failure) { setError(plantError(failure)); } }}>Загрузить актуальное состояние</button>}
    {addOpen && <ModalDialog labelledBy='addPlantTitle' isBusy={pending.has('create')} onClose={() => setAddOpen(false)}><h2 id='addPlantTitle'>Добавить растение</h2><PlantForm photoForm={add} name={add.draft.name} acquiredAt={add.draft.acquiredAt} onNameChange={value => add.setField('name', value)} onDateChange={value => add.setField('acquiredAt', value)} photosEnabled={false} showDetails showWateringSettings fieldsDisabled={store.hasPending('create:' + draftId.current) && !pending.has('create')} isSubmitting={pending.has('create')} error={error} onCancel={() => setAddOpen(false)} onSubmit={async event => { event.preventDefault(); if (await run('create', () => store.create(fieldsFromDraft(add.draft), draftId.current))) { add.cancelEdit(); draftId.current = idempotencyKey(); setAddOpen(false); } }} /></ModalDialog>}
    {state.loading && <p className='startMessage'>Загружаем ваши растения…</p>}
    {state.error && <p className='formError' role='alert'>{plantError(state.error)} <button onClick={() => { void store.start(); }}>Повторить загрузку</button></p>}
    {!state.loading && !state.error && !state.items.length && <p className='startMessage' role='status'>{search || store.query.hidden === 'only' || store.query.needsReplant || store.query.due ? 'Нет растений с учётом выбранных фильтров.' : 'Добавьте первое растение!'}</p>}
    <div className={`plantListWrap plantListWrap--columns-${visible} ${compact ? 'plantListWrap--compact' : ''} ${prefs.plantsMobileCompact ? 'plantListWrap--mobile-compact' : ''}`} role='list' aria-label='Растения'>
      {state.items.map(plant => <PlantCard key={plant.id} plant={plant} actions={actions} editor={editor} sqlMode notesPanel={<Notes plant={plant} />} noteText='' onNoteTextChange={() => {}} isPending={pending.has(plant.id)} onSale={() => setError('Продажи будут подключены на следующем этапе.')} runAction={work => run(plant.id, work)} />)}
    </div>
    {state.moreError && <p className='formError' role='alert'>{plantError(state.moreError)}</p>}
    {!state.loading && state.nextOffset < state.total && <button className='btn' disabled={state.loadingMore} onClick={() => { void store.load(true); }}>{state.loadingMore ? 'Загружаем…' : state.moreError ? 'Повторить дозагрузку' : 'Показать ещё'}</button>}
  </div><ScrollToTop /><Footer /></>;
}
