import { createContext, useContext, useEffect, useState } from 'react';
import { isHttpsPhotoUrl } from '../utils/photoUrl';
import PlantPhotoView from '../components/PlantPhotoView';

export const SqlPhotoContext = createContext(null);

function useSqlPhoto(plant, enabled, variant) {
  const links = useContext(SqlPhotoContext);
  const { id, photoGeneration, photoKey, photo } = plant;
  const [result, setResult] = useState(null);
  const identity = JSON.stringify([id, photoGeneration, variant, photoKey, photo]);
  const [retryState, setRetryState] = useState(null);
  const attempt = retryState?.identity === identity ? retryState.count : 0;
  const current = result?.identity === identity && result.links === links && result.attempt === attempt ? result : null;
  const item = { plantId: id, photoGeneration, variant };

  useEffect(() => {
    if (!enabled || !photoKey || !links || !Number.isSafeInteger(photoGeneration)) return undefined;
    const controller = new AbortController();
    const request = { plantId: id, photoGeneration, variant };
    const scope = { identity, links, attempt };
    const resolve = async () => {
      try {
        const link = await links.read(request, controller.signal);
        if (!controller.signal.aborted) setResult({ ...scope, link });
      } catch {
        if (!controller.signal.aborted) setResult({ ...scope, failed: true });
      }
    };
    void resolve();
    return () => controller.abort();
  }, [links, enabled, id, photoGeneration, variant, photoKey, identity, attempt]);

  const reset = () => {
    if (current?.link) links.invalidate(item, current.link.url);
    setResult(null);
    setRetryState({ identity, count: attempt + 1 });
  };
  return {
    src: enabled && !current?.failed ? (photoKey ? current?.link?.url : isHttpsPhotoUrl(photo) ? photo : null) : null,
    failed: !!current?.failed,
    revision: attempt,
    retry: reset,
    onError: () => {
      if (attempt === 0 && current?.link && Date.now() >= current.link.refreshAt) { reset(); return; }
      if (current?.link) links.invalidate(item, current.link.url);
      setResult({ identity, links, attempt, failed: true });
    },
  };
}

export default function SqlPlantPhoto(props) {
  return <PlantPhotoView {...props} usePhoto={useSqlPhoto} sql />;
}
