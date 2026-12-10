import { renderHook } from '@testing-library/react';
import { addDoc, doc, onSnapshot, updateDoc, deleteDoc, runTransaction } from 'firebase/firestore';
import { mockTransaction } from '../testUtils/firestoreTransaction';
import { usePlants } from './usePlants';
import { photoRequest, savePlantPhoto } from '../services/plantPhotos';

jest.mock('../firebase', () => ({ db: {} }));
jest.mock('../services/plantPhotos', () => ({ photoRequest: jest.fn(), savePlantPhoto: jest.fn() }));
jest.mock('firebase/firestore', () => ({
  getDoc: jest.fn(), getDocs: jest.fn(), orderBy: jest.fn(), limit: jest.fn(),
  collection: jest.fn(), query: jest.fn(), where: jest.fn(), doc: jest.fn(),
  onSnapshot: jest.fn(), addDoc: jest.fn(), updateDoc: jest.fn(), deleteDoc: jest.fn(), runTransaction: jest.fn(),
}));
const user = { uid: 'owner' };

test.each([['850', 850], ['0', 0], ['', null]])('purchase price %p is persisted as %p on creation and metadata edit', async (price, expected) => {
  const { result } = renderHook(() => usePlants(user));
  const draft = { name: 'Ficus', acquiredAt: '', price };
  await result.current.actions.createPlant(draft);
  expect(addDoc.mock.calls[0][1].price).toBe(expected);
  await result.current.actions.savePlant('plant', draft);
  expect(updateDoc).toHaveBeenCalledWith({ id: 'plant' }, { name: 'Ficus', acquiredAt: '', price: expected });
});

test('purchase and sale prices survive saves through both photo API paths', async () => {
  const { result } = renderHook(() => usePlants(user));
  const draft = { name: 'Ficus', acquiredAt: '', price: '0', hasSale: true, soldAt: '2026-11-26', salePrice: '1200' };
  await result.current.actions.savePlant('plant', { ...draft, photoBlob: new Blob(['photo']) });
  expect(savePlantPhoto).toHaveBeenCalledWith(user, expect.objectContaining({ fields: {
    name: 'Ficus', acquiredAt: '', price: 0, soldAt: '2026-11-26', salePrice: 1200,
  } }));
  await result.current.actions.savePlant('plant', { ...draft, photoSource: 'url', photoUrl: 'https://example.com/photo.jpg' });
  expect(photoRequest).toHaveBeenCalledWith(user, expect.objectContaining({ fields: {
    name: 'Ficus', acquiredAt: '', price: 0, soldAt: '2026-11-26', salePrice: 1200,
  } }));
});
beforeEach(() => {
  jest.resetAllMocks();
  doc.mockImplementation((db, collection, id) => ({ id: id || 'new-id' }));
  onSnapshot.mockImplementation((query, cb) => { cb({ docs: [] }); return jest.fn(); });
  savePlantPhoto.mockResolvedValue({ photoKey: 'new-key' });
  updateDoc.mockResolvedValue();
  mockTransaction(runTransaction, updateDoc, () => ({ userId: 'owner', wateringLog: [] }));
});

test('new plant with photo keeps its ID on retry and does not create a partial document', async () => {
  const draft = { name: 'Ficus', acquiredAt: '', photoBlob: new Blob(['webp'], { type: 'image/webp' }) };
  savePlantPhoto.mockRejectedValueOnce(new Error('offline'));
  const { result } = renderHook(() => usePlants(user));
  await expect(result.current.actions.createPlant(draft)).rejects.toThrow();
  await result.current.actions.createPlant({ ...draft, name: 'Ficus retry' });
  expect(savePlantPhoto.mock.calls.map((call) => call[1].plantId)).toEqual(['new-id', 'new-id']);
  expect(savePlantPhoto.mock.calls[1][1].fields.name).toBe('Ficus retry');
  expect(addDoc).not.toHaveBeenCalled();
});

test.each(['savePlant', 'saveWish'])('%s metadata never writes photo or photoKey, including null and undefined', async (action) => {
  const { result } = renderHook(() => usePlants(user));
  for (const extra of [{}, { photo: null }, { photo: undefined }]) {
    await result.current.actions[action]('plant', { name: 'Ficus', acquiredAt: '', photoKey: 'stored-key', ...extra });
  }
  expect(updateDoc).toHaveBeenCalledTimes(3);
  for (const [ref, fields] of updateDoc.mock.calls) {
    expect(ref).toEqual({ id: 'plant' });
    expect(fields.name).toBe('Ficus');
    expect(fields).not.toHaveProperty('photo');
    expect(fields).not.toHaveProperty('photoKey');
  }
  expect(savePlantPhoto).not.toHaveBeenCalled();
});

