import { getDocs } from 'firebase/firestore';
import { loadCareStatistics, loadHistoryPage, invalidateCareHistory, assertCareVersion } from './careHistory';
jest.mock('../firebase', () => ({ db: {} }));
jest.mock('firebase/firestore', () => ({ collection: jest.fn(), collectionGroup: jest.fn(), query: jest.fn(), where: jest.fn(), orderBy: jest.fn(), limit: jest.fn(), startAfter: jest.fn(), getDocs: jest.fn() }));
const options = { uid: 'owner', plantId: 'p', from: '1000-01-01', to: '2027-01-01' };
beforeEach(() => { jest.resetAllMocks(); invalidateCareHistory(); });
test('one-off history pages filter tombstones and return a document snapshot cursor', async () => {
  const last = { id: 'b', data: () => ({ type: 'watering', deleted: true }) };
  getDocs.mockResolvedValue({ docs: [{ id: 'a', data: () => ({ type: 'watering', at: '2026-12-01', deleted: false }) }, last], size: 2 });
  const page = await loadHistoryPage({ ...options, size: 2 });
  expect(page.events).toHaveLength(1); expect(page.cursor).toBe(last); expect(page.more).toBe(true);
});
test('unchanged statistics reuse the request; failures can be retried; invalidation clears cached totals', async () => {
  getDocs.mockRejectedValueOnce(new Error('offline')).mockResolvedValue({ docs: [], size: 0 });
  await expect(loadCareStatistics(options)).rejects.toThrow('offline');
  await loadCareStatistics(options); await loadCareStatistics(options); expect(getDocs).toHaveBeenCalledTimes(2);
  invalidateCareHistory(); await loadCareStatistics(options); expect(getDocs).toHaveBeenCalledTimes(3);
});
test('identical concurrent statistics requests share reads, and one cancelled consumer does not cancel another', async () => {
  let release;
  getDocs.mockImplementationOnce(() => new Promise(resolve => { release = resolve; }));
  const controller = new AbortController();
  const first = loadCareStatistics(options, { signal: controller.signal }), second = loadCareStatistics(options);
  const aborted = expect(first).rejects.toHaveProperty('name', 'AbortError');
  await Promise.resolve(); controller.abort(); release({ docs: [], size: 0 });
  await aborted; await second; expect(getDocs).toHaveBeenCalledTimes(1);
});
test('cancelling the last consumer stops obsolete pagination after the in-flight SDK read', async () => {
  let release;
  getDocs.mockImplementationOnce(() => new Promise(resolve => { release = resolve; }));
  const controller = new AbortController(), first = loadCareStatistics(options, { signal: controller.signal });
  const aborted = expect(first).rejects.toHaveProperty('name', 'AbortError');
  await Promise.resolve(); controller.abort(); await Promise.resolve(); release({ docs: [], size: 500 });
  await aborted; await Promise.resolve(); await Promise.resolve(); expect(getDocs).toHaveBeenCalledTimes(1);
});
test('only an explicitly newer persisted history protocol confirms incompatibility', () => {
  expect(() => assertCareVersion({})).not.toThrow(); expect(() => assertCareVersion({ careHistoryVersion: 1 })).not.toThrow();
  expect(() => assertCareVersion({ careHistoryVersion: 2 })).toThrow('Приложение обновилось. Обновите страницу, чтобы продолжить работу');
});
