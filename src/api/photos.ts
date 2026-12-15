import { ApiError, SqlApiClient } from './client';
import { Fields, Plant, PlantApi, plantDto } from './plants';

export type PhotoVariant = 'thumbnail' | 'original';
export type PhotoIdentity = Pick<Plant, 'id' | 'photoGeneration'>;
export interface PhotoRead {
  plantId: string;
  photoGeneration: number;
  variant: PhotoVariant;
}
interface PhotoResult extends PhotoRead {
  state: 'local' | 'external' | 'none' | 'stale_generation' | 'unavailable';
  url?: string;
  expiresIn?: number;
}
interface Draft { plant: Plant; state: 'draft' | 'published'; expiresAt: string | null }
interface Ticket { uploadId: string; url: string; expiresIn: number }
interface Receipt extends PhotoIdentity { revision: number }
interface Commit { receipt: Omit<Receipt, 'id'> & { uploadId: string }; plant: Plant }
export type PhotoForm = Fields & { isWishlisted?: boolean };
const ROOT = '/api/v1';
const capabilityPath = (url: string) => {
  if (!/^\/api\/v1\/photo-files\?token=[A-Za-z0-9._~%=-]+$/.test(url)) throw new ApiError(0, 'invalid_response');
  return url;
};

export class PhotoApi {
  constructor(public readonly client: SqlApiClient, private plants = new PlantApi(client)) {}
  links(items: PhotoRead[], signal: AbortSignal) {
    return this.client.request<{ owner: string; items: PhotoResult[] }>(ROOT + '/photo-links', { method: 'POST', body: { items }, signal });
  }
  file(url: string) {
    return this.client.request<Blob>(capabilityPath(url), { response: 'blob' });
  }
  draft(body: PhotoForm, idempotencyKey: string, signal?: AbortSignal) {
    return this.client.request<Draft>(ROOT + '/photo-drafts', { method: 'POST', body, idempotencyKey, signal });
  }
  cancel(id: string, idempotencyKey: string) {
    return this.client.request<{ id: string; state: 'cancelled' }>(ROOT + '/photo-drafts/' + encodeURIComponent(id), { method: 'DELETE', idempotencyKey });
  }
  ticket(id: string, draft: boolean, size: number, revision: number, idempotencyKey: string, signal: AbortSignal) {
    const path = draft ? ROOT + '/photo-drafts/' + encodeURIComponent(id) : this.plants.path(id);
    return this.client.request<Ticket>(path + '/photo-uploads', { method: 'POST', body: { size }, revision, idempotencyKey, signal });
  }
  put(ticket: Ticket, binary: Blob, signal: AbortSignal) {
    return this.client.request<{ uploadId: string; state: 'uploaded' }>(capabilityPath(ticket.url), {
      method: 'PUT', binary, contentType: 'image/webp', timeoutMs: 120000, signal,
    });
  }
  prepare(id: string, uploadId: string, signal: AbortSignal) {
    return this.client.request<{ uploadId: string; state: 'prepared' }>(this.uploadPath(id, uploadId) + '/prepare', { method: 'POST', timeoutMs: 120000, signal });
  }
  async commit(id: string, uploadId: string, revision: number, idempotencyKey: string) {
    const result = await this.client.request<Commit>(this.uploadPath(id, uploadId) + '/commit', { method: 'POST', revision, idempotencyKey });
    return plantDto(result.plant);
  }
  externalCreate(plant: PhotoForm, photo: string, idempotencyKey: string) {
    return this.client.request<Receipt>(ROOT + '/plants/external-photo', { method: 'POST', body: { plant, photo }, idempotencyKey });
  }
  change(plant: Plant, photo: string | null, idempotencyKey: string) {
    const body = photo === null ? { photoGeneration: plant.photoGeneration } : { photo, photoGeneration: plant.photoGeneration };
    return this.client.request<Receipt & { changed: boolean }>(this.plants.path(plant.id) + '/photo', {
      method: photo === null ? 'DELETE' : 'PUT', body, revision: plant.revision, idempotencyKey,
    });
  }
  private uploadPath(id: string, uploadId: string) {
    return this.plants.path(id) + '/photo-uploads/' + encodeURIComponent(uploadId);
  }
}

interface Link { url: string; refreshAt: number }
interface Waiter { resolve: (value: Link) => void; reject: (error: unknown) => void }
interface Pending {
  item: PhotoRead;
  waiters: Set<Waiter>;
  batch?: { controller: AbortController; entries: Pending[] };
}
const readKey = ({ plantId, photoGeneration, variant }: PhotoRead) => JSON.stringify([plantId, photoGeneration, variant]);
const cancelled = () => new ApiError(0, 'request_aborted');
export const PHOTO_BATCH_LIMIT = 30;

