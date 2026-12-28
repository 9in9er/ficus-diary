import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { AnalyticsStore } from '../api/analytics';
import { ApiError } from '../api/client';
import { SqlHistory, SqlPlantAnalyticsDialog, SqlStatistics } from './SqlAnalytics';
import SalesSummary from '../components/SalesSummary';

const plant = { id: 'ficus', name: 'Фикус' };
const coverage = { soilCheck: { days: 365, from: '2025-12-15' }, checkPostponed: { days: 90, from: '2026-09-16' }, operativeExceptions: true };
const activity = { bucket: '2026-12-14', watering: 3, fertilizing: 1 };
const statistics = { counts: { watering: 3, fertilizing: 1 }, uniquePlants: 2, activity: [activity], activityGrouping: 'day', limitedHistory: coverage, historyIncomplete: 0 };
const detailed = {
  ...statistics, counts: { ...statistics.counts, soilCheck: 0, checkPostponed: 0 }, average: 8.5, median: 7, min: 3, max: 10,
  forecast: { mode: 'smart', baseIntervalDays: 12, intervalDays: 10, informativeCycles: 2 },
  intervalsComplete: false, intervalChartGrouping: 'month', intervalChart: [{ label: '2026-12', value: 8.5 }],
  months: [{ month: '2026-12', average: 8.5 }], conditions: { ready: 0, slightlyMoist: 0, wet: 0 },
};
const event = {
  id: 'water1', plantId: plant.id, plantName: plant.name, plantRevision: 7, revision: 2, canDelete: true,
  at: '2026-12-14T23:30:00.000Z', day: '2026-12-14', type: 'watering', payload: {},
};
function setup() {
  const cache = jest.fn();
  const api = {
    client: { registerCache: fn => { cache.mockImplementation(fn); return () => {}; } },
    history: jest.fn().mockResolvedValue({ items: [event], limitedHistory: coverage, historyIncomplete: 1, cursor: null }),
    plant: jest.fn().mockResolvedValue(detailed),
    collection: jest.fn().mockResolvedValue(statistics),
  };
  const analytics = new AnalyticsStore(api);
  return { api, analytics, cache, store: { care: jest.fn().mockResolvedValue(undefined), hasPending: () => false }, care: { active: true, load: jest.fn() } };
}

test('plant analytics opens statistics only, renders aggregated months, then requests archive explicitly', async () => {
  const s = setup();
  render(<SqlPlantAnalyticsDialog {...s} plant={plant} timezone='Europe/Moscow' onClose={() => {}} />);
  expect(await screen.findByText('Детальные интервалы за этот период сгруппированы по месяцам.')).toBeInTheDocument();
  expect(screen.getByRole('img', { name: 'Средние интервалы полива по месяцам' })).toBeInTheDocument();
  expect(screen.queryByRole('img', { name: 'Динамика интервалов полива' })).toBeNull();
  expect(s.api.history).not.toHaveBeenCalled();
  fireEvent.change(screen.getByLabelText('Период'), { target: { value: 'all' } });
  await waitFor(() => expect(s.api.plant).toHaveBeenLastCalledWith('ficus', { period: 'all' }, expect.any(AbortSignal)));
  fireEvent.click(screen.getByRole('button', { name: 'История' }));
  expect(await screen.findByText(/История ухода неполная/)).toBeInTheDocument();
  expect(screen.getByText('14.12.2026')).toBeInTheDocument();
  expect(screen.getByText('02:30')).toBeInTheDocument();
  expect(screen.getByText(/переносы — 90 дней/)).toBeInTheDocument();
  expect(s.api.history).toHaveBeenCalledWith({ plantId: 'ficus', type: 'all', state: 'all' }, null, expect.any(AbortSignal));
});

test('collection statistics only exposes supported periods and metrics, reconciles limit errors and zero activity', async () => {
  const s = setup();
  s.api.collection.mockRejectedValueOnce(new ApiError(503, 'statistics_budget_exceeded'))
    .mockResolvedValueOnce({ ...statistics, counts: { watering: 0, fertilizing: 0 }, uniquePlants: 0, activity: [] });
  render(<SqlStatistics analytics={s.analytics} />);
  expect(await screen.findByRole('alert')).toHaveTextContent('Выберите меньший период');
  expect(screen.queryByRole('option', { name: 'Всё время' })).toBeNull();
  expect(screen.queryByText('Медианный интервал полива')).toBeNull();
  fireEvent.click(screen.getByRole('button', { name: 'Повторить' }));
  expect(await screen.findByText('За период событий нет.')).toBeInTheDocument();
  expect(screen.getAllByText('0')).toHaveLength(3);
  fireEvent.change(screen.getByLabelText('Состояние растений'), { target: { value: 'hidden' } });
  await waitFor(() => expect(s.api.collection).toHaveBeenLastCalledWith({ state: 'hidden', period: '30' }, expect.any(AbortSignal)));
});

test.each([['month', '2026-12', 'по месяцам'], ['year', '2026', 'по годам']])('plant activity uses %s buckets directly', async (activityGrouping, bucket, label) => {
  const s = setup();
  s.api.plant.mockResolvedValueOnce({ ...detailed, activityGrouping, activity: [{ ...activity, bucket }] });
  render(<SqlStatistics analytics={s.analytics} plant={plant} />);
  expect(await screen.findByRole('heading', { name: 'Активность ' + label })).toBeInTheDocument();
  expect(within(screen.getByRole('img', { name: 'Поливы' })).getAllByText(bucket).length).toBeGreaterThan(0);
});

test('changing archive filters clears the cursor, selects a plant and deletes with both revisions', async () => {
  const s = setup();
  s.api.history.mockResolvedValueOnce({ items: [event], cursor: 'synthetic-cursor', historyIncomplete: 0 });
  render(<SqlHistory {...s} />);
  fireEvent.change(screen.getByLabelText('Тип события'), { target: { value: 'watering' } });
  fireEvent.click(await screen.findByRole('button', { name: 'Фикус' }));
  await waitFor(() => expect(s.api.history).toHaveBeenLastCalledWith({ type: 'watering', state: 'all', plantId: 'ficus' }, null, expect.any(AbortSignal)));
  fireEvent.click(await screen.findByRole('button', { name: /Удалить запись/ }));
  await waitFor(() => expect(s.store.care).toHaveBeenCalledWith('ficus', { kind: 'delete', eventId: 'water1', eventRevision: 2 }, 7));
  expect(s.care.load).toHaveBeenCalled();
  act(() => s.cache());
  expect(screen.queryByRole('button', { name: /Удалить запись/ })).toBeNull();
});

test('finance keeps zero acquisition cost distinct from unknown and hides a misleading difference', () => {
  const aggregate = { count: 2, missingSalePrice: 1, revenue: '0.30', purchase: '0.10', incomplete: 0, difference: '0.20', acquiredCount: 1, acquisitionCost: null, incompleteData: true, missingAcquisitionPrice: 1 };
  const { rerender } = render(<SalesSummary sqlMode serverSummary={aggregate} />);
  expect(screen.getByText('Стоимость приобретений: не указана')).toBeInTheDocument();
  expect(screen.getByText('Разница: недостаточно данных')).toBeInTheDocument();
  rerender(<SalesSummary sqlMode serverSummary={{ ...aggregate, acquisitionCost: '0.00' }} />);
  expect(screen.getByText('Стоимость приобретений: 0 ₽')).toBeInTheDocument();
});
