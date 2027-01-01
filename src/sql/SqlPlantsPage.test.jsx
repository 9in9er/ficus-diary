import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Routes, Route } from 'react-router-dom';
import { belongs } from '../api/plants';
import { cents } from '../utils/decimalMoney';
import { AuthContext } from '../contexts/AuthContext';
import { SqlApiClient } from '../api/client';
import { resizePlantPhoto } from '../utils/resizePlantPhoto';
jest.mock('../utils/resizePlantPhoto', () => ({ resizePlantPhoto: jest.fn() }));
beforeEach(() => { URL.createObjectURL = jest.fn(() => 'blob:synthetic-photo'); URL.revokeObjectURL = jest.fn(); });
const SqlPlantsPage = require('./SqlPlantsPage').default;
const SqlPlantDomain = require('./SqlPlantsPage').SqlPlantDomain;
const SqlCarePage = require('./SqlCarePage').default;
// Reuse the React19 SVG shim used by existing PlantsToolbar tests.
jest.mock('../i/icons/grid-3-columns.svg', () => ({ ReactComponent: () => <svg /> }));
jest.mock('../i/icons/grid-4-columns.svg', () => ({ ReactComponent: () => <svg /> }));
jest.mock('../i/icons/grid-5-columns.svg', () => ({ ReactComponent: () => <svg /> }));
jest.mock('../i/icons/grid-8-columns.svg', () => ({ ReactComponent: () => <svg /> }));
jest.mock('../i/icons/grid-1-column.svg', () => ({ ReactComponent: () => <svg /> }));
jest.mock('../i/icons/grid-2-columns.svg', () => ({ ReactComponent: () => <svg /> }));
const makePlant = (extra = {}) => ({ id: 'p1', name: 'Фикус', price: '0.00', acquiredAt: '2026-03-29', description: 'original', links: [], revision: 1, photoGeneration: 7, photoKey: 'synthetic-reference', photoThumbKey: 'synthetic-thumbnail-reference', photo: null, pinned: false, hidden: false, replanted: false, isWishlisted: false, soldAt: null, deletedAt: null, salePrice: null, createdAt: null, notes: [], notesCount: 0, wateringLog: [], fertilizingLog: [], soilCheckLog: [], wateringSettings: { mode: 'smart' }, wateringCheckOverride: null, careHistoryRevision: 3, careHistoryVersion: 1, ...extra });
beforeAll(() => Object.defineProperty(globalThis, 'crypto', { configurable: true, value: require('crypto').webcrypto }));
const careForecast = { mode: 'fixed', state: 'today', daysUntilCheck: 0, progress: 100, count: 1, elapsedDays: 1, intervalDays: 1, intervals: [], lastWatering: '2026-12-13T10:00:00.000Z', nextCheck: '2026-12-14T00:00:00.000Z' };

test('collection sentinel loads consecutive pages once, stops on error, and disappears at the end', async () => {
  const original = global.IntersectionObserver;
  const observers = [];
  global.IntersectionObserver = class {
    constructor(callback, options) { this.callback = callback; this.options = options; }
    observe(target) { if (this.options.rootMargin === '600px 0px') { this.target = target; observers.push(this); } }
    disconnect() { this.disconnected = true; }
    unobserve() {}
  };
  const items = Array.from({ length: 151 }, (_, i) => makePlant({ id: `page-${i}`, name: `Fixture ${i}`, photoKey: null, photoThumbKey: null }));
  const s = setup(items);
  const cards = () => within(screen.getByRole('list', { name: 'Растения' })).getAllByRole('listitem');
  const offsets = () => s.transport.mock.calls.filter(([url]) => new URL(url).pathname === '/api/v1/plants').map(([url]) => Number(new URL(url).searchParams.get('offset')));
  const intersect = () => {
    const observer = observers.at(-1);
    observer.callback([{ isIntersecting: true, target: observer.target }]);
    observer.callback([{ isIntersecting: true, target: observer.target }]);
  };
  try {
    await screen.findByRole('listitem', { name: 'Fixture 0' });
    expect(cards()).toHaveLength(50);
    expect(screen.queryByRole('button', { name: 'Показать ещё' })).not.toBeInTheDocument();
    const firstObserver = observers.at(-1);
    act(intersect);
    await waitFor(() => expect(cards()).toHaveLength(100));
    expect(firstObserver.disconnected).toBe(true);
    act(() => firstObserver.callback([{ isIntersecting: true }]));
    expect(offsets()).toEqual([0, 50]);
    s.data.failure = path => path === '/api/v1/plants' ? { ok: false, status: 503, headers: { get: () => null }, json: async () => ({ error: { code: 'unavailable' } }) } : null;
    act(intersect);
    const retry = await screen.findByRole('button', { name: 'Повторить дозагрузку' });
    expect(cards()).toHaveLength(100);
    act(intersect);
    expect(offsets()).toEqual([0, 50, 100]);
    s.data.failure = null;
    fireEvent.click(retry);
    await waitFor(() => expect(cards()).toHaveLength(150));
    act(intersect);
    await waitFor(() => expect(cards()).toHaveLength(151));
    expect(offsets()).toEqual([0, 50, 100, 100, 150]);
    expect(observers.at(-1).disconnected).toBe(true);
    expect(screen.queryByText('Загружаем…')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Показать ещё|Повторить дозагрузку/ })).not.toBeInTheDocument();
  } finally { s.view.unmount(); global.IntersectionObserver = original; }
});

