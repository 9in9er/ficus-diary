import { ApiError, SqlApiClient } from './client';
import { Fields, Plant, PlantApi, plantDto } from './plants';

export type PhotoVariant = 'thumbnail' | 'original';
export type PhotoIdentity = Pick<Plant, 'id' | 'photoGeneration'>;
export interface PhotoRead {
  plantId: string;
  photoGeneration: number;
  variant: PhotoVariant;
}
interface Draft { plant: Plant; state: 'draft' | 'published'; expiresAt: string | null }
interface Ticket { uploadId: string; url: string; expiresIn: number }
interface Receipt extends PhotoIdentity { revision: number }
interface Commit { receipt: Omit<Receipt, 'id'> & { uploadId: string }; plant: Plant }
export type PhotoForm = Fields & { isWishlisted?: boolean };
const ROOT = '/api/v1';
export function photoPath(item: PhotoRead) {
  if (!/^[A-Za-z0-9_-]{1,128}$/.test(item.plantId) || !Number.isSafeInteger(item.photoGeneration) || item.photoGeneration < 0 || !['thumbnail', 'original'].includes(item.variant)) throw new ApiError(0, 'invalid_photo_read');
  return `${ROOT}/plants/${item.plantId}/photo?variant=${item.variant}&photoGeneration=${item.photoGeneration}`;
}

