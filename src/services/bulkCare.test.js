import { runTransaction } from 'firebase/firestore';
import { executeBulkCare } from './bulkCare';
jest.mock('../firebase', () => ({ db: {} }));
jest.mock('firebase/firestore', () => ({ doc: (_db, ...parts) => ({ id: parts.at(-1), ...(parts.length > 2 ? { careEvent: true } : {}) }), runTransaction: jest.fn() }));
const at = '2026-12-09T12:00:00.000Z';
let records;
beforeEach(() => {
  records = new Map(Array.from({ length: 30 }, (_, i) => [`p${i}`, { userId: 'owner', wateringLog: ['2026-12-01'] }]));
  runTransaction.mockReset();
  runTransaction.mockImplementation(async (_db, callback) => {
    const writes = [];
    const result = await callback({ get: async ref => ({ exists: () => !ref.careEvent && records.has(ref.id), data: () => records.get(ref.id) }),
      set: () => {},
      update: (ref, patch) => writes.push(() => records.set(ref.id, { ...records.get(ref.id), ...patch })) });
    writes.forEach(write => write()); return result;
  });
});
const request = () => ({ kind: 'water', at, ids: [...records.keys()] });

test('all selected plants use one time, retain latest history and do not touch unselected records', async () => {
  const result = await executeBulkCare('owner', { ...request(), ids: ['p0', 'p1', 'p0'] });
  expect(result.succeeded).toEqual(['p0', 'p1']);
  expect(records.get('p0').wateringLog).toEqual(['2026-12-01', at]); expect(records.get('p1').wateringLog.at(-1)).toBe(at);
  expect(records.get('p2')).not.toHaveProperty('wateringCheckOverride');
});

test('partial failure retains the remaining group and retry cannot duplicate a committed-but-unacknowledged group', async () => {
  const transaction = runTransaction.getMockImplementation();
  runTransaction.mockImplementationOnce(transaction).mockImplementationOnce(async (...args) => { await transaction(...args); throw new Error('lost response'); });
  const req = request(); const result = await executeBulkCare('owner', req);
  expect(result.succeeded).toHaveLength(5); expect(result.failed).toHaveLength(25);
  const retry = await executeBulkCare('owner', { ...req, ids: result.failed });
  expect(retry.succeeded).toHaveLength(25);
  for (const plant of records.values()) expect(plant.wateringLog.filter(value => value === at)).toHaveLength(1);
});

test('fresh unavailable states are skipped and foreign ownership aborts a group without writes', async () => {
  records.get('p0').hidden = true;
  const result = await executeBulkCare('owner', { ...request(), ids: ['p0', 'missing', 'p1'] });
  expect(result.succeeded).toEqual(['p1']); expect(result.skipped).toHaveLength(2);
  records.get('p2').userId = 'other';
  const denied = await executeBulkCare('owner', { ...request(), ids: ['p2', 'p3'] });
  expect(denied.failed).toEqual(['p2', 'p3']); expect(records.get('p3').wateringLog).toEqual(['2026-12-01']);
});

test('postponement excludes off/no forecast, preserves later deadlines and never writes soil or watering logs', async () => {
  records.get('p0').wateringSettings = { mode: 'fixed', fixedIntervalDays: 3 };
  records.get('p1').wateringSettings = { mode: 'off' };
  records.get('p2').wateringSettings = { mode: 'fixed', fixedIntervalDays: 30 };
  const result = await executeBulkCare('owner', { kind: 'postpone', at, days: 2, ids: ['p0', 'p1', 'p2', 'p3'] });
  expect(result.succeeded).toEqual(['p0']); expect(result.skipped.map(item => item.reason)).toEqual(['unsupported', 'later', 'unsupported']);
  expect(records.get('p0').wateringLog).toEqual(['2026-12-01']); expect(records.get('p0')).not.toHaveProperty('soilCheckLog');
});