test('without IntersectionObserver the existing manual control loads a page and disappears at the end', async () => {
  const items = Array.from({ length: 51 }, (_, i) => makePlant({ id: `manual-${i}`, name: `Fixture ${i}`, photoKey: null, photoThumbKey: null }));
  setup(items);
  fireEvent.click(await screen.findByRole('button', { name: 'Показать ещё' }));
  await screen.findByRole('listitem', { name: 'Fixture 50' });
  expect(screen.queryByRole('button', { name: 'Показать ещё' })).not.toBeInTheDocument();
});
function setup(items = [makePlant()], wishlist = false, shared = false, initialPath) {
  const data = { items, settings: { timezone: 'UTC', preferences: {}, revision: 1 }, failure: null, bodies: [], draft: null };
  const transport = jest.fn(async (url, options) => {
    const path = new URL(url).pathname, body = typeof options.body === 'string' ? JSON.parse(options.body) : options.body;
    if (options.method !== 'GET') data.bodies.push({ path, ...options, body });
    if (data.failure) { const result = data.failure(path, options); if (result) return result; }
    let result;
    if (path.endsWith('/photo') && options.method === 'GET') return { ok: true, status: 200, blob: async () => new Blob(['synthetic'], { type: 'image/webp' }) };
    else if (path === '/api/v1/photo-drafts') {
      data.draft = makePlant({ ...body, id: 'hidden-draft', photoGeneration: 0, photoKey: null, photoThumbKey: null });
      result = { plant: data.draft, state: 'draft', expiresAt: null };
    } else if (path.endsWith('/photo-uploads')) {
      result = { uploadId: '00000000-0000-4000-8000-000000000001', url: '/api/v1/photo-uploads/00000000-0000-4000-8000-000000000001/content', expiresIn: 300 };
    } else if (path === '/api/v1/photo-uploads/00000000-0000-4000-8000-000000000001/content') {
      result = { uploadId: '00000000-0000-4000-8000-000000000001', state: 'uploaded' };
    } else if (path.endsWith('/prepare')) {
      result = { uploadId: '00000000-0000-4000-8000-000000000001', state: 'prepared' };
    } else if (path.endsWith('/commit')) {
      const id = path.split('/')[4];
      const row = id === data.draft?.id ? data.draft : data.items.find(value => value.id === id);
      Object.assign(row, { photo: null, photoKey: 'synthetic-full', photoThumbKey: 'synthetic-thumb', photoGeneration: row.photoGeneration + 1, revision: row.revision + 1 });
      if (row === data.draft) data.items.push(row);
      result = { plant: row, receipt: { uploadId: '00000000-0000-4000-8000-000000000001', revision: row.revision, photoGeneration: row.photoGeneration } };
    } else if (path === '/api/v1/plants/external-photo') {
      const row = makePlant({ ...body.plant, id: 'external-created', photo: body.photo, photoGeneration: 1, photoKey: null, photoThumbKey: null });
      data.items.push(row);
      result = { id: row.id, revision: row.revision, photoGeneration: row.photoGeneration };
    } else if (path.endsWith('/photo')) {
      const row = data.items.find(value => value.id === path.split('/')[4]);
      Object.assign(row, { photo: body.photo ?? null, photoKey: null, photoThumbKey: null, photoGeneration: row.photoGeneration + 1, revision: row.revision + 1 });
      result = { id: row.id, revision: row.revision, photoGeneration: row.photoGeneration, changed: true };
    } else if (path === '/api/v1/settings') { if (body) { data.settings.preferences = { ...data.settings.preferences, ...body.preferences }; data.settings.revision++; } result = data.settings; }
    else if (path === '/api/v1/care/history') {
      const row = data.items[0];
      result = { items: [{ id: 'archive-event', plantId: row.id, plantName: row.name, plantRevision: row.revision, revision: 1,
        day: '2026-03-20', at: '2026-03-20', type: 'watering', payload: {}, canDelete: true }], cursor: null, historyIncomplete: 0 };
    } else if (path === '/api/v1/care') {
      const active = data.items.filter(plant => belongs(plant, 'collection') && !plant.hidden);
      const params = new URL(url).searchParams;
      const visible = active.filter(plant => plant.name.includes(params.get('search') || ''));
      result = { counts: { today: active.length, attention: active.length, total: active.length, overdue: 0, upcoming: 0, wateredToday: 0 },
        groups: { today: visible.length }, total: visible.length, timezone: 'UTC', asOf: '2026-12-14T10:00:00Z',
        items: visible.slice(Number(params.get('offset')), Number(params.get('offset')) + 50).map(plant => ({
          ...plant, group: 'today', forecast: plant.forecast || careForecast, wateringAt: plant.wateringAt ?? null,
          nextCheck: '2026-12-14', actions: { water: true, check: true, bulkPostpone: true },
        })) };
    } else if (path.endsWith('/care')) {
      const plant = data.items.find(row => row.id === path.split('/')[4]);
      plant.revision++;
      if (body.kind === 'water' || body.water) {
        plant.wateringAt = '2026-12-14T10:00:00.000Z';
        plant.wateringLog = [...plant.wateringLog, plant.wateringAt];
        plant.forecast = { ...careForecast, state: 'soon', daysUntilCheck: 1, progress: 0, elapsedDays: 0 };
      }
      result = { id: plant.id, revision: plant.revision };
    } else if (path === '/api/v1/plants/sales-summary') { const sales=data.items.filter(row=>belongs(row,'sold')), known=sales.filter(row=>row.price!==null), sum=field=>sales.reduce((total,row)=>total+cents(row[field]??'0'),BigInt(0)), decimal=value=>(value/BigInt(100)).toString()+'.'+(value%BigInt(100)).toString().padStart(2,'0'); result=data.summary || {count:sales.length,revenue:decimal(sum('salePrice')),purchase:decimal(sum('price')),difference:decimal(known.reduce((total,row)=>total+cents(row.salePrice??'0')-cents(row.price),BigInt(0))),incomplete:sales.length-known.length,missingSalePrice:sales.filter(row=>row.salePrice===null).length}; }
    else if (path === '/api/v1/plants') { if (body) { data.items.push(makePlant({ ...body, id: 'new' })); result = { id: 'new', revision: 1 }; } else {const params=new URL(url).searchParams, view=params.get('state')==='wishlist'?'wishlist':params.get('state')==='sold'?'sold':params.get('state')==='trash'?params.get('section')==='wishlist'?'wishlistTrash':'trash':'collection', offset=Number(params.get('offset')||0); const rows=data.items.filter(row=>belongs(row,view)&&(!params.get('search')||row.name.includes(params.get('search')))); result = { items: rows.slice(offset,offset+50), total: rows.length, limit: 50, offset, quota: { used: data.items.length, active: data.items.length, limit: 1000 } }; } }
    else if (/\/(acquire|trash|restore|sale)$/.test(path)) {const row=data.items.find(row=>row.id===path.split('/')[4]); if(Number(options.headers['If-Match'])!==row.revision)return {ok:false,status:409,headers:{get:()=>null},json:async()=>({error:{code:'revision_conflict'}})}; const action=path.split('/').at(-1); if(action==='acquire')Object.assign(row,{isWishlisted:false,acquiredAt:'2026-03-29',pinned:false,hidden:false,replanted:false}); if(action==='trash')Object.assign(row,{deletedAt:'2026-12-14T12:00:00Z',pinned:false,hidden:false}); if(action==='restore')row.deletedAt=null; if(action==='sale')Object.assign(row,options.method==='DELETE'?{soldAt:null,salePrice:null,pinned:false,hidden:false}:{...body.fields,soldAt:body.soldAt,salePrice:body.salePrice,pinned:false,hidden:false}); row.revision++; result={id:row.id,revision:row.revision};}
    else if (path.includes('/notes/')) { const note = data.items[0].notes[0]; if (options.method === 'DELETE') { data.items[0].notes = []; data.items[0].notesCount = 0; } else { note.text = body.text; note.revision++; } data.items[0].revision++; result = { id: note.id, revision: note.revision }; }
    else if (path.endsWith('/notes')) { if (body) { data.items[0].notes.push({ id: 'n1', text: body.text, revision: 1, createdAt: '2026-12-14T12:00:00Z' }); data.items[0].notesCount++; data.items[0].revision++; result = { id: 'n1', revision: 1 }; } else result = { items: data.items[0].notes.slice(Number(new URL(url).searchParams.get('offset'))).slice(0, 100), total: data.items[0].notes.length }; }
    else { const index=data.items.findIndex(row=>row.id===path.split('/')[4]); if (body) { data.items[index] = { ...data.items[index], ...body, revision: data.items[index].revision + 1 }; } result = data.items[index]; }
    return { ok: true, status: 200, json: async () => ({ data: JSON.parse(JSON.stringify(result)) }) };
  });
  const client = new SqlApiClient(transport, 'https://localhost:3443'); client.setCsrf('a'.repeat(64));
  const page=shared?<SqlPlantDomain><Routes><Route path='/plants' element={<SqlPlantsPage/>}/><Route path='/wishlist' element={<SqlPlantsPage isWishlist/>}/><Route path='/care' element={<SqlCarePage/>}/></Routes></SqlPlantDomain>:<SqlPlantsPage isWishlist={wishlist}/>;
  const view = render(<MemoryRouter initialEntries={[initialPath || (wishlist?'/wishlist':'/plants')]}><AuthContext.Provider value={{ user: { id: 'local' }, apiClient: client }}>{page}</AuthContext.Provider></MemoryRouter>);
  return { data, transport, client, view };
}
const edit = async () => { await screen.findByRole('listitem', { name: 'Фикус' }); fireEvent.click(screen.getByAltText('menu').closest('button')); fireEvent.click(screen.getByAltText('iconEmojiPencil').closest('button')); return screen.getByRole('form', { name: 'Данные растения' }); };
test('collection care writes by revision and refreshes one card with the server forecast', async () => {
  const s = setup([makePlant({ forecast: careForecast, wateringAt: careForecast.lastWatering, nextCheck: '2026-12-14' })]);
  await screen.findByRole('img', { name: 'Фикус' });
  const reads = () => s.transport.mock.calls.filter(([url, options]) => options.method === 'GET' && new URL(url).pathname.endsWith('/photo'));
  expect(reads()).toHaveLength(1);
  fireEvent.click(await screen.findByRole('button', { name: 'Полить' }));
  await waitFor(() => expect(screen.getByRole('progressbar')).toHaveAttribute('aria-valuenow', '0'));
  expect(s.data.bodies[0]).toMatchObject({ path: '/api/v1/plants/p1/care', body: { kind: 'water' }, headers: { 'If-Match': '1' } });
  expect(s.transport.mock.calls.filter(([url]) => new URL(url).pathname === '/api/v1/plants')).toHaveLength(1);
  expect(reads()).toHaveLength(1);
});
test('direct care route uses server counters and writes atomic check against its original cycle', async () => {
  const s = setup([makePlant({ wateringAt: careForecast.lastWatering }), makePlant({ id: 'hidden', hidden: true })], false, true, '/care');
  const row = await screen.findByRole('listitem', { name: 'Фикус' });
  expect(s.transport.mock.calls.filter(([url]) => !new URL(url).pathname.endsWith('/photo')).map(([url]) => new URL(url).pathname)).toEqual(['/api/v1/care']);
  fireEvent.click(within(row).getByRole('button', { name: 'Проверить грунт' }));
  fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Полить' }));
  await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  expect(s.data.bodies[0]).toMatchObject({ path: '/api/v1/plants/p1/care', body: { kind: 'check', water: true, wateringAt: careForecast.lastWatering } });
  expect(s.transport.mock.calls.filter(([url]) => new URL(url).pathname === '/api/v1/care')).toHaveLength(2);
  fireEvent.click(screen.getByRole('link', { name: 'Мои растения' }));
  await waitFor(() => expect(s.transport.mock.calls.some(([url]) => new URL(url).pathname === '/api/v1/plants')).toBe(true));
});
test('shared card keeps layout and loads the original only when opened', async () => {
  const s = setup();
  const card = await screen.findByRole('listitem', { name: 'Фикус' });
  expect(card).toHaveClass('plantWrap');
  expect(within(card).getByText('Цена покупки: 0 ₽')).toBeInTheDocument();
  const thumb = await within(card).findByRole('img', { name: 'Фикус' });
  expect(thumb).toHaveClass('plantPhoto');
  expect(thumb).toHaveAttribute('loading', 'lazy');
  expect(thumb).toHaveAttribute('src', 'blob:synthetic-photo');
  const variants = () => s.transport.mock.calls.filter(([url]) => new URL(url).pathname.endsWith('/photo')).map(([url]) => new URL(url).searchParams.get('variant'));
  expect(variants()).toEqual(['thumbnail']);
  fireEvent.click(within(card).getByRole('button', { name: 'Увеличить фото: Фикус' }));
  const dialog = screen.getByRole('dialog', { name: 'Фикус' });
  expect(await within(dialog).findByRole('img', { name: 'Фикус' })).toHaveAttribute('src', 'blob:synthetic-photo');
  expect(variants()).toEqual(['thumbnail', 'original']);
  expect(s.transport.mock.calls.every(([url]) => url.startsWith('https://localhost:3443/api/v1/'))).toBe(true);
});
test('empty list has empty collection message and no fake card', async () => { setup([]); expect(await screen.findByText('Добавьте первое растение!')).toBeInTheDocument(); expect(screen.queryAllByRole('listitem')).toHaveLength(0); });
test('creation reuses PlantForm without collection description and links, with watering; a failed creation without photo preserves form', async () => { const s = setup([]); await screen.findByText('Добавьте первое растение!'); fireEvent.click(screen.getByRole('button', { name: 'Добавить растение' })); const form = screen.getByRole('form', { name: 'Данные растения' }); fireEvent.change(within(form).getByLabelText('Название растения'), { target: { value: 'Новый фикус' } }); fireEvent.change(within(form).getByLabelText('Цена покупки, ₽'), { target: { value: '0' } }); expect(form.querySelector('input[type=file]')).toBeInTheDocument();
  s.data.failure = (path, options) => options.method === 'POST' ? { ok: false, status: 429, headers: { get: () => '60' }, json: async () => ({ error: { code: 'plant_quota' } }) } : null;
  fireEvent.submit(form); await screen.findAllByText('Достигнут лимит растений.'); expect(within(form).getByLabelText('Название растения')).toHaveValue('Новый фикус'); expect(within(form).getByLabelText('Цена покупки, ₽')).toHaveValue(0);
  s.data.failure = (path, options) => options.method === 'POST' ? { ok: false, status: 503, headers: { get: () => null }, json: async () => ({ error: { code: 'service_unavailable' } }) } : null; fireEvent.submit(form); await screen.findAllByText('Сервис временно недоступен. Повторите позже.'); expect(within(form).getByLabelText('Название растения')).toBeDisabled(); expect(within(form).getByRole('button', { name: 'Сохранить' })).toBeEnabled(); s.data.failure = null; fireEvent.submit(form); await screen.findByRole('listitem', { name: 'Новый фикус' }); expect(s.data.bodies.at(-1).body.price).toBe('0');
});
test('edit sends only dirty fields with captured revision and leaves photo references untouched', async () => { const s = setup(); const form = await edit(); fireEvent.change(within(form).getByLabelText('Название растения'), { target: { value: 'Алоказия' } }); fireEvent.submit(form); await screen.findByRole('listitem', { name: 'Алоказия' }); expect(s.data.bodies[0].body).toEqual({ name: 'Алоказия' }); expect(s.data.bodies[0].headers['If-Match']).toBe('1'); expect(s.data.items[0].photoGeneration).toBe(7); expect(s.data.items[0].photoKey).toBe('synthetic-reference'); expect(s.data.items[0].description).toBe('original'); expect(s.data.items[0].links).toEqual([]); });
test('conflict keeps draft and rebases only user edits, preserving the other tab description', async () => { const s = setup(); const form = await edit(); fireEvent.change(within(form).getByLabelText('Название растения'), { target: { value: 'Моё имя' } }); s.data.items[0] = makePlant({ revision: 2, description: 'other tab' });
  s.data.failure = (path, options) => options.method === 'PATCH' ? { ok: false, status: 409, headers: { get: () => null }, json: async () => ({ error: { code: 'revision_conflict' } }) } : null;
  fireEvent.submit(form); await screen.findByRole('button', { name: 'Загрузить актуальное состояние' }); expect(within(form).getByLabelText('Название растения')).toHaveValue('Моё имя'); fireEvent.click(screen.getByRole('button', { name: 'Загрузить актуальное состояние' })); await waitFor(() => expect(screen.queryByRole('button', { name: 'Загрузить актуальное состояние' })).toBeNull()); expect(within(form).queryByLabelText('Описание')).toBeNull(); s.data.failure = null; fireEvent.submit(form); await screen.findByRole('listitem', { name: 'Моё имя' }); expect(s.data.bodies.at(-1).body).toEqual({ name: 'Моё имя' }); expect(s.data.items[0].description).toBe('other tab'); expect(s.data.bodies.at(-1).headers['If-Match']).toBe('2');
});
test('watering settings cancel never sends mutation; save uses shared form 1–365 range', async () => { const s = setup(); const form = await edit(); fireEvent.change(within(form).getByLabelText('Прогнозирование проверки грунта'), { target: { value: 'fixed' } }); const interval = within(form).getByLabelText('Интервал проверки, дней'); expect(interval).toHaveAttribute('min','1'); expect(interval).toHaveAttribute('max','365'); fireEvent.change(interval, { target: { value: '365' } }); fireEvent.click(within(form).getByRole('button', { name: 'Отмена' })); expect(s.data.bodies).toHaveLength(0); });
test('new note uses endpoint and compact card updates; all notes are loaded on demand only', async () => { const s = setup(); await screen.findByRole('listitem', { name: 'Фикус' }); await screen.findByRole('img', { name: 'Фикус' }); expect(s.transport.mock.calls.some(([url]) => url.includes('/notes'))).toBe(false); fireEvent.change(screen.getByLabelText('Новая заметка'), { target: { value: 'Синтетическая заметка' } }); fireEvent.click(screen.getByRole('button', { name: 'Сохранить заметку' })); await screen.findByText('Синтетическая заметка'); await waitFor(() => expect(screen.getByLabelText('Новая заметка')).toHaveValue('')); expect(screen.queryByText(/Показать все заметки/)).toBeNull();
  expect(s.transport.mock.calls.some(([url]) => url.includes('/notes?'))).toBe(false);
  expect(s.transport.mock.calls.filter(([url, options]) => options.method === 'GET' && new URL(url).pathname.endsWith('/photo'))).toHaveLength(1);
});
test.each([0, 1, 3, 4, 20, 105])('shows three previews and requests older notes only when expanded (%i)', async total => {
  const notes = Array.from({ length: total }, (_, i) => ({ id: 'n' + i, text: 'Запись ' + i,
    revision: 1, createdAt: new Date(Date.UTC(2026, 11, 16) - i * 60000).toISOString() }));
  const s = setup([makePlant({ notes: notes.slice(0, 3), notesCount: total })]);
  const card = await screen.findByRole('listitem', { name: 'Фикус' });
  expect(card.querySelectorAll('.notesItem')).toHaveLength(Math.min(3, total));
  expect(card.querySelector('.notesInput')).toHaveAttribute('rows', '1');
  expect(screen.queryByText('Редактировать заметку')).toBeNull();
  expect(s.transport.mock.calls.some(([url]) => url.includes('/notes'))).toBe(false);
  if (total <= 3) { expect(card.querySelector('summary')).toBeNull(); return; }
  s.data.items[0].notes = notes;
  fireEvent.click(screen.getByText('Показать все заметки (' + (total - 3) + ')')); await waitFor(() => expect(s.transport.mock.calls.some(([url]) => url.includes('/notes?limit=100&offset=0'))).toBe(true));
  await screen.findByText('Запись 3');
  if (total > 100) {
    fireEvent.click(await screen.findByText('Показать ещё заметки'));
    await screen.findByText('Запись 104');
    expect(s.transport.mock.calls.some(([url]) => url.includes('/notes?limit=100&offset=100'))).toBe(true);
  }
  expect(card.querySelectorAll('.notesItem')).toHaveLength(total);
});
test('opening a card menu does not prefetch statistics or call legacy APIs', async () => { const s = setup(); await screen.findByRole('listitem', { name: 'Фикус' }); expect(screen.getByRole('button', { name: 'Полить' })).toBeEnabled(); fireEvent.click(screen.getByAltText('menu').closest('button')); expect(screen.getByRole('button', { name: 'Статистика ухода' })).toBeEnabled(); expect(s.transport.mock.calls.some(([url]) => url.endsWith('/statistics'))).toBe(false); expect(s.data.bodies).toHaveLength(0); });
test('all filter controls coalesce into one global request and do not show trash warning', async () => { const s = setup([makePlant({ photoKey: null })]); await screen.findByRole('listitem', { name: 'Фикус' }); fireEvent.click(screen.getByRole('button', { name: 'Скрытые' })); await waitFor(() => expect(s.transport).toHaveBeenCalledTimes(3)); expect(s.transport.mock.calls[2][0]).toContain('hidden=only'); expect(screen.queryByText('Корзина будет подключена на следующем этапе.')).toBeNull(); fireEvent.click(screen.getByRole('button', { name: /Все растения/ })); await waitFor(() => expect(s.transport).toHaveBeenCalledTimes(4)); });
test('logout invalidation immediately removes all visible account data', async () => { const s = setup(); await screen.findByRole('listitem', { name: 'Фикус' }); s.view.unmount(); s.client.invalidate(); expect(screen.queryByText('Фикус')).toBeNull(); });
test('SQL grid and mobile compact controls persist preferences through the shared toolbar', async () => { const s = setup(); await screen.findByRole('listitem', { name: 'Фикус' }); await screen.findByRole('img', { name: 'Фикус' }); fireEvent.click(screen.getByRole('button', { name: /Компактные:/ })); await waitFor(() => expect(screen.getByRole('list', { name: 'Растения' })).toHaveClass('plantListWrap--compact')); expect(s.data.settings.preferences.plantsGridColumns).toBe(8); fireEvent.click(screen.getByRole('button', { name: 'Компактный вид: 2 карточки в ряду' })); await waitFor(() => expect(screen.getByRole('list', { name: 'Растения' })).toHaveClass('plantListWrap--mobile-compact')); expect(s.data.settings.preferences.plantsMobileCompact).toBe(true); expect(screen.getByRole('button', { name: 'Архив' })).toBeEnabled(); expect(s.transport.mock.calls.filter(([url, options]) => options.method === 'GET' && new URL(url).pathname.endsWith('/photo'))).toHaveLength(1); });
test('legacy note text survives conflict and explicit revision reload before individual edit/delete', async () => { const note = { id: 'n1', revision: 1, createdAt: '2026-12-14T12:00:00Z', text: 'x'.repeat(5000) }; const s = setup([makePlant({ notes: [note], notesCount: 1 })]); await screen.findByRole('listitem', { name: 'Фикус' }); fireEvent.click(screen.getByRole('button', { name: 'Редактировать заметку' })); expect(screen.getByLabelText('Текст заметки')).toHaveValue('x'.repeat(5000)); fireEvent.change(screen.getByLabelText('Текст заметки'), { target: { value: 'Сокращённый текст' } }); s.data.items[0].notes[0] = { ...note, revision: 2, text: 'other tab' };
  s.data.failure = (path, options) => path.includes('/notes/') && options.method === 'PATCH' ? { ok: false, status: 409, headers: { get: () => null }, json: async () => ({ error: { code: 'revision_conflict' } }) } : null;
  fireEvent.click(screen.getByRole('button', { name: 'Сохранить изменения заметки' })); await screen.findByRole('button', { name: 'Загрузить актуальные заметки' }); expect(screen.getByLabelText('Текст заметки')).toHaveValue('Сокращённый текст'); fireEvent.click(screen.getByRole('button', { name: 'Загрузить актуальные заметки' })); await waitFor(() => expect(screen.getByRole('button', { name: 'Сохранить изменения заметки' })).toBeEnabled()); s.data.failure = null; fireEvent.click(screen.getByRole('button', { name: 'Сохранить изменения заметки' })); await waitFor(() => expect(screen.queryByLabelText('Текст заметки')).toBeNull()); expect(s.data.bodies.at(-1).headers['If-Match']).toBe('2'); expect(s.data.items[0].notes[0].text).toBe('Сокращённый текст'); fireEvent.click(screen.getByRole('button', { name: 'Удалить заметку' })); await screen.findByText('Пока нет заметок.'); expect(s.data.bodies.at(-1).method).toBe('DELETE');
});
test('identity recreation is inert and verified background refresh waits for an unsaved note', async () => {
  const s = setup([makePlant({ photoKey: null })]);
  await screen.findByRole('listitem', { name: 'Фикус' });
  const rerender = verified => s.view.rerender(<MemoryRouter><AuthContext.Provider
    value={{ user: { id: 'local' }, apiClient: s.client, verified }}><SqlPlantsPage /></AuthContext.Provider></MemoryRouter>);
  rerender(undefined);
  expect(s.transport).toHaveBeenCalledTimes(2);
  fireEvent.change(screen.getByLabelText('Новая заметка'), { target: { value: 'Черновик' } });
  rerender({ focus: true });
  expect(screen.getByLabelText('Новая заметка')).toHaveValue('Черновик');
  expect(s.transport).toHaveBeenCalledTimes(2);
  fireEvent.change(screen.getByLabelText('Новая заметка'), { target: { value: '' } });
  await waitFor(() => expect(s.transport).toHaveBeenCalledTimes(4));
});
test('wishlist uses shared card/form and its own preferences without reading other sections',async()=>{const s=setup([makePlant({isWishlisted:true,price:'1500–2000 ₽'})],true); await screen.findByRole('listitem',{name:'Фикус'}); expect(s.transport.mock.calls.filter(([url])=>new URL(url).pathname==='/api/v1/plants').every(([url])=>url.includes('state=wishlist'))).toBe(true); expect(screen.queryByLabelText('Новая заметка')).toBeNull(); fireEvent.click(screen.getByRole('button',{name:'Действия с растением'})); fireEvent.click(screen.getByRole('button',{name:'Редактировать'})); const form=screen.getByRole('form',{name:'Данные растения в вишлисте'}); expect(form.querySelector('input[type=file]')).toBeInTheDocument(); expect(within(form).getByLabelText('Примерная цена')).toHaveValue('1500–2000 ₽'); fireEvent.change(within(form).getByLabelText('Описание'),{target:{value:'wish edited'}}); fireEvent.submit(form); await waitFor(()=>expect(screen.queryByRole('form')).toBeNull()); expect(s.data.bodies[0].body).toEqual({description:'wish edited'}); fireEvent.change(screen.getByLabelText('Сортировать растения'),{target:{value:'name'}}); await waitFor(()=>expect(s.data.settings.preferences.wishlistSortMode).toBe('name')); expect(s.data.settings.preferences.plantsSortMode).toBeUndefined();});
test('wishlist create preserves raw price and independent grid preference',async()=>{const s=setup([],true); await screen.findByText('Добавьте первое растение в вишлист!'); fireEvent.click(screen.getByRole('button',{name:'Добавить в вишлист'})); const form=screen.getByRole('form',{name:'Данные растения в вишлисте'}); fireEvent.change(within(form).getByLabelText('Название растения'),{target:{value:'Желание'}}); fireEvent.change(within(form).getByLabelText('Примерная цена'),{target:{value:'0'}}); fireEvent.submit(form); await screen.findByRole('listitem',{name:'Желание'}); expect(s.data.bodies[0].body).toMatchObject({isWishlisted:true,price:'0'}); fireEvent.click(screen.getByRole('button',{name:/Крупные: 2/})); await waitFor(()=>expect(s.data.settings.preferences.wishlistGridColumns).toBe(2)); expect(s.data.settings.preferences.plantsGridColumns).toBeUndefined();});
test('shared lifecycle UI preserves one ID through acquire/sale/trash/restore/cancel and uses server summary',async()=>{const s=setup([makePlant({isWishlisted:true,price:'0.10'})],true,true); await screen.findByRole('listitem',{name:'Фикус'}); fireEvent.click(screen.getByRole('button',{name:'Уже у меня'})); await screen.findByText('Перемещение выполнено.'); expect(screen.queryByRole('listitem',{name:'Фикус'})).toBeNull(); fireEvent.click(screen.getByRole('link',{name:'Мои растения'})); await screen.findByRole('listitem',{name:'Фикус'}); fireEvent.click(screen.getByAltText('menu').closest('button')); fireEvent.click(screen.getByRole('button',{name:'Продано'})); const sale=screen.getByRole('dialog',{name:'Продажа растения'}); fireEvent.change(within(sale).getByLabelText('Цена продажи, ₽'),{target:{value:'0.30'}}); fireEvent.change(within(sale).getByLabelText('Дата продажи'),{target:{value:'2026-03-29'}}); fireEvent.click(within(sale).getByRole('button',{name:'Отметить проданным'})); await waitFor(()=>expect(screen.queryByRole('dialog')).toBeNull()); fireEvent.click(screen.getByRole('button',{name:'Архив'})); await screen.findByRole('listitem',{name:'Фикус'}); await waitFor(()=>expect(within(screen.getByRole('region',{name:'Сводка продаж'})).getByText('0,3 ₽')).toBeInTheDocument()); fireEvent.click(screen.getByAltText('menu').closest('button')); fireEvent.click(screen.getByAltText('iconEmojiWastebasket').closest('button')); await waitFor(()=>expect(screen.queryByRole('listitem',{name:'Фикус'})).toBeNull()); fireEvent.click(screen.getByRole('button',{name:'Корзина'})); await screen.findByRole('listitem',{name:'Фикус'}); expect(screen.getByRole('button',{name:'Удалить растение навсегда'})).toBeDisabled();
  expect(screen.queryByText(/Цена продажи|Дата продажи|Разница:/)).toBeNull();
  expect(screen.getByText('Цена покупки: 0,1 ₽')).toBeInTheDocument(); fireEvent.click(screen.getByRole('button',{name:'Восстановить растение'})); await screen.findByText('Корзина пуста.'); fireEvent.click(screen.getByRole('button',{name:'Проданные'})); await screen.findByRole('listitem',{name:'Фикус'}); expect(s.data.items[0].soldAt).toBe('2026-03-29'); fireEvent.click(screen.getByAltText('menu').closest('button')); fireEvent.click(screen.getByRole('button',{name:'Отменить продажу'})); fireEvent.click(screen.getByRole('button',{name:'Вернуть в коллекцию'})); await waitFor(()=>expect(screen.queryByRole('listitem',{name:'Фикус'})).toBeNull()); fireEvent.click(screen.getByRole('button',{name:/Все растения/})); await screen.findByRole('listitem',{name:'Фикус'}); expect(s.data.items[0]).toMatchObject({id:'p1',price:'0.10',salePrice:null,soldAt:null,photoKey:'synthetic-reference',photoGeneration:7}); expect(s.transport.mock.calls.filter(([url,options])=>new URL(url).pathname==='/api/v1/settings'&&options.method==='GET')).toHaveLength(1);});
