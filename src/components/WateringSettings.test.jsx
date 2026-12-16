import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { doc, onSnapshot, updateDoc, runTransaction } from 'firebase/firestore';
import { mockTransaction } from '../testUtils/firestoreTransaction';
import PlantsPage from './PlantsPage';
jest.mock('../firebase', () => ({ db: {} }));
jest.mock('../services/plantPhotos', () => ({ photoRequest: jest.fn(), savePlantPhoto: jest.fn() }));
jest.mock('../hooks/useAuth', () => { const user = { uid: 'owner' }; return { useAuth: () => ({ user }) }; });
jest.mock('firebase/firestore', () => ({ getDoc: jest.fn(), getDocs: jest.fn(), orderBy: jest.fn(), limit: jest.fn(), collection: jest.fn(), query: jest.fn(), where: jest.fn(), doc: jest.fn(), onSnapshot: jest.fn(), addDoc: jest.fn(), updateDoc: jest.fn(), runTransaction: jest.fn() }));
jest.mock('../i/icons/grid-3-columns.svg', () => ({ ReactComponent: () => <svg /> }));
jest.mock('../i/icons/grid-4-columns.svg', () => ({ ReactComponent: () => <svg /> }));
jest.mock('../i/icons/grid-5-columns.svg', () => ({ ReactComponent: () => <svg /> }));
jest.mock('../i/icons/grid-8-columns.svg', () => ({ ReactComponent: () => <svg /> }));
jest.mock('../i/icons/grid-1-column.svg', () => ({ ReactComponent: () => <svg /> }));
jest.mock('../i/icons/grid-2-columns.svg', () => ({ ReactComponent: () => <svg /> }));
const originalResizeObserver = window.ResizeObserver;
beforeAll(() => { window.ResizeObserver = class { observe() {} disconnect() {} }; });
afterAll(() => { window.ResizeObserver = originalResizeObserver; });
const plant = { id: 'ficus', name: 'Фикус', acquiredAt: '', wateringLog: ['2026-10-01', '2026-10-08', '2026-10-15', '2026-10-22'], notes: [], fertilizingLog: [] };
let records, emit;
beforeEach(() => {
  jest.clearAllMocks(); localStorage.clear(); records = [{ ...plant }];
  doc.mockImplementation((db, collection, id) => ({ id }));
  onSnapshot.mockImplementation((query, cb) => { emit = () => cb({ docs: records.map(({ id, ...data }) => ({ id, data: () => data })) }); emit(); return jest.fn(); });
  updateDoc.mockImplementation(async ({ id }, patch) => { records = records.map(p => p.id === id ? { ...p, ...patch } : p); emit(); });
  mockTransaction(runTransaction, updateDoc, ref => ({ ...records.find(p => p.id === ref.id), userId: 'owner' }));
});
const renderPage = (props) => render(<MemoryRouter><PlantsPage {...props} /></MemoryRouter>);
const edit = () => { fireEvent.click(screen.getByRole('button', { name: 'Действия с растением' })); fireEvent.click(screen.getByRole('button', { name: 'Редактировать' })); };
const modeSelect = () => screen.getByRole('combobox', { name: 'Прогнозирование проверки грунта' });
const mode = (value) => fireEvent.change(modeSelect(), { target: { value } });
test('opening and cancelling settings performs no writes', () => {
  renderPage(); edit(); expect(modeSelect()).toHaveValue('smart');
  expect(screen.getByText('Расчётный интервал')).toBeInTheDocument();
  mode('fixed'); expect(screen.getByLabelText('Интервал проверки, дней')).toHaveValue(7);
  fireEvent.change(screen.getByLabelText('Интервал проверки, дней'), { target: { value: '12' } });
  mode('off'); mode('smart'); mode('fixed');
  expect(screen.getByLabelText('Интервал проверки, дней')).toHaveValue(12);
  fireEvent.click(screen.getByRole('button', { name: 'Отмена' }));
  expect(updateDoc).not.toHaveBeenCalled(); expect(records[0]).not.toHaveProperty('wateringSettings');
  edit(); expect(modeSelect()).toHaveValue('smart');
});

