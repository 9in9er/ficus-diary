const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises'), os = require('node:os'), path = require('node:path'), crypto = require('node:crypto');
const { exportHistory } = require('../../scripts/backup-firestore.cjs');
test('history backup uses the parent snapshot time, exports every page and hashes the exact file', async () => {
  const directory = await fs.mkdtemp(path.join(os.tmpdir(), 'ficus-history-test-'));
  try {
    const projectId = 'demo-ficus-diary-rules', readTime = '2026-12-10T10:00:00.000000000Z';
    const documents = Array.from({ length: 501 }, (_, i) => ({ name: `projects/${projectId}/databases/(default)/documents/plants/p/careEvents/e${String(i).padStart(4, '0')}`, fields: { type: { stringValue: 'watering' } } }));
    let reads = 0;
    const result = await exportHistory({ directory, projectId, readTime, read: async (kind, options) => {
      assert.equal(options.readTime, readTime);
      if (kind === 'historyCount') return [{ result: { aggregateFields: { documentCount: { integerValue: '501' } } } }];
      assert.equal(kind, 'history');
      const start = options.cursor ? documents.findIndex(d => d.name === options.cursor) + 1 : 0;
      reads++; return documents.slice(start, start + 500).map(document => ({ document }));
    } });
    const bytes = await fs.readFile(path.join(directory, 'care-events.json'));
    assert.equal(reads, 2); assert.equal(result.documentCount, 501); assert.equal(result.sha256, crypto.createHash('sha256').update(bytes).digest('hex'));
    const parsed = JSON.parse(bytes); assert.equal(parsed.readTime, readTime); assert.deepEqual(parsed.documents, documents);
  } finally { await fs.rm(directory, { recursive: true, force: true }); }
});
