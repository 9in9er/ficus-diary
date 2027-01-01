import { ApiError, idempotencyKey, SqlApiClient } from './client';
import type { Plant } from './plants';
import type { WateringForecast } from '../utils/smartWatering';

export type Delay = 1 | 2 | 3 | 5;
export type Condition = 'ready' | 'slightlyMoist' | 'wet';
export type CareCommand =
  | { kind: 'fertilizeWatering'; wateringAt: string }
  | { kind: 'water' | 'waterAndFertilize' | 'fertilize'; at?: string }
  | { kind: 'check'; wateringAt: string | null; condition: Condition; days: Delay; water: boolean }
  | { kind: 'postpone'; wateringAt: string | null; days: Delay }
  | { kind: 'delete'; eventId: string; eventRevision: number };
export interface CareEntry { type: 'watering' | 'fertilizing' | 'soilCheck'; at: string; id: string; revision: number }
export type ForecastDto = Omit<WateringForecast, 'lastWatering' | 'nextCheck'> & { lastWatering: string | null; nextCheck: string | null };
export interface CareFields { wateringAt?: string | null; nextCheck?: string | null; forecast?: ForecastDto; careEntries?: CareEntry[] }
export type CareGroup = 'overdue' | 'today' | 'upcoming' | 'unplanned';
export interface CareQuery { mode: 'attention' | 'all' | 'upcoming'; filter: '' | 'overdue' | 'today' | 'upcoming' | 'wateredToday'; search: string }
export interface CareTask extends Pick<Plant, 'id' | 'name' | 'revision' | 'careHistoryRevision' | 'wateringLog' | 'fertilizingLog' | 'soilCheckLog' | 'photoKey' | 'photoThumbKey' | 'photo' | 'photoGeneration'>, CareFields {
  forecast: ForecastDto; wateringAt: string | null; group: CareGroup;
  actions: { water: boolean; fertilize: boolean; check: boolean; bulkPostpone: boolean };
}
export interface Dashboard {
  counts: Record<'overdue' | 'today' | 'upcoming' | 'wateredToday' | 'attention' | 'total', number>;
  groups: Partial<Record<CareGroup, number>>; total: number; items: CareTask[]; timezone: string; asOf: string;
}
type BulkKind = 'water' | 'postpone';
interface BulkRequest { operationId: string; kind: BulkKind; ids: string[]; at: string; cycles: Record<string, string | null>; days?: Delay }
interface BulkResult {
  succeeded: string[]; skipped: { id: string; reason: 'unavailable' | 'changed' | 'unsupported' | 'later' }[];
  failed: string[]; pending?: string[]; complete: boolean; error?: string;
}
interface BulkState { request: BulkRequest; result: BulkResult | null; busy: boolean; error: ApiError | null }
interface CareState { page: Dashboard | null; loading: boolean; moreLoading: boolean; error: ApiError | null; moreError: ApiError | null; bulk: BulkState | null }
const initial = (): CareState => ({ page: null, loading: false, moreLoading: false, error: null, moreError: null, bulk: null });
const initialQuery = (): CareQuery => ({ mode: 'attention', filter: '', search: '' });
const pageSize = 50;

export class CareApi {
  constructor(readonly client: SqlApiClient) {}
  dashboard(query: CareQuery, offset: number, signal: AbortSignal, limit = pageSize): Promise<Dashboard> {
    const params = new URLSearchParams({ ...query, limit: String(limit), offset: String(offset) });
    return this.client.request('/api/v1/care?' + params, { signal });
  }
  bulk(request: BulkRequest): Promise<BulkResult> {
    return this.client.request('/api/v1/care/bulk', { method: 'POST', body: { ...request, maxGroups: 1 } });
  }
}