test('wishlist trash restore keeps wishlist flag and blocks permanent delete',async()=>{const s=setup([makePlant({isWishlisted:true,soldAt:'2026-03-29'})],true); await screen.findByRole('listitem',{name:'Фикус'}); fireEvent.click(screen.getByRole('button',{name:'Действия с растением'})); fireEvent.click(screen.getByRole('button',{name:'Удалить'})); await screen.findByText('Добавьте первое растение в вишлист!'); fireEvent.click(screen.getByRole('button',{name:'Корзина'})); await screen.findByRole('listitem',{name:'Фикус'}); expect(screen.getByRole('button',{name:'Удалить навсегда'})).toBeDisabled(); fireEvent.click(screen.getByRole('button',{name:'Восстановить'})); await screen.findByText('Корзина пуста.'); fireEvent.click(screen.getByRole('button',{name:/Все желания/})); await screen.findByRole('listitem',{name:'Фикус'}); expect(s.data.items[0]).toMatchObject({id:'p1',isWishlisted:true,soldAt:'2026-03-29',deletedAt:null}); expect(s.data.bodies.every(row=>row.method!=='DELETE')).toBe(true);});
test('sale network error preserves and locks exact fields; manual retry retains key',async()=>{const s=setup([makePlant({photoKey:null})]); await screen.findByRole('listitem',{name:'Фикус'}); fireEvent.click(screen.getByAltText('menu').closest('button')); fireEvent.click(screen.getByRole('button',{name:'Продано'})); const sale=screen.getByRole('dialog',{name:'Продажа растения'}); fireEvent.change(within(sale).getByLabelText('Цена продажи, ₽'),{target:{value:'0.10'}}); s.data.failure=(path,options)=>path.endsWith('/sale')&&options.method==='POST'?{ok:false,status:503,headers:{get:()=>null},json:async()=>({error:{code:'service_unavailable'}})}:null; fireEvent.click(within(sale).getByRole('button',{name:'Отметить проданным'})); await within(sale).findByRole('alert'); expect(within(sale).getByLabelText('Цена продажи, ₽')).toHaveValue(0.1); expect(within(sale).getByLabelText('Цена продажи, ₽')).toBeDisabled(); s.data.failure=null; fireEvent.click(within(sale).getByRole('button',{name:'Отметить проданным'})); await waitFor(()=>expect(screen.queryByRole('dialog')).toBeNull()); expect(s.data.bodies[0].headers['Idempotency-Key']).toBe(s.data.bodies[1].headers['Idempotency-Key']); expect(s.data.bodies[1].body.salePrice).toBe('0.10');});
test('sale revision conflict retains input and explicitly reloads before retry',async()=>{const s=setup(); await screen.findByRole('listitem',{name:'Фикус'}); fireEvent.click(screen.getByAltText('menu').closest('button')); fireEvent.click(screen.getByRole('button',{name:'Продано'})); const sale=screen.getByRole('dialog',{name:'Продажа растения'}); fireEvent.change(within(sale).getByLabelText('Цена продажи, ₽'),{target:{value:'0.20'}}); s.data.items[0].revision=2; fireEvent.click(within(sale).getByRole('button',{name:'Отметить проданным'})); await within(sale).findByRole('alert'); expect(within(sale).getByLabelText('Цена продажи, ₽')).toHaveValue(0.2); fireEvent.click(within(sale).getByRole('button',{name:'Загрузить актуальное состояние'})); await within(sale).findByText('Версия обновлена. Проверьте сохранённые поля перед повтором.'); fireEvent.click(within(sale).getByRole('button',{name:'Отметить проданным'})); await waitFor(()=>expect(screen.queryByRole('dialog')).toBeNull()); expect(s.data.bodies.at(-1).headers['If-Match']).toBe('2');});

