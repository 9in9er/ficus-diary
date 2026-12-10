import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import CarePage from './CarePage';
import { executeBulkCare } from '../services/bulkCare';
import { loadCareStatistics } from '../services/careHistory';
import { buildCareModel, planBulkCare } from '../utils/careDashboard';
import { soilActionPatch, wateringPatch } from '../utils/soilChecks.ts';

jest.mock('../hooks/usePlants', () => ({ usePlants: () => mockStore }));
jest.mock('../hooks/useAuth', () => ({ useAuth: () => ({ user: { uid: 'owner' } }) }));
jest.mock('../services/bulkCare', () => ({ executeBulkCare: jest.fn() }));
jest.mock('./PlantPhoto', () => () => null);
let mockStore, refresh;
const fixed = (id, name, interval) => ({ id, name, wateringLog: ['2026-12-01'], wateringSettings: { mode: 'fixed', fixedIntervalDays: interval } });
function update(id, patch) { mockStore.plants = mockStore.plants.map(plant => plant.id === id ? { ...plant, ...patch } : plant); refresh(); }
function renderPage() {
  const view = render(<MemoryRouter initialEntries={['/care']}><CarePage /></MemoryRouter>);
  refresh = () => { mockStore.now = new Date(); mockStore.care = buildCareModel(mockStore.plants, mockStore.now); view.rerender(<MemoryRouter initialEntries={['/care']}><CarePage /></MemoryRouter>); };
  return view;
}
const choose = name => fireEvent.click(screen.getByRole('checkbox', { name: `Выбрать: ${name}` }));
const all = () => fireEvent.click(screen.getByRole('checkbox', { name: /^Выбрать все/ }));
beforeEach(() => {
  jest.useFakeTimers().setSystemTime(new Date(2026, 11, 9, 12));
  mockStore = { plants: [fixed('a', 'Алоказия', 5), fixed('b', 'Бегония', 8), fixed('c', 'Хойя', 12),
    { id: 'off', name: 'Фикус', wateringLog: ['2026-12-03'], wateringSettings: { mode: 'off' } }, { id: 'new', name: 'Алоэ', wateringLog: [] }],
    loadingPlants: false, plantsError: '', now: new Date(), actions: {} };
  mockStore.care = buildCareModel(mockStore.plants, mockStore.now);
  mockStore.actions.handleWaterPlant = jest.fn(async id => update(id, wateringPatch(mockStore.plants.find(plant => plant.id === id), new Date())));
  mockStore.actions.saveSoilCheck = jest.fn(async (id, action) => update(id, soilActionPatch(mockStore.plants.find(plant => plant.id === id), action, new Date())));
  executeBulkCare.mockReset();
  executeBulkCare.mockImplementation(async (_uid, request) => {
    const result = { succeeded: [], skipped: [], failed: [] };
    request.ids.forEach(id => {
      const plant = mockStore.plants.find(item => item.id === id); const plan = planBulkCare(plant, request);
      if (plan.status === 'write') update(id, plan.patch);
      if (['write', 'succeeded'].includes(plan.status)) result.succeeded.push(id); else result.skipped.push({ id, reason: plan.status });
    }); return result;
  });
});
afterEach(() => jest.useRealTimers());

test('default groups and navigation counter use shared forecasts; all mode includes off and learning', () => {
  renderPage();
  expect(screen.getAllByRole('listitem')).toHaveLength(2);
  expect(screen.getByLabelText('Требуют проверки: 2')).toBeInTheDocument();
  expect(screen.getByRole('region', { name: 'Просроченные проверки' })).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Предстоящие', exact: true }));
  expect(screen.getAllByRole('listitem')).toHaveLength(1);
  fireEvent.click(screen.getByRole('button', { name: 'Все растения', exact: true }));
  expect(screen.getAllByRole('listitem')).toHaveLength(5);
  const off = screen.getByRole('listitem', { name: 'Фикус' });
  expect(within(off).getByRole('button', { name: 'Полить' })).toBeEnabled();
  expect(within(off).getByText('Прогнозирование отключено')).toBeInTheDocument();
  expect(within(off).queryByText('Отложить проверку')).not.toBeInTheDocument();
  expect(within(off).queryByRole('button', { name: 'Отложить', exact: true })).not.toBeInTheDocument();
  expect(within(off).queryByRole('button', { name: 'Проверить грунт', exact: true })).not.toBeInTheDocument();
});