export class PhotoLinks {
  private cached = new Map<string, Link>();
  private pending = new Map<string, Pending>();
  private timer: ReturnType<typeof setTimeout> | undefined;
  constructor(private api: PhotoApi, private owner: string) {}

  read(item: PhotoRead, signal: AbortSignal): Promise<Link> {
    if (signal.aborted) return Promise.reject(cancelled());
    const key = readKey(item);
    const cached = this.cached.get(key);
    if (cached && cached.refreshAt > Date.now()) return Promise.resolve(cached);
    this.cached.delete(key);
    const entry = this.pending.get(key) ?? { item, waiters: new Set<Waiter>() };
    this.pending.set(key, entry);
    return new Promise((resolve, reject) => {
      const cleanup = () => signal.removeEventListener('abort', abort);
      const waiter: Waiter = {
        resolve: value => { cleanup(); resolve(value); },
        reject: error => { cleanup(); reject(error); },
      };
      const abort = () => {
        entry.waiters.delete(waiter);
        waiter.reject(cancelled());
        if (!entry.waiters.size) this.drop(key, entry);
      };
      entry.waiters.add(waiter);
      signal.addEventListener('abort', abort, { once: true });
      if (!entry.batch && this.timer === undefined) this.timer = setTimeout(() => this.flush(), 16);
    });
  }

  invalidate(item: PhotoRead, usedUrl: string) {
    const key = readKey(item);
    if (this.cached.get(key)?.url === usedUrl) this.cached.delete(key);
  }

  changed(plant: PhotoIdentity) {
    for (const [key, link] of this.cached) {
      const [id, generation] = JSON.parse(key);
      if (link.refreshAt <= Date.now() || (id === plant.id && generation < plant.photoGeneration)) this.cached.delete(key);
    }
    for (const [key, entry] of this.pending) {
      if (entry.item.plantId === plant.id && entry.item.photoGeneration < plant.photoGeneration) this.drop(key, entry);
    }
  }

  clear() {
    clearTimeout(this.timer);
    this.timer = undefined;
    this.cached.clear();
    for (const [key, entry] of this.pending) this.drop(key, entry);
  }

  private drop(key: string, entry: Pending) {
    this.pending.delete(key);
    entry.waiters.forEach(waiter => waiter.reject(cancelled()));
    entry.waiters.clear();
    if (entry.batch?.entries.every(member => !member.waiters.size)) entry.batch.controller.abort();
  }

  private flush() {
    this.timer = undefined;
    for (const [key, link] of this.cached) if (link.refreshAt <= Date.now()) this.cached.delete(key);
    for (const variant of ['thumbnail', 'original']) {
      const queued = Array.from(this.pending.values()).filter(entry => !entry.batch && entry.item.variant === variant);
      for (let offset = 0; offset < queued.length; offset += PHOTO_BATCH_LIMIT) void this.batch(queued.slice(offset, offset + PHOTO_BATCH_LIMIT));
    }
  }

  private async batch(entries: Pending[]) {
    const controller = new AbortController();
    const batch = { controller, entries };
    entries.forEach(entry => { entry.batch = batch; });
    const started = Date.now();
    const settle = (entry: Pending, resolve: (waiter: Waiter) => void) => {
      const key = readKey(entry.item);
      if (this.pending.get(key) !== entry) return;
      this.pending.delete(key);
      entry.waiters.forEach(resolve);
      entry.waiters.clear();
    };
    try {
      const result = await this.api.links(entries.map(entry => entry.item), controller.signal);
      if (result.owner !== this.owner || !Array.isArray(result.items)) throw new ApiError(0, 'invalid_response');
      const items = new Map(result.items.map(item => [readKey(item), item]));
      for (const entry of entries) settle(entry, waiter => {
        const key = readKey(entry.item);
        const item = items.get(key);
        if (item?.state !== 'local' || !item.url || !item.expiresIn || item.expiresIn <= 15 || item.expiresIn > 600) {
          waiter.reject(new ApiError(item?.state === 'stale_generation' ? 409 : 404, item?.state === 'stale_generation' ? 'photo_generation_conflict' : 'photo_unavailable'));
          return;
        }
        try {
          const value = { url: capabilityPath(item.url), refreshAt: started + (item.expiresIn - 15) * 1000 };
          if (value.refreshAt <= Date.now()) throw new ApiError(410, 'photo_link_expired');
          this.cached.set(key, value);
          waiter.resolve(value);
        } catch (error) { waiter.reject(error); }
      });
    } catch (error) { entries.forEach(entry => settle(entry, waiter => waiter.reject(error))); }
  }
}