test('local form saves through the hidden draft, preserves input on failure and releases the preview after retry', async () => {
  const savedCreate = URL.createObjectURL, savedRevoke = URL.revokeObjectURL;
  URL.createObjectURL = jest.fn(() => 'blob:synthetic-preview');
  URL.revokeObjectURL = jest.fn();
  const blob = new Blob(['synthetic'], { type: 'image/webp' });
  resizePlantPhoto.mockResolvedValueOnce(blob);
  try {
    const s = setup([]);
    await screen.findByText('Добавьте первое растение!');
    fireEvent.click(screen.getByRole('button', { name: 'Добавить растение' }));
    const form = screen.getByRole('form', { name: 'Данные растения' });
    fireEvent.change(within(form).getByLabelText('Название растения'), { target: { value: 'Синтетическое фото' } });
    fireEvent.change(within(form).getByLabelText('Фотография растения', { selector: 'input' }), { target: { files: [new File(['fixture'], 'synthetic.webp', { type: 'image/webp' })] } });
    const preview = await within(form).findByRole('img', { name: 'Предпросмотр фотографии' });
    expect(preview).toHaveAttribute('src', 'blob:synthetic-preview');
    s.data.failure = path => path.endsWith('/prepare') ? { ok: false, status: 503, headers: { get: () => null }, json: async () => ({ error: { code: 'unavailable' } }) } : null;
    fireEvent.submit(form);
    await within(form).findByRole('alert');
    expect(s.data.items).toHaveLength(0);
    expect(within(form).getByLabelText('Название растения')).toHaveValue('Синтетическое фото');
    s.data.failure = null;
    fireEvent.submit(form);
    await screen.findByRole('listitem', { name: 'Синтетическое фото' });
    expect(s.data.bodies.map(row => row.path)).toEqual([
      '/api/v1/photo-drafts', '/api/v1/photo-drafts/hidden-draft/photo-uploads', '/api/v1/photo-uploads/00000000-0000-4000-8000-000000000001/content',
      '/api/v1/plants/hidden-draft/photo-uploads/00000000-0000-4000-8000-000000000001/prepare',
      '/api/v1/plants/hidden-draft/photo-uploads/00000000-0000-4000-8000-000000000001/prepare',
      '/api/v1/plants/hidden-draft/photo-uploads/00000000-0000-4000-8000-000000000001/commit',
    ]);
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:synthetic-preview');
  } finally { URL.createObjectURL = savedCreate; URL.revokeObjectURL = savedRevoke; }
});

