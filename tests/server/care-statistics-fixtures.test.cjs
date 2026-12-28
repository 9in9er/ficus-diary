const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {generate}=require('../../php/tests/generate-statistics-fixtures.cjs');
test('SQL history/statistics fixtures match unchanged TS/JS reference functions',()=>assert.deepEqual(JSON.parse(fs.readFileSync(path.join(__dirname,'../../php/tests/fixtures/care-statistics.json'),'utf8')),generate()));
