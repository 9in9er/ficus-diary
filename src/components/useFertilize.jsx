import { useId, useState } from 'react';
import { calendarDayNumber } from '../utils/plantDates';
import ModalDialog from './ModalDialog';

export default function useFertilize(plant, timezone, busy, save) {
  const titleId = useId();
  const [choice, setChoice] = useState(null);
  const close = () => setChoice(null);
  const start = () => {
    const now = new Date().toISOString();
    const today = calendarDayNumber(now, timezone);
    const waterings = (plant.wateringLog || []).filter(at => calendarDayNumber(at, timezone) === today);
    const wateringAt = waterings.findLast(at => !plant.fertilizingLog?.includes(at)) || waterings.at(-1);
    if (!wateringAt) return save({ kind: 'waterAndFertilize' }, plant.revision);
    setChoice({ wateringAt, revision: plant.revision, paired: plant.fertilizingLog?.includes(wateringAt) });
  };
  const submit = command => {
    close();
    return save(command, choice.revision);
  };
  const dialog = choice && <ModalDialog labelledBy={titleId} className='fertilizeDialog' onClose={close} isBusy={busy}>
    <h2 id={titleId}>Сегодня уже был полив</h2>
    <p>{plant.name}</p>
    {choice.paired ? <p>Сегодняшние поливы уже отмечены с подкормкой.</p> :
      <button className='btn btnSubmit' disabled={busy}
        onClick={() => submit({ kind: 'fertilizeWatering', wateringAt: choice.wateringAt })}>Добавить подкормку к поливу</button>}
    <button className='btn btnToggle' disabled={busy}
      onClick={() => submit({ kind: 'waterAndFertilize' })}>Новый полив с подкормкой</button>
    <button className='btn btnToggle' disabled={busy} onClick={close}>Отмена</button>
  </ModalDialog>;
  return { start, dialog };
}
