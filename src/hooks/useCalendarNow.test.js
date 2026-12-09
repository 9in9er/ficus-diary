import { act, renderHook } from '@testing-library/react';
import useCalendarNow from './useCalendarNow';

beforeEach(() => jest.useFakeTimers().setSystemTime(new Date(2026, 9, 31, 23, 59, 59)));
afterEach(() => jest.useRealTimers());
test('refreshes at local midnight and cleans up timers', () => {
  const { result, unmount } = renderHook(() => useCalendarNow());
  act(() => jest.advanceTimersByTime(1100));
  expect(result.current.getDate()).toBe(1);
  expect(result.current.getMonth()).toBe(10);
  unmount();
  expect(jest.getTimerCount()).toBe(0);
});
test('refreshes on foregrounding after sleep or clock changes', () => {
  const { result } = renderHook(() => useCalendarNow());
  jest.setSystemTime(new Date(2026, 10, 4, 12));
  act(() => document.dispatchEvent(new Event('visibilitychange')));
  expect(result.current.getDate()).toBe(4);
  jest.setSystemTime(new Date(2026, 10, 5, 12));
  act(() => window.dispatchEvent(new Event('focus')));
  expect(result.current.getDate()).toBe(5);
});

test('reads the current clock when a snapshot rerenders between timer ticks', () => {
  const { result, rerender } = renderHook(() => useCalendarNow());
  const initial = result.current.getTime();
  jest.setSystemTime(new Date(initial + 500));
  rerender();
  expect(result.current.getTime()).toBe(initial + 500);
});
