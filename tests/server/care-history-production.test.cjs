const { test } = require('node:test');
const assert = require('node:assert/strict');
const { parseArgs } = require('../../scripts/migrate-care-history-production.cjs');
const { assertLocalProject } = require('../../scripts/backup-firestore.cjs');
test('production migration is explicit, defaults to dry-run and never falls back to an emulator', () => {
  assert.equal(parseArgs(['--project', 'example-project']).dryRun, true);
  assert.equal(parseArgs(['--project', 'example-project', '--apply']).dryRun, false);
  for (const args of [[], ['--apply'], ['--project', 'demo-ficus-diary-rules'], ['--project', 'example-project', '--apply', '--dry-run']]) assert.throws(() => parseArgs(args));
  const env = { FIREBASE_PROJECT_ID: 'example-project', FIREBASE_CLIENT_EMAIL: 'admin@example-project.iam.gserviceaccount.com', FIREBASE_PRIVATE_KEY: 'synthetic-only' };
  assert.doesNotThrow(() => assertLocalProject('example-project', env));
  for (const extra of [{ FIRESTORE_EMULATOR_HOST: 'localhost:8080' }, { FIREBASE_PROJECT_ID: 'another-project' }, { FIREBASE_CLIENT_EMAIL: 'admin@another-project.iam.gserviceaccount.com' }, { CI: 'true' }]) assert.throws(() => assertLocalProject('example-project', { ...env, ...extra }));
});
