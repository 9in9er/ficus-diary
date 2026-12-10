import { createContext, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { collection, addDoc, query, where, onSnapshot, doc, updateDoc, runTransaction } from 'firebase/firestore';
import { db } from '../firebase';
import { getLocalDate } from '../utils/plantDates';
import { getWishlistDetails } from '../utils/wishlist';
import { photoRequest, savePlantPhoto } from '../services/plantPhotos';
import { getDraftPhotoUrl } from '../utils/photoUrl';
import { parsePrice, saleFields } from '../utils/plantSales';
import { validateWateringSettings, wateringSettingsChanged, isActivePlant } from '../utils/smartWatering.ts';
import { soilActionPatch, removeSoilCheckPatch, validOverride, wateringPatch } from '../utils/soilChecks.ts';
import useCalendarNow from './useCalendarNow';
import { useAuth } from './useAuth';
import { buildCareModel } from '../utils/careDashboard';

const CARE_LOG_LIMIT = 8;

const PlantsContext = createContext(null);

export function PlantsProvider({ children }) {
  const { user } = useAuth();
  return <PlantStoreProvider key={user?.uid || 'signed-out'} user={user}>{children}</PlantStoreProvider>;
}

function PlantStoreProvider({ user, children }) {
  const state = usePlantStore(user);
  return <PlantsContext.Provider value={state}>{children}</PlantsContext.Provider>;
}

export function usePlants(user) {
  const shared = useContext(PlantsContext);
  // Standalone consumers/tests keep their old API; a shared consumer never subscribes again.
  const local = usePlantStore(shared ? null : user);
  return shared || local;
}

function usePlantStore(user) {
  const [plants, setPlants] = useState([]);
  const [loadingPlants, setLoadingPlants] = useState(true);
  const [plantsError, setPlantsError] = useState('');
  const userId = user?.uid;
  const newPhotoPlantIds = useRef(new WeakMap());
  const now = useCalendarNow();
  const referenceTime = now.getTime();
  const care = useMemo(() => buildCareModel(plants, new Date(referenceTime)), [plants, referenceTime]);

  useEffect(() => {
    setPlants([]);
    setPlantsError('');
    if (!userId) {
      setLoadingPlants(false);
      return;
    }
    setLoadingPlants(true);
    const plantsQuery = query(collection(db, 'plants'), where('userId', '==', userId));
    return onSnapshot(plantsQuery, (snapshot) => {
      setPlants(snapshot.docs.map((item) => ({ ...item.data(), id: item.id })));
      setLoadingPlants(false);
    }, () => {
      setPlantsError('Не удалось загрузить растения. Обновите страницу и попробуйте ещё раз.');
      setLoadingPlants(false);
    });
  }, [userId]);

  const updatePlant = (id, changes) => updateDoc(doc(db, 'plants', id), changes);
  const transactPlant = (id, getPatch, activeOnly = false, visibleOnly = false) => runTransaction(db, async (transaction) => {
    const ref = doc(db, 'plants', id);
    const snapshot = await transaction.get(ref);
    if (!snapshot.exists()) throw new Error('Растение не найдено.');
    const current = snapshot.data();
    if (!userId || current.userId !== userId || current._photoDeleting || (activeOnly && !isActivePlant(current)) || (visibleOnly && current.hidden)) throw new Error('Действие недоступно для этого растения.');
    transaction.update(ref, getPatch(current));
  });

  const saveWithPhoto = (id, draft, fields, creating = false, isWishlisted = false) => {
    let plantId = id;
    if (creating) {
      const previous = newPhotoPlantIds.current.get(draft.photoBlob);
      plantId = previous?.uid === userId ? previous.id : doc(collection(db, 'plants')).id;
      newPhotoPlantIds.current.set(draft.photoBlob, { uid: userId, id: plantId });
    }
    return savePlantPhoto(user, { plantId, blob: draft.photoBlob, fields, creating, isWishlisted });
  };

  const createPlant = async (draft) => {
    if (!draft.name.trim() || !userId) throw new Error('Не заполнены данные растения или аккаунта.');
    if (draft.photoSource === 'url') return saveWithPhotoUrl(null, draft, {
      name: draft.name, acquiredAt: draft.acquiredAt || '', price: parsePrice(draft.price),
    }, true);
    if (draft.photoBlob) return saveWithPhoto(null, draft, {
      name: draft.name, acquiredAt: draft.acquiredAt || '', price: parsePrice(draft.price),
    }, true);
    await addDoc(collection(db, 'plants'), {
      name: draft.name,
      acquiredAt: draft.acquiredAt,
      price: parsePrice(draft.price),
      wateringLog: [], fertilizingLog: [], notes: [],
      userId,
      createdAt: new Date().toISOString(),
      pinned: false, hidden: false, deletedAt: null,
    });
  };

  const savePlant = (id, draft) => {
    const fields = { name: draft.name, acquiredAt: draft.acquiredAt, price: parsePrice(draft.price),
      ...(!draft.hasSale && draft.wateringSettings !== undefined
        ? { wateringSettings: validateWateringSettings(draft.wateringSettings) } : {}),
      ...(draft.hasSale ? saleFields(draft) : {}) };
    if (draft.photoSource === 'url') return saveWithPhotoUrl(id, draft, fields);
    if (draft.photoBlob) return saveWithPhoto(id, draft, fields);
    return fields.wateringSettings === undefined ? updatePlant(id, fields) : transactPlant(id, current => ({ ...fields,
      ...(wateringSettingsChanged(current.wateringSettings, fields.wateringSettings) ? { wateringCheckOverride: null } : {}) }));
  };

  const createWish = async (draft) => {
    if (!draft.name.trim() || !userId) throw new Error('Не заполнены данные растения или аккаунта.');
    const fields = { name: draft.name.trim(), ...getWishlistDetails(draft) };
    if (draft.photoSource === 'url') return saveWithPhotoUrl(null, draft, fields, true, true);
    if (draft.photoBlob) return saveWithPhoto(null, draft, fields, true, true);
    await addDoc(collection(db, 'plants'), {
      ...fields,
      isWishlisted: true, userId, createdAt: new Date().toISOString(),
      deletedAt: null, hidden: false, pinned: false,
    });
  };

  const saveWish = (id, draft) => {
    const fields = { name: draft.name.trim(), ...getWishlistDetails(draft) };
    if (draft.photoSource === 'url') return saveWithPhotoUrl(id, draft, fields);
    return draft.photoBlob ? saveWithPhoto(id, draft, fields) : updatePlant(id, fields);
  };

  const saveWithPhotoUrl = (id, draft, fields, creating = false, isWishlisted = false) => {
    const photo = getDraftPhotoUrl(draft);
    return photoRequest(user, { action: 'link', plantId: id || doc(collection(db, 'plants')).id,
      photo, fields, creating, isWishlisted });
  };

  const appendCareEntry = (id, field, log) => {
    const entries = Array.isArray(log) ? log : [];
    return updatePlant(id, { [field]: [...entries, new Date().toISOString()].slice(-CARE_LOG_LIMIT) });
  };

  const deleteCareEntry = (id, field, log, entryToDelete) => {
    const entries = Array.isArray(log) ? log : [];
    return updatePlant(id, { [field]: entries.filter((entry) => entry !== entryToDelete) });
  };

  const addNoteToPlant = async (id, notes, text) => {
    if (!text.trim()) return;
    await updatePlant(id, { notes: [...(notes || []), {
      id: Date.now().toString(), text, createdAt: new Date().toISOString(),
    }] });
  };

  const actions = {
    createPlant,
    savePlant,
    createWish,
    saveWish,
    sellPlant: (id, draft) => updatePlant(id, { ...saleFields(draft), hidden: false, pinned: false }),
    cancelSale: (id) => updatePlant(id, { soldAt: null, salePrice: null, hidden: false, pinned: false }),
    acquireWish: (id) => updatePlant(id, {
      isWishlisted: false, acquiredAt: getLocalDate(),
      createdAt: new Date().toISOString(),
      wateringLog: [], fertilizingLog: [], notes: [],
      pinned: false, hidden: false, replanted: false, deletedAt: null,
    }),
    handleDeletePlant: (id) => updatePlant(id, {
      deletedAt: new Date().toISOString(), hidden: false, pinned: false,
    }),
    restorePlant: (id) => updatePlant(id, { deletedAt: null }),
    permanentlyDeletePlant: (id) => photoRequest(user, { action: 'delete', plantId: id }),
    handleWaterPlant: (id, log, visibleOnly = false) => transactPlant(id, current => wateringPatch(current, new Date()), true, visibleOnly),
    handleFertilizePlant: (id, log) => appendCareEntry(id, 'fertilizingLog', log),
    deleteWateringEntry: (id, log, entry, visibleOnly = false) => transactPlant(id, current => ({
      wateringLog: (Array.isArray(current.wateringLog) ? current.wateringLog : []).filter(value => value !== entry),
      ...(validOverride(current.wateringCheckOverride) && current.wateringCheckOverride.wateringAt === entry ? { wateringCheckOverride: null } : {}),
    }), true, visibleOnly),
    saveSoilCheck: (id, action, visibleOnly = false) => transactPlant(id, current => soilActionPatch(current, action, new Date()), true, visibleOnly),
    deleteSoilCheck: (id, checkedAt, visibleOnly = false) => transactPlant(id, current => removeSoilCheckPatch(current, checkedAt), true, visibleOnly),
    deleteFertilizingEntry: (id, log, entry) => deleteCareEntry(id, 'fertilizingLog', log, entry),
    addNoteToPlant,
    deleteNoteFromPlant: (id, notes, noteId) => updatePlant(id, {
      notes: (notes || []).filter((note) => note.id !== noteId),
    }),
    // Сохраняем существующее имя поля Firestore для совместимости с данными.
    toggleNeedReplant: (id, needsReplant) => updatePlant(id, { replanted: !needsReplant }),
    togglePinPlant: (id, pinned) => updatePlant(id, { pinned: !pinned }),
    toggleHidePlant: (id, hidden) => updatePlant(id, { hidden: !hidden }),
  };

  return { plants, loadingPlants, plantsError, actions, care, now };
}