test('soil check can be cancelled without writing, and wet results persist after remount', async () => {
  const view = renderPage();
  fireEvent.click(screen.getByRole('button', { name: 'Проверить грунт', exact: true }));
  fireEvent.click(screen.getByRole('button', { name: 'Отмена', exact: true }));
  expect(updateDoc).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'Проверить грунт', exact: true }));
  fireEvent.click(screen.getByLabelText('Влажный, поливать рано'));
  expect(screen.getByRole('combobox', { name: 'Повторно проверить через' })).toHaveValue('2');
  fireEvent.change(screen.getByRole('combobox', { name: 'Повторно проверить через' }), { target: { value: '3' } });
  fireEvent.click(screen.getByRole('button', { name: 'Сохранить проверку', exact: true }));
  await waitFor(() => expect(records[0].soilCheckLog).toHaveLength(1));
  expect(records[0].wateringLog).toEqual(plant.wateringLog);
  expect(screen.getByText('Повторная проверка')).toBeInTheDocument();
  expect(screen.getByText('Через 3 дня')).toBeInTheDocument();
  view.unmount(); renderPage();
  expect(screen.getByText('Повторная проверка')).toBeInTheDocument();
  expect(screen.getByText('Через 3 дня')).toBeInTheDocument();
  fireEvent.click(screen.getByText('Полив'));
  fireEvent.click(screen.getByText('Проверки грунта (1)'));
  fireEvent.click(screen.getByRole('button', { name: /^Удалить проверку грунта:/ }));
  await waitFor(() => expect(records[0].soilCheckLog).toHaveLength(0));
  expect(records[0].wateringCheckOverride).toBeNull();
});

test.each([false, true])('ready check with watering=%s keeps the two facts distinct', async water => {
  renderPage();
  fireEvent.click(screen.getByRole('button', { name: 'Проверить грунт', exact: true }));
  fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: water ? 'Полить' : 'Только сохранить проверку', exact: true }));
  await waitFor(() => expect(records[0].soilCheckLog).toHaveLength(1));
  expect(records[0].soilCheckLog[0]).toMatchObject({ condition: 'ready', wateringAt: plant.wateringLog.at(-1) });
  expect(records[0].wateringLog).toHaveLength(plant.wateringLog.length + (water ? 1 : 0));
  expect(records[0].wateringCheckOverride === null).toBe(water);
});

test('postponement excludes a plant from the due filter without adding a soil observation', async () => {
  renderPage(); fireEvent.click(screen.getByRole('button', { name: 'Пора проверить грунт', exact: true }));
  fireEvent.click(screen.getByRole('button', { name: 'Отложить проверку', exact: true }));
  fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Отложить проверку', exact: true }));
  await waitFor(() => expect(screen.queryByRole('listitem', { name: 'Фикус' })).not.toBeInTheDocument());
  expect(records[0]).not.toHaveProperty('soilCheckLog'); expect(records[0].wateringLog).toEqual(plant.wateringLog);
});