export class PhotoApi {
  constructor(public readonly client: SqlApiClient, private plants = new PlantApi(client)) {}
  file(item: PhotoRead, signal: AbortSignal) {
    return this.client.request<Blob>(photoPath(item), { response: 'blob', signal, revalidatePhoto: true });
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
    const path = `${ROOT}/photo-uploads/${ticket.uploadId}/content`;
    if (!/^[a-f0-9-]{36}$/.test(ticket.uploadId) || ticket.url !== path) throw new ApiError(0, 'invalid_response');
    return this.client.request<{ uploadId: string; state: 'uploaded' }>(path, {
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

interface Waiter { signal: AbortSignal; priority: number; resolve: (value: string) => void; reject: (error: unknown) => void; cleanup: () => void }
interface Pending {
  item: PhotoRead;
  waiters: Set<Waiter>;
  priority: number;
  readyAt: number;
  attempts: number;
  controller?: AbortController;
  url?: string;
  thumbnail?: Blob;
  validatedAt?: number;
}
const readKey = ({ plantId, photoGeneration, variant }: PhotoRead) => JSON.stringify([plantId, photoGeneration, variant]);
const cancelled = () => new ApiError(0, 'request_aborted');
export const PHOTO_CONCURRENCY = 4;
export const PHOTO_START_INTERVAL = 125;

interface HeldThumbnail {
  blob: Blob;
  mount: AbortSignal;
  item: PhotoRead;
  validatedAt: number;
  cleanup: () => void;
}
const MAX_HELD = 24;
const MAX_HELD_BYTES = 1 * 1024 * 1024;
const MAX_AGE = 12000;

/** Active subscribers share an object URL. New mounts revalidate through the HTTP cache. */
export class PhotoImages {
  // This pool counts compressed blobs only. No offscreen image URL is kept alive.
  // Remounts, retries and different account scopes must go back through HTTP.
  private held = new Map<string, HeldThumbnail>();
  private heldBytes = 0;
  private boundary = 0;
  private entries = new Map<string, Pending>();
  private timer: ReturnType<typeof setTimeout> | undefined;
  private active = 0;
  private permits = PHOTO_CONCURRENCY;
  private lastRefill = Date.now();
  private pausedUntil = 0;
  constructor(private api: PhotoApi) {}

  private release(key: string) {
    const saved = this.held.get(key);
    if (!saved) return;
    this.held.delete(key);
    this.heldBytes -= saved.blob.size;
    saved.cleanup();
  }

  forgetRecent = () => {
    this.boundary++;
    for (const key of this.held.keys()) this.release(key);
    for (const entry of this.entries.values()) entry.thumbnail = undefined;
  };

  private reusable() {
    return typeof document !== 'undefined' && !document.hidden && navigator.onLine
      && this.api.client.canHoldThumbnail();
  }

  private keep(key: string, entry: Pending, mount: AbortSignal) {
    const { thumbnail, validatedAt } = entry;
    if (!thumbnail || validatedAt === undefined || !thumbnail.size || thumbnail.size > MAX_HELD_BYTES
      || mount.aborted || !this.reusable() || !entry.url) return;
    const age = Date.now() - validatedAt;
    if (age < 0 || age >= MAX_AGE) return;
    while (this.held.size >= MAX_HELD || this.heldBytes + thumbnail.size > MAX_HELD_BYTES) {
      this.release(this.held.keys().next().value!);
    }
    const expire = () => this.release(key);
    const timer = setTimeout(expire, MAX_AGE - age);
    mount.addEventListener('abort', expire, { once: true });
    this.held.set(key, { item: entry.item, blob: thumbnail, validatedAt, mount, cleanup: () => {
      clearTimeout(timer);
      mount.removeEventListener('abort', expire);
    } });
    this.heldBytes += thumbnail.size;
  }

  read(item: PhotoRead, signal: AbortSignal, priority = 2, mount?: AbortSignal): Promise<string> {
    if (signal.aborted) return Promise.reject(cancelled());
    const key = readKey(item);
    const entry: Pending = this.entries.get(key) ?? { item, waiters: new Set<Waiter>(), priority, readyAt: 0, attempts: 0 };
    const saved = this.held.get(key);
    if (saved) {
      this.release(key);
      const age = Date.now() - saved.validatedAt;
      if (mount === saved.mount && !mount.aborted && this.reusable() && age >= 0 && age < MAX_AGE) {
        entry.url = URL.createObjectURL(saved.blob);
        entry.thumbnail = saved.blob;
        entry.validatedAt = saved.validatedAt;
      }
    }
    entry.priority = Math.min(entry.priority, priority);
    this.entries.set(key, entry);
    return new Promise((resolve, reject) => {
      const cleanup = () => signal.removeEventListener('abort', abort);
      const waiter = { signal, priority, resolve, reject, cleanup };
      const abort = () => {
        cleanup();
        entry.waiters.delete(waiter);
        reject(cancelled());
        if (!entry.waiters.size) {
          if (mount) this.keep(key, entry, mount);
          this.drop(key, entry);
        }
        else entry.priority = Math.min(...Array.from(entry.waiters, member => member.priority));
      };
      entry.waiters.add(waiter);
      signal.addEventListener('abort', abort, { once: true });
      if (entry.url) resolve(entry.url);
      else this.schedule();
    });
  }

  prioritize(item: PhotoRead, signal: AbortSignal, priority: number) {
    const entry = this.entries.get(readKey(item));
    if (!entry) return;
    entry.waiters.forEach(waiter => { if (waiter.signal === signal) waiter.priority = priority; });
    entry.priority = Math.min(...Array.from(entry.waiters, waiter => waiter.priority));
    this.schedule();
  }

  changed(plant: PhotoIdentity) {
    for (const [key, { item }] of this.held) {
      if (item.plantId === plant.id && item.photoGeneration < plant.photoGeneration) this.release(key);
    }
    for (const [key, entry] of this.entries) {
      if (entry.item.plantId === plant.id && entry.item.photoGeneration < plant.photoGeneration) this.drop(key, entry);
    }
  }

  clear() {
    this.forgetRecent();
    for (const [key, entry] of this.entries) this.drop(key, entry);
    clearTimeout(this.timer);
    this.timer = undefined;
  }

  private drop(key: string, entry: Pending, error: unknown = cancelled()) {
    if (this.entries.get(key) !== entry) return;
    this.entries.delete(key);
    entry.controller?.abort();
    if (entry.url) URL.revokeObjectURL(entry.url);
    entry.waiters.forEach(waiter => { waiter.cleanup(); waiter.reject(error); });
    entry.waiters.clear();
  }

  private schedule() {
    clearTimeout(this.timer);
    this.timer = undefined;
    if (this.active >= PHOTO_CONCURRENCY) return;
    const queued = Array.from(this.entries.values()).filter(entry => !entry.url && !entry.controller);
    if (!queued.length) return;
    const now = Date.now();
    this.refill(now);
    const ready = queued.filter(entry => entry.readyAt <= now).sort((a, b) => a.priority - b.priority);
    const start = Math.max(this.permits > 0 ? now : this.lastRefill + PHOTO_START_INTERVAL, this.pausedUntil, Math.min(...queued.map(entry => entry.readyAt)));
    // A short initial scheduling window allows visible cards to precede nearby ones.
    if (!ready.length || start > now) {
      this.timer = setTimeout(() => this.schedule(), Math.max(1, start - now));
      return;
    }
    this.timer = setTimeout(() => {
      this.timer = undefined;
      if (this.entries.get(readKey(ready[0].item)) === ready[0] && !ready[0].controller) {
        this.permits--;
        void this.load(ready[0]);
      }
      this.schedule();
    }, 0);
  }

  private refill(now: number) {
    const elapsed = Math.floor((now - this.lastRefill) / PHOTO_START_INTERVAL);
    if (elapsed <= 0) return;
    this.permits = Math.min(PHOTO_CONCURRENCY, this.permits + elapsed);
    this.lastRefill += elapsed * PHOTO_START_INTERVAL;
  }

  private async load(entry: Pending) {
    const key = readKey(entry.item);
    const controller = new AbortController();
    entry.controller = controller;
    entry.attempts++;
    this.active++;
    try {
      const started = Date.now(), boundary = this.boundary;
      const blob = await this.api.file(entry.item, controller.signal);
      if (this.entries.get(key) !== entry) return;
      if (entry.item.variant === 'thumbnail' && boundary === this.boundary && this.reusable()) {
        entry.thumbnail = blob;
        entry.validatedAt = started;
      }
      entry.url = URL.createObjectURL(blob);
      entry.waiters.forEach(waiter => waiter.resolve(entry.url!));
    } catch (error) {
      if (this.entries.get(key) !== entry) return;
      if (error instanceof ApiError && [401, 403, 404].includes(error.status)) this.forgetRecent();
      const transient = error instanceof ApiError && (error.status === 429 || [502, 503, 504].includes(error.status) || ['network_error', 'request_timeout'].includes(error.code));
      if (transient) {
        const delay = Math.max(500 * 2 ** (entry.attempts - 1) + Math.random() * 250, (error.retryAfter ?? 0) * 1000);
        // All image consumers share the pause, including when this item has exhausted retries.
        this.pausedUntil = Math.max(this.pausedUntil, Date.now() + delay);
        this.permits = 1;
        this.lastRefill = this.pausedUntil;
        if (entry.attempts < 3) { entry.readyAt = this.pausedUntil; return; }
      }
      this.drop(key, entry, error);
    } finally {
      entry.controller = undefined;
      this.active--;
      this.schedule();
    }
  }
}
