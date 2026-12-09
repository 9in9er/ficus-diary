import { act, renderHook } from '@testing-library/react';
import usePlantFilters from './usePlantFilters';

const plants = [
  { id: 'fern', name: 'Папоротник', createdAt: '2026-01-01', wateringLog: ['2026-03-03'] },
  { id: 'ficus', name: 'Фикус', createdAt: '2026-02-01', wateringLog: ['2026-03-01'], replanted: true },
  { id: 'aloe', name: 'Алоэ', createdAt: '2026-03-01', pinned: true },
  { id: 'hidden', name: 'Фикус скрытый', hidden: true, replanted: true },
  { id: 'trash-old', name: 'Удалённое', deletedAt: '2026-03-01' },
  { id: 'trash-new', name: 'Удалённое позже', deletedAt: '2026-03-02' },
];

beforeEach(() => localStorage.clear());

test('effective check dates drive sorting and re-enter due filtering at midnight', () => {
  jest.useFakeTimers().setSystemTime(new Date(2026, 11, 9, 23, 59, 59));
  const log = ['2026-11-01', '2026-11-08', '2026-11-15', '2026-11-22'];
  const postponed = { id: 'later', wateringLog: log, wateringCheckOverride: { until: '2026-12-10', wateringAt: log.at(-1), reason: 'postponed', createdAt: '2026-12-09T10:00:00.000Z' } };
  const { result, unmount } = renderHook(() => usePlantFilters([postponed, { id: 'due', wateringLog: log }]));
  act(() => result.current.setSortMode('check'));
  expect(result.current.sortedPlants.map(p => p.id)).toEqual(['due', 'later']);
  act(() => result.current.setShowOnlyCheckDue(true));
  expect(result.current.sortedPlants.map(p => p.id)).toEqual(['due']);
  act(() => jest.advanceTimersByTime(1100));
  expect(result.current.sortedPlants.map(p => p.id)).toEqual(['due', 'later']);
  unmount(); jest.useRealTimers();
});

test.each([
  ['date', ['aloe', 'ficus', 'fern']],
  ['name', ['aloe', 'fern', 'ficus']],
  ['watering', ['aloe', 'ficus', 'fern']],
])('sorts by %s and keeps pinned plants first', (mode, expected) => {
  const { result } = renderHook(() => usePlantFilters(plants));
  act(() => result.current.setSortMode(mode));
  expect(result.current.sortedPlants.map((plant) => plant.id)).toEqual(expected);
  expect(localStorage.getItem('plantsSortMode')).toBe(mode);
});

test('combines search, hidden and replant filters and sorts trash independently', () => {
  const { result } = renderHook(() => usePlantFilters(plants));
  act(() => {
    result.current.setSearchQuery('ФИКУС');
    result.current.setShowOnlyNeedReplant(true);
  });
  expect(result.current.sortedPlants.map((plant) => plant.id)).toEqual(['ficus']);
  act(() => result.current.setShowOnlyHidden(true));
  expect(result.current.sortedPlants.map((plant) => plant.id)).toEqual(['hidden']);
  expect(result.current.sortedTrashPlants.map((plant) => plant.id)).toEqual(['trash-new', 'trash-old']);
});

test('sorts forecasts by deadline with pinned priority and combines filters', () => {
  jest.useFakeTimers().setSystemTime(new Date(2026, 9, 29, 12));
  const log = (last) => ['2026-10-01', '2026-10-08', '2026-10-15', last];
  const items = [
    { id: 'later', name: 'Фикус позже', wateringLog: log('2026-10-23') },
    { id: 'today', name: 'Фикус сегодня', wateringLog: log('2026-10-22'), replanted: true },
    { id: 'overdue', name: 'Фикус раньше', wateringLog: log('2026-10-21'), replanted: true },
    { id: 'pinned', pinned: true }, { id: 'empty' },
    { id: 'wish', isWishlisted: true, wateringLog: log('2026-10-21') },
    { id: 'sold', soldAt: '2026-10-28', wateringLog: log('2026-10-21') },
    { id: 'trash', deletedAt: '2026-10-28', wateringLog: log('2026-10-21') },
  ];
  try {
    const { result } = renderHook(() => usePlantFilters(items));
    act(() => result.current.setSortMode('check'));
    expect(result.current.sortedPlants.map((plant) => plant.id)).toEqual(['pinned', 'overdue', 'today', 'later', 'empty', 'wish']);
    act(() => { result.current.setShowOnlyCheckDue(true); result.current.setSearchQuery('Фикус'); result.current.setShowOnlyNeedReplant(true); });
    expect(result.current.sortedPlants.map((plant) => plant.id)).toEqual(['overdue', 'today']);
    act(() => { result.current.setShowOnlyNeedReplant(false); jest.advanceTimersByTime(2 * 86400000); });
    expect(result.current.sortedPlants.map((plant) => plant.id)).toEqual(['overdue', 'today', 'later']);
  } finally { jest.useRealTimers(); }
});

test('sorts mixed modes by deadline and excludes disabled and untrained plants from due filter', () => {
  const history = ['2026-10-01', '2026-10-08', '2026-10-15', '2026-10-22'];
  const items = [
    { id: 'off', wateringLog: history, wateringSettings: { mode: 'off' } },
    { id: 'future', wateringLog: ['2026-10-22'], wateringSettings: { mode: 'fixed', fixedIntervalDays: 10 } },
    { id: 'smart', wateringLog: history },
    { id: 'fixed', wateringLog: ['2026-10-22'], wateringSettings: { mode: 'fixed', fixedIntervalDays: 5 } },
    { id: 'learning', wateringLog: ['2026-10-22'] }, { id: 'empty' },
    { id: 'pinned', pinned: true, wateringSettings: { mode: 'off' } },
  ];
  jest.useFakeTimers().setSystemTime(new Date(2026, 9, 29, 12));
  try {
    const { result, rerender } = renderHook(({ plants }) => usePlantFilters(plants), { initialProps: { plants: items } });
    act(() => result.current.setSortMode('check'));
    expect(result.current.sortedPlants.map(p => p.id)).toEqual(['pinned', 'fixed', 'smart', 'future', 'off', 'learning', 'empty']);
    act(() => result.current.setShowOnlyCheckDue(true));
    expect(result.current.sortedPlants.map(p => p.id)).toEqual(['fixed', 'smart']);
    rerender({ plants: items.map(p => p.id === 'fixed' ? { ...p, wateringSettings: { mode: 'off' } } : p) });
    expect(result.current.sortedPlants.map(p => p.id)).toEqual(['smart']);
  } finally { jest.useRealTimers(); }
});