test('cards expose one labelled action per operation and preserve the history trigger', () => {
  renderPage();
  const row = within(screen.getByRole('listitem', { name: 'Алоказия' }));
  expect(row.getByRole('button', { name: 'Полить', exact: true })).toHaveTextContent('Полить');
  expect(row.getByRole('button', { name: 'Проверить грунт', exact: true })).toHaveTextContent('Проверить грунт');
  expect(row.getByRole('button', { name: 'Отложить', exact: true })).toHaveTextContent('Отложить');
  expect(row.getByRole('button', { name: 'Статистика ухода', exact: true })).toHaveAttribute('title', 'Статистика ухода');
  expect(row.queryByLabelText('Действия проверки: Алоказия')).not.toBeInTheDocument();
  fireEvent.click(row.getByRole('button', { name: /Полив/ }));
  expect(screen.getByRole('dialog', { name: 'История полива' })).toBeInTheDocument();
});

test('shared header keeps account navigation and active care section without adding plant actions', () => {
  const { container } = renderPage();
  const header = within(container.querySelector('.plantsToolbar'));
  const account = header.getByRole('link', { name: 'Личный кабинет' });
  expect(account).toHaveClass('btnAccount');
  expect(account).toHaveAttribute('href', '/account');
  expect(account.querySelector('svg')).toBeInTheDocument();
  expect(header.getByLabelText('Требуют проверки: 2')).toBeInTheDocument();
  expect(header.getByRole('link', { name: /Уход/ })).toHaveAttribute('aria-current', 'page');
  expect(header.queryByRole('button', { name: 'Добавить растение' })).not.toBeInTheDocument();
});

test('select all is limited to visible search results, has an intermediate state and resets on view changes', () => {
  renderPage(); choose('Алоказия');
  expect(screen.getByRole('checkbox', { name: /^Выбрать все/ })).toBePartiallyChecked();
  fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'бего' } });
  expect(screen.queryByRole('region', { name: 'Массовые действия' })).not.toBeInTheDocument();
  all(); expect(screen.getByRole('button', { name: 'Полить выбранные (1)' })).toBeEnabled();
  fireEvent.click(screen.getByRole('button', { name: 'Все растения', exact: true }));
  expect(screen.queryByRole('region', { name: 'Массовые действия' })).not.toBeInTheDocument();
});

test('summary filters share the main mode, intersect search, and reset selection', () => {
  renderPage(); choose('Алоказия');
  const filters = within(screen.getByRole('group', { name: 'Быстрые фильтры' }));
  const today = filters.getByRole('button', { name: 'Сегодня 1' });
  fireEvent.click(today);
  expect(today).toHaveAttribute('aria-pressed', 'true');
  expect(screen.getByRole('button', { name: 'Требуют внимания', exact: true })).toHaveAttribute('aria-pressed', 'true');
  expect(screen.getAllByRole('listitem')).toHaveLength(1);
  expect(screen.getByRole('listitem', { name: 'Бегония' })).toBeInTheDocument();
  expect(screen.queryByRole('region', { name: 'Массовые действия' })).not.toBeInTheDocument();
  fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'ало' } });
  expect(screen.queryAllByRole('listitem')).toHaveLength(0);
  fireEvent.change(screen.getByRole('searchbox'), { target: { value: '' } });
  fireEvent.click(today);
  expect(screen.getAllByRole('listitem')).toHaveLength(2);
  fireEvent.click(filters.getByRole('button', { name: 'Просрочено 1' }));
  expect(screen.getAllByRole('listitem')).toHaveLength(1);
  fireEvent.click(screen.getByRole('button', { name: 'Все растения', exact: true }));
  expect(filters.getByRole('button', { name: 'Просрочено 1' })).toHaveAttribute('aria-pressed', 'false');
  expect(screen.getAllByRole('listitem')).toHaveLength(5);
});

