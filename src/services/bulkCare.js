import { doc, runTransaction } from 'firebase/firestore';
import { db } from '../firebase';
import { planBulkCare } from '../utils/careDashboard';
import { prepareCareWrite, invalidateCareHistory, assertCareVersion } from './careHistory';
import { eventId } from '../utils/careHistory';

export const BULK_CARE_CHUNK_SIZE = 5;

export async function executeBulkCare(uid, request, onProgress = () => {}) {
  if (!uid || !Array.isArray(request.ids) || request.ids.some(id => typeof id !== 'string' || !/^[A-Za-z0-9_-]{1,128}$/.test(id))) throw new Error('Недоступная операция ухода.');
  const ids = [...new Set(request.ids)];
  const result = { succeeded: [], skipped: [], failed: [] };
  for (let offset = 0; offset < ids.length; offset += BULK_CARE_CHUNK_SIZE) {
    const chunk = ids.slice(offset, offset + BULK_CARE_CHUNK_SIZE);
    try {
      const outcomes = await runTransaction(db, async transaction => {
        const refs = chunk.map(id => doc(db, 'plants', id));
        // All reads precede all writes. Retries rebuild patches from the current server state.
        const snapshots = await Promise.all(refs.map(ref => transaction.get(ref)));
        const receipts = await Promise.all(chunk.map(id => transaction.get(doc(db, 'plants', id, 'careEvents', eventId(request.kind === 'water' ? 'watering' : 'checkPostponed', request.at)))));
        const plans = snapshots.map((snapshot, index) => {
          if (!snapshot.exists()) return { id: chunk[index], status: 'unavailable' };
          const plant = snapshot.data();
          if (plant.userId !== uid) throw new Error('Нет доступа к растению.');
          assertCareVersion(plant);
          if (receipts[index].exists()) return { id: chunk[index], status: 'succeeded' };
          return { id: chunk[index], ...planBulkCare({ ...plant, id: chunk[index] }, request) };
        });
        const writes = await Promise.all(plans.map((plan, index) => plan.status === 'write'
          ? prepareCareWrite(transaction, refs[index], snapshots[index].data(), plan.patch, { knownSnapshots: new Map([[eventId(request.kind === 'water' ? 'watering' : 'checkPostponed', request.at), receipts[index]]]) }) : null));
        writes.forEach(write => write?.());
        return plans;
      });
      outcomes.forEach(outcome => {
        if (['write', 'succeeded'].includes(outcome.status)) result.succeeded.push(outcome.id);
        else result.skipped.push({ id: outcome.id, reason: outcome.status });
      });
    } catch (error) {
      if (error.code === 'care-history-version-mismatch') result.versionMessage = error.message;
      // Stop after a failed group. Retrying uses the same event time, including ambiguous commits.
      result.failed.push(...ids.slice(offset));
      onProgress({ ...result });
      break;
    }
    onProgress({ ...result });
  }
  invalidateCareHistory();
  return result;
}
