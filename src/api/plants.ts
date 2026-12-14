import { ApiError, idempotencyKey, SqlApiClient } from './client';
export interface Note { id: string; text: string; createdAt: string; revision: number; ordinal?: number }
export interface WateringSettings { mode: 'smart' | 'fixed' | 'off'; fixedIntervalDays?: number }
export interface Plant {
  id: string; name: string; description: string | null; links: string[]; price: string | null;
  acquiredAt: string | null; createdAt: string | null; revision: number; photoGeneration: number;
  photoKey: string | null; photoThumbKey: string | null; photo: string | null;
  pinned: boolean; hidden: boolean; replanted: boolean; isWishlisted: boolean;
  soldAt: string | null; deletedAt: string | null; salePrice: string | null;
  notes: Note[]; notesCount: number; wateringLog: string[]; fertilizingLog: string[];
  soilCheckLog: unknown[]; wateringSettings: WateringSettings | null; wateringCheckOverride: unknown;
  careHistoryVersion: number; careHistoryRevision: number;
}
export interface Fields { name?: string; description?: string | null; links?: string[]; acquiredAt?: string | null; price?: string | null; pinned?: boolean; hidden?: boolean; replanted?: boolean; wateringSettings?: WateringSettings }
export interface Quota { used: number; active: number; limit: number }
export interface Page { items: Plant[]; total: number; limit: number; offset: number; quota: Quota }
export interface Query { search: string; sort: 'date' | 'name' | 'watering' | 'check'; hidden: 'visible' | 'only'; needsReplant: boolean; due: boolean }
export interface Preferences { plantsSortMode?: Query['sort']; wishlistSortMode?: 'date' | 'name' | 'watering'; plantsGridColumns?: number; wishlistGridColumns?: number; plantsMobileCompact?: boolean }
export interface Settings { timezone: string; preferences: Preferences; revision: number }
export interface NotePage { items: Note[]; total: number }
const fields = ['name', 'description', 'links', 'acquiredAt', 'price', 'pinned', 'hidden', 'replanted', 'wateringSettings'] as const;
const plantKeys = ['id','name','description','links','price','acquiredAt','createdAt','revision','photoGeneration','photoKey','photoThumbKey','photo','pinned','hidden','replanted','isWishlisted','soldAt','deletedAt','salePrice','notes','notesCount','wateringLog','fertilizingLog','soilCheckLog','wateringSettings','wateringCheckOverride','careHistoryVersion','careHistoryRevision'] as const;
export function plantDto(value: Plant): Plant {
  if (!value || typeof value.id !== 'string' || typeof value.name !== 'string' || !Number.isSafeInteger(value.revision) || !Array.isArray(value.notes) || (value.price !== null && typeof value.price !== 'string')) throw new ApiError(0, 'invalid_response');
  // Keep the public DTO, never SQL source envelopes. DECIMAL and calendar days stay strings.
  return Object.fromEntries(plantKeys.map(key => [key, value[key]])) as unknown as Plant;
}
export function userFields(value: Fields, before?: Plant): Fields {
  const result: Fields = {};
  for (const key of fields) if (Object.prototype.hasOwnProperty.call(value, key) && (!before || JSON.stringify(value[key]) !== JSON.stringify(before[key]))) Object.assign(result, { [key]: value[key] });
  return result;
}
export class PlantApi {
  constructor(public readonly client: SqlApiClient) {}
  list(query: Query, offset = 0, signal?: AbortSignal): Promise<Page> {
    const params = new URLSearchParams({ state: 'active', section: 'collection', limit: '50', offset: String(offset), ...Object.fromEntries(Object.entries(query).map(([k,v]) => [k, String(v)])) });
    return this.client.request<Page>('/api/v1/plants?' + params, { signal }).then(page => ({ ...page, items: page.items.map(plantDto) }));
  }
  get(id: string): Promise<Plant> { return this.client.request<Plant>(this.path(id)).then(plantDto); }
  path(id: string): string { if (!/^[A-Za-z0-9_-]{1,128}$/.test(id)) throw new ApiError(0, 'invalid_plant_id'); return '/api/v1/plants/' + id; }
  notes(id: string, offset = 0): Promise<NotePage> { return this.client.request(this.path(id) + '/notes?limit=100&offset=' + offset); }
  settings(): Promise<Settings> { return this.client.request('/api/v1/settings'); }
  quota(): Promise<Quota> { return this.client.request('/api/v1/plants/quota'); }
}
interface Attempt { fingerprint: string; key: string; revision?: number }
export interface PlantState { items: Plant[]; total: number; nextOffset: number; loading: boolean; loadingMore: boolean; error: ApiError | null; moreError: ApiError | null; settings: Settings | null; quota: Quota | null }
const empty = (): PlantState => ({ items: [], total: 0, nextOffset: 0, loading: true, loadingMore: false, error: null, moreError: null, settings: null, quota: null });
/** One account-scoped source of truth; no persisted collection or background polling. */
export class PlantStore {
  private state = empty(); private entities = new Map<string, Plant>(); private ids: string[] = [];
  private listeners = new Set<(value: PlantState) => void>(); private attempts = new Map<string, Attempt>();
  private busy = new Set<string>(); private epoch = 0; private queryEpoch = 0; private disposed = false;
  private pageAbort: AbortController | null = null; private unregister: () => void;
  private drafts = new Set<string>(); private refreshPending = false;
  query: Query = { search: '', sort: 'date', hidden: 'visible', needsReplant: false, due: false };
  constructor(public readonly api: PlantApi) { this.unregister = api.client.registerCache(() => this.clear()); }
  subscribe(fn: (value: PlantState) => void): () => void { this.listeners.add(fn); fn(this.state); return () => this.listeners.delete(fn); }
  hasPending(slot: string): boolean { return this.attempts.has(slot); }
  holdRefresh(id: string, dirty: boolean): void { if (dirty) this.drafts.add(id); else this.drafts.delete(id); if (!this.drafts.size && this.refreshPending && !this.disposed) { this.refreshPending = false; void this.refresh(); } }
  async refresh(): Promise<void> {
    if (this.disposed) return;
    if (this.drafts.size || this.busy.size) { this.refreshPending = true; return; }
    try { await this.refreshSettings(); if (this.drafts.size || this.busy.size) { this.refreshPending = true; return; } this.query.sort = this.state.settings?.preferences.plantsSortMode || 'date'; await this.load(); }
    catch (error) { this.emit({ error: error as ApiError }); }
  }
  private emit(patch: Partial<PlantState>): void { if (this.disposed) return; this.state = { ...this.state, ...patch }; this.listeners.forEach(fn => fn(this.state)); }
  private acceptSettings(settings: Settings): Settings {
    const previous = this.state.settings, current = previous && previous.revision > settings.revision ? previous : settings;
    const pending = this.attempts.get('settings');
    // A newer authoritative revision settles the old CAS attempt: it either
    // committed already or can no longer modify settings with its old If-Match.
    if (pending?.revision !== undefined && current.revision > pending.revision) this.attempts.delete('settings');
    if (current !== previous) this.emit({ settings: current }); return current;
  }
  private current(epoch: number): void { if (this.disposed || epoch !== this.epoch) throw new ApiError(0, 'stale_response'); }
  private upsert(plant: Plant): Plant { const current = this.entities.get(plant.id); if (current && current.revision > plant.revision) return current; this.entities.set(plant.id, plant); return plant; }
  private clear(): void { ++this.epoch; ++this.queryEpoch; this.pageAbort?.abort(); this.entities.clear(); this.ids = []; this.attempts.clear(); this.busy.clear(); this.refreshPending = false; this.emit(empty()); }
  dispose(): void { this.clear(); this.disposed = true; this.unregister(); this.listeners.clear(); }
  async start(): Promise<void> {
    const epoch = this.epoch;
    try { const settings = await this.api.settings(); this.current(epoch); const current = this.acceptSettings(settings); this.query.sort = current.preferences.plantsSortMode || 'date'; await this.load(false); }
    catch (error) { if (epoch === this.epoch) this.emit({ loading: false, error: error as ApiError }); }
  }
  setQuery(patch: Partial<Query>): Promise<void> { this.query = { ...this.query, ...patch }; return this.load(false, true); }
  async load(more = false, changedQuery = false): Promise<void> {
    if (this.disposed || (more && (this.state.loading || this.state.loadingMore || this.state.nextOffset >= this.state.total))) return;
    const epoch = this.epoch, queryEpoch = ++this.queryEpoch; this.pageAbort?.abort(); this.pageAbort = new AbortController();
    const offset = more ? this.state.nextOffset : 0;
    if (!more) {
      if (changedQuery) { this.ids = []; this.emit({ items: [], total: 0, nextOffset: 0 }); }
      this.emit({ loading: true, error: null, moreError: null });
    }
    else this.emit({ loadingMore: true, moreError: null });
    try {
      const page = await this.api.list(this.query, offset, this.pageAbort.signal); this.current(epoch); if (queryEpoch !== this.queryEpoch) return;
      page.items.forEach(plant => this.upsert(plant));
      this.ids = Array.from(new Set([...(more ? this.ids : []), ...page.items.map(plant => plant.id)]));
      this.emit({ items: this.ids.map(id => this.entities.get(id)!), total: page.total, nextOffset: offset + page.items.length, quota: page.quota, loading: false, loadingMore: false });
    } catch (error) { if (epoch === this.epoch && queryEpoch === this.queryEpoch) this.emit(more ? { loadingMore: false, moreError: error as ApiError } : { loading: false, loadingMore: false, error: error as ApiError }); }
  }
  async detail(id: string): Promise<Plant> { const epoch = this.epoch, plant = await this.api.get(id); this.current(epoch); const current = this.upsert(plant); this.emit({ items: this.ids.map(key => this.entities.get(key)!) }); return current; }
  async notes(id: string, offset = 0): Promise<NotePage> { const epoch = this.epoch, page = await this.api.notes(id, offset); this.current(epoch); return page; }
  private async mutate<T>(slot: string, path: string, method: 'POST' | 'PATCH' | 'DELETE', body: unknown, revision?: number): Promise<T> {
    if (this.busy.has(slot)) throw new ApiError(0, 'mutation_busy');
    const fingerprint = JSON.stringify([path, method, body, revision]); const previous = this.attempts.get(slot);
    if (previous && previous.fingerprint !== fingerprint) throw new ApiError(409, 'pending_mutation');
    const attempt = previous || { fingerprint, key: idempotencyKey(), revision }; this.attempts.set(slot, attempt); this.busy.add(slot); const epoch = this.epoch;
    try { const result = await this.api.client.request<T>(path, { method, body, revision, idempotencyKey: attempt.key }); this.current(epoch); this.attempts.delete(slot); return result; }
    catch (error) {
      // An auth/rate rejection of a replay does not settle the earlier lost reply.
      const settled = error instanceof ApiError && error.status >= 400 && error.status < 500 && (!previous || ['revision_conflict','plant_quota','note_quota','note_budget'].includes(error.code));
      if (epoch === this.epoch && settled) this.attempts.delete(slot); throw error;
    }
    finally { this.busy.delete(slot); if (!this.busy.size && !this.drafts.size && this.refreshPending && !this.disposed) { this.refreshPending = false; void this.refresh(); } }
  }
  async create(value: Fields, draftId: string): Promise<void> {
    const body = userFields(value); delete body.pinned; delete body.hidden; delete body.replanted;
    await this.mutate('create:' + draftId, '/api/v1/plants', 'POST', body); await this.load(false);
  }
  async patch(id: string, value: Fields, revision: number): Promise<void> {
    const body = userFields(value); if (!Object.keys(body).length) return;
    await this.mutate('plant:' + id, this.api.path(id), 'PATCH', body, revision);
    const reorder = ['pinned','hidden'].some(key => key in body) || ('replanted' in body && this.query.needsReplant) || ('acquiredAt' in body && this.query.sort === 'date') || ('name' in body && (this.query.sort === 'name' || !!this.query.search)) || ('wateringSettings' in body && (this.query.due || this.query.sort === 'check'));
    if (reorder) await this.load(false); else await this.detail(id).catch(error => this.emit({ error }));
  }
  async note(id: string, action: 'add' | 'edit' | 'delete', text: string, note?: Note): Promise<void> {
    const path = this.api.path(id) + '/notes' + (note ? '/' + encodeURIComponent(note.id) : '');
    await this.mutate('notes:' + id, path, action === 'add' ? 'POST' : action === 'edit' ? 'PATCH' : 'DELETE', action === 'delete' ? {} : { text }, note?.revision); await this.detail(id).catch(error => this.emit({ error }));
  }
  async preferences(patch: Preferences): Promise<void> {
    const settings = this.state.settings; if (!settings) throw new ApiError(0, 'settings_not_ready');
    const result = await this.mutate<{ revision: number }>('settings', '/api/v1/settings', 'PATCH', { preferences: patch }, settings.revision);
    const current = this.acceptSettings({ ...settings, revision: result.revision, preferences: { ...settings.preferences, ...patch } });
    if (patch.plantsSortMode) await this.setQuery({ sort: current.preferences.plantsSortMode || 'date' });
  }
  async refreshSettings(): Promise<void> { const epoch = this.epoch, settings = await this.api.settings(); this.current(epoch); this.acceptSettings(settings); }
}