test.each(['createPlant', 'createWish'])('%s without a file never writes photo, photoKey, or photoBlob', async (action) => {
  const { result } = renderHook(() => usePlants(user));
  await result.current.actions[action]({ name: 'Ficus', acquiredAt: '', photoKey: null, photoBlob: null });
  expect(addDoc).toHaveBeenCalledTimes(1);
  const fields = addDoc.mock.calls[0][1];
  expect(fields).not.toHaveProperty('photo');
  expect(fields).not.toHaveProperty('photoKey');
  expect(fields).not.toHaveProperty('photoBlob');
  expect(savePlantPhoto).not.toHaveBeenCalled();
});

test.each(['createPlant', 'createWish', 'savePlant', 'saveWish'])('%s with a file sends only metadata fields to the photo service', async (action) => {
  const draft = { name: 'Ficus', acquiredAt: '', photoKey: 'stored-key', photoBlob: new Blob(['webp'], { type: 'image/webp' }) };
  const { result } = renderHook(() => usePlants(user));
  if (action.startsWith('create')) await result.current.actions[action](draft);
  else await result.current.actions[action]('plant', draft);
  expect(savePlantPhoto).toHaveBeenCalledTimes(1);
  const options = savePlantPhoto.mock.calls[0][1];
  expect(options.blob).toBe(draft.photoBlob);
  expect(options.fields.name).toBe('Ficus');
  expect(options.fields).not.toHaveProperty('photo');
  expect(options.fields).not.toHaveProperty('photoKey');
  expect(options.fields).not.toHaveProperty('photoBlob');
  expect(addDoc).not.toHaveBeenCalled();
  expect(updateDoc).not.toHaveBeenCalled();
});

test.each([
  ['createPlant', true, false], ['savePlant', false, false],
  ['createWish', true, true], ['saveWish', false, false],
])('%s saves an external URL through the protected API without uploading a file', async (action, creating, isWishlisted) => {
  const { result } = renderHook(() => usePlants(user));
  const draft = { name: 'Ficus', acquiredAt: '', description: '', price: '', links: '',
    photoSource: 'url', photoUrl: ' https://example.com/image?id=123 ', photoKey: 'old-key' };
  const args = creating ? [draft] : ['plant', draft];
  await result.current.actions[action](...args);
  expect(photoRequest).toHaveBeenCalledWith(user, expect.objectContaining({
    action: 'link', plantId: creating ? 'new-id' : 'plant', creating, isWishlisted,
    photo: 'https://example.com/image?id=123', fields: expect.objectContaining({ name: 'Ficus' }),
  }));
  expect(addDoc).not.toHaveBeenCalled();
  expect(updateDoc).not.toHaveBeenCalled();
  expect(savePlantPhoto).not.toHaveBeenCalled();
});

test('invalid URL drafts never reach Firestore or the photo API', async () => {
  const { result } = renderHook(() => usePlants(user));
  await expect(result.current.actions.createPlant({ name: 'Ficus', photoSource: 'url', photoUrl: 'javascript:alert(1)' })).rejects.toThrow('http://');
  expect(photoRequest).not.toHaveBeenCalled();
  expect(addDoc).not.toHaveBeenCalled();
});

test('opening old trash never automatically deletes records; permanent deletion uses API', async () => {
  onSnapshot.mockImplementation((query, cb) => {
    cb({ docs: [{ id: 'old-trash', data: () => ({ name: 'Ficus', deletedAt: '2020-01-01', photoKey: 'stored-key' }) }] });
    return jest.fn();
  });
  const { result } = renderHook(() => usePlants(user));
  expect(deleteDoc).not.toHaveBeenCalled();
  expect(photoRequest).not.toHaveBeenCalled();
  await result.current.actions.permanentlyDeletePlant('old-trash');
  expect(photoRequest).toHaveBeenCalledWith(user, { action: 'delete', plantId: 'old-trash' });
  expect(deleteDoc).not.toHaveBeenCalled();
});