test('photo observer defers requests and image failures allow explicit recovery after repeated temporary failures', async () => {
  const savedObserver = global.IntersectionObserver;
  const observe = jest.fn(), disconnect = jest.fn();
  const observers = [];
  global.IntersectionObserver = jest.fn(callback => { observers.push(callback); return { observe, disconnect }; });
  try {
    const s = setup();
    const card = await screen.findByRole('listitem', { name: 'Фикус' });
    expect(observe).toHaveBeenCalledWith(card);
    const calls = () => s.transport.mock.calls.filter(([url]) => new URL(url).pathname.endsWith('/photo'));
    expect(calls()).toHaveLength(0);
    act(() => observers.forEach(reveal => reveal([{ isIntersecting: true }])));
    fireEvent.error(await within(card).findByRole('img', { name: 'Фикус' }));
    fireEvent.click(within(card).getByRole('button', { name: 'Повторить' }));
    fireEvent.error(await within(card).findByRole('img', { name: 'Фикус' }));
    fireEvent.click(within(card).getByRole('button', { name: 'Повторить' }));
    await within(card).findByRole('img', { name: 'Фикус' });
    expect(calls()).toHaveLength(3);
  } finally { global.IntersectionObserver = savedObserver; }
});

test('detach from the shared editor uses the photo endpoint and keeps the remaining plant fields', async () => {
  const s = setup();
  const form = await edit();
  fireEvent.click(within(form).getByRole('button', { name: 'Удалить фото' }));
  fireEvent.change(within(form).getByLabelText('Название растения'), { target: { value: 'Другое имя' } });
  fireEvent.submit(form);
  await waitFor(() => expect(screen.queryByRole('form')).toBeNull());
  expect(s.data.bodies[0]).toMatchObject({ method: 'DELETE', path: '/api/v1/plants/p1/photo', body: { photoGeneration: 7 }, headers: { 'If-Match': '1' } });
  expect(s.data.bodies[1]).toMatchObject({ method: 'PATCH', path: '/api/v1/plants/p1', body: { name: 'Другое имя' }, headers: { 'If-Match': '2' } });
  expect(s.data.items[0]).toMatchObject({ photoKey: null, photoThumbKey: null, photoGeneration: 8 });
});

