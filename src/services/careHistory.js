import { collection, collectionGroup, doc, getDoc, getDocs, query, where, orderBy, limit, startAfter, runTransaction } from 'firebase/firestore';
import { db } from '../firebase';
import { eventId, legacyEvents, patchEvents, historyQueryBounds, eventDay } from '../utils/careHistory';
import { wateringPatch, soilActionPatch, removeSoilCheckPatch, validOverride } from '../utils/soilChecks.ts';
import { isActivePlant } from '../utils/smartWatering.ts';

export const HISTORY_PAGE_SIZE = 50;
const cache = new Map();
const pageCache = new Map();
export function invalidateCareHistory() { cache.clear(); pageCache.clear(); }
export function hasCareStatisticsCache(options) { return cache.get(JSON.stringify(options))?.state === 'ready'; }
export function assertCareVersion(plant) {
  if (Number.isInteger(plant.careHistoryVersion) && plant.careHistoryVersion > 1) throw Object.assign(new Error('Приложение обновилось. Обновите страницу, чтобы продолжить работу'), { code: 'care-history-version-mismatch' });
}
const historyRef = id => collection(db, 'plants', id, 'careEvents');
const refFor = (id, event) => doc(db, 'plants', id, 'careEvents', event.id);
const dataOf = e => { const { id, ...data } = e; return data; };
const version = plant => JSON.stringify([plant.careHistoryRevision || 0, plant.wateringLog, plant.fertilizingLog, plant.soilCheckLog, plant.wateringCheckOverride]);

// Read phase is separate so bulk callers can finish ALL reads before any write.
export async function prepareCareWrite(tx, plantRef, plant, patch, { removing, intended = [], knownSnapshots = new Map() } = {}) {
  const added = [...patchEvents(plant, patch, plantRef.id), ...intended];
  const seed = plant.careHistoryVersion === 1 ? [] : legacyEvents(plant, plantRef.id);
  const candidates = [...new Map([...seed, ...added, ...(removing ? [removing] : [])].map(e => [e.id, e])).values()];
  const snapshots = await Promise.all(candidates.map(e => knownSnapshots.get(e.id) || tx.get(refFor(plantRef.id, e))));
  return () => {
    candidates.forEach((event, i) => {
      if (event.id === removing?.id) tx.set(refFor(plantRef.id, event), { ...dataOf(event), deleted: true });
      else if (!snapshots[i].exists()) tx.set(refFor(plantRef.id, event), dataOf(event));
    });
    tx.update(plantRef, { ...patch, careHistoryVersion: 1, careHistoryRevision: (plant.careHistoryRevision || 0) + 1 });
  };
}

export async function mutateCare(uid, id, request, visibleOnly = false) {
  const ref = doc(db, 'plants', id), at = new Date(request.at);
  // Deletion queries use a parent revision fence: retry if any history write races the query.
  for (let attempt = 0; attempt < 5; attempt++) {
    let fence, attemptedVersion, older = [];
    const removing = request.kind.startsWith('delete');
    if (removing) {
      const before = await getDoc(ref); if (!before.exists() || before.data().userId !== uid) throw new Error('Нет доступа к растению.');
      fence = version(before.data());
      const type = request.type;
      const rows = await getDocs(query(historyRef(id), where('userId', '==', uid), where('type', '==', type), where('deleted', '==', false), orderBy('at', 'desc'), limit(type === 'soilCheck' ? 33 : 9)));
      older = rows.docs.map(s => ({ ...s.data(), id: s.id }));
    }
    try {
      await runTransaction(db, async tx => {
        const snapshot = await tx.get(ref);
        if (!snapshot.exists()) throw new Error('Растение не найдено.');
        const plant = snapshot.data();
        attemptedVersion = version(plant);
        if (!uid || plant.userId !== uid || plant._photoDeleting || !isActivePlant(plant) || (visibleOnly && plant.hidden)) throw new Error('Действие недоступно для этого растения.');
        assertCareVersion(plant);
        const knownSnapshots = new Map();
        if (!removing) {
          const type = request.kind === 'water' ? 'watering' : request.kind === 'fertilize' ? 'fertilizing' : request.action?.kind === 'postpone' ? 'checkPostponed' : 'soilCheck';
          const receipt = await tx.get(doc(db, 'plants', id, 'careEvents', eventId(type, request.at)));
          knownSnapshots.set(eventId(type, request.at), receipt);
          if (receipt.exists()) return;
        }
        if (fence && fence !== version(plant)) throw Object.assign(new Error('retry'), { historyConflict: true });
        let patch, deletedEvent;
        if (request.kind === 'water') patch = wateringPatch(plant, at);
        else if (request.kind === 'fertilize') patch = { fertilizingLog: [...new Set([...(Array.isArray(plant.fertilizingLog) ? plant.fertilizingLog : []), request.at])].sort().slice(-8) };
        else if (request.kind === 'soil') patch = soilActionPatch(plant, request.action, at);
        else if (removing) {
          const type = request.type, field = { watering: 'wateringLog', fertilizing: 'fertilizingLog', soilCheck: 'soilCheckLog' }[type];
          if (!field) throw new Error('Недоступный тип события.');
          const known = [...legacyEvents(plant, id), ...older].filter(e => e.type === type && e.at !== request.entry && !e.deleted);
          const events = [...new Map(known.map(e => [e.id, e])).values()].sort((a, b) => a.at.localeCompare(b.at)).slice(type === 'soilCheck' ? -32 : -8);
          patch = type === 'soilCheck' ? removeSoilCheckPatch(plant, request.entry) : {};
          patch[field] = type === 'soilCheck' ? events.map(e => ({ checkedAt: e.at, wateringAt: e.wateringAt, condition: e.condition })) : events.map(e => e.at);
          if (type === 'watering' && validOverride(plant.wateringCheckOverride) && plant.wateringCheckOverride.wateringAt === request.entry) patch.wateringCheckOverride = null;
          deletedEvent = older.find(e => e.at === request.entry) || legacyEvents(plant, id).find(e => e.type === type && e.at === request.entry);
          if (!deletedEvent) return;
        } else throw new Error('Неизвестное действие.');
        const intended = ['water', 'fertilize'].includes(request.kind) ? [{
          id: eventId(request.kind === 'water' ? 'watering' : 'fertilizing', request.at),
          type: request.kind === 'water' ? 'watering' : 'fertilizing', at: request.at, plantId: id, userId: uid, deleted: false,
        }] : [];
        const write = await prepareCareWrite(tx, ref, plant, patch, { removing: deletedEvent, intended, knownSnapshots });
        write();
      });
      invalidateCareHistory(); return;
    } catch (error) {
      // Rules can observe a competing revision before the SDK reports ABORTED.
      // Retry only after proving that the owned parent really changed.
      if (error.code === 'permission-denied' && attempt < 4) {
        const fresh = await getDoc(ref);
        if (fresh.exists() && fresh.data().userId === uid && version(fresh.data()) !== attemptedVersion) continue;
      }
      if (!error.historyConflict || attempt === 4) throw error;
    }
  }
}

