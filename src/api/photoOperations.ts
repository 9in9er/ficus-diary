import { ApiError, idempotencyKey } from './client';
import { Plant, PlantStore } from './plants';
import { PhotoApi, PhotoForm, PhotoLinks } from './photos';

export type PhotoInput = { file: Blob } | { url: string | null };
type Stage = 'draft' | 'ticket' | 'upload' | 'prepare' | 'commit' | 'refresh' | 'cancel';
interface Operation {
  fields?: PhotoForm;
  parent?: Plant;
  input: PhotoInput;
  createKey: string;
  ticketKey: string;
  commitKey: string;
  cancelKey: string;
  ticket?: Awaited<ReturnType<PhotoApi['ticket']>>;
  ticketUntil?: number;
  ticketRevision?: number;
  id?: string;
  stage: Stage;
  cancelling?: boolean;
  uncertain?: boolean;
  busy: boolean;
  active?: { controller: AbortController; finished: Promise<void> };
}

export class SqlPhotos {
  readonly links: PhotoLinks;
  private operations = new Map<string, Operation>();
  private unregister: () => void;

  constructor(private api: PhotoApi, private plants: PlantStore, owner: string) {
    this.links = new PhotoLinks(api, owner);
    this.unregister = api.client.registerCache(() => this.clear());
  }

  private clear() {
    this.operations.clear();
    this.links.clear();
  }

  dispose() {
    this.unregister();
    this.clear();
  }

  has(slot: string) { return this.operations.has(slot); }
  slots() { return Array.from(this.operations.keys()); }

  save(slot: string, input: PhotoInput, options: { fields?: PhotoForm; parent?: Plant }, progress?: (stage: Stage) => void) {
    if (!this.has(slot)) {
      if ('file' in input && (input.file.type !== 'image/webp' || !input.file.size || input.file.size > 5242880)) {
        throw new ApiError(422, 'invalid_photo_size');
      }
      this.operations.set(slot, {
        ...options, input, createKey: idempotencyKey(), ticketKey: idempotencyKey(),
        commitKey: idempotencyKey(), cancelKey: idempotencyKey(), id: options.parent?.id,
        stage: options.parent && 'file' in input ? 'ticket' : 'draft', busy: false,
      });
    }
    return this.resume(slot, progress);
  }

  async resume(slot: string, progress?: (stage: Stage) => void): Promise<Plant> {
    const op = this.operations.get(slot);
    if (!op || op.cancelling) throw new ApiError(409, 'pending_mutation');
    if (op.busy) throw new ApiError(0, 'mutation_busy');
    op.busy = true;
    const controller = new AbortController();
    let finish!: () => void;
    const finished = new Promise<void>(resolve => { finish = resolve; });
    op.active = { controller, finished };
    const advance = (stage: Stage) => {
      if (this.operations.get(slot) !== op) throw new ApiError(0, 'stale_response');
      if (controller.signal.aborted) throw new ApiError(0, 'photo_paused');
      op.stage = stage;
      progress?.(stage);
    };
    try {
      advance(op.stage);
      let result: Plant | undefined;
      if ('url' in op.input) {
        if (op.stage !== 'refresh') {
          const receipt = op.parent
            ? await this.api.change(op.parent, op.input.url, op.createKey)
            : await this.api.externalCreate(op.fields!, op.input.url!, op.createKey);
          op.id = receipt.id;
          this.links.changed(receipt);
          advance('refresh');
        }
      } else {
        result = await this.upload(op, op.input.file, advance, controller.signal);
      }
      if (!result) result = await this.plants.detail(op.id!);
      advance('refresh');
      if (!op.parent) await this.plants.photoCreated(result);
      else result = this.plants.acceptPhoto(result);
      this.links.changed(result);
      if (this.operations.get(slot) !== op) throw new ApiError(0, 'stale_response');
      this.operations.delete(slot);
      return result;
    } catch (error) {
      if (controller.signal.aborted) throw new ApiError(0, 'photo_paused');
      // A definitive conflict cannot be retried against a newer revision implicitly.
      if (error instanceof ApiError) {
        const definitive = error.status >= 400 && error.status < 500 && !op.uncertain;
        if ((op.parent && error.code === 'revision_conflict')
          || (definitive && op.stage === 'draft' && [400, 413, 415, 422].includes(error.status))) this.operations.delete(slot);
        if (!error.status || error.status >= 500) op.uncertain = true;
      }
      throw error;
    } finally { op.busy = false; op.active = undefined; finish(); }
  }

  private async upload(op: Operation, file: Blob, advance: (stage: Stage) => void, signal: AbortSignal) {
    const draft = !!op.fields;
    if (op.stage === 'draft') {
      const result = await this.api.draft(op.fields!, op.createKey, signal);
      if (result.state === 'published') return result.plant;
      op.parent = undefined;
      op.id = result.plant.id;
      // Preserve the draft revision even while replaying later requests.
      op.ticketRevision = result.plant.revision;
      advance('ticket');
    }
    const id = op.id!;
    const revision = op.parent?.revision ?? op.ticketRevision!;
    let renewed = false;
    while (op.stage !== 'refresh') {
      try {
        if (op.stage === 'ticket') {
          const started = Date.now();
          op.ticket = await this.api.ticket(id, draft, file.size, revision, op.ticketKey, signal);
          op.ticketUntil = started + op.ticket.expiresIn * 1000;
          advance('upload');
        }
        if (op.stage === 'upload') {
          await this.api.put(op.ticket!, file, signal);
          advance('prepare');
        }
        if (op.stage === 'prepare') {
          await this.api.prepare(id, op.ticket!.uploadId, signal);
          advance('commit');
        }
        const plant = await this.api.commit(id, op.ticket!.uploadId, revision, op.commitKey);
        advance('refresh');
        return plant;
      } catch (error) {
        const expired = error instanceof ApiError && (error.code === 'photo_ticket_expired'
          || (op.stage === 'upload' && error.code === 'invalid_photo_capability' && Date.now() >= op.ticketUntil!));
        // A commit replay consults its durable receipt before checking ticket expiry.
        if (!expired || renewed) throw error;
        renewed = true;
        op.ticket = undefined;
        op.ticketKey = idempotencyKey();
        op.commitKey = idempotencyKey();
        advance('ticket');
      }
    }
    return undefined;
  }

  async cancel(slot: string) {
    const op = this.operations.get(slot);
    if (!op) return;
    if (op.cancelling && op.busy) throw new ApiError(0, 'mutation_busy');
    // Resolve a possible publication before reporting cancellation.
    if (op.stage === 'commit' || op.stage === 'refresh' || 'url' in op.input) {
      throw new ApiError(409, 'photo_result_pending');
    }
    op.cancelling = true;
    const active = op.active;
    if (active) {
      active.controller.abort();
      await active.finished;
    }
    if (this.operations.get(slot) !== op) throw new ApiError(0, 'stale_response');
    op.busy = true;
    try {
      if (op.fields) {
        if (!op.id) {
          const result = await this.api.draft(op.fields, op.createKey);
          op.id = result.plant.id;
          if (result.state === 'published') {
            op.stage = 'refresh';
            op.cancelling = false;
            throw new ApiError(409, 'photo_result_pending');
          }
        }
        if (this.operations.get(slot) !== op) throw new ApiError(0, 'stale_response');
        await this.api.cancel(op.id, op.cancelKey);
      }
      if (this.operations.get(slot) === op) this.operations.delete(slot);
    } finally { op.busy = false; }
  }
}