test('opening the archive from a SQL card does not fetch statistics or history until explicitly requested', async () => {
  const s = setup([makePlant({ photoKey: null, wateringLog: ['2026-03-29'] })]);
  const card = await screen.findByRole('listitem', { name: 'Фикус' });
  fireEvent.click(within(card).getByRole('button', { name: /Полив / }));
  const popup = screen.getByRole('dialog', { name: 'История полива' });
  expect(s.transport.mock.calls.some(([url]) => url.includes('/care/history'))).toBe(false);
  fireEvent.click(within(popup).getByRole('button', { name: 'Полная история ухода' }));
  expect(await screen.findByText('20.03.2026')).toBeInTheDocument();
  expect(s.transport.mock.calls.filter(([url]) => url.includes('/care/history')).map(([url]) => new URL(url).searchParams.get('plantId'))).toEqual(['p1']);
  expect(s.transport.mock.calls.some(([url]) => url.includes('/statistics'))).toBe(false);
});

test.each(['off', 'today', 'learning', 'empty'])('uses server soil state and original SVG actions: %s', async state => {
  const forecast = { ...careForecast, state, mode: state === 'off' ? 'off' : 'smart' };
  const s = setup([makePlant({ forecast, wateringSettings: {mode: forecast.mode} })]);
  const card = await screen.findByRole('listitem', {name:'Фикус'});
  for (const [label, file] of [['Полить','droplet'], ['Удобрить','flask-conical']]) {
    expect(within(card).getByRole('button',{name:label}).querySelector('img')).toHaveAttribute('src',file+'.svg');
  }
  expect(!!card.querySelector('.wateringForecast')).toBe(state !== 'off');
  expect(!!card.querySelector('.soilCheckActions')).toBe(state !== 'off');
  const menu = within(card).getByRole('button',{name:'Действия с растением'});
  fireEvent.click(menu);
  expect(within(card).getByTitle('Статистика ухода').querySelector('img')).toHaveAttribute('src','chart-column.svg');
  fireEvent.keyDown(menu,{key:'Escape'});
  expect(menu).toHaveAttribute('aria-expanded','false');
  expect(s.data.bodies).toHaveLength(0);
});

