import { useEffect, useId, useRef, useState } from 'react';
import { isHttpPhotoUrl, isHttpsPhotoUrl } from '../utils/photoUrl';
import ModalDialog from './ModalDialog';
import closeIcon from '../i/icons/close.svg';
import '../styles/PlantPhoto.scss';

export default function PlantPhotoView({ usePhoto, plant, className, alt = plant.name, lazy = true, variant = 'thumbnail', zoomable = lazy, aspectRatio = '4 / 5' }) {
  const imageRef = useRef(null);
  const [nearViewport, setNearViewport] = useState(() => !lazy || typeof IntersectionObserver === 'undefined');
  const [visible, setVisible] = useState(() => !lazy || typeof IntersectionObserver === 'undefined');
  const enabled = !lazy || nearViewport;
  const hasPhoto = !!plant.photoKey || isHttpsPhotoUrl(plant.photo);
  const photoIdentity = (variant === 'thumbnail' && plant.photoThumbKey) || plant.photoKey || plant.photo;
  const originalIdentity = JSON.stringify([plant.id, plant.photoGeneration, plant.photoKey, plant.photo]);
  const [expandedPhoto, setExpandedPhoto] = useState(null);
  const titleId = useId();
  useEffect(() => {
    if (!lazy || !hasPhoto || !imageRef.current || typeof IntersectionObserver === 'undefined') return undefined;
    const observer = new IntersectionObserver((entries) => {
      const near = entries.some((entry) => entry.isIntersecting);
      setNearViewport(near);
    }, { rootMargin: '300px' });
    observer.observe(imageRef.current.closest('[role="listitem"]') || imageRef.current);
    return () => observer.disconnect();
  }, [lazy, hasPhoto, photoIdentity]);
  useEffect(() => {
    if (!lazy || !hasPhoto || !imageRef.current || typeof IntersectionObserver === 'undefined') return undefined;
    const observer = new IntersectionObserver(entries => setVisible(entries.some(entry => entry.isIntersecting)));
    observer.observe(imageRef.current.closest('[role="listitem"]') || imageRef.current);
    return () => observer.disconnect();
  }, [lazy, hasPhoto, photoIdentity]);
  const { src, failed, retry, onError, revision } = usePhoto(plant, enabled, variant, variant === 'original' ? 1 : visible ? 0 : 2);
  const isExternal = !plant.photoKey && isHttpPhotoUrl(plant.photo);
  const placeholder = hasPhoto && lazy && (!src || failed);
  const image = hasPhoto && <img ref={imageRef}
    key={`${photoIdentity}-${revision}`} className={className}
    src={src || undefined} alt={src ? alt : ''} aria-hidden={!src || undefined}
    referrerPolicy='no-referrer' loading={lazy ? 'lazy' : undefined}
    decoding='async' width={lazy ? 150 : undefined} height={lazy ? 188 : undefined}
    style={{ visibility: src || placeholder ? undefined : 'hidden', color: placeholder ? 'transparent' : undefined,
      background: placeholder ? '#eee' : undefined, ...(lazy ? { aspectRatio, height: 'auto' } : {}) }}
    onError={onError} />;
  return <>
    {image && (zoomable ? <button type='button' className='plantPhotoButton' disabled={!src || failed}
      aria-label={`Увеличить фото: ${alt}`} onClick={() => setExpandedPhoto(originalIdentity)}>{image}</button> : image)}
    {failed && <span className='formError' role='status'>Не удалось загрузить фото. {isExternal && 'Изображение недоступно или сайт запрещает его показ. '}<button type='button' className='btn' onClick={retry}>Повторить</button></span>}
    {hasPhoto && zoomable && expandedPhoto === originalIdentity && <ModalDialog labelledBy={titleId}
      className='plantPhotoDialog' onClose={() => setExpandedPhoto(null)}>
      <h2 id={titleId}>{alt}</h2>
      <button type='button' className='plantPhotoClose' aria-label='Закрыть' title='Закрыть'
        onClick={() => setExpandedPhoto(null)}>
        <img src={closeIcon} alt='' aria-hidden='true' />
      </button>
      <PlantPhotoView usePhoto={usePhoto} plant={plant} className='plantPhotoFull' alt={alt} lazy={false} variant='original' zoomable={false} />
    </ModalDialog>}
  </>;
}
