// Preserve existing write/failure assertions while modeling the transaction's fresh read.
export function mockTransaction(runTransaction, updateDoc, getPlant) {
  runTransaction.mockImplementation(async (_db, callback) => {
    const writes = [];
    await callback({
      get: async ref => ({ exists: () => true, data: () => getPlant(ref) }),
      update: (ref, patch) => { writes.push(updateDoc(ref, patch)); },
    });
    await Promise.all(writes);
  });
}