test('care shows both histories and keeps a single pair of primary actions', async () => {
  const at = new Date().toISOString();
  setup([makePlant({ wateringLog: [at], wateringAt: at, fertilizingLog: [at] })], false, true, '/care');
  const row = within(await screen.findByRole('listitem', { name: 'Фикус' }));
  expect(row.getByRole('button', { name: 'Полить' })).toBeEnabled();
  expect(row.getByRole('button', { name: 'Удобрить' })).toBeEnabled();
  fireEvent.click(row.getByRole('button', { name: /Подкормка.*сегодня/ }));
  expect(screen.getByRole('dialog', { name: 'История подкормок' })).toBeInTheDocument();
});

test('returning to care with a retained multi-page dashboard renders before effects subscribe', async () => {
  const items = Array.from({ length: 51 }, (_, i) => makePlant({ id: 'p' + i, name: 'Fixture ' + i, photoKey: null, photoThumbKey: null }));
  setup(items, false, true, '/plants');
  await screen.findByRole('listitem', { name: 'Fixture 0' });
  fireEvent.click(screen.getByRole('link', { name: /Уход/ }));
  await screen.findByRole('group', { name: 'Раздел ухода' });
  await screen.findByRole('listitem', { name: 'Fixture 0' });
  await screen.findByRole('button', { name: 'Показать ещё' });
  fireEvent.click(screen.getByRole('link', { name: 'Мои растения' }));
  await screen.findByRole('listitem', { name: 'Fixture 0' });
  fireEvent.click(screen.getByRole('link', { name: /Уход/ }));
  await screen.findByRole('button', { name: 'Показать ещё' });
  expect(screen.queryByRole('heading', { name: 'Уход' })).not.toBeInTheDocument();
  expect(screen.getByRole('checkbox', { name: 'Выбрать показанные (50)' })).toBeInTheDocument();
});

