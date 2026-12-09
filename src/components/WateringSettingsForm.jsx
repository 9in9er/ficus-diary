import { useId } from 'react';
import { calculateWateringForecast, pluralizeDays, validFixedInterval } from '../utils/smartWatering.ts';
import useCalendarNow from '../hooks/useCalendarNow';

export default function WateringSettingsForm({ form, disabled }) {
  const fieldId = useId();
  const now = useCalendarNow();
  const settings = form.draft.wateringSettings || { mode: 'smart' };
  const smart = calculateWateringForecast(form.draft.wateringLog, now);
  const fixedValid = validFixedInterval(settings.fixedIntervalDays);
  const changeMode = (mode) => {
    const next = { mode };
    if (fixedValid) next.fixedIntervalDays = settings.fixedIntervalDays;
    if (mode === 'fixed' && !fixedValid) next.fixedIntervalDays = Math.min(365, smart.intervalDays ?? 7);
    form.setField('wateringSettings', next);
  };
  return <fieldset className='wateringSettingsForm' disabled={disabled}>
    <legend>Режим полива</legend>
    <label htmlFor={fieldId}>Прогнозирование проверки грунта</label>
    <select id={fieldId} value={settings.mode} onChange={(event) => changeMode(event.target.value)}>
      <option value='smart'>Умный полив</option>
      <option value='fixed'>Фиксированный интервал</option>
      <option value='off'>Без прогнозирования</option>
    </select>
    {settings.mode === 'smart' && <>
      <p>Автоматический расчёт на основе истории поливов.</p>
      {smart.intervalDays === null ? <p>Изучаем интервалы · {smart.count}/4</p> : <dl>
        <div><dt>Расчётный интервал</dt><dd>{smart.intervalDays} {pluralizeDays(smart.intervalDays)}</dd></div>
        <div><dt>Наблюдаемые интервалы (мин. / макс.)</dt><dd>{smart.minDays} / {smart.maxDays} дн.</dd></div>
        <div><dt>Интервалов в расчёте</dt><dd>{smart.intervals.length}</dd></div>
      </dl>}
    </>}
    {settings.mode === 'fixed' && <>
      <p>Проверка грунта через заданное количество дней.</p>
      <label htmlFor={`${fieldId}-days`}>Интервал проверки, дней</label>
      <input id={`${fieldId}-days`} type='number' className='input' min='1' max='365' step='1' required
        value={settings.fixedIntervalDays ?? ''} aria-invalid={!fixedValid}
        aria-describedby={!fixedValid ? `${fieldId}-error` : undefined}
        onChange={(event) => form.setField('wateringSettings', { ...settings, fixedIntervalDays: event.target.value === '' ? '' : Number(event.target.value) })} />
      {!fixedValid && <p className='formError' id={`${fieldId}-error`} role='alert'>Укажите целый интервал от 1 до 365 дней.</p>}
    </>}
    {settings.mode === 'off' && <p>История поливов сохраняется. Прогнозы и напоминания о проверке грунта не отображаются.</p>}
  </fieldset>;
}
