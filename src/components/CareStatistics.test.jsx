import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { CareStatistics } from './CareStatistics';
import { loadCareStatistics, loadHistoryPage, hasCareStatisticsCache } from '../services/careHistory';
jest.mock('../hooks/useAuth', () => ({ useAuth: () => ({ user: { uid: 'owner' } }) }));
jest.mock('../services/careHistory', () => ({ loadCareStatistics: jest.fn(), loadHistoryPage: jest.fn(), hasCareStatisticsCache: jest.fn(() => false) }));
const plant = { id: 'p', name: 'Фикус', careHistoryVersion: 1, wateringLog: [] };
beforeEach(() => { jest.clearAllMocks(); loadCareStatistics.mockResolvedValue([]); loadHistoryPage.mockResolvedValue({ events: [], more: false }); });
test('plant statistics default to 90 days, show neutral intervals, filter and paginate history', async () => {
  loadHistoryPage.mockResolvedValueOnce({ events: [{ id: 'one', type: 'watering', at: '2026-12-01', plantId: 'p' }], more: true, cursor: 'one' }).mockResolvedValue({ events: [], more: false });
  render(<CareStatistics plant={plant} now={new Date(2026, 11, 10)} />);
  expect(screen.getByLabelText('Период')).toHaveValue('90');
  await screen.findByText('Динамика интервалов полива'); expect(screen.getAllByText('Недостаточно данных').length).toBeGreaterThan(0);
  fireEvent.click(await screen.findByRole('button', { name: 'Показать ещё' }));
  await waitFor(() => expect(loadHistoryPage).toHaveBeenCalledWith(expect.objectContaining({ cursor: 'one' })));
  fireEvent.change(screen.getByLabelText('Тип события'), { target: { value: 'soilCheck' } });
  await waitFor(() => expect(loadHistoryPage).toHaveBeenCalledWith(expect.objectContaining({ type: 'soilCheck' })));
});
test('collection statistics default to 30 days, exclude hidden plants and expose selectable daily counts', async () => {
  loadCareStatistics.mockResolvedValue([{ type: 'watering', plantId: 'p', at: '2026-12-10', deleted: false }, { type: 'watering', plantId: 'hidden', at: '2026-12-10', deleted: false }]);
  render(<CareStatistics plants={[plant, { ...plant, id: 'hidden', hidden: true }]} now={new Date(2026, 11, 10)} />);
  expect(screen.getByLabelText('Период')).toHaveValue('30');
  fireEvent.click(await screen.findByRole('button', { name: '10.12.2026: 1 событий' })); expect(screen.getByRole('status')).toHaveTextContent('10.12.2026');
});
test('loading errors keep totals hidden and offer a retry', async () => {
  loadCareStatistics.mockRejectedValueOnce(new Error('Не удалось загрузить статистику.'));
  render(<CareStatistics plants={[]} />); await screen.findByRole('alert');
  fireEvent.click(screen.getByRole('button', { name: 'Повторить' })); await screen.findByText('Календарь активности');
});
test('annual collection statistics require confirmation only without a current cache and rerenders reuse the request', async () => {
  const view = render(<CareStatistics plants={[]} now={new Date(2026, 11, 10)} />);
  await screen.findByText('Календарь активности'); expect(loadCareStatistics).toHaveBeenCalledTimes(1);
  fireEvent.change(screen.getByLabelText('Период'), { target: { value: '365' } });
  const confirm = await screen.findByRole('button', { name: 'Загрузить статистику за год' });
  expect(loadCareStatistics).toHaveBeenCalledTimes(1);
  fireEvent.click(confirm); await screen.findByText('Календарь активности'); expect(loadCareStatistics).toHaveBeenCalledTimes(2);
  view.rerender(<CareStatistics plants={[]} now={new Date(2026, 11, 10)} />); expect(loadCareStatistics).toHaveBeenCalledTimes(2);
  hasCareStatisticsCache.mockReturnValue(true);
  fireEvent.change(screen.getByLabelText('Период'), { target: { value: '30' } }); await screen.findByText('Календарь активности');
  fireEvent.change(screen.getByLabelText('Период'), { target: { value: '365' } }); await screen.findByText('Календарь активности');
  expect(screen.queryByRole('button', { name: 'Загрузить статистику за год' })).not.toBeInTheDocument();
});