/** Dashboard projections and durable bulk receipts belong to the same account as PlantStore. */
export class CareStore {
  private state = initial();
  private listeners = new Set<(value: CareState) => void>();
  private epoch = 0;
  private generation = 0;
  private offset = 0;
  private abort: AbortController | null = null;
  private unregister: () => void;
  query = initialQuery();
  active = false;
  constructor(readonly api: CareApi, private readonly changed: (ids: string[]) => void) {
    this.unregister = api.client.registerCache(() => this.clear());
  }
  getSnapshot = (): CareState => this.state;
  subscribe(listener: (state: CareState) => void): () => void {
    this.listeners.add(listener);
    listener(this.state);
    return () => this.listeners.delete(listener);
  }
  private emit(patch: Partial<CareState>): void {
    this.state = { ...this.state, ...patch };
    this.listeners.forEach(listener => listener(this.state));
  }
  enter(): void { this.active = true; void this.load(); }
  leave(): void {
    this.active = false;
    this.generation++;
    this.abort?.abort();
  }
  private clear(): void {
    this.epoch++;
    this.leave();
    this.offset = 0;
    this.query = initialQuery();
    this.emit(initial());
  }
  dispose(): void { this.clear(); this.unregister(); this.listeners.clear(); }
  setQuery(patch: Partial<CareQuery>): Promise<void> {
    this.query = { ...this.query, ...patch };
    this.offset = 0;
    this.emit({ page: null });
    return this.load();
  }
  async load(more = false): Promise<void> {
    if (!this.active || (more && (this.state.loading || this.state.moreLoading || this.offset >= (this.state.page?.total ?? 0)))) return;
    const generation = ++this.generation;
    this.abort?.abort();
    this.abort = new AbortController();
    const offset = more ? this.offset : 0;
    this.emit(more ? { moreLoading: true, moreError: null } : { loading: true, moreLoading: false, error: null, moreError: null });
    try {
      const page = await this.api.dashboard(this.query, offset, this.abort.signal);
      if (generation !== this.generation) return;
      this.offset = offset + page.items.length;
      const items = new Map((more ? this.state.page?.items ?? [] : []).map(item => [item.id, item]));
      for (const item of page.items) {
        const previous = items.get(item.id);
        if (!previous || previous.revision <= item.revision) items.set(item.id, item);
      }
      this.emit({ page: { ...page, items: [...items.values()] }, loading: false, moreLoading: false });
    } catch (error) {
      if (generation === this.generation) this.emit(more ? { moreLoading: false, moreError: error as ApiError } : { loading: false, error: error as ApiError });
    }
  }
  hasMore(): boolean { return this.offset < (this.state.page?.total ?? 0); }
  async startBulk(kind: BulkKind, tasks: CareTask[], days?: Delay): Promise<void> {
    const existing = this.state.bulk;
    if (existing && this.canContinue(existing)) throw new ApiError(409, 'bulk_pending');
    const ids = [...new Set(tasks.map(task => task.id))];
    if (!ids.length || ids.length > 1000) throw new ApiError(422, 'invalid_bulk');
    const request = {
      operationId: idempotencyKey(), ids, kind, at: new Date().toISOString(),
      cycles: Object.fromEntries(tasks.map(task => [task.id, task.wateringAt])),
      ...(kind === 'postpone' ? { days } : {}),
    };
    this.emit({ bulk: { request, result: null, busy: false, error: null } });
    await this.continueBulk();
  }
  canContinue(bulk: BulkState): boolean {
    const invalidManifest = bulk.error && [400, 404, 409, 410, 422].includes(bulk.error.status);
    return !bulk.result?.complete && bulk.result?.error !== 'bulk_expired' && !invalidManifest;
  }
  async continueBulk(): Promise<void> {
    const bulk = this.state.bulk;
    if (!this.active || !bulk || bulk.busy || !this.canContinue(bulk)) return;
    const epoch = this.epoch;
    const { request } = bulk;
    let result = bulk.result;
    let error = null;
    this.emit({ bulk: { request, result, busy: true, error } });
    try {
      do {
        result = await this.api.bulk(request);
        if (epoch !== this.epoch) return;
        this.emit({ bulk: { request, result, busy: true, error } });
      } while (this.active && !result.complete && !result.error && result.pending?.length);
    } catch (failure) {
      error = failure as ApiError;
    } finally {
      if (epoch === this.epoch) {
        this.changed(error ? request.ids : result?.succeeded ?? []);
        await this.load();
        if (epoch === this.epoch) this.emit({ bulk: { request, result, busy: false, error } });
      }
    }
  }
}