test.each(['file', 'url', 'none'])('watering settings are saved atomically with %s photo edits', async (photoSource) => {
  const { result } = renderHook(() => usePlants(user));
  const wateringSettings = { mode: 'fixed', fixedIntervalDays: 12 };
  const draft = { name: 'Ficus', acquiredAt: '', wateringSettings, ...(photoSource === 'file' ? { photoBlob: new Blob(['webp']) }
    : photoSource === 'url' ? { photoSource: 'url', photoUrl: 'https://example.com/image' } : {}) };
  await result.current.actions.savePlant('plant', draft);
  const fields = photoSource === 'file' ? savePlantPhoto.mock.calls[0][1].fields
    : photoSource === 'url' ? photoRequest.mock.calls[0][1].fields : updateDoc.mock.calls[0][1];
  expect(fields).toMatchObject({ name: 'Ficus', wateringSettings });
});
test('invalid settings fail before any write or photo request', () => {
  const { result } = renderHook(() => usePlants(user));
  expect(() => result.current.actions.savePlant('plant', { name: 'Ficus', acquiredAt: '', wateringSettings: { mode: 'fixed', fixedIntervalDays: 0 } })).toThrow();
  expect(updateDoc).not.toHaveBeenCalled(); expect(photoRequest).not.toHaveBeenCalled(); expect(savePlantPhoto).not.toHaveBeenCalled();
});
test('care, sale, trash and restore patches never overwrite watering settings', async () => {
  const { result } = renderHook(() => usePlants(user));
  const actions = result.current.actions;
  await actions.handleWaterPlant('plant', []);
  await actions.deleteWateringEntry('plant', ['date'], 'date');
  await actions.handleDeletePlant('plant'); await actions.restorePlant('plant');
  await actions.sellPlant('plant', { soldAt: '2026-10-28', salePrice: '0' });
  await actions.cancelSale('plant'); await actions.acquireWish('plant');
  for (const [, patch] of updateDoc.mock.calls) expect(patch).not.toHaveProperty('wateringSettings');
});

test('watering reads fresh history and clears the previous cycle override instead of replacing with stale UI history', async () => {
  const first = '2026-11-01T10:00:00.000Z', concurrent = '2026-11-08T10:00:00.000Z';
  mockTransaction(runTransaction, updateDoc, () => ({ userId: 'owner', wateringLog: [first, concurrent],
    soilCheckLog: [{ checkedAt: '2026-11-09T10:00:00.000Z', wateringAt: concurrent, condition: 'wet' }], wateringCheckOverride: { until: '2026-11-11', wateringAt: concurrent, reason: 'postponed', createdAt: '2026-11-09T10:00:00.000Z' } }));
  const { result } = renderHook(() => usePlants(user));
  await result.current.actions.handleWaterPlant('plant', [first]);
  const patch = updateDoc.mock.calls[0][1];
  expect(patch.wateringLog.slice(0, 2)).toEqual([first, concurrent]); expect(patch.wateringLog).toHaveLength(3);
  expect(patch.wateringCheckOverride).toBeNull(); expect(patch).not.toHaveProperty('soilCheckLog');
});

test('deleting a linked watering invalidates its override and keeps checks for explanation without retraining them', async () => {
  const entry = '2026-11-01T10:00:00.000Z';
  mockTransaction(runTransaction, updateDoc, () => ({ userId: 'owner', wateringLog: [entry],
    wateringCheckOverride: { until: '2026-11-11', wateringAt: entry, reason: 'postponed', createdAt: '2026-11-09T10:00:00.000Z' } }));
  const { result } = renderHook(() => usePlants(user));
  await result.current.actions.deleteWateringEntry('plant', [], entry);
  expect(updateDoc).toHaveBeenCalledWith({ id: 'plant' }, expect.objectContaining({ wateringLog: [], wateringCheckOverride: null }));
});

test('care-page actions recheck hidden state while ordinary collection actions keep their existing behavior', async () => {
  mockTransaction(runTransaction, updateDoc, () => ({ userId: 'owner', hidden: true, wateringLog: [] }));
  const { result } = renderHook(() => usePlants(user));
  await expect(result.current.actions.handleWaterPlant('plant', undefined, true)).rejects.toThrow('недоступно');
  expect(updateDoc).not.toHaveBeenCalled();
  await result.current.actions.handleWaterPlant('plant', []);
  expect(updateDoc).toHaveBeenCalledTimes(1);
});
