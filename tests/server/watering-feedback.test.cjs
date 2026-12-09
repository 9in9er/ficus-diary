const { test } = require('node:test');
const assert = require('node:assert/strict');
const { feedbackFields, feedbackPatch } = require('../../server/wateringFeedback.cjs');
const check = { checkedAt: '2026-12-09T10:00:00.000Z', wateringAt: '2026-12-01', condition: 'wet' };
const override = { until: '2026-12-11', wateringAt: '2026-12-01', reason: 'soilCheck', createdAt: check.checkedAt };
test('Node feedback validation bounds all entries and strictly validates dates, keys and enum values', () => {
  for (const condition of ['ready', 'slightlyMoist', 'wet']) assert.deepEqual(feedbackFields({ soilCheckLog: [{ ...check, condition }] }).soilCheckLog[0].condition, condition);
  assert.equal(feedbackFields({ soilCheckLog: Array(32).fill(check), wateringCheckOverride: override }).soilCheckLog.length, 32);
  assert.deepEqual(feedbackFields({}), {}); assert.deepEqual(feedbackFields({ wateringCheckOverride: null }), { wateringCheckOverride: null });
  for (const invalid of [
    { soilCheckLog: null }, { soilCheckLog: Array(33).fill(check) },
    { soilCheckLog: [...Array(31).fill(check), { ...check, condition: 'dry' }] },
    { soilCheckLog: [{ ...check, extra: true }] }, { soilCheckLog: [{ ...check, wateringAt: false }] },
    ...['2026-02-30T10:00:00.000Z', '2026-12-09T24:00:00.000Z', '2026-12-09', 'bad'].map(checkedAt => ({ soilCheckLog: [{ ...check, checkedAt }] })),
    { wateringCheckOverride: [] }, { wateringCheckOverride: { ...override, reason: 'wet' } },
    { wateringCheckOverride: { ...override, until: '2026-02-29' } }, { wateringCheckOverride: { ...override, extra: true } },
  ]) assert.throws(() => feedbackFields(invalid), { status: 400 });
});
test('Node settings changes clear only the current override and preserve history via partial updates', () => {
  const plant = { wateringSettings: { mode: 'fixed', fixedIntervalDays: 7 }, soilCheckLog: [check], wateringCheckOverride: override };
  assert.deepEqual(feedbackPatch(plant, { name: 'New' }), { name: 'New' });
  assert.deepEqual(feedbackPatch(plant, { wateringSettings: plant.wateringSettings }), { wateringSettings: plant.wateringSettings });
  assert.equal(feedbackPatch(plant, { wateringSettings: { mode: 'fixed', fixedIntervalDays: 8 } }).wateringCheckOverride, null);
  for (const extra of [{ isWishlisted: true }, { soldAt: '2026-12-01' }, { deletedAt: '2026-12-01' }, { wateringSettings: { mode: 'off' } }]) {
    assert.throws(() => feedbackPatch({ ...plant, ...extra }, { soilCheckLog: [check] }), { status: 400 });
  }
});