test('seven-day and watered-today summaries match their counts without changing forecasts', () => {
  mockStore.plants.push(fixed('later', 'Поздняя проверка', 20),
    { ...fixed('watered', 'Политое растение', 5), wateringLog: ['2026-12-09'] });
  mockStore.care = buildCareModel(mockStore.plants, mockStore.now);
  const original = mockStore.care;
  renderPage();
  const filters = within(screen.getByRole('group', { name: 'Быстрые фильтры' }));
  fireEvent.click(filters.getByRole('button', { name: 'В ближайшие 7 дней 2' }));
  expect(screen.getAllByRole('listitem')).toHaveLength(2);
  expect(screen.queryByRole('listitem', { name: 'Поздняя проверка' })).not.toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Предстоящие', exact: true })).toHaveAttribute('aria-pressed', 'true');
  fireEvent.click(filters.getByRole('button', { name: 'Полито сегодня 1' }));
  expect(screen.getAllByRole('listitem')).toHaveLength(1);
  expect(screen.getByRole('listitem', { name: 'Политое растение' })).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Все растения', exact: true })).toHaveAttribute('aria-pressed', 'true');
  expect(mockStore.care).toBe(original);
});

test('a newly hidden selected plant is removed from selection', () => {
  renderPage(); choose('Алоказия');
  act(() => update('a', { hidden: true }));
  expect(screen.queryByRole('region', { name: 'Массовые действия' })).not.toBeInTheDocument();
});

test('individual watering updates the row, counters and due membership immediately', async () => {
  renderPage(); fireEvent.click(within(screen.getByRole('listitem', { name: 'Алоказия' })).getByRole('button', { name: 'Полить' }));
  await waitFor(() => expect(screen.queryByRole('listitem', { name: 'Алоказия' })).not.toBeInTheDocument());
  expect(mockStore.actions.handleWaterPlant).toHaveBeenCalledWith('a', undefined, true);
  expect(mockStore.care.counts.wateredToday).toBe(1); expect(mockStore.care.counts.attention).toBe(1);
});

test.each(['check', 'postpone'])('reuses the existing %s dialog and applies its result', async kind => {
  renderPage(); const row = screen.getByRole('listitem', { name: 'Алоказия' });
  fireEvent.click(within(row).getByRole('button', { name: kind === 'check' ? 'Проверить грунт' : 'Отложить', exact: true }));
  const dialog = screen.getByRole('dialog');
  if (kind === 'check') fireEvent.click(within(dialog).getByLabelText('Влажный, поливать рано'));
  fireEvent.click(within(dialog).getByRole('button', { name: kind === 'check' ? 'Сохранить проверку' : 'Отложить проверку', exact: true }));
  await waitFor(() => expect(screen.queryByRole('listitem', { name: 'Алоказия' })).not.toBeInTheDocument());
  expect(mockStore.actions.saveSoilCheck).toHaveBeenCalledWith('a', expect.objectContaining({ kind }), true);
});

test('failed individual save stays visible and prevents duplicate taps while pending', async () => {
  let reject;
  mockStore.actions.handleWaterPlant.mockImplementation(() => new Promise((_resolve, fail) => { reject = fail; }));
  renderPage(); const button = within(screen.getByRole('listitem', { name: 'Алоказия' })).getByRole('button', { name: 'Полить' });
  fireEvent.click(button); fireEvent.click(button); expect(button).toBeDisabled(); expect(mockStore.actions.handleWaterPlant).toHaveBeenCalledTimes(1);
  await act(async () => reject(new Error('offline')));
  expect(screen.getByRole('alert')).toHaveTextContent('Не удалось сохранить полив'); expect(button).toBeEnabled();
  expect(screen.getByRole('listitem', { name: 'Алоказия' })).toBeInTheDocument();
});

test('mass watering requires confirmation, uses one timestamp and clears selection after success', async () => {
  renderPage(); all(); fireEvent.click(screen.getByRole('button', { name: 'Полить выбранные (2)' }));
  expect(executeBulkCare).not.toHaveBeenCalled();
  expect(screen.getByRole('dialog')).toHaveTextContent('для 2 растений');
  fireEvent.click(screen.getByRole('button', { name: 'Подтвердить полив' }));
  await waitFor(() => expect(executeBulkCare).toHaveBeenCalledTimes(1));
  const request = executeBulkCare.mock.calls[0][1];
  expect(request.ids).toEqual(['a', 'b']); expect(mockStore.plants[0].wateringLog.at(-1)).toBe(request.at); expect(mockStore.plants[1].wateringLog.at(-1)).toBe(request.at);
  expect(await screen.findByText('Нет актуальных проверок на сегодня.')).toBeInTheDocument();
});

