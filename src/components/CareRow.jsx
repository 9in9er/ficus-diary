import useFertilize from './useFertilize';
import fertilizerIcon from '../i/icons/flask-conical.svg';
import PlantPhoto from './PlantPhoto';
import PlantCareHistory from './PlantCareHistory';
import waterIcon from '../i/icons/droplet.svg';
import checkIcon from '../i/icons/check.svg';
import clockIcon from '../i/icons/clock.svg';
import sproutIcon from '../i/icons/sprout.svg';
import statisticsIcon from '../i/icons/chart-column.svg';

export default function CareRow({ row, selected, onSelect, busy, run, actions, onDialog, timezone, onStatistics, onArchive }) {
  const { plant, forecast } = row;
  const fertilize = useFertilize(plant, timezone, busy, (command, revision) =>
    run(plant, () => actions.handleFertilizePlant(plant.id, command, revision), 'Не удалось сохранить подкормку.'));
  return <article className='careRow' role='listitem' aria-label={plant.name} aria-busy={busy}>
    <input type='checkbox' aria-label={`Выбрать: ${plant.name}`} checked={selected} disabled={busy} onChange={onSelect} />
    <div className='carePhoto'>
      {(plant.photoKey && plant.photoThumbKey) || (plant.photo) ? <PlantPhoto plant={plant} className='careThumbnail' variant='thumbnail' zoomable={false} /> : <img src={sproutIcon} alt='' />}
    </div>
    <div className='careName'><strong title={plant.name}>{plant.name}</strong></div>
    <PlantCareHistory plantId={plant.id} log={Array.isArray(plant.wateringLog) ? plant.wateringLog : []} forecast={forecast}
      soilCheckLog={plant.soilCheckLog} timezone={timezone} onArchive={onArchive ? () => onArchive(plant) : undefined} title='Полив' historyTitle='История полива' emptyMessage='Ещё не поливали'
      icon={waterIcon} iconAlt='Полить' actionLabel='Полить' actionClassName='btnWatering' listClassName='wateringList' isTrash={false} isPending={busy}
      companionAction={<button className='btn plantCareAction btnFertilizing' type='button' disabled={busy} onClick={fertilize.start}>
        <img src={fertilizerIcon} alt='' />Удобрить
      </button>}
      onAction={() => run(plant, () => actions.handleWaterPlant(plant.id, undefined, true), 'Не удалось сохранить полив.')}
      onDelete={actions.deleteWateringEntry ? (id, log, entry) => run(plant, () => actions.deleteWateringEntry(id, log, entry, true), 'Не удалось удалить полив.') : undefined}
      onDeleteSoilCheck={forecast.mode !== 'off' && actions.deleteSoilCheck ? checkedAt => run(plant, () => actions.deleteSoilCheck(plant.id, checkedAt, true), 'Не удалось удалить проверку.') : undefined} />
    <PlantCareHistory plantId={plant.id} log={plant.fertilizingLog || []} timezone={timezone}
      title='Подкормка' historyTitle='История подкормок' emptyMessage='Ещё не удобряли'
      actionClassName='btnFertilizing' listClassName='fertilizingList' isPending={busy}
      onArchive={onArchive ? () => onArchive(plant) : undefined} />
    {fertilize.dialog}
    {forecast.mode === 'off' && <small className='careOff'>Прогнозирование отключено</small>}
    <button className='btn careStatisticsButton' aria-label='Статистика ухода' title='Статистика ухода' disabled={busy} onClick={() => onStatistics?.(plant)}>
      <img src={statisticsIcon} alt='' />
    </button>
    {forecast.mode !== 'off' && <div className='careCheckActions' role='group' aria-label={`Проверка грунта: ${plant.name}`}>
      <button className='btn' disabled={busy} onClick={() => onDialog(plant, 'check')}><img src={checkIcon} alt='' />Проверить грунт</button>
      <button className='btn' title='Отложить проверку' disabled={busy} onClick={() => onDialog(plant, 'postpone')}><img src={clockIcon} alt='' />Отложить</button>
    </div>}
  </article>;
}