test('collection forms omit description and links while edits retain both stored fields', async () => {
  const links = ['https://example.invalid/fixture'];
  const s = setup([makePlant({ links })]);
  const form = await edit();
  expect(within(form).queryByText('Описание и ссылки')).toBeNull();
  expect(within(form).queryByLabelText('Описание')).toBeNull();
  fireEvent.change(within(form).getByLabelText('Название растения'), { target: { value: 'Изменённое название' } });
  fireEvent.submit(form);
  await screen.findByRole('listitem', { name: 'Изменённое название' });
  expect(s.data.bodies[0].body).toEqual({ name: 'Изменённое название' });
  expect(s.data.items[0]).toMatchObject({ description: 'original', links });
  fireEvent.click(screen.getByRole('button', { name: 'Добавить растение' }));
  const add = screen.getByRole('form', { name: 'Данные растения' });
  expect(within(add).queryByText('Описание и ссылки')).toBeNull();
  expect(within(add).getByLabelText('Прогнозирование проверки грунта')).toBeInTheDocument();
});

test('wishlist creation retains its published description and link fields', async () => {
  setup([], true);
  fireEvent.click(await screen.findByRole('button', { name: 'Добавить в вишлист' }));
  const form = screen.getByRole('form', { name: 'Данные растения в вишлисте' });
  expect(within(form).getByLabelText('Описание')).toBeInTheDocument();
  expect(within(form).getByLabelText('Ссылки')).toBeInTheDocument();
});

test('collection fertilizer submits one combined care command', async () => {
  const s = setup();
  fireEvent.click(await screen.findByRole('button', { name: 'Удобрить' }));
  await waitFor(() => expect(s.data.bodies).toHaveLength(1));
  expect(s.data.bodies[0]).toMatchObject({ path: '/api/v1/plants/p1/care', body: { kind: 'waterAndFertilize' }, headers: { 'If-Match': '1' } });
});

test.each([
  ['Добавить подкормку к поливу', 'fertilizeWatering'],
  ['Новый полив с подкормкой', 'waterAndFertilize'],
])('care row offers today’s watering or a new one: %s', async (label, kind) => {
  const wateringAt = new Date().toISOString();
  const s = setup([makePlant({ wateringLog: [wateringAt], wateringAt })], false, true, '/care');
  fireEvent.click(await screen.findByRole('button', { name: 'Удобрить' }));
  expect(s.data.bodies).toHaveLength(0);
  fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: label }));
  await waitFor(() => expect(s.data.bodies).toHaveLength(1));
  expect(s.data.bodies[0].body).toEqual(kind === 'fertilizeWatering' ? { kind, wateringAt } : { kind });
});

test('direction survives search and starts a fresh page with the saved criterion', async () => {
  const s = setup();
  await screen.findByRole('listitem', { name: 'Фикус' });
  fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'Фик' } });
  const latest = () => s.transport.mock.calls.map(([url]) => new URL(url)).filter(url => url.pathname === '/api/v1/plants').at(-1).searchParams;
  await waitFor(() => expect(latest().get('search')).toBe('Фик'));
  fireEvent.click(screen.getByRole('button', { name: 'Сортировать по возрастанию' }));
  await waitFor(() => expect(latest().get('direction')).toBe('asc'));
  expect(Object.fromEntries(latest())).toMatchObject({ sort: 'date', search: 'Фик', offset: '0' });
  expect(s.data.settings.preferences.plantsSortDirection).toBe('asc');
});
