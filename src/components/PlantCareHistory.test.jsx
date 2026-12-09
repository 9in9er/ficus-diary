import { fireEvent, render, screen } from '@testing-library/react';
import PlantCareHistory, { getCareHistoryStats } from './PlantCareHistory';
import { calculateWateringForecast } from '../utils/smartWatering';

const log = [
  // Calendar intervals are measured in the viewer's local timezone.
  '2026-10-01T23:30:00',
  '2026-10-08T01:00:00',
  '2026-10-18T12:00:00',
];

const props = {
  plantId: 'plant-1',
  log,
  title: 'Полив',
  historyTitle: 'История полива',
  emptyMessage: 'Ещё не поливали',
  icon: 'droplet.svg',
  iconAlt: 'Полить',
  actionClassName: 'btnWatering',
  listClassName: 'wateringList',
  isTrash: false,
  isPending: false,
  onAction: jest.fn(),
  onDelete: jest.fn(),
};

test('calculates calendar-day intervals from newest to oldest and their average', () => {
  const stats = getCareHistoryStats(log);
  expect(stats.rows.map(({ interval }) => interval)).toEqual([10, 7, null]);
  expect(stats.average).toBe(8.5);
});

test('opens a popover without an inline list and closes it with Escape', () => {
  render(<PlantCareHistory {...props} />);
  expect(screen.queryByRole('list')).not.toBeInTheDocument();

  fireEvent.click(screen.getByRole('button', { name: /Полив/ }));
  expect(screen.getByRole('dialog', { name: 'История полива' })).toBeInTheDocument();
  expect(screen.getByText('8,5 дня')).toBeInTheDocument();

  fireEvent.keyDown(document, { key: 'Escape' });
  expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
});

test('shows no history trigger or disclosure indicator for an empty log', () => {
  render(<PlantCareHistory {...props} log={[]} />);
  expect(screen.getByText('Ещё не поливали')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: /Полив/ })).not.toBeInTheDocument();
});

test('displays forecast below elapsed time and details in the existing history', () => {
  const forecast = calculateWateringForecast(['2026-10-01', '2026-10-08', '2026-10-15', '2026-10-22'], new Date(2026, 9, 25, 12));
  render(<PlantCareHistory {...props} forecast={forecast} />);
  expect(screen.getByText('Проверка грунта через 4 дня')).toBeInTheDocument();
  expect(screen.getByRole('progressbar')).toHaveAttribute('aria-valuenow', '43');
  expect(screen.getByRole('button', { name: /Полив 3 дня назад/ })).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: /Полив/ }));
  expect(screen.getAllByRole('dialog')).toHaveLength(1);
  expect(screen.getByText('Расчётный интервал полива')).toBeInTheDocument();
  expect(screen.getByText('29.10.2026')).toBeInTheDocument();
  expect(screen.getByText(/Прогноз основан на истории поливов/)).toBeInTheDocument();
});
test('learning has no progress bar and empty history has no extra line', () => {
  const { rerender } = render(<PlantCareHistory {...props} forecast={calculateWateringForecast(log, new Date(2026, 9, 25))} />);
  expect(screen.getByText('Изучаем интервалы · 3/4')).toBeInTheDocument();
  expect(screen.queryByRole('progressbar')).not.toBeInTheDocument();
  rerender(<PlantCareHistory {...props} log={[]} forecast={calculateWateringForecast([], new Date())} />);
  expect(screen.getAllByText('Ещё не поливали')).toHaveLength(1);
  expect(screen.queryByText(/Изучаем/)).not.toBeInTheDocument();
});