test('partial errors keep failed plants selected and retry uses the original operation time', async () => {
  executeBulkCare.mockImplementationOnce(async (_uid, request) => { update('a', wateringPatch(mockStore.plants[0], new Date(request.at))); return { succeeded: ['a'], skipped: [], failed: ['b'] }; });
  renderPage(); all(); fireEvent.click(screen.getByRole('button', { name: 'Полить выбранные (2)' })); fireEvent.click(screen.getByRole('button', { name: 'Подтвердить полив' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Не сохранено: 1');
  expect(screen.getByRole('checkbox', { name: 'Выбрать: Бегония' })).toBeChecked();
  fireEvent.click(screen.getByRole('button', { name: 'Повторить для 1' }));
  await waitFor(() => expect(executeBulkCare).toHaveBeenCalledTimes(2));
  expect(executeBulkCare.mock.calls[1][1]).toMatchObject({ at: executeBulkCare.mock.calls[0][1].at, ids: ['b'] });
});

test('mass postponement counts eligible plants and preserves later dates, off modes and missing forecasts', async () => {
  renderPage(); fireEvent.click(screen.getByRole('button', { name: 'Все растения', exact: true })); all();
  fireEvent.click(screen.getByRole('button', { name: 'Отложить выбранные (3)' }));
  expect(screen.getByRole('dialog')).toHaveTextContent('для 3 из 5');
  fireEvent.change(screen.getByRole('combobox'), { target: { value: '2' } }); fireEvent.click(screen.getByRole('button', { name: 'Подтвердить перенос' }));
  expect(await screen.findByText(/^Перенесено: 2. Пропущено: 3/)).toBeInTheDocument();
  expect(mockStore.plants[0].wateringLog).toEqual(['2026-12-01']); expect(mockStore.plants[0]).not.toHaveProperty('soilCheckLog');
});

test('double confirmation only starts one bulk request and disables competing actions', async () => {
  let resolve;
  executeBulkCare.mockImplementation(() => new Promise(done => { resolve = done; }));
  renderPage(); all(); fireEvent.click(screen.getByRole('button', { name: 'Полить выбранные (2)' }));
  const confirm = screen.getByRole('button', { name: 'Подтвердить полив' }); fireEvent.click(confirm); fireEvent.click(confirm);
  expect(executeBulkCare).toHaveBeenCalledTimes(1); screen.getAllByRole('button', { name: 'Полить', exact: true }).forEach(button => expect(button).toBeDisabled());
  await act(async () => resolve({ succeeded: [], skipped: [], failed: ['a', 'b'] }));
});

test.each(['loading', 'error', 'empty', 'search', 'upcoming'])('empty state distinguishes %s', state => {
  if (state === 'loading') mockStore.loadingPlants = true;
  if (state === 'error') mockStore.plantsError = 'Не удалось загрузить растения.';
  if (state === 'empty') { mockStore.plants = []; mockStore.care = buildCareModel([], new Date()); }
  if (state === 'upcoming') { mockStore.plants = mockStore.plants.slice(0, 2); mockStore.care = buildCareModel(mockStore.plants, new Date()); }
  renderPage();
  if (state === 'search') fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'нет такого' } });
  if (state === 'upcoming') fireEvent.click(screen.getByRole('button', { name: 'Предстоящие', exact: true }));
  const messages = { loading: 'Загрузка растений…', error: 'Не удалось загрузить растения.', empty: 'В коллекции пока нет доступных растений.', search: 'По вашему запросу растения не найдены.', upcoming: 'Нет предстоящих проверок.' };
  expect(screen.getByText(messages[state])).toBeInTheDocument(); expect(screen.queryByText('Нет актуальных проверок на сегодня.')).not.toBeInTheDocument();
});
jest.mock('../services/careHistory', () => ({ loadCareStatistics: jest.fn(), loadHistoryPage: jest.fn(), hasCareStatisticsCache: jest.fn(() => false) }));

test('tasks and bulk care do not load archive statistics before opening its tab', async () => {
  loadCareStatistics.mockResolvedValue([]);
  renderPage(); expect(loadCareStatistics).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'Статистика', exact: true }));
  await screen.findByText('Календарь активности'); expect(loadCareStatistics).toHaveBeenCalledTimes(1);
});
