const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {generate}=require('../../php/tests/generate-care-fixtures.cjs');
test('SQL care write/dashboard fixtures match current pure TS and JS algorithms',()=>assert.deepEqual(JSON.parse(fs.readFileSync(path.join(__dirname,'../../php/tests/fixtures/care-write.json'),'utf8')),generate()));
