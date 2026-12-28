const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { generate } = require('../../php/tests/generate-forecast-fixtures.cjs');

test('SQL deadline fixture expectations stay aligned with the actual frontend pure algorithms', () => {
  const fixtures = JSON.parse(fs.readFileSync(path.join(__dirname, '../../php/tests/fixtures/forecast-sort.json'), 'utf8'));
  const before = process.env.TZ;
  assert.deepEqual(generate(), fixtures);
  assert.equal(process.env.TZ, before);
});
