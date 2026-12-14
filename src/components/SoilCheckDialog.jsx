import { useState } from 'react';
import ModalDialog from './ModalDialog';
import { CHECK_DELAYS, wateringCycle } from '../utils/soilChecks.ts';
import { pluralizeDays } from '../utils/smartWatering.ts';

export const soilConditionLabel = {
  ready: 'Достаточно просох для полива', slightlyMoist: 'Ещё немного влажный', wet: 'Влажный, поливать рано',
};

export default function SoilCheckDialog({ plant, postpone = false, onSave, onClose, isPending, sqlMode = false }) {
  const [condition, setCondition] = useState('ready');
  const [days, setDays] = useState(1);
  const [snapshot] = useState(() => ({
    wateringAt: sqlMode ? plant.wateringAt ?? null : wateringCycle(plant.wateringLog, new Date()),
    revision: plant.revision,
  }));
  const [error, setError] = useState('');
  const titleId = `soil-check-${plant.id}`;
  const save = async (water = false) => {
    setError('');
    const action = { kind: postpone ? 'postpone' : 'check', wateringAt: snapshot.wateringAt, condition, days, water };
    const saved = sqlMode ? await onSave(action, snapshot.revision) : await onSave(action);
    if (saved) onClose(); else setError('Не удалось сохранить. Проверьте соединение и актуальность истории полива.');
  };
  return <ModalDialog labelledBy={titleId} onClose={onClose} isBusy={isPending}>
    <h2 id={titleId}>{postpone ? 'Отложить проверку' : 'Проверка грунта'}</h2>
    <p>{plant.name}</p>
    {!postpone && <>
      <p>Оцените просыхание с учётом потребностей этого растения.</p>
      <fieldset className='soilCheckChoices' disabled={isPending}>
        <legend>Состояние грунта</legend>
        {Object.entries(soilConditionLabel).map(([value, label]) => <label key={value}>
          <input type='radio' name={titleId} checked={condition === value} onChange={() => { setCondition(value); setDays(value === 'wet' ? 2 : 1); }} />{label}
        </label>)}
      </fieldset>
    </>}
    {(postpone || condition !== 'ready') && <label className='soilCheckDelay'>
      {postpone ? 'Перенести на' : 'Повторно проверить через'}
      <select value={days} disabled={isPending} onChange={event => setDays(Number(event.target.value))}>
        {CHECK_DELAYS.map(value => <option key={value} value={value}>{value} {pluralizeDays(value)}</option>)}
      </select>
    </label>}
    {postpone && <p>Перенос не записывает оценку грунта и не влияет на расчёт интервала.</p>}
    {error && <p role='alert'>{error}</p>}
    <div className='modalButtons soilCheckButtons'>
      <button className='btn btnCancel' disabled={isPending} onClick={onClose}>Отмена</button>
      <button className='btn btnSubmit' disabled={isPending} onClick={() => save(false)}>{postpone ? 'Отложить проверку' : condition === 'ready' ? 'Только сохранить проверку' : 'Сохранить проверку'}</button>
      {!postpone && condition === 'ready' && <button className='btn btnSubmit' disabled={isPending} onClick={() => save(true)}>Полить</button>}
    </div>
  </ModalDialog>;
}
