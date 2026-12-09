const fail = () => { throw Object.assign(new Error('Некорректные данные проверки грунта.'), { status: 400 }); };
function calendar(value) {
  return typeof value === 'string' && /^[1-9]\d{3}-\d{2}-\d{2}$/.test(value)
    && Number.isFinite(Date.parse(value)) && new Date(value).toISOString().slice(0, 10) === value;
}
function event(value) {
  return typeof value === 'string' && /^[1-9]\d{3}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/.test(value)
    && Number.isFinite(Date.parse(value)) && new Date(value).toISOString() === value;
}
const cycle = value => value === null || calendar(value) || event(value);
const map = (value, keys) => value && typeof value === 'object' && !Array.isArray(value)
  && Object.keys(value).length === keys.length && keys.every(key => Object.hasOwn(value, key));
function feedbackFields(input) {
  const result = {};
  if (Object.hasOwn(input, 'soilCheckLog')) {
    if (!Array.isArray(input.soilCheckLog) || input.soilCheckLog.length > 32 || !input.soilCheckLog.every(v =>
      map(v, ['checkedAt', 'wateringAt', 'condition']) && event(v.checkedAt) && cycle(v.wateringAt) && ['ready', 'slightlyMoist', 'wet'].includes(v.condition))) fail();
    result.soilCheckLog = input.soilCheckLog;
  }
  if (Object.hasOwn(input, 'wateringCheckOverride')) {
    const v = input.wateringCheckOverride;
    if (v !== null && !(map(v, ['until', 'wateringAt', 'reason', 'createdAt']) && calendar(v.until) && cycle(v.wateringAt)
      && event(v.createdAt) && ['soilCheck', 'postponed'].includes(v.reason))) fail();
    result.wateringCheckOverride = v;
  }
  return result;
}
function feedbackPatch(plant, fields) {
  if ((Object.hasOwn(fields, 'soilCheckLog') || fields.wateringCheckOverride != null) && (plant.soldAt || plant.isWishlisted || plant.deletedAt || plant.wateringSettings?.mode === 'off')) fail();
  if (!Object.hasOwn(fields, 'wateringSettings')) return fields;
  const a = plant.wateringSettings || {mode:'smart'}, b = fields.wateringSettings;
  return a.mode !== b.mode || a.fixedIntervalDays !== b.fixedIntervalDays ? { ...fields, wateringCheckOverride: null } : fields;
}
module.exports = { feedbackFields, feedbackPatch };