test('check actions are available with no watering history, and hidden in off mode', () => {
  records[0].wateringLog = [];
  const view = renderPage(); expect(screen.getByRole('button', { name: 'Проверить грунт', exact: true })).toBeEnabled();
  view.unmount(); records[0].wateringSettings = { mode: 'off' }; renderPage();
  expect(screen.queryByRole('button', { name: 'Проверить грунт', exact: true })).not.toBeInTheDocument();
});
test('settings save with plant edits and persist when reopened', async () => {
  renderPage(); edit(); mode('fixed');
  fireEvent.change(screen.getByLabelText('Интервал проверки, дней'), { target: { value: '12' } });
  mode('off');
  fireEvent.click(screen.getByRole('button', { name: 'Сохранить', exact: true }));
  await waitFor(() => expect(screen.queryByRole('form')).not.toBeInTheDocument());
  expect(updateDoc).toHaveBeenCalledWith({ id: 'ficus' }, { name: 'Фикус', acquiredAt: '', price: null, wateringSettings: { mode: 'off', fixedIntervalDays: 12 }, wateringCheckOverride: null });
  expect(records[0].wateringLog).toEqual(plant.wateringLog);
  expect(screen.queryByRole('progressbar')).not.toBeInTheDocument();
  edit(); mode('fixed'); expect(screen.getByLabelText('Интервал проверки, дней')).toHaveValue(12);
});
test.each(['0', '366', '1.5', ''])('rejects invalid fixed input %p without saving', (value) => {
  renderPage(); edit(); mode('fixed');
  fireEvent.change(screen.getByLabelText('Интервал проверки, дней'), { target: { value } });
  expect(screen.getByRole('alert')).toHaveTextContent('от 1 до 365');
  fireEvent.submit(screen.getByRole('form'));
  expect(updateDoc).not.toHaveBeenCalled();
});
test('fixed defaults to seven without history and smart shows learning', () => {
  records[0].wateringLog = [];
  renderPage(); edit(); expect(screen.getByText('Изучаем интервалы · 0/4')).toBeInTheDocument();
  mode('fixed'); expect(screen.getByLabelText('Интервал проверки, дней')).toHaveValue(7);
});
test('first fixed selection uses the current smart interval', () => {
  records[0].wateringLog = ['2026-09-22', '2026-10-02', '2026-10-12', '2026-10-22'];
  renderPage(); edit(); mode('fixed');
  expect(screen.getByLabelText('Интервал проверки, дней')).toHaveValue(10);
});
test('disabled forecasts keep history and permit watering without changing settings', async () => {
  records[0].wateringSettings = { mode: 'off', fixedIntervalDays: 12 };
  renderPage();
  expect(screen.queryByRole('progressbar')).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: /Полив.*назад/ }));
  const history = within(screen.getByRole('dialog', { name: 'История полива' }));
  expect(history.queryByText('Следующая проверка (прогноз)')).not.toBeInTheDocument();
  fireEvent.keyDown(document, { key: 'Escape' });
  fireEvent.click(screen.getByRole('button', { name: 'Полить' }));
  await waitFor(() => expect(records[0].wateringLog).toHaveLength(5));
  expect(records[0].wateringSettings).toEqual({ mode: 'off', fixedIntervalDays: 12 });
});
test('fixed mode uses one watering and hides learning statistics in history', () => {
  records[0] = { ...plant, wateringLog: ['2026-10-22'], wateringSettings: { mode: 'fixed', fixedIntervalDays: 7 } };
  renderPage();
  expect(screen.getByRole('progressbar')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: /Полив.*назад/ }));
  const history = within(screen.getByRole('dialog', { name: 'История полива' }));
  expect(history.getByText('Фиксированный интервал')).toBeInTheDocument();
  expect(history.queryByText('Интервалов в расчёте')).not.toBeInTheDocument();
});
test('active due filter immediately removes a plant after disabling forecasts', async () => {
  renderPage(); fireEvent.click(screen.getByRole('button', { name: 'Пора проверить грунт', exact: true }));
  edit(); mode('off'); fireEvent.click(screen.getByRole('button', { name: 'Сохранить', exact: true }));
  await waitFor(() => expect(screen.queryByRole('listitem', { name: 'Фикус' })).not.toBeInTheDocument());
});
test('sold and wishlist forms have no watering settings', () => {
  records[0] = { ...plant, soldAt: '2026-10-28', salePrice: 0, wateringSettings: { mode: 'fixed', fixedIntervalDays: 7 } };
  const { unmount } = renderPage(); fireEvent.click(screen.getByRole('button', { name: 'Архив' }));
  fireEvent.click(screen.getByRole('button', { name: 'Действия с растением' })); fireEvent.click(screen.getByRole('button', { name: 'Редактировать' }));
  expect(screen.queryByText('Режим полива')).not.toBeInTheDocument(); unmount();
  records[0] = { ...plant, isWishlisted: true }; renderPage({ isWishlist: true });
  fireEvent.click(screen.getByRole('button', { name: 'Действия с растением' })); fireEvent.click(screen.getByRole('button', { name: 'Редактировать' }));
  expect(screen.queryByText('Режим полива')).not.toBeInTheDocument();
});