export async function loadHistoryPage(options) {
  const key = JSON.stringify({ ...options, cursor: options.cursor?.ref?.path || options.cursor?.id });
  if (pageCache.has(key)) return pageCache.get(key);
  const promise = readHistoryPage(options); pageCache.set(key, promise);
  if (pageCache.size > 40) pageCache.delete(pageCache.keys().next().value);
  try { return await promise; } catch (error) { pageCache.delete(key); throw error; }
}
async function readHistoryPage({ uid, plantId, from, to, type = 'all', cursor, size = HISTORY_PAGE_SIZE, includeBoundaryEvents = false }) {
  const source = plantId ? historyRef(plantId) : collectionGroup(db, 'careEvents');
  const bounds = historyQueryBounds({ from, to });
  const constraints = [where('userId', '==', uid), where('at', '>=', bounds.from), where('at', '<', bounds.to)];
  if (type !== 'all') constraints.push(where('type', '==', type));
  constraints.push(orderBy('at', 'desc'), limit(Math.min(size, 500)));
  if (cursor) constraints.push(startAfter(cursor));
  const snapshot = await getDocs(query(source, ...constraints));
  return { events: snapshot.docs.map(s => ({ ...s.data(), id: s.id })).filter(e => !e.deleted && (includeBoundaryEvents || (eventDay(e.at) >= from && eventDay(e.at) < to))), cursor: snapshot.docs.at(-1), more: snapshot.size === Math.min(size, 500) };
}

const cancelled = () => Object.assign(new Error('Statistics request cancelled'), { name: 'AbortError' });
export function loadCareStatistics(options, { signal } = {}) {
  const key = JSON.stringify(options);
  if (signal?.aborted) return Promise.reject(cancelled());
  let job = cache.get(key);
  if (!job) {
    job = { state: 'pending', users: 0, controller: new AbortController() };
    const ensureActive = () => { if (job.controller.signal.aborted) throw cancelled(); };
    job.promise = Promise.resolve().then(async () => {
    const events = []; let cursor;
    // Explicit read ceiling; never silently present truncated totals as complete.
    for (let page = 0; page < 100; page++) {
      ensureActive();
      const result = await loadHistoryPage({ ...options, cursor, size: 500, includeBoundaryEvents: true });
      ensureActive();
      events.push(...result.events);
      if (!result.more) {
        if (options.plantId && options.from !== '1000-01-01') {
          const preceding = await getDocs(query(historyRef(options.plantId), where('userId', '==', options.uid), where('type', '==', 'watering'), where('deleted', '==', false), where('at', '<', historyQueryBounds(options).from), orderBy('at', 'desc'), limit(1)));
          ensureActive();
          events.push(...preceding.docs.map(s => ({ ...s.data(), id: s.id })));
        }
        return events;
      }
      cursor = result.cursor;
    }
    throw new Error('Слишком много событий. Выберите более короткий период.');
    }).then(events => { job.state = 'ready'; return events; }, error => { if (cache.get(key) === job) cache.delete(key); throw error; });
    cache.set(key, job);
    if (cache.size > 12) cache.delete(cache.keys().next().value);
  }
  return new Promise((resolve, reject) => {
    job.users++;
    let finished = false;
    const finish = (callback, value) => {
      if (finished) return; finished = true; signal?.removeEventListener('abort', abort); job.users--;
      callback(value);
      // StrictMode can immediately subscribe again. Never cancel another consumer.
      if (!job.users && job.state === 'pending') Promise.resolve().then(() => {
        if (!job.users && job.state === 'pending') {
          job.controller.abort(); if (cache.get(key) === job) cache.delete(key);
        }
      });
    };
    const abort = () => finish(reject, cancelled());
    signal?.addEventListener('abort', abort, { once: true });
    job.promise.then(value => finish(resolve, value), error => finish(reject, error));
  });
}
