import { useState } from 'react';
import PlantPhoto from './PlantPhoto';
import PlantCareHistory from './PlantCareHistory';
import waterIcon from '../i/icons/droplet.svg';
import checkIcon from '../i/icons/check.svg';
import clockIcon from '../i/icons/clock.svg';
import sproutIcon from '../i/icons/sprout.svg';
import statisticsIcon from '../i/icons/chart-column.svg';

const PlantCareStatistics = process.env.REACT_APP_BACKEND === 'sql-local' ? () => null : require('./CareStatistics').default;
export default function CareRow({ row, selected, onSelect, busy, run, actions, onDialog, sqlMode = false, timezone, onStatistics, onArchive }) {
  const { plant, forecast } = row;
  const [statisticsOpen, setStatisticsOpen] = useState(false);
  return <article className='careRow' role='listitem' aria-label={plant.name} aria-busy={busy}>
    {!sqlMode && statisticsOpen && <PlantCareStatistics plant={plant} onClose={() => setStatisticsOpen(false)} />}
    <input type='checkbox' aria-label={`Выбрать: ${plant.name}`} checked={selected} disabled={busy} onChange={onSelect} />
    <div className='carePhoto'>
      {(plant.photoKey && plant.photoThumbKey) || (sqlMode && plant.photo) ? <PlantPhoto plant={plant} className='careThumbnail' variant='thumbnail' zoomable={false} /> : <img src={sproutIcon} alt='' />}
    </div>
    <div className='careName'><strong title={plant.name}>{plant.name}</strong></div>
    <PlantCareHistory plantId={plant.id} log={Array.isArray(plant.wateringLog) ? plant.wateringLog : []} forecast={forecast}
      soilCheckLog={plant.soilCheckLog} timezone={timezone} onArchive={onArchive ? () => onArchive(plant) : undefined} title='Полив' historyTitle='История полива' emptyMessage='Ещё не поливали'
      icon={waterIcon} iconAlt='Полить' actionLabel='Полить' actionClassName='btnWatering' listClassName='wateringList' isTrash={false} isPending={busy}
      onAction={() => run(plant, () => actions.handleWaterPlant(plant.id, undefined, true), 'Не удалось сохранить полив.')}
      onDelete={actions.deleteWateringEntry ? (id, log, entry) => run(plant, () => actions.deleteWateringEntry(id, log, entry, true), 'Не удалось удалить полив.') : undefined}
      onDeleteSoilCheck={forecast.mode !== 'off' && actions.deleteSoilCheck ? checkedAt => run(plant, () => actions.deleteSoilCheck(plant.id, checkedAt, true), 'Не удалось удалить проверку.') : undefined} />
    {forecast.mode === 'off' && <small className='careOff'>Прогнозирование отключено</small>}
    <button className='btn careStatisticsButton' aria-label='Статистика ухода' title='Статистика ухода' disabled={busy} onClick={() => onStatistics ? onStatistics(plant) : setStatisticsOpen(true)}>
      <img src={statisticsIcon} alt='' />
    </button>
    {forecast.mode !== 'off' && <div className='careCheckActions' role='group' aria-label={`Проверка грунта: ${plant.name}`}>
      <button className='btn' disabled={busy} onClick={() => onDialog(plant, 'check')}><img src={checkIcon} alt='' />Проверить грунт</button>
      <button className='btn' title='Отложить проверку' disabled={busy} onClick={() => onDialog(plant, 'postpone')}><img src={clockIcon} alt='' />Отложить</button>
    </div>}
  </article>;
}
