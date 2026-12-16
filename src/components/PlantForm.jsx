import PlantPhotoInput from './PlantPhotoInput';
import WateringSettingsForm from './WateringSettingsForm';
import '../styles/PlantForm.scss';

function PlantForm({
  name,
  acquiredAt,
  photoForm,
  onNameChange,
  onDateChange,
  onSubmit,
  onCancel,
  isSubmitting = false,
  isProcessingPhoto = false,
  error = '',
  showWateringSettings = false,
  showDetails = false,
  fieldsDisabled = false,
}) {
  const locked = isSubmitting || fieldsDisabled || photoForm.cancellingUpload;
  const legacyPrice = showDetails && photoForm.draft.price && !/^\d+(?:\.\d{1,2})?$/.test(photoForm.draft.price);
  return (
    <form className='mainForm' onSubmit={(event) => {
      if (!photoForm.isPhotoReady) { event.preventDefault(); return; }
      onSubmit(event);
    }} aria-label='Данные растения' aria-busy={isSubmitting}>
      <div className='mainForm_wrap'>
        <div className='nameAndDate'>
          <label className='nameLabel'>
            Название растения
            <input
              className='input inputPlantName'
              type='text'
              placeholder='напр. алоказия фрайдек'
              value={name}
              onChange={(e) => onNameChange(e.target.value)}
              required
              disabled={locked}
            />
          </label>
          <label className='dateLabel'>
            Дата появления
            <input
              className='plantDate'
              type='date'
              value={acquiredAt}
              onChange={(e) => onDateChange(e.target.value)}
              disabled={locked}
            />
          </label>
        </div>
      </div>

      <label className='moneyLabel'>
        Цена покупки, ₽
        <input className='input' type='number' min='0' max='1000000000000' step='0.01'
          value={legacyPrice ? '' : photoForm.draft.price ?? ''} disabled={locked}
          onChange={(event) => photoForm.setField('price', event.target.value)} />
      </label>
      {legacyPrice && <small>Сохранённая примерная цена: {photoForm.draft.price}. Она сохранится, если не вводить новую цену. <button type='button' disabled={locked} onClick={() => photoForm.setField('price', '')}>Очистить сохранённую цену</button></small>}
      {photoForm.draft.hasSale && <div className='saleFields'>
        <label className='moneyLabel'>Цена продажи, ₽
          <input className='input' type='number' min='0' max='1000000000000' step='0.01' required
            value={photoForm.draft.salePrice ?? ''} disabled={locked}
            onChange={(event) => photoForm.setField('salePrice', event.target.value)} />
        </label>
        <label className='moneyLabel'>Дата продажи
          <input className='plantDate' type='date' required value={photoForm.draft.soldAt} disabled={locked}
            onChange={(event) => photoForm.setField('soldAt', event.target.value)} />
        </label>
      </div>}

      {showDetails && <details className='plantExtraFields'>
        <summary>Описание и ссылки</summary>
        <label>Описание<textarea className='input' value={photoForm.draft.description ?? ''} disabled={locked} onChange={event => photoForm.setField('description', event.target.value)} /></label>
        <label>Ссылки, по одной в строке<textarea className='input' value={photoForm.draft.links ?? ''} disabled={locked} onChange={event => photoForm.setField('links', event.target.value)} /></label>
      </details>}
      <PlantPhotoInput form={photoForm} disabled={locked} />
      {showWateringSettings && <WateringSettingsForm form={photoForm} disabled={locked} />}
      {fieldsDisabled && <small>Результат сохранения неизвестен. Повторите сохранение с прежними данными.</small>}
      {error && <p className='formError' role='alert'>{error}</p>}
      {photoForm.cancelUpload && <button className='btn btnToggle' type='button' disabled={photoForm.cancellingUpload} onClick={photoForm.cancelUpload}>Отменить загрузку фото</button>}
      <div className='modalButtons'>
        <button className='btn btnSubmit' type='submit' disabled={isSubmitting || photoForm.cancellingUpload || isProcessingPhoto || !photoForm.isPhotoReady}>
          {isSubmitting ? (photoForm.progress || 'Сохраняем…') : isProcessingPhoto ? 'Обрабатываем фото…' : 'Сохранить'}
        </button>
        <button
          className='btn btnCancel'
          type='button'
          onClick={onCancel}
          disabled={locked}
        >
          Отмена
        </button>
      </div>
    </form>
  );
}

export default PlantForm;
