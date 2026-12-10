import { doc, runTransaction } from 'firebase/firestore';
import { db } from '../firebase';
import { planBulkCare } from '../utils/careDashboard';

export const BULK_CARE_CHUNK_SIZE = 25;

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
        const plans = snapshots.map((snapshot, index) => {
          if (!snapshot.exists()) return { id: chunk[index], status: 'unavailable' };
          const plant = snapshot.data();
          if (plant.userId !== uid) throw new Error('Нет доступа к растению.');
          return { id: chunk[index], ...planBulkCare({ ...plant, id: chunk[index] }, request) };
        });
        plans.forEach((plan, index) => { if (plan.status === 'write') transaction.update(refs[index], plan.patch); });
        return plans;
      });
      outcomes.forEach(outcome => {
        if (['write', 'succeeded'].includes(outcome.status)) result.succeeded.push(outcome.id);
        else result.skipped.push({ id: outcome.id, reason: outcome.status });
      });
    } catch {
      // Stop after a failed group. Retrying uses the same event time, including ambiguous commits.
      result.failed.push(...ids.slice(offset));
      onProgress({ ...result });
      break;
    }
    onProgress({ ...result });
  }
  return result;
}
