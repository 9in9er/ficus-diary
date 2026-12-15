import { useState } from 'react';
import useAutoResizeTextarea from '../hooks/useAutoResizeTextarea';
import { formatDate } from '../utils/plantDates';
import PlantCareHistory from './PlantCareHistory';
import { getWateringForecast, isActivePlant, validateWateringSettings } from '../utils/smartWatering.ts';
import '../styles/PlantCard.scss';

import iconEmojiDroplet from '../i/icons/droplet.svg';
import iconEmojiTestTube from '../i/icons/flask-conical.svg';
import iconEmojiPencil from '../i/icons/pencil.svg';
import iconEmojiPushpin from '../i/icons/pin.svg';
import iconEmojiEye from '../i/icons/eye.svg';
import iconEmojiEyeOff from '../i/icons/eye-off.svg';
import iconEmojiWastebasket from '../i/icons/trash.svg';
import recycleIcon from '../i/icons/recycle.svg';
import iconEmojiShovel from '../i/icons/shovel.svg';

import dotsMenuIcon from '../i/icons/dots-menu.svg';
import closeIcon from '../i/icons/close.svg';

import PlantForm from './PlantForm';
import PlantPhoto from './PlantPhoto';
import CardSavingOverlay from './CardSavingOverlay';
import PlantName from './PlantName';
import ModalDialog from './ModalDialog';
import SoilCheckDialog from './SoilCheckDialog';
import saleIcon from '../i/icons/circle-dollar-sign.svg';
import { isSold, purchasePriceText, formatMoney, priceDifference, formatDifference, parsePrice, saleFields } from '../utils/plantSales';
import { exactMoney, decimalDifference } from '../utils/decimalMoney';
const PlantCareStatistics = process.env.REACT_APP_BACKEND === 'sql-local' ? () => null : require('./CareStatistics').default;

