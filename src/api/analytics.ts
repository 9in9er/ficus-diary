import { ApiError, SqlApiClient } from './client';
import type { Condition, ForecastDto } from './care';
import type { PlantApi } from './plants';

export type Period = '7' | '30' | '90' | '365' | 'all';
export type DateFilter = { period?: Period; from?: never; to?: never } | { period?: never; from?: string; to?: string };
export type Scope = 'all' | 'active' | 'visible' | 'hidden' | 'sold' | 'wishlist' | 'trash';
export type EventType = 'watering' | 'fertilizing' | 'soilCheck' | 'checkPostponed';
type Filters = { plantId?: string; state?: Scope };
export type HistoryFilter = DateFilter & Filters & { type?: EventType | 'all'; limit?: number };
export type StatisticsFilter = DateFilter & Filters;
interface Coverage {
  soilCheck: { days: number; from: string };
  checkPostponed: { days: number; from: string };
  operativeExceptions: boolean;
}
interface CalendarRange {
  from: string;
  to: string;
  state: Scope;
  limitedHistory: Coverage;
  calendar: 'persisted-event-day';
}
export interface HistoryItem {
  id: string;
  plantId: string;
  plantName: string;
  plantRevision: number;
  canDelete: boolean;
  type: EventType;
  at: string;
  day: string;
  revision: number;
  payload: { condition?: Condition | null; until?: string | null };
}
export interface HistoryPage extends CalendarRange {
  items: HistoryItem[];
  cursor: string | null;
  historyIncomplete: number;
}
type Counts = Record<'watering' | 'fertilizing', number> & Partial<Record<'soilCheck' | 'checkPostponed', number>>;
interface StatisticsBase extends CalendarRange {
  counts: Counts;
  activity: Array<{ bucket: string } & Counts>;
  activityGrouping: 'day' | 'month' | 'year';
  uniquePlants: number;
  historyIncomplete: number;
  historyCoverageComplete: boolean;
  timezone: string;
}
export interface CollectionStatistics extends StatisticsBase { activityGrouping: 'day'; forecast: null }
export interface PlantStatistics extends StatisticsBase {
  average: number | null;
  median: number | null;
  min: number | null;
  max: number | null;
  intervalChart: Array<{ label: string; value: number }>;
  intervalChartGrouping: 'event' | 'month';
  intervalsComplete: boolean;
  months: Array<{ month: string; average: number }>;
  conditions: Record<Condition, number>;
  forecast: ForecastDto;
}

export function queryString(filters: object): string {
  const values = new URLSearchParams();
  for (const [key, value] of Object.entries(filters)) if (value !== undefined && value !== null && value !== '') values.set(key, String(value));
  const result = values.toString();
  return result ? '?' + result : '';
}
export class AnalyticsApi {
  constructor(readonly client: SqlApiClient, private plants: PlantApi) {}
  history(filter: HistoryFilter, cursor: string | null, signal: AbortSignal) {
    return this.client.request<HistoryPage>('/api/v1/care/history' + queryString({ ...filter, cursor }), { signal });
  }
  collection(filter: Omit<StatisticsFilter, 'plantId'>, signal: AbortSignal) {
    return this.client.request<CollectionStatistics>('/api/v1/care/statistics' + queryString(filter), { signal });
  }
  plant(id: string, filter: DateFilter, signal: AbortSignal) {
    return this.client.request<PlantStatistics>(this.plants.path(id) + '/statistics' + queryString(filter), { signal });
  }
}

export interface ReadState<T> { data: T | null; loading: boolean; moreLoading: boolean; error: ApiError | null; moreError: ApiError | null }
type ReadListener<T> = (state: ReadState<T>) => void;
export type PlantChange = { kind: 'care' | 'membership' | 'forecast' | 'name'; ids?: readonly string[] };
const initial = <T>(): ReadState<T> => ({ data: null, loading: false, moreLoading: false, error: null, moreError: null });

class OpenRead<T> {
  private state = initial<T>();
  private request?: AbortController;
  private active = true;
  constructor(private load: (signal: AbortSignal, previous: T | null) => Promise<T>, private publish: ReadListener<T>) {}

  async refresh(more = false) {
    if (!this.active || (more && (this.state.loading || this.state.moreLoading || !this.state.data))) return;
    this.request?.abort();
    const controller = new AbortController();
    this.request = controller;
    const previous = more ? this.state.data : null;
    this.set({ ...initial<T>(), data: previous, loading: !more, moreLoading: more });
    try {
      const data = await this.load(controller.signal, previous);
      if (!controller.signal.aborted) this.set({ ...initial<T>(), data });
    } catch (error) {
      if (!controller.signal.aborted) this.set({
        ...initial<T>(), data: previous,
        error: more ? null : error as ApiError,
        moreError: more ? error as ApiError : null,
      });
    }
  }

  private set(state: ReadState<T>) { this.state = state; this.publish(state); }
  close(clear = false) {
    this.active = false;
    this.request?.abort();
    if (clear) this.set(initial<T>());
  }
}
function mergeHistory(previous: HistoryPage | null, next: HistoryPage): HistoryPage {
  const unique = new Map<string, HistoryItem>();
  for (const event of [...(previous?.items ?? []), ...next.items]) {
    const key = JSON.stringify([event.plantId, event.id]);
    const old = unique.get(key);
    if (!old || event.revision >= old.revision) unique.set(key, event);
  }
  return { ...next, items: [...unique.values()] };
}

/** Keeps only mounted queries. Closing a view releases its cursor, data and request. */
export class AnalyticsStore {
  private opened = new Map<{ refresh: () => void; close: (clear?: boolean) => void }, { type: 'history' | 'plant' | 'collection'; id?: string }>();
  private unregister: () => void;
  constructor(readonly api: AnalyticsApi) {
    this.unregister = api.client.registerCache(() => this.clear());
  }
  history(filter: HistoryFilter, publish: ReadListener<HistoryPage>) {
    return this.open('history', filter.plantId, async (signal, previous: HistoryPage | null) =>
      mergeHistory(previous, await this.api.history(filter, previous?.cursor ?? null, signal)), publish);
  }
  plant(id: string, filter: DateFilter, publish: ReadListener<PlantStatistics>) {
    return this.open('plant', id, signal => this.api.plant(id, filter, signal), publish);
  }
  collection(filter: Omit<StatisticsFilter, 'plantId'>, publish: ReadListener<CollectionStatistics>) {
    return this.open('collection', undefined, signal => this.api.collection(filter, signal), publish);
  }
  invalidate(change: PlantChange) {
    if (change.ids?.length === 0) return;
    for (const [reader, scope] of this.opened) {
      if (scope.id && change.ids && !change.ids.includes(scope.id)) continue;
      if (change.kind === 'forecast' && scope.type === 'collection') continue;
      // Names affect the archive's plant labels but not statistical aggregates.
      if (change.kind === 'name' && scope.type !== 'history') continue;
      reader.refresh();
    }
  }
  dispose() { this.unregister(); this.clear(); }
  private clear() {
    for (const reader of this.opened.keys()) reader.close(true);
    this.opened.clear();
  }
  private open<T>(type: 'history' | 'plant' | 'collection', id: string | undefined, load: (signal: AbortSignal, previous: T | null) => Promise<T>, publish: ReadListener<T>) {
    const reader = new OpenRead(load, publish);
    this.opened.set(reader, { type, id });
    void reader.refresh();
    return {
      retry: () => reader.refresh(),
      more: () => reader.refresh(true),
      close: () => { reader.close(); this.opened.delete(reader); },
    };
  }
}
