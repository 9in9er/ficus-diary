import { fireEvent, render, screen } from '@testing-library/react';
import WateringForecast from './WateringForecast';

const forecast = { state: 'waiting', daysUntilCheck: 5, progress: 30, count: 4, nextCheck: new Date(2026, 11, 15) };

test.each([
  ['waiting', 5, undefined, 'Проверка грунта', 'Через 5 дней'],
  ['waiting', 2, 'soilCheck', 'Повторная проверка', 'Через 2 дня'],
  ['soon', 1, 'postponed', 'Повторная проверка', 'Завтра'],
  ['today', 0, undefined, 'Проверка грунта', 'Сегодня'],
  ['today', 0, 'soilCheck', 'Повторная проверка', 'Сегодня'],
  ['overdue', -1, undefined, 'Проверка грунта', 'Просрочена на 1 д.'],
  ['overdue', -12, 'postponed', 'Повторная проверка', 'Просрочена на 12 д.'],
])('card separates title and deadline for %s / %s / %s', (state, daysUntilCheck, overrideReason, title, deadline) => {
  render(<WateringForecast variant='card' forecast={{ ...forecast, state, daysUntilCheck, overrideReason }} />);
  expect(screen.getByText(title)).toHaveClass('wateringForecastTitle');
  expect(screen.getByText(deadline).tagName).toBe('STRONG');
  expect(screen.getByRole('progressbar')).toHaveAttribute('aria-valuetext', `${title}: ${deadline}`);
});

test('card keeps the existing check and postpone actions and pending state', () => {
  const onCheck = jest.fn(), onPostpone = jest.fn();
  const props = { variant: 'card', forecast, onCheck, onPostpone };
  const { rerender } = render(<WateringForecast {...props} />);
  fireEvent.click(screen.getByRole('button', { name: 'Проверить грунт' }));
  fireEvent.click(screen.getByRole('button', { name: 'Отложить проверку' }));
  expect(onCheck).toHaveBeenCalledTimes(1);
  expect(onPostpone).toHaveBeenCalledTimes(1);
  rerender(<WateringForecast {...props} isPending />);
  screen.getAllByRole('button').forEach(button => expect(button).toBeDisabled());
});

test.each([
  ['empty', 'Ещё не поливали'],
  ['learning', 'Изучаем интервалы · 2/4'],
])('card explains %s without inventing a deadline or progress', (state, text) => {
  render(<WateringForecast variant='card' forecast={{ ...forecast, state, count: 2, daysUntilCheck: null, progress: null }} />);
  expect(screen.getByText(text)).toBeInTheDocument();
  expect(screen.queryByRole('progressbar')).not.toBeInTheDocument();
});

test('off mode keeps check actions unavailable', () => {
  const { container } = render(<WateringForecast variant='card' forecast={{ ...forecast, state: 'off' }} onCheck={jest.fn()} />);
  expect(container).toBeEmptyDOMElement();
});