function PlantCard({ plant, actions, editor, noteText, onNoteTextChange, isTrash = false, isPending, runAction: executeAction, onSale, wateringForecast, sqlMode = false, notesPanel, timezone, onStatistics, onArchive }) {
  const {
    handleWaterPlant, handleFertilizePlant, deleteWateringEntry, deleteFertilizingEntry,
    handleDeletePlant, toggleNeedReplant, togglePinPlant, toggleHidePlant,
    addNoteToPlant, deleteNoteFromPlant, restorePlant, permanentlyDeletePlant,
  } = actions;
  const { editingId, draft: editPlant, startEdit: startEditPlant, cancelEdit } = editor;
  const [isDotsMenuOpen, setIsDotsMenuOpen] = useState(false);
  const [editError, setEditError] = useState('');
  const [confirmCancelSale, setConfirmCancelSale] = useState(false);
  const [soilDialog, setSoilDialog] = useState(null);
  const [statisticsOpen, setStatisticsOpen] = useState(false);
  const runAction = (...args) => { if (sqlMode) setIsDotsMenuOpen(false); return executeAction(...args); };
  const sold = isSold(plant);
  const difference = sqlMode ? decimalDifference(plant.salePrice, plant.price) : priceDifference(plant);
  const isEditing = editingId === plant.id;
  const noteInputRef = useAutoResizeTextarea(noteText, isEditing, isTrash);

  const notes = plant.notes || [];
  const sortedNotes = [...notes].sort(
    (a, b) => new Date(b.createdAt) - new Date(a.createdAt)
  );
  const latestNotes = sortedNotes.slice(0, 3);
  const olderNotes = sortedNotes.slice(3);
  const wateringLog = Array.isArray(plant.wateringLog) ? plant.wateringLog : [];
  const forecast = !isTrash && isActivePlant(plant)
    ? (sqlMode ? wateringForecast : wateringForecast ?? getWateringForecast(wateringLog, new Date(), plant.wateringSettings, plant.soilCheckLog, plant.wateringCheckOverride)) : null;
  const fertilizingLog = Array.isArray(plant.fertilizingLog) ? plant.fertilizingLog : [];
  const needReplant = !!plant.replanted;
  const isPinned = !!plant.pinned;
  const isHidden = !!plant.hidden;

  const submitNote = async () => {
    if (isPending || !noteText.trim()) return;
    const saved = await runAction(
      () => addNoteToPlant(plant.id, notes, noteText),
      'Не удалось сохранить заметку. Попробуйте ещё раз.'
    );
    if (saved) onNoteTextChange('');
  };

  const submitEdit = async (event) => {
    event.preventDefault();
    if (isPending || editor.isProcessingPhoto) return;
    if (!editPlant.name.trim()) {
      setEditError('Введите название растения.');
      return;
    }
    setEditError('');
    try {
      if (!sqlMode) parsePrice(editPlant.price);
      if (sold && !sqlMode) saleFields(editPlant);
      if (!sold && !isTrash && editPlant.wateringSettings !== undefined) validateWateringSettings(editPlant.wateringSettings);
    } catch (error) { setEditError(error.message); return; }
    const saved = await runAction(
      () => actions.savePlant(plant.id, editPlant),
      'Не удалось сохранить изменения. Попробуйте ещё раз.'
    );
    if (saved) cancelEdit();
  };

  const renderNoteItem = (note) => (
    <li key={note.id} className='notesItem'>
      <div>
        <div className='notesText'>{note.text}</div>
        <div className='notesDate'>
          {formatDate(note.createdAt)}{' '}
          {new Date(note.createdAt).toLocaleTimeString('ru-RU', {
            hour: '2-digit',
            minute: '2-digit',
          })}
        </div>
      </div>
      {!isTrash && !sold && (
        <button
          className='btn btnDelete'
          type='button'
          disabled={isPending}
          onClick={() => runAction(
            () => deleteNoteFromPlant(plant.id, notes, note.id),
            'Не удалось удалить заметку. Попробуйте ещё раз.'
          )}
        >
          ✖
        </button>
      )}
    </li>
  );

  return (
    <div
      role='listitem'
      aria-label={plant.name}
      aria-busy={isPending}
      className={`plantWrap ${isPinned ? 'plantWrap--pinned' : ''} ${isTrash ? 'plantWrap--trash' : ''} ${sold ? 'plantWrap--sold' : ''}`}
      onMouseLeave={() => setIsDotsMenuOpen(false)}
    >
      {isPending && <CardSavingOverlay />}
      {soilDialog && forecast && forecast.mode !== 'off' && <SoilCheckDialog plant={plant} postpone={soilDialog === 'postpone'} isPending={isPending}
        sqlMode={sqlMode} onClose={() => setSoilDialog(null)} onSave={(action, revision) => runAction(() => sqlMode ? actions.saveSoilCheck(plant.id, action, revision) : actions.saveSoilCheck(plant.id, action), 'Не удалось сохранить проверку. Попробуйте ещё раз.')} />}
      {confirmCancelSale && <ModalDialog labelledBy={`cancelSale-${plant.id}`} onClose={() => setConfirmCancelSale(false)} isBusy={isPending}>
        <h2 id={`cancelSale-${plant.id}`}>Отменить продажу?</h2>
        <p>«{plant.name}» вернётся в основную коллекцию. Цена и дата продажи будут очищены.</p>
        <div className='modalButtons'>
          <button className='btn btnCancel' disabled={isPending} onClick={() => setConfirmCancelSale(false)}>Оставить продажу</button>
          <button className='btn btnSubmit' disabled={isPending} onClick={async () => {
            const saved = await runAction(() => sqlMode ? actions.cancelSale(plant.id, confirmCancelSale.revision) : actions.cancelSale(plant.id), 'Не удалось отменить продажу. Попробуйте ещё раз.');
            if (saved) setConfirmCancelSale(false);
          }}>Вернуть в коллекцию</button>
        </div>
      </ModalDialog>}
      {statisticsOpen && <PlantCareStatistics plant={plant} onClose={() => setStatisticsOpen(false)} />}
      <div className='plantInfo'>
        {isEditing ? (
          <PlantForm
            showDetails={sqlMode}
            fieldsDisabled={sqlMode && editor.locked}
            photoForm={editor}
            showWateringSettings={!isTrash && isActivePlant(plant)}
            name={editPlant.name}
            acquiredAt={editPlant.acquiredAt}
            onNameChange={(newName) =>
              editor.setField('name', newName)
            }
            onDateChange={(newDate) =>
              editor.setField('acquiredAt', newDate)
            }
            onSubmit={submitEdit}
            onCancel={() => { setEditError(''); (editor.discard || cancelEdit)(); }}
            isSubmitting={isPending}
            error={editError || editor.photoError}
            isProcessingPhoto={editor.isProcessingPhoto}
          />
        ) : (
          <>
            <div className='aboutPlant'>
              <div className={`badge badge--replant ${needReplant ? 'badge--active' : ''}`}><img src={iconEmojiShovel} alt='iconEmojiShovel'/></div>
              <PlantName name={plant.name} />
              <div className="aboutPlantWrap">
                <div className='photoInfo'>
                  <PlantPhoto plant={plant} className='plantPhoto' aspectRatio='4 / 6' />

                  {!sold && <><PlantCareHistory
                    plantId={plant.id}
                    log={wateringLog} timezone={timezone} onArchive={onArchive ? () => onArchive(plant) : undefined}
                    forecast={forecast}
                    forecastVariant='card'
                    soilCheckLog={plant.soilCheckLog}
                    onCheck={forecast && forecast.mode !== 'off' ? () => setSoilDialog('check') : undefined}
                    onPostpone={() => setSoilDialog('postpone')}
                    onDeleteSoilCheck={forecast && forecast.mode !== 'off' ? checkedAt => runAction(() => actions.deleteSoilCheck(plant.id, checkedAt), 'Не удалось удалить проверку. Попробуйте ещё раз.') : undefined}
                    title='Полив'
                    historyTitle='История полива'
                    emptyMessage='Ещё не поливали'
                    icon={iconEmojiDroplet}
                    iconAlt='iconEmojiDroplet'
                    actionClassName='btnWatering'
                    listClassName='wateringList'
                    isTrash={isTrash}
                    isPending={isPending}
                    onAction={() => runAction(
                      () => handleWaterPlant(plant.id, wateringLog),
                      'Не удалось сохранить полив. Попробуйте ещё раз.'
                    )}
                    onDelete={(id, log, date) => runAction(
                      () => deleteWateringEntry(id, log, date),
                      'Не удалось удалить запись полива. Попробуйте ещё раз.'
                    )}
                  />
                  <PlantCareHistory
                    plantId={plant.id}
                    log={fertilizingLog} timezone={timezone} onArchive={onArchive ? () => onArchive(plant) : undefined}
                    title='Удобрение'
                    historyTitle='История удобрения'
                    emptyMessage='Ещё не удобряли'
                    icon={iconEmojiTestTube}
                    iconAlt='iconEmojiTestTube'
                    actionClassName='btnFertilizing'
                    listClassName='fertilizingList'
                    isTrash={isTrash}
                    isPending={isPending}
                    onAction={() => runAction(
                      () => handleFertilizePlant(plant.id, fertilizingLog),
                      'Не удалось сохранить удобрение. Попробуйте ещё раз.'
                    )}
                    onDelete={(id, log, date) => runAction(
                      () => deleteFertilizingEntry(id, log, date),
                      'Не удалось удалить запись удобрения. Попробуйте ещё раз.'
                    )}
                  /></>}
                </div>
                <div className='textInfos'>
                  <p className='dateOfAppearance'>
                    <strong>Дата появления: </strong>
                    {plant.acquiredAt ? (sqlMode && /^\d{4}-\d{2}-\d{2}$/.test(plant.acquiredAt) ? plant.acquiredAt.split('-').reverse().join('.') : formatDate(plant.acquiredAt)) : 'неизвестно'}
                  </p>

                  <p className='purchasePrice'>Цена покупки: {sqlMode ? exactMoney(plant.price) : purchasePriceText(plant.price)}</p>
                  {sold && <>
                    <p className='saleDate'>Дата продажи: {sqlMode ? plant.soldAt.split('-').reverse().join('.') : formatDate(plant.soldAt)}</p>
                    <p className='salePrice'>Цена продажи: {sqlMode ? exactMoney(plant.salePrice) : formatMoney(plant.salePrice ?? 0)}</p>
                    {difference !== null && <p className={`saleDifference ${sqlMode ? String(difference).startsWith('-') ? 'saleDifference--negative' : 'saleDifference--positive' : difference < 0 ? 'saleDifference--negative' : 'saleDifference--positive'}`}>Разница: {sqlMode ? exactMoney(difference, true) : formatDifference(difference)}</p>}
                    <details className='soldHistory'>
                      <summary>История ухода и заметки</summary>
                      {[['Полив', wateringLog], ['Удобрение', fertilizingLog]].map(([title, log]) => <section key={title}>
                        <h3>{title}</h3>
                        {log.length ? <ul>{[...log].reverse().map((date, index) => <li key={`${date}-${index}`}>{formatDate(date)}</li>)}</ul> : <p>Нет записей.</p>}
                      </section>)}
                      <h3>Заметки</h3>
                      {notesPanel || (sortedNotes.length ? <ul className='notesList'>{sortedNotes.map(renderNoteItem)}</ul> : <p>Пока нет заметок.</p>)}
                    </details>
                  </>}

                  {!sold && (notesPanel || <div className='notesBlock'>
                    {!isTrash && (
                      <div className='notesAdd'>
                        <textarea
                          ref={noteInputRef}
                          className='input notesInput'
                          rows={1}
                          aria-label='Новая заметка'
                          placeholder='Новая заметка...'
                          value={noteText}
                          disabled={isPending}
                          onChange={(e) => onNoteTextChange(e.target.value)}
                        />
                        <button
                          className='btn btnSubmit'
                          type='button'
                          onClick={submitNote}
                          disabled={isPending}
                          aria-label='Сохранить заметку'
                        >
                          ↩
                        </button>
                      </div>
                    )}

                    {sortedNotes.length === 0 && (
                      <p className='notesEmpty'>Пока нет заметок.</p>
                    )}

                    {sortedNotes.length > 0 && (
                      <>
                        <ul className='notesList'>
                          {latestNotes.map(renderNoteItem)}
                        </ul>
                        {olderNotes.length > 0 && (
                          <details className='notesMore'>
                            <summary>
                              Показать все заметки ({sortedNotes.length - 3})
                            </summary>
                            <ul className='notesList'>
                              {olderNotes.map(renderNoteItem)}
                            </ul>
                          </details>
                        )}
                      </>
                    )}
                  </div>)}

                  {isTrash && (
                    <div className="trashInfo">
                        <p>
                            Удалено:{' '}
                            {formatDate(plant.deletedAt)}
                        </p>

                        <p>Хранится в корзине до удаления вручную.</p>

                    </div>
                  )}
                </div>
              </div>
              
              {!isTrash && (
                <div className='btnsWrap cardBtns'>
                  {isDotsMenuOpen && (
                    <>
                      <button className='btn' disabled={isPending} onClick={() => { setIsDotsMenuOpen(false); if (onStatistics) onStatistics(plant); else setStatisticsOpen(true); }}>Статистика ухода</button>
                      <button
                        className='btn btnEdit'
                        aria-label={sold ? 'Редактировать' : undefined}
                        disabled={isPending}
                        onClick={() => { setIsDotsMenuOpen(false); startEditPlant(plant); }}
                      >
                        <span>
                          <img src={iconEmojiPencil} alt='iconEmojiPencil'/>
                        </span>
                      </button>
                      {!sold && <><button
                        className={`btn btnPin ${isPinned ? 'btnPin--active' : ''}`}
                        disabled={isPending}
                        onClick={() => runAction(
                          () => togglePinPlant(plant.id, isPinned),
                          'Не удалось изменить закрепление. Попробуйте ещё раз.'
                        )}
                      >
                        <span>
                          <img src={iconEmojiPushpin} alt='iconEmojiPushpin'/>
                        </span>
                      </button>
                      <button
                        className={`btn btnReplant ${needReplant ? 'btnReplant--active' : ''}`}
                        disabled={isPending}
                        onClick={() => runAction(
                          () => toggleNeedReplant(plant.id, needReplant),
                          'Не удалось изменить отметку пересадки. Попробуйте ещё раз.'
                        )}
                      >
                        <span>
                          <img src={iconEmojiShovel} alt='iconEmojiShovel'/>
                        </span>
                      </button>
                      <button
                        className={`btn btnHide ${isHidden ? 'btnHide--active' : ''}`}
                        disabled={isPending}
                        onClick={() => runAction(
                          () => toggleHidePlant(plant.id, isHidden),
                          'Не удалось изменить видимость растения. Попробуйте ещё раз.'
                        )}
                      >
                        <span>
                          <img src={iconEmojiEye} alt='iconEmojiEye'/>
                        </span>
                        <span>
                          <img src={iconEmojiEyeOff} alt='iconEmojiEyeOff'/>
                        </span>
                      </button></>}
                      {sold ? <button className='btn' aria-label='Отменить продажу' title='Отменить продажу' disabled={isPending}
                        onClick={() => { setIsDotsMenuOpen(false); setConfirmCancelSale(sqlMode ? plant : true); }}>
                        <span><img src={recycleIcon} alt='' /></span>
                      </button> : !plant.isWishlisted && <button className='btn btnSell' aria-label='Продано' title='Продано' disabled={isPending}
                        onClick={() => { setIsDotsMenuOpen(false); onSale(); }}>
                        <span><img src={saleIcon} alt='' /></span>
                      </button>}
                      <button
                        className='btn btnDelete'
                        aria-label={sold ? 'Удалить' : undefined}
                        disabled={isPending}
                        onClick={() => runAction(
                          () => handleDeletePlant(plant.id),
                          'Не удалось переместить растение в корзину. Попробуйте ещё раз.'
                        )}
                      >
                        <span>
                          <img src={iconEmojiWastebasket} alt='iconEmojiWastebasket'/>
                        </span>
                      </button>
                    </>
                  )}
                  <button
                    className='btn btnDotsMenu'
                    onClick={() => setIsDotsMenuOpen((prev) => !prev)}
                  >
                    {isDotsMenuOpen ? (
                      <span><img src={closeIcon} alt='close'/></span>
                    ) : (
                      <span><img src={dotsMenuIcon} alt='menu'/></span>
                    )}
                  </button>
                </div>
              )}

              {isTrash && (
                <div className='btnsWrap cardBtns'>
                  <button
                    className="btn btnRestore"
                    aria-label="Восстановить растение"
                    disabled={isPending}
                    onClick={() => runAction(
                      () => restorePlant(plant.id),
                      'Не удалось восстановить растение. Попробуйте ещё раз.'
                    )}
                  >
                    <span><img src={recycleIcon} alt='' /></span>
                  </button>

                  <button
                    className="btn btnDelete"
                    aria-label="Удалить растение навсегда"
                    disabled={isPending || sqlMode}
                    onClick={() => runAction(
                      () => permanentlyDeletePlant(plant.id),
                      'Не удалось удалить растение навсегда. Попробуйте ещё раз.'
                    )}
                  >
                    <span><img src={iconEmojiWastebasket} alt='' /></span>
                  </button>
                </div>
              )}
            </div>
          </>
        )}
      </div>
    </div>
  );
}

export default PlantCard;
