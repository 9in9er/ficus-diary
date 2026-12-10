import * as firestore from 'firebase/firestore';

// Preserve existing write/failure assertions while modeling the transaction's fresh read.
export function mockTransaction(runTransaction, updateDoc, getPlant) {
  firestore.doc.mockImplementation((_db, ...parts) => ({ id: parts.at(-1) || 'new-id', ...(parts.length > 2 ? { careEvent: true } : {}) }));
  firestore.getDoc?.mockImplementation(async ref => ({ exists: () => true, data: () => getPlant(ref) }));
  firestore.getDocs?.mockResolvedValue({ docs: [], size: 0 });
  runTransaction.mockImplementation(async (_db, callback) => {
    const writes = [];
    await callback({
      get: async ref => ({ exists: () => !ref.careEvent, data: () => ref.careEvent ? undefined : getPlant(ref) }),
      set: () => {},
      update: (ref, patch) => { writes.push(updateDoc(ref, patch)); },
    });
    await Promise.all(writes);
  });
}
