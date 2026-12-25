import { createContext, useContext, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { isHttpsPhotoUrl } from '../utils/photoUrl';
import PlantPhotoView from '../components/PlantPhotoView';

export const SqlPhotoContext = createContext(null);

function useSqlPhoto(plant, enabled, variant, priority) {
  const links = useContext(SqlPhotoContext);
  const { id, photoGeneration, photoKey, photo } = plant;
  const [result, setResult] = useState(null);
  const active = useRef(null);
  const mount = useRef(null);
  const identity = JSON.stringify([id, photoGeneration, variant, photoKey, photo]);
  const [retryState, setRetryState] = useState(null);
  const attempt = retryState?.identity === identity ? retryState.count : 0;
  const current = result?.identity === identity && result.links === links && result.attempt === attempt ? result : null;

  useLayoutEffect(() => {
    if (!links || !photoKey || variant !== 'thumbnail') return undefined;
    const card = new AbortController();
    mount.current = card.signal;
    return () => { card.abort(); mount.current = null; };
  }, [links, identity, photoKey, variant, attempt, plant.deletedAt]);

  useEffect(() => {
    if (!enabled || !photoKey || !links || !Number.isSafeInteger(photoGeneration)) return undefined;
    const controller = new AbortController();
    active.current = controller;
    const request = { plantId: id, photoGeneration, variant };
    const scope = { identity, links, attempt };
    const resolve = async () => {
      try {
        const url = await links.read(request, controller.signal, variant === 'original' ? 1 : 2, mount.current);
        if (!controller.signal.aborted) setResult({ ...scope, url });
      } catch {
        if (!controller.signal.aborted) setResult({ ...scope, failed: true });
      }
    };
    void resolve();
    return () => { controller.abort(); if (active.current === controller) active.current = null; setResult(previous => previous?.identity === identity ? null : previous); };
  }, [links, enabled, id, photoGeneration, variant, photoKey, identity, attempt]);
  useEffect(() => { if (active.current) links?.prioritize({ plantId: id, photoGeneration, variant }, active.current.signal, priority); }, [links, enabled, id, photoGeneration, variant, priority, attempt]);

  const reset = () => {
    setResult(null);
    setRetryState({ identity, count: attempt + 1 });
  };
  return {
    src: enabled && !current?.failed ? (photoKey ? current?.url : isHttpsPhotoUrl(photo) ? photo : null) : null,
    failed: !!current?.failed,
    revision: attempt,
    retry: reset,
    onError: () => {
      links?.forgetRecent();
      setResult({ identity, links, attempt, failed: true });
    },
  };
}

export default function SqlPlantPhoto(props) {
  return <PlantPhotoView {...props} usePhoto={useSqlPhoto} sql />;
}
