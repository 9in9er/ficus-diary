import { ApiError, idempotencyKey, SqlApiClient } from './client';
import type { CareCommand, CareFields } from './care';
import { queryString } from './analytics';
import type { DateFilter, PlantChange } from './analytics';
export interface Note { id: string; text: string; createdAt: string; revision: number; ordinal?: number }
export interface WateringSettings { mode: 'smart' | 'fixed' | 'off'; fixedIntervalDays?: number }
export interface Plant extends CareFields {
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
export interface LifecyclePayloads { acquire: { acquiredAt?: string }; trash: Record<string, never>; restore: Record<string, never>; sale: { soldAt: string; salePrice: string; fields?: Pick<Fields, 'name' | 'description' | 'links' | 'acquiredAt' | 'price'> }; 'cancel-sale': Record<string, never> }
export interface Quota { used: number; active: number; limit: number }
type Navigation = Record<'attention' | 'sold' | 'trash' | 'wishlistTrash', number>;
export interface Page { navigation?: Navigation; items: Plant[]; total: number; limit: number; offset: number; quota: Quota }
export type View = 'collection' | 'wishlist' | 'sold' | 'trash' | 'wishlistTrash';
type Direction = 'asc' | 'desc';
export function defaultDirection(sort: Query['sort']): Direction {
  return ['date', 'recent', 'priceDesc'].includes(sort) ? 'desc' : 'asc';
}
export interface Query { direction?: Direction; search: string; sort: 'date' | 'name' | 'watering' | 'check' | 'recent' | 'oldest' | 'priceAsc' | 'priceDesc'; hidden: 'visible' | 'only' | 'all'; needsReplant: boolean; due: boolean; state?: 'active' | 'wishlist' | 'sold' | 'trash'; section?: 'collection' | 'wishlist' }
export interface Preferences { plantsSortDirection?: Direction; wishlistSortDirection?: Direction; plantsSortMode?: 'date' | 'name' | 'watering' | 'check'; wishlistSortMode?: 'date' | 'name' | 'watering'; plantsGridColumns?: number; wishlistGridColumns?: number; plantsMobileCompact?: boolean }
export interface SalesSummary { count: number; revenue: string; purchase: string; difference: string; incomplete: number; missingSalePrice: number; acquiredCount: number; acquisitionCost: string | null; missingAcquisitionPrice: number; missingAcquisitionDate: number; from: string; to: string; incompleteData: boolean }
export interface Settings { timezone: string; preferences: Preferences; revision: number }
export interface NotePage { items: Note[]; total: number }
const fields = ['name', 'description', 'links', 'acquiredAt', 'price', 'pinned', 'hidden', 'replanted', 'wateringSettings'] as const;
const plantKeys = ['id','name','description','links','price','acquiredAt','createdAt','revision','photoGeneration','photoKey','photoThumbKey','photo','pinned','hidden','replanted','isWishlisted','soldAt','deletedAt','salePrice','notes','notesCount','wateringLog','fertilizingLog','soilCheckLog','wateringSettings','wateringCheckOverride','careHistoryVersion','careHistoryRevision','forecast','nextCheck','wateringAt','careEntries'] as const;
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
  summary(signal?: AbortSignal, filter: DateFilter = {}): Promise<SalesSummary> { return this.client.request('/api/v1/plants/sales-summary' + queryString(filter), { signal }); }
}
interface Attempt { fingerprint: string; key: string; revision?: number; path: string; method: 'POST' | 'PATCH' | 'DELETE'; body: unknown }
export interface PlantState { navigation?: Navigation; view: View; items: Plant[]; total: number; nextOffset: number; loading: boolean; loadingMore: boolean; error: ApiError | null; moreError: ApiError | null; settings: Settings | null; quota: Quota | null; summary: SalesSummary | null; summaryLoading: boolean; summaryError: ApiError | null }
const empty = (view: View = 'collection'): PlantState => ({ view, items: [], total: 0, nextOffset: 0, loading: true, loadingMore: false, error: null, moreError: null, settings: null, quota: null, summary: null, summaryLoading: false, summaryError: null });
interface Selection { query: Query; state: PlantState; ids: string[]; version: number; abort: AbortController | null; loaded: boolean; dirty: boolean }
// Match CollectionService's care ordering, including NULLs and the ASCII id tie-breaker.
function compareCareRank(a: Plant, b: Plant, query: Query): number {
  if (a.pinned !== b.pinned) return Number(b.pinned) - Number(a.pinned);
  const { sort, direction } = query;
  const left = sort === 'watering' ? a.wateringLog.at(-1) ?? '' : a.forecast?.daysUntilCheck ?? Infinity;
  const right = sort === 'watering' ? b.wateringLog.at(-1) ?? '' : b.forecast?.daysUntilCheck ?? Infinity;
  if (left === Infinity && right !== Infinity) return 1;
  if (right === Infinity && left !== Infinity) return -1;
  if (left !== right) return (left < right ? -1 : 1) * (direction === 'desc' ? -1 : 1);
  return a.id < b.id ? -1 : a.id > b.id ? 1 : 0;
}
const due = (plant: Plant) => ['overdue', 'today'].includes(plant.forecast?.state ?? '');
export function belongs(plant: Plant, view: View): boolean {
  if (plant.deletedAt) return view === (plant.isWishlisted ? 'wishlistTrash' : 'trash');
  return view === (plant.isWishlisted ? 'wishlist' : plant.soldAt ? 'sold' : 'collection');
}
/** One account-scoped source of truth; no persisted collection or background polling. */
export class PlantStore {
  private state = empty(); private entities = new Map<string, Plant>(); private selections = new Map<View, Selection>();
  private active: View = 'collection';
  private selection(view = this.active): Selection {
    let value = this.selections.get(view);
    if (!value) {
      const state = view === 'collection' ? 'active' : view === 'wishlist' ? 'wishlist' : view === 'sold' ? 'sold' : 'trash';
      value = { query: { search: '', sort: view === 'sold' ? 'recent' : 'date', hidden: ['sold','trash','wishlistTrash'].includes(view) ? 'all' : 'visible', needsReplant: false, due: false, state, section: view === 'wishlist' || view === 'wishlistTrash' ? 'wishlist' : 'collection' }, state: empty(view), ids: [], version: 0, abort: null, loaded: false, dirty: true };
      this.selections.set(view, value);
    }
    return value;
  }
  private get ids(): string[] { return this.selection().ids; }
  private set ids(value: string[]) { this.selection().ids = value; }
  private listeners = new Set<(value: PlantState) => void>(); private attempts = new Map<string, Attempt>();
  private busy = new Set<string>(); private epoch = 0; private disposed = false;
  private unregister: () => void; private summaryVersion = 0; private summaryAbort: AbortController | null = null; private summaryDirty = true;
  private summaryFilter: DateFilter = {};
  private changeListeners = new Set<(change: PlantChange) => void>();
  private refreshFlight?: Promise<void>;
  private recent?: { selection: Selection; version: number; until: number };
  private focusTimer?: ReturnType<typeof setTimeout>;
  private drafts = new Set<string>(); private refreshPending = false;
  get query(): Query { return this.selection().query; }
  set query(value: Query) { this.selection().query = value; }
  private showingCollection: boolean;
  constructor(public readonly api: PlantApi, view: View = 'collection', showingCollection = true) { this.active = view; this.showingCollection = showingCollection; this.state = empty(view); this.unregister = api.client.registerCache(() => this.clear()); }
  pauseCollection(): void {
    this.showingCollection = false;
    if (this.active === 'sold') this.invalidateFinance();
    const selection = this.selection();
    selection.abort?.abort(); selection.version++; selection.dirty = true;
  }
  resumeCollection(): boolean {
    const wasPaused = !this.showingCollection;
    this.showingCollection = true;
    return wasPaused;
  }
  invalidateCare(): void { this.selection('collection').dirty = true; }
  reconcileCare(ids?: string[]): void {
    this.invalidateCare();
    this.changed({ kind: 'care', ids });
    if (this.showingCollection && this.active === 'collection') void this.refreshLoaded();
  }
  async care(id: string, command: CareCommand, revision: number): Promise<void> {
    const epoch = this.epoch;
    const selection = this.selection('collection');
    const version = selection.version;
    const stable = this.active === 'collection' && !this.state.loading && !this.state.loadingMore && !selection.dirty;
    await this.mutate('plant:' + id, this.api.path(id) + '/care', 'POST', command, revision);
    this.current(epoch);
    await this.afterCare(id, stable ? version : undefined);
  }
  private async afterCare(id: string, version?: number): Promise<void> {
    const epoch = this.epoch;
    this.changed({ kind: 'care', ids: [id] });
    if (!this.showingCollection || this.active !== 'collection') { this.invalidateCare(); return; }
    const selection = this.selection();
    const sensitive = this.query.due || ['watering', 'check'].includes(this.query.sort);
    if (!sensitive) {
      await this.detail(id).catch(error => { if (epoch === this.epoch) this.emit({ error }); });
      if (epoch === this.epoch && this.active === 'collection' && (this.query.due || ['watering', 'check'].includes(this.query.sort))) await this.refreshLoaded();
      return;
    }
    // Offset pagination can be adjusted locally for a known change to one
    // loaded row. If a list request or query change overlapped the mutation,
    // revalidate the loaded range against the server instead.
    if (version !== selection.version || this.state.loading || this.state.loadingMore || selection.dirty || !this.ids.includes(id)) {
      await this.refreshLoaded();
      return;
    }
    try {
      const plant = await this.api.get(id);
      this.current(epoch);
      if (this.active !== 'collection') { this.upsert(plant); this.invalidateCare(); return; }
      if (version !== selection.version || this.state.loading || this.state.loadingMore || selection.dirty || !this.ids.includes(id)) {
        await this.refreshLoaded();
        return;
      }
      const previous = this.entities.get(id)!;
      // Only the leading nextOffset IDs are a contiguous server prefix. A
      // card moved beyond it remains rendered until scrolling reaches its
      // new server position; later pages merge it without counting it twice.
      const inPrefix = this.ids.indexOf(id) < this.state.nextOffset;
      const frontier = this.entities.get(this.ids[this.state.nextOffset - 1]);
      if ((this.query.due || this.query.sort === 'check') && !plant.forecast) { await this.refreshLoaded(); return; }
      const current = this.upsert(plant);
      const leaves = this.query.due && !due(current);
      const ranked = this.query.sort === 'watering' || this.query.sort === 'check';
      const beyond = ranked && this.state.nextOffset < this.state.total && (!frontier || compareCareRank(current, frontier, this.query) > 0);
      if (leaves) this.ids = this.ids.filter(key => key !== id);
      else if (ranked) this.ids = [...this.ids].sort((a, b) => compareCareRank(this.entities.get(a)!, this.entities.get(b)!, this.query));
      this.emit({ total: this.state.total - Number(leaves), nextOffset: this.state.nextOffset - Number(inPrefix) + Number(!leaves && !beyond), navigation: this.careNavigation(previous, current) });
    } catch (error) {
      if (epoch === this.epoch) await this.refreshLoaded();
    }
  }
  queryFor(view: View): Query { return this.selection(view).query; }
  entity(id: string): Plant | undefined { return this.entities.get(id); }
  async select(view: View): Promise<void> {
    if (this.active !== view) { const old = this.selection(); old.abort?.abort(); old.version++; old.dirty = true; old.state = { ...old.state, loading: false, loadingMore: false }; if (this.active === 'sold' || view === 'sold') this.invalidateFinance(); this.active = view; }
    const selection = this.selection();
    this.state = { ...selection.state, view, items: selection.ids.map(id => this.entities.get(id)!).filter(plant => plant && belongs(plant, view)), settings: this.state.settings, quota: this.state.quota, summary: this.state.summary, summaryLoading: this.state.summaryLoading, summaryError: this.state.summaryError };
    this.emit({});
    if (!this.state.settings) return;
    const changed = this.applySort();
    if (changed) await this.load(false, true);
    else if (selection.dirty || !selection.loaded) await this.refreshLoaded();
    if (this.active === view && view === 'sold' && this.summaryDirty) await this.loadSummary();
  }
  onChange(listener: (change: PlantChange) => void): () => void {
    this.changeListeners.add(listener);
    return () => this.changeListeners.delete(listener);
  }
  private changed(change: PlantChange) { this.changeListeners.forEach(listener => listener(change)); }
  subscribe(fn: (value: PlantState) => void): () => void { this.listeners.add(fn); fn(this.state); return () => this.listeners.delete(fn); }
  hasPending(slot: string): boolean { return this.attempts.has(slot); }
  pendingOperations(): Array<{ slot: string; id: string | null }> { return [...this.attempts.keys()].filter(slot => !this.busy.has(slot) && /^(plant|create|notes):/.test(slot)).map(slot => ({ slot, id: slot.startsWith('create:') ? null : slot.slice(6) })); }
  async replay(slot: string): Promise<void> {
    const attempt = this.attempts.get(slot); if (!attempt || !/^(plant|create|notes):/.test(slot)) throw new ApiError(0,'no_pending_mutation');
    await this.mutate(slot, attempt.path, attempt.method, attempt.body, attempt.revision);
    if (slot.startsWith('plant:') && attempt.path.endsWith('/care')) await this.afterCare(slot.slice(6));
    else if (slot.startsWith('plant:') && attempt.method === 'PATCH') await this.afterPatch(slot.slice(6), attempt.body as Fields);
    else if (slot.startsWith('plant:')) await this.afterLifecycle(slot.slice(6));
    else if (slot.startsWith('notes:')) await this.detail(slot.slice(6)).catch(error => this.emit({ error }));
    else await this.afterCreate();
  }
  holdRefresh(id: string, dirty: boolean): void { if (dirty) this.drafts.add(id); else this.drafts.delete(id); if (!this.drafts.size && this.refreshPending && !this.disposed) { this.refreshPending = false; void this.refresh(); } }
  // Only successful same-session focus checks may reuse a complete, unchanged traversal.
  onFocus(): void {
    if (this.disposed || !this.showingCollection || this.refreshFlight) return;
    const recent = this.recent, current = this.selection();
    if (recent && recent.selection === current && recent.version === current.version && !current.dirty
      && !this.state.error && !this.state.moreError && Date.now() < recent.until) {
      // A final reconciliation also picks up changes made elsewhere during the quiet period.
      if (!this.focusTimer) this.focusTimer = setTimeout(() => {
        this.focusTimer = undefined;
        if (this.recent === recent && this.selection() === current && !document.hidden) void this.refresh();
      }, recent.until - Date.now());
      return;
    }
    void this.refresh();
  }
  refresh(): Promise<void> {
    if (this.refreshFlight) return this.refreshFlight;
    clearTimeout(this.focusTimer);
    this.focusTimer = undefined;
    this.recent = undefined;
    if (this.disposed || !this.showingCollection) return Promise.resolve();
    if (this.drafts.size || this.busy.size) { this.refreshPending = true; return Promise.resolve(); }
    const task = this.reconcile().finally(() => { if (this.refreshFlight === task) this.refreshFlight = undefined; });
    this.refreshFlight = task;
    return task;
  }
  private async reconcile(): Promise<void> {
    const epoch = this.epoch, started = Date.now(), settingsRevision = this.state.settings?.revision;
    try {
      await this.refreshSettings();
      if (this.drafts.size || this.busy.size) { this.refreshPending = true; return; }
      this.selections.forEach(value => { value.dirty = true; });
      this.invalidateFinance();
      const view = this.active, selection = this.selection(), version = selection.version;
      const sort = this.query.sort, previous = this.state.items, total = this.state.total;
      this.applySort();
      await this.refreshLoaded();
      if (this.active === view && view === 'sold') await this.loadSummary();
      if (epoch === this.epoch && this.active === view && selection.version === version + 1
        && !selection.dirty && !this.state.error && !this.state.moreError && sort === this.query.sort
        && total === this.state.total && settingsRevision === this.state.settings?.revision
        && previous.length === this.state.items.length && previous.every((item, index) => {
          const next = this.state.items[index];
          return item.id === next.id && item.revision === next.revision && item.photoGeneration === next.photoGeneration;
        })) this.recent = { selection, version: selection.version, until: started + 15000 };
    } catch (error) { if (epoch === this.epoch) this.emit({ error: error as ApiError }); }
  }
  private emit(patch: Partial<PlantState>): void { if (this.disposed) return; this.state = { ...this.state, ...patch }; this.state.items = this.ids.map(id => this.entities.get(id)!).filter(plant => plant && belongs(plant, this.active)); this.selection().state = this.state; this.listeners.forEach(fn => fn(this.state)); }
  private savedSort(preferences: Preferences): Pick<Query, 'sort' | 'direction'> {
    const wishlist = this.active === 'wishlist';
    const sort = (wishlist ? preferences.wishlistSortMode : preferences.plantsSortMode) || 'date';
    const direction = wishlist ? preferences.wishlistSortDirection : preferences.plantsSortDirection;
    return { sort, direction: direction || defaultDirection(sort) };
  }
  private applySort(): boolean {
    if (this.active !== 'collection' && this.active !== 'wishlist') return false;
    const next = this.savedSort(this.state.settings?.preferences || {});
    const changed = next.sort !== this.query.sort || next.direction !== this.query.direction;
    Object.assign(this.query, next);
    return changed;
  }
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
  private clear(): void {
    clearTimeout(this.focusTimer);
    this.focusTimer = undefined;
    this.recent = undefined;
    this.refreshFlight = undefined;
    ++this.epoch; ++this.summaryVersion;
    this.summaryAbort?.abort();
    this.selections.forEach(value => value.abort?.abort());
    this.selections.clear(); this.entities.clear(); this.attempts.clear(); this.busy.clear();
    this.refreshPending = false; this.summaryDirty = true; this.summaryFilter = {};
    this.emit(empty(this.active));
  }
  dispose(): void { this.clear(); this.disposed = true; this.unregister(); this.listeners.clear(); this.changeListeners.clear(); }
  async start(): Promise<void> {
    const epoch = this.epoch;
    try { const settings = await this.api.settings(); this.current(epoch); this.acceptSettings(settings); const changed = this.applySort(); const view = this.active; if (changed) await this.load(false, true); else await this.refreshLoaded(); if (this.active === view && view === 'sold' && this.summaryDirty) await this.loadSummary(); }
    catch (error) { if (epoch === this.epoch) this.emit({ loading: false, error: error as ApiError }); }
  }
  setQuery(patch: Partial<Query>, view = this.active): Promise<void> {
    const selection = this.selection(view);
    if (Object.entries(patch).every(([key, value]) => selection.query[key as keyof Query] === value)) return Promise.resolve();
    selection.query = { ...selection.query, ...patch }; selection.dirty = true;
    if (view === this.active) return this.load(false, true);
    selection.ids = []; selection.loaded = false; selection.state = empty(view);
    return Promise.resolve();
  }
  private refreshLoaded(): Promise<void> { return this.load(false, false, true); }
  async load(more = false, changedQuery = false, preserve = false): Promise<void> {
    if (this.disposed || !this.showingCollection || (more && (this.state.loading || this.state.loadingMore || (!this.state.moreError && this.state.nextOffset >= this.state.total)))) return;
    const selection = this.selection();
    if (more && (selection.dirty || this.state.moreError?.code === 'collection_page_changed')) { more = false; preserve = true; }
    const depth = preserve && selection.loaded ? this.ids.length : 0;
    const repairing = preserve && selection.loaded;
    if (repairing) selection.dirty = true;
    const epoch = this.epoch, view = this.active, queryEpoch = ++selection.version; selection.abort?.abort(); selection.abort = new AbortController();
    const signal = selection.abort.signal, query = { ...selection.query };
    const offset = more ? this.state.nextOffset : 0;
    if (!more && !repairing) {
      if (changedQuery) { this.ids = []; selection.loaded = false; this.emit({ items: [], total: 0, nextOffset: 0 }); }
      this.emit({ loading: true, loadingMore: false, error: null, moreError: null });
    }
    else this.emit({ loading: false, loadingMore: true, error: null, moreError: null });
    try {
      const ids = new Set(more ? this.ids.slice(0, offset) : []);
      const retained = more ? this.ids.slice(offset) : [];
      const items: Plant[] = [];
      let nextOffset = offset, total = more ? this.state.total : undefined;
      let page: Page, navigation: Navigation | undefined;
      do {
        page = await this.api.list(query, nextOffset, signal);
        this.current(epoch); if (queryEpoch !== selection.version || this.active !== view) return;
        if ((total !== undefined && total !== page.total) || nextOffset + page.items.length > page.total || (!page.items.length && nextOffset < page.total)) throw new ApiError(409, 'collection_page_changed');
        for (const plant of page.items) {
          if (ids.has(plant.id)) throw new ApiError(409, 'collection_page_changed');
          ids.add(plant.id); items.push(plant);
        }
        total = page.total; nextOffset += page.items.length;
        navigation = page.navigation ?? navigation;
      } while (repairing && nextOffset < Math.min(depth, total));
      const remaining = retained.filter(id => !ids.has(id));
      if (nextOffset >= total && remaining.length) throw new ApiError(409, 'collection_page_changed');
      items.forEach(plant => this.upsert(plant));
      this.ids = [...ids, ...remaining];
      selection.loaded = true; selection.dirty = false;
      this.emit({ navigation: navigation ?? this.state.navigation, total, nextOffset, quota: page.quota, loading: false, loadingMore: false });
    } catch (error) { if (epoch === this.epoch && queryEpoch === selection.version && this.active === view) this.emit(more || repairing ? { loadingMore: false, moreError: error as ApiError } : { loading: false, loadingMore: false, error: error as ApiError }); }
  }
  acceptPhoto(plant: Plant): Plant {
    const current = this.upsert(plant);
    this.emit({});
    return current;
  }
  async photoCreated(plant: Plant): Promise<void> {
    this.acceptPhoto(plant);
    this.invalidateFinance();
    const view = plant.isWishlisted ? 'wishlist' : 'collection';
    this.selection(view).dirty = true;
    if (this.showingCollection && this.active === view) await this.refreshLoaded();
    if (this.showingCollection && this.active === 'sold') await this.loadSummary();
  }
  async detail(id: string): Promise<Plant> {
    const epoch = this.epoch, plant = await this.api.get(id);
    this.current(epoch);
    const previous = this.entities.get(id);
    const current = this.upsert(plant);
    this.emit({ navigation: this.careNavigation(previous, current) });
    return current;
  }
  private careNavigation(previous: Plant | undefined, current: Plant): Navigation | undefined {
    const attention = (item: Plant) => Number(!item.hidden && belongs(item, 'collection') && due(item));
    const navigation = this.state.navigation;
    return navigation && previous ? { ...navigation, attention: Math.max(0, navigation.attention + attention(current) - attention(previous)) } : navigation;
  }
  async notes(id: string, offset = 0): Promise<NotePage> { const epoch = this.epoch, page = await this.api.notes(id, offset); this.current(epoch); return page; }
  private async mutate<T>(slot: string, path: string, method: 'POST' | 'PATCH' | 'DELETE', body: unknown, revision?: number): Promise<T> {
    if (this.busy.has(slot)) throw new ApiError(0, 'mutation_busy');
    const fingerprint = JSON.stringify([path, method, body, revision]); const previous = this.attempts.get(slot);
    if (previous && previous.fingerprint !== fingerprint) throw new ApiError(409, 'pending_mutation');
    const attempt = previous || { fingerprint, key: idempotencyKey(), revision, path, method, body: JSON.parse(JSON.stringify(body)) }; this.attempts.set(slot, attempt); this.busy.add(slot); const epoch = this.epoch;
    try { const result = await this.api.client.request<T>(path, { method, body, revision, idempotencyKey: attempt.key }); this.current(epoch); this.attempts.delete(slot); return result; }
    catch (error) {
      // An auth/rate rejection of a replay does not settle the earlier lost reply.
      if (epoch === this.epoch && error instanceof ApiError && error.status === 409) {
        this.recent = undefined;
        if (error.code === 'revision_conflict' && slot !== 'settings') this.refreshPending = true;
      }
      const settled = error instanceof ApiError && error.status >= 400 && error.status < 500 && (!previous || ['revision_conflict','plant_quota','note_quota','note_budget'].includes(error.code));
      if (epoch === this.epoch && settled) this.attempts.delete(slot); throw error;
    }
    finally { this.busy.delete(slot); if (!this.busy.size && !this.drafts.size && this.refreshPending && !this.disposed) { this.refreshPending = false; void this.refresh(); } }
  }
  async create(value: Fields, draftId: string, wishlist = false): Promise<void> {
    const body = userFields(value); delete body.pinned; delete body.hidden; delete body.replanted;
    await this.mutate('create:' + draftId, '/api/v1/plants', 'POST', wishlist ? { ...body, isWishlisted: true } : body);
    await this.afterCreate();
  }
  private async afterCreate(): Promise<void> {
    this.invalidateFinance();
    this.selections.forEach(value => { value.dirty = true; });
    await this.refreshLoaded();
    if (this.showingCollection && this.active === 'sold') await this.loadSummary();
  }
  async patch(id: string, value: Fields, revision: number): Promise<void> {
    const body = userFields(value); if (!Object.keys(body).length) return;
    await this.mutate('plant:' + id, this.api.path(id), 'PATCH', body, revision);
    await this.afterPatch(id, body);
  }
  private async afterPatch(id: string, body: Fields): Promise<void> {
    if ('hidden' in body) this.changed({ kind: 'membership', ids: [id] });
    else if ('wateringSettings' in body) this.changed({ kind: 'forecast', ids: [id] });
    else if ('name' in body) this.changed({ kind: 'name', ids: [id] });
    const financeChanged = 'price' in body || 'acquiredAt' in body;
    if (financeChanged) this.invalidateFinance();
    const reorder = ['pinned','hidden'].some(key => key in body) || ('replanted' in body && this.query.needsReplant) || ('acquiredAt' in body && this.query.sort === 'date') || ('name' in body && (this.query.sort === 'name' || !!this.query.search)) || ('wateringSettings' in body && (this.query.due || this.query.sort === 'check'));
    if (reorder) await this.refreshLoaded(); else await this.detail(id).catch(error => this.emit({ error }));
    if (financeChanged && this.showingCollection && this.active === 'sold') await this.loadSummary();
  }
  async note(id: string, action: 'add' | 'edit' | 'delete', text: string, note?: Note): Promise<void> {
    const path = this.api.path(id) + '/notes' + (note ? '/' + encodeURIComponent(note.id) : '');
    await this.mutate('notes:' + id, path, action === 'add' ? 'POST' : action === 'edit' ? 'PATCH' : 'DELETE', action === 'delete' ? {} : { text }, note?.revision); await this.detail(id).catch(error => this.emit({ error }));
  }
  async preferences(patch: Preferences): Promise<void> {
    const settings = this.state.settings; if (!settings) throw new ApiError(0, 'settings_not_ready');
    const result = await this.mutate<{ revision: number }>('settings', '/api/v1/settings', 'PATCH', { preferences: patch }, settings.revision);
    const current = this.acceptSettings({ ...settings, revision: result.revision, preferences: { ...settings.preferences, ...patch } });
    if ((this.active === 'collection' && (patch.plantsSortMode || patch.plantsSortDirection))
      || (this.active === 'wishlist' && (patch.wishlistSortMode || patch.wishlistSortDirection))) {
      await this.setQuery(this.savedSort(current.preferences));
    }
  }
  async timezone(timezone: string): Promise<void> {
    const settings = this.state.settings;
    if (!settings) throw new ApiError(0, 'settings_not_ready');
    if (settings.timezone === timezone) return;
    const result = await this.mutate<{ revision: number }>('settings', '/api/v1/settings', 'PATCH', { timezone }, settings.revision);
    this.acceptSettings({ ...settings, timezone, revision: result.revision });
  }
  async refreshSettings(): Promise<void> { const epoch = this.epoch, settings = await this.api.settings(); this.current(epoch); this.acceptSettings(settings); }
  get summaryDateFilter(): DateFilter { return this.summaryFilter; }
  setSummaryFilter(filter: DateFilter): Promise<void> {
    this.summaryFilter = filter;
    this.invalidateFinance();
    return this.showingCollection && this.active === 'sold' ? this.loadSummary() : Promise.resolve();
  }
  async loadSummary(): Promise<void> {
    const epoch = this.epoch, version = ++this.summaryVersion; this.summaryAbort?.abort(); this.summaryAbort = new AbortController(); this.emit({ summaryLoading: true, summaryError: null });
    try { const summary = await this.api.summary(this.summaryAbort.signal, this.summaryFilter); this.current(epoch); if (version !== this.summaryVersion) return; this.summaryDirty = false; this.emit({ summary, summaryLoading: false }); }
    catch (error) { if (epoch === this.epoch && version === this.summaryVersion) this.emit({ summaryLoading: false, summaryError: error as ApiError }); }
  }
  private invalidateMembership(id: string): void {
    this.selections.forEach((value, view) => { value.dirty = true; value.version++; value.abort?.abort(); value.ids = value.ids.filter(key => key !== id || (!!this.entities.get(key) && belongs(this.entities.get(key)!, view))); });
    this.invalidateFinance(); this.emit({ items: this.ids.map(key => this.entities.get(key)!) });
  }
  private invalidateFinance(): void { this.summaryDirty = true; ++this.summaryVersion; this.summaryAbort?.abort(); this.emit({ summary: null, summaryLoading: false, summaryError: null }); }
  async lifecycle<A extends keyof LifecyclePayloads>(id: string, action: A, body: LifecyclePayloads[A], revision: number): Promise<void> {
    const path = this.api.path(id) + '/' + (action === 'cancel-sale' ? 'sale' : action);
    await this.mutate('plant:' + id, path, action === 'cancel-sale' ? 'DELETE' : 'POST', body, revision);
    await this.afterLifecycle(id);
  }
  async replayPlant(id: string): Promise<void> {
    return this.replay('plant:' + id);
  }
  private async afterLifecycle(id: string): Promise<void> {
    try { await this.detail(id); }
    catch (error) { this.selections.forEach(value => { value.ids = value.ids.filter(key => key !== id); }); this.emit({ error: error as ApiError }); }
    this.changed({ kind: 'membership', ids: [id] });
    this.invalidateMembership(id); const view = this.active; await this.refreshLoaded(); if (this.active === view && view === 'sold') await this.loadSummary();
  }
}
