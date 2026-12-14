# SQL photo domain: HTTP and service contracts

The SQL photo HTTP API is registered in the SQL backend factory and separate next-public entry.
Production continues using the existing Firebase photo API. React is unchanged.

## Reuse and compatibility

`LocalFiles` retains private storage paths, immutable keys, ownership/path validation,
WebP validation and normalization, EXIF orientation, metadata removal, original quality
80 and thumbnail quality 75. Originals are bounded to 1600 pixels per side, thumbnails
to 300, incoming server payloads to 5 MiB. The existing frontend already converts source
JPG/PNG/WebP to WebP; the server does not need new decoders or external URL downloading.
No existing files or keys need renaming or reprocessing.

`SignedLinks` retains its relative capability format and 300/600 second lifetimes.
The SQL ticket module derives a domain-separated signing key and uses a separate URL
namespace. A capability is never a substitute for ticket/session/owner checks at the
registered file endpoint. No signing keys are stored in SQL receipts or frontend config.

## Implemented internal service

`PhotoTickets::issue(sid, requestKey, plant, {size}, revision)` supports existing plants.
It uses `DomainMutations` for durable idempotency, session fencing and owner locking;
checks ownership, revision, trash state and configured hourly/daily/parallel quotas;
stores one owner/parent-bound ticket with its generation and issuing session digest.
Default upload quotas remain 60/hour, 200/day and two active tickets. Expired tickets
still count toward the issuance windows. Replay does not create another ticket.
Receipts store only uploadId, allowing a bounded capability to be reissued separately.

`capability(sid, uploadId)` checks current account/session, issuing session, ticket state
and remaining lifetime. Expired tickets return 410; inaccessible tickets return 404.
`verifyUpload(token)` validates the signature and claim shape only. It does not read or
write a file. The returned relative URL is served by the registered GET/PUT photo-files route.

Schema 7 adds `plants.photo_generation`, `photo_uploads` with composite parent FK and
`photo_file_jobs` retaining immutable keys for later lifecycle work. Migrations 001–006
are unchanged. Jobs have no worker and no physical deletion is enabled.

## Existing-plant upload service

`upload(sid, capability, bytes, files)` validates the issuing session, live ticket,
owner, revision/generation and exact byte size before accepting private staging bytes.
It stores the input SHA-256 with the uploaded state. The body limit is 5 MiB and the
existing WebP decoder remains bounded to 1600 pixels per side. Its memory estimate
must fit both an 80 MiB processing budget and the remaining PHP memory limit.

`prepare(sid, plantId, uploadId, files)` checks the staging hash and reuses `LocalFiles`
normalization/orientation and thumbnail encoding. Original WebP uses quality 80;
thumbnail WebP uses quality 75 and at most 300 pixels per side, without upscaling.
Metadata is stripped. Stable ticket-derived keys preserve the existing key format
and let a retry reuse partial immutable output after a process interruption or SQL
rollback. Prepared state stores both keys and a manifest of sizes, dimensions and
SHA-256 hashes. It publishes no plant references. Prepared replay verifies the files.
Individual files are flushed and synced before rename; this is process crash recovery,
not a claim of atomic SQL/filesystem durability across hardware or filesystem failure.

`commit(sid, requestKey, plantId, uploadId, expectedRevision, files)` reuses
`DomainMutations` owner/session fencing and durable receipts. The lock order is owner,
session, parent, ticket, then the per-plant filesystem lock. It checks ticket binding,
state, expiry, revision/generation and both files against the durable manifest. In one
SQL transaction it publishes both references, increments revision and generation,
marks the ticket committed, records a minimal receipt, registers superseded keys and
retains the staging key in file jobs. SQL failure preserves the previous references.
No physical file cleanup occurs. Completed ticket replay returns its original receipt,
even under a new request key or after a later replacement, without restoring old refs.
Current session/account and issuing-session checks still apply to every replay.

Migration 009 adds the input checksum, prepared manifest and committed receipt to
`photo_uploads`. Migrations 001–008 are unchanged. Apply only through the versioned
migration runner. The runtime compatibility check expects schema 10 after migration 010.

Run the isolated, synthetic SQL photo suite with `php php/tests/sql-photo.php` using
the same loopback-only test environment as `sql-integration.php`. It reuses ticket/PUT
fixtures and tests file/SQL failures, concurrent tickets and process interruption.

## Integration status

PhotoApi is registered before generic plant routing, with session/CSRF/Origin middleware,
bounded binary PUT and authorized WebP streams. The dev router and separate next-public
front controller share next-http.php. Production Firebase routing and React are unchanged.
The HTTP contract is in photo-domain.openapi.yaml; rollout requires the hosting checks below.

Retain superseded/uncommitted keys for stage 6B. Do not perform filesystem cleanup in a
SQL transaction. Do not enable permanent plant deletion, cron or an account deletion worker.

## Unpublished creation contract (stage 6A.4)

The internal `PhotoDrafts` service coordinates creation with a local photo. These
service operations back the registered HTTP routes; React integration remains future work.
One Save action in the future client retains the draft ID and operation keys while
performing create, ticket, PUT, prepare and publish. Only publish produces a normal
collection/wishlist item. Creation without a photo still uses the ordinary create API.

### Model and validation

Migration 010 adds `plants.publication_state` (`published`, `draft`, `cancelled`) and
`draft_expires_at`, with a constraint requiring an expiry for unpublished rows and an
owner/state/expiry index. Existing rows default to published. Migrations 001–009 are
unchanged; runtime compatibility now expects schema 10. Keeping one parent table
preserves the composite ticket owner/parent FK and the existing photo pipeline. Drafts
have their own lifecycle; trash, hidden and wishlist flags retain their usual meanings.

Both creation paths use `PlantFields::creation` and `PlantDomainService::createRow`.
The accepted body is the existing SQL create body: `name`, `description`, `links`,
`acquiredAt`, `price`, `isWishlisted`, `wateringSettings`. Price uses a decimal string,
including `"0"`, or null; wishlist raw-price normalization is unchanged. Initial notes
are not part of the existing SQL create body and remain rejected on both paths.
Owner, ID, revisions, file keys and publication state cannot be supplied by the client.
Draft form fields are fixed at creation; changing them requires cancelling and creating
a new draft with a new operation key. Upload retries retain the existing form.

Creation initializes empty operative logs and `care_history_version=1` through the
same code as ordinary creation. It invents no watering/fertilizing events. Publication
preserves these fields and wishlist status, sets both file references, increments
revision from 1 to 2 and photo generation from 0 to 1 in the existing commit transaction.

### Service sequence and responses

| Operation | Result | Retry contract |
|---|---|---|
| `PhotoDrafts::create(sid, key, form)` | 201, `data: {plant, state, expiresAt}` | Same body/key retains one permanent ID. After publication it returns the current published DTO. Cancelled/expired drafts return 410. |
| `PhotoDrafts::get(sid, id)` | `{plant, state, expiresAt}` | Owner-only form recovery via a current session. Foreign/missing IDs return 404. |
| `PhotoDrafts::ticket(sid, key, id, {size}, revision)` | Existing ticket/capability response | New key retires previous active tickets for this draft atomically. Same key reuses its ticket without another quota charge while the ticket is usable. |
| Existing `upload` and `prepare` | Existing uploaded/prepared responses | Identical immutable input/versions; all existing size, hash, expiry and session checks apply. No plant publication. |
| `PhotoDrafts::publish(sid, key, id, uploadId, revision, files)` | `data: {receipt, plant}` | Durable minimal receipt plus current final DTO. Replay never republishes or restores references. |
| `PhotoDrafts::cancel(sid, key, id)` | `data: {id, state: "cancelled"}` | Logical, idempotent and owner-scoped. It cannot cancel an already published plant. |

The future client keeps the create key across a lost response and checks the returned
state before continuing. Use a new ticket key after an expired/retired/unusable upload;
never recreate the form merely because a five-minute capability expired. Prepared
ticket issuance replay can return 409: recover with get/prepare/publish rather than
starting another plant. Capabilities are short-lived response data, never durable
receipts. Tickets remain bound to their issuing session. A new valid owner session can
recover the draft and request a replacement ticket. Invalid state/revision returns 409,
expired/cancelled draft 410, resource quota 429; none publishes a partial plant.

### Isolation, quotas and recovery

Ordinary repository lookups/cards/rename, collection/search/counts, details, notes,
care/bulk/history, plant/collection statistics and financial statistics all require
published parents. `photoParent` is an explicit internal lookup used only by photo and
draft services. Audit scans unpublished parents too, reports their separate count and
flags unexpected archive/projection/reference state. Rebuild never repairs or publishes
an unpublished row. Retention processes published parents; its retention rules are unchanged.

Draft lifetime defaults to 24 hours (server constructor policy allows 5 minutes through
7 days). It is not refreshed by replay or ticket renewal. Active draft capacity reuses
`user_quotas.parallel_uploads`, default two. All retained rows, including cancelled and
expired drafts, reserve plant-quota capacity until future cleanup. Published user counts
exclude those reservations. Cancellation/expiry cannot be used to accumulate unbounded
retained rows or bypass ordinary plant creation's resource limit.

Ticket issuance continues to enforce account-wide hourly/daily/active limits (defaults
60/200/2), including expired/retired tickets in issuance windows. Replacement retires
old tickets under owner → parent → ticket locks before checking active capacity; a
failed quota check rolls retirement back. Cancellation uses the same retirement code,
records staging and stable prepared keys for future cleanup, and deletes no files.
An expired draft's outstanding ticket can occupy active capacity until its own expiry
or explicit cancellation. Physical cleanup is deferred to stage 6B.

The existing manifest/immutable-key recovery applies to drafts. File faults, SQL rollback
or process termination preserve the form and leave it unpublished. After successful
publication, a lost response can be replayed safely. Old create/ticket/commit operations
cannot revive a cancelled, expired or missing parent. Future cleanup must retain the
required receipts/fences and must not reuse permanent plant IDs. No worker, cron,
permanent deletion, frontend integration or real-data migration is enabled here.

## Reference mutations (stage 6A.5)

`PhotoReferences` uses the existing `DomainMutations` owner/session fence and parent
row locks. PhotoApi delegates to this service without logging input. New external URLs must be
valid HTTPS URLs, at most 2048 Unicode characters, with a host and no credentials,
backslashes, whitespace, raw control/format characters or percent-encoded C0/DEL.
The URL is stored as supplied after validation. The service never performs DNS, HEAD,
GET, server downloads, image probing or proxying. It never logs URL values. Future
migration validation must separately report nonconforming legacy references without
rewriting or deleting them; new URL validation is not a migration repair operation.

| Service operation | Input and result |
|---|---|
| `create(sid, key, form, url)` | Existing ordinary create form, separate external URL. Atomically creates a published collection/wishlist item with URL and no local keys. Returns 201 with `{id, revision: 1, photoGeneration: 1}`; obtain the current DTO through `PlantDomainService::get`. No draft or upload ticket. |
| `external(sid, key, plantId, url, expectedRevision, expectedGeneration)` | Replaces none/local/external with external. Returns `{id, revision, photoGeneration, changed}`. |
| `detach(sid, key, plantId, expectedRevision, expectedGeneration)` | Replaces local/external with none without deleting the plant. Returns the same minimal receipt shape. |

All mutation inputs are server-validated. Existing mutations require a published,
owned parent, active account/session and current revision/generation. Trash mutation
restrictions match the upload pipeline. Wishlist/sold parents retain ordinary photo
mutation rules. The receipt contains neither a URL nor a capability. A changed photo
increments revision and generation once; a checked detach on none, or setting the
identical external URL, is a no-op with `changed: false` and unchanged counters.
The no-op still requires matching revision/generation and records an idempotency receipt.
Same-key replay returns the prior receipt without touching later photographs.

The three reference states are mutually exclusive in new service writes: local has
both original/thumbnail keys and no URL; external has a URL and no keys; none has no
photo references. Local → external registers both old keys as `superseded`; local →
none registers both as `detached`. External resources produce no file jobs. SQL
rollback preserves the old references, counters and jobs. All local transitions reuse
`PhotoTickets` upload/prepare/commit: its commit clears a previous external URL. Old
pending tickets conflict after replacement/detach because both revision and generation
change. Completed upload replay returns its receipt without restoring old references.

Schema remains 10; migrations 001–010 are unchanged and migration 011 is unnecessary.
Existing file-key formats, WebP processing, upload limits, private storage and draft
rules remain applicable. Plant/card/detail and care dashboard DTOs additionally expose
integer `photoGeneration`; the external URL remains in the existing `photo` field.

## Signed read and batch contract

`PhotoReads::signed(sid, plantId, variant, photoGeneration)` returns `data` for one item.
`PhotoReads::batch(sid, items)` accepts a list of 1–30 objects, each exactly
`{plantId, variant, photoGeneration}`. Variant is `original` or `thumbnail`, and
generation is a nonnegative integer. Clients cannot submit file keys. Structurally
invalid requests fail with 422. Duplicate items count toward 30 and remain in order.

Batch uses exactly two SELECTs: one session/account resolution and one owner-scoped
published-parent query for all unique IDs. It does not stat, open, hash or decode image
files. One inaccessible item does not fail other items. The response is
`data: {owner, items}`, with one item per input, preserving the three input fields:

| `state` | Additional fields and meaning |
|---|---|
| `local` | `key`, relative `url`, `expiresIn: 600`. Exact current original/thumbnail pair, owner/parent-bound keys and requested generation verified. |
| `external` | `photo`, the existing external URL; no local capability or proxy. Legacy values are preserved. |
| `none` | No photo references; no URL. |
| `stale_generation` | Owned published parent has changed generation. No current key or capability is disclosed. |
| `unavailable` | Identical result for missing, foreign, unpublished or incoherent local reference state. No key or capability. |

Single issuance maps unavailable to 404 and stale generation to 409, otherwise returns
the corresponding item. Published trash, wishlist and sold plants may read current
photographs. Cache identity is `(owner, key, variant, photoGeneration)`; the future
client must clear account/session caches on logout or session invalidation.

Links use the existing `SignedLinks`, SQL-separated `sql-photo-v1` key derivation and
read purpose. The relative preparatory namespace remains `/api/v1/photo-files?token=...`.
Claims bind owner, plant, exact key, variant, generation, issuing-session digest and
expiry. They contain no raw session token. Capabilities are response data, never
durable receipts. Production Firebase capabilities and upload capabilities are invalid
for SQL reads. Issuance is advisory: current authorization is checked again at open.

## Authorized file stream contract

`PhotoReads::open(sid, token, LocalFiles)` verifies signature/domain/purpose/expiry,
claim shape and exact session digest, resolves the current session/account, then locks
owner → session → published parent → filesystem plant lock. It checks the current
generation, exact key and variant, complete local pair and owner/plant namespace.
Replacement, detach, revocation and account blocking therefore prevent new opens
through earlier links. Draft/prepared-only, staging and superseded files are denied.

The internal result contains `{stream, length, contentType: "image/webp", headers}`.
`stream` is an open resource positioned at byte zero. ResponseEmitter owns it:
set Content-Length from `length`, send the fixed safe headers, stream bytes and close
the resource in a finally block. Never JSON-serialize the resource, inspect/expose its
filesystem URI or use an unchecked path/sendfile redirect. Headers include WebP type,
`nosniff` and `Cache-Control: private, no-store`. The service does not load the complete
image, decode it or regenerate versions. It opens only regular files in the photos
namespace, checks size and bounded RIFF/WebP framing and verifies the path/descriptor
identity through the existing private LocalFiles path and symlink protections.

Malformed capabilities return 403; invalid sessions/accounts 401; no longer current
references 404; missing/unsafe files 404 `photo_file_unavailable` without an internal
exception or absolute path; other internal open failures return sanitized 503.
An authorization already used to open a stream is linearized before a subsequent
replacement/revocation. Locks are released after opening; already delivered bytes
cannot be recalled. The storage root must remain private to trusted application code,
and the future cleanup worker must use the same lock order. No worker exists here.

## Metadata retained for stage 6B

No schema extension to `photo_file_jobs` is needed. It retains owner/parent, immutable
key, reason (`superseded`, `detached`, `uncommitted`) and creation time. Existing ticket
and draft metadata retains staging keys, durable prepared keys/manifests, stable
ticket-derived partial-output keys and expiry/cancellation state. Cancel/renewal already
registers uncommitted keys; the future expiry collector must discover expired tickets
and drafts and register any remaining keys before physical cleanup. This stage neither
executes jobs nor cleans expired drafts or files, and never reuses old immutable keys.

## Registered HTTP routes (6A.6)

All paths below start with `/api/v1`. JSON uses the existing `data`/`meta.requestId`
envelope; errors use `error.code`, `error.message`, `requestId`. Exact request/response
schemas are in [photo-domain.openapi.yaml](photo-domain.openapi.yaml).

| Method and path | Request / result |
|---|---|
| POST `/photo-drafts` | Ordinary create form → 201 `{plant,state,expiresAt}`. |
| GET `/photo-drafts/{id}` | Recover own form/current published result. |
| DELETE `/photo-drafts/{id}` | `{}` → logical cancellation receipt. |
| POST `/photo-drafts/{id}/photo-uploads` | `{size}` → new/renewed ticket. |
| POST `/plants/{id}/photo-uploads` | `{size}` → existing-parent ticket. |
| PUT `/photo-files?token=...` | Exact raw `image/webp` bytes → uploaded state. |
| POST `/plants/{id}/photo-uploads/{uploadId}/prepare` | `{}` → prepared state. |
| POST `/plants/{id}/photo-uploads/{uploadId}/commit` | `{}` → `{receipt,plant}`; also atomically publishes draft. |
| POST `/plants/external-photo` | `{plant: <ordinary create form>, photo: <HTTPS URL>}` → 201 ID/revision/generation receipt. |
| PUT `/plants/{id}/photo` | `{photo,photoGeneration}` → external reference receipt. |
| DELETE `/plants/{id}/photo` | `{photoGeneration}` → detach/no-op receipt. |
| GET `/plants/{id}/photo?variant=thumbnail&photoGeneration=G` | Signed item; original is the default variant. |
| POST `/photo-links` | `{items:[{plantId,variant,photoGeneration}]}` → ordered batch. |
| GET `/photo-files?token=...` | Current authorized WebP stream; no JSON resource serialization. |

Every request requires the SQL session cookie. Every non-GET mutation, binary PUT and
POST batch requires exact configured Origin and X-CSRF-Token. GET file reads require
the bound session/capability without a mutation CSRF token. No owner/session/path input
is trusted, method overrides are rejected, and unsupported methods return 405/Allow.
HEAD is unsupported (405); Range is unsupported (416). There is no public caching.
Photo requests share the configured domain read/write rate buckets with other plant
operations; batch POST uses the read quota but retains POST CSRF protection.

Idempotency-Key is required for create, cancel, ticket issuance, commit and reference
mutations. Prepare and binary PUT replay by uploadId/identical bytes; signed issuance
does not persist a receipt. If-Match is required for ticket/commit/reference mutations.
The URL/detach body and read requests additionally carry the expected photoGeneration.
Ticket binds its own generation/revision at issue; clients cannot choose storage keys.

JSON bodies are read at most 256 KiB + one overflow byte. Only exact binary PUT uses
the 5 MiB + one overflow-byte limit. Actual size is checked even without Content-Length;
when supplied, Content-Length must match. MIME must be image/webp, encoding wrappers
are rejected, and the existing decoder validates actual WebP content/dimensions. Empty,
corrupt, oversized and interrupted PUT never publish partial staging. PHP/webserver
request limits must be set high enough for this bounded application contract at rollout.

ResponseEmitter reads authorized streams in 64 KiB chunks, sends Content-Type/Length,
nosniff, private/no-store and no-referrer, and closes in finally even after client abort.
The configured storage root must be private and outside both legacy/SQL/frontend public
directories. Missing storage is a sanitized temporary failure; missing current file is
a controlled 404. SQL HTTP initialization verifies schema 10 and never applies migrations.

## Frontend call sequences

The session is bootstrapped/logged in through the existing SQL auth API. Retain the
create key, draft ID, ticket and operation keys across network retries. In these
sequences R/G mean the current DTO revision/photoGeneration, not client-created values.

1. **No photo:** POST `/plants` with the ordinary form and creation key; no draft required.
2. **Local photo:** POST `/photo-drafts`; POST its `/photo-uploads` with size, If-Match1
   and a ticket key; PUT the returned URL with WebP/session/CSRF/Origin; POST plant/upload
   `/prepare` with `{}`; POST `/commit` with If-Match1 and commit key. Use returned plant.
3. **Wishlist local:** the same sequence with `isWishlisted:true` in the initial form.
4. **External:** POST `/plants/external-photo` with `{plant,photo}` and creation key;
   GET `/plants/{id}` for the complete DTO. No upload or server fetch.
5. **Replace local:** POST `/plants/{id}/photo-uploads` with If-Match R, then PUT,
   prepare, commit with the same expected R. Result increments R/G once.
6. **Remove:** DELETE `/plants/{id}/photo` with `{photoGeneration:G}`, If-Match R and
   detach key. Do not retry under a new key after a lost response; replay the same key.
7. **Collection thumbnails:** POST `/photo-links` with at most30 thumbnail items and
   current generations. Keep valid results even when other items are unavailable/stale.
8. **Original:** GET `/plants/{id}/photo?variant=original&photoGeneration=G`, then GET
   its relative URL with the session cookie. Never persist or send capability to analytics.
9. **Expired upload:** GET own draft; if still draft, request a new ticket with a new
   ticket key and existing form/ID/revision. Do not recreate the plant or lose the form.
10. **Cancel:** DELETE `/photo-drafts/{id}` with `{}` and a cancel key. Outstanding
    tickets become unusable; files/reservations remain for stage6B.

External images should use `referrerPolicy="no-referrer"` in the future frontend.
Clear owner/session photo caches at logout/revocation. Capabilities, session/CSRF,
external URLs with private parameters and form/photo content must never enter analytics,
durable user data or diagnostic logs. React has not been integrated in this stage.

## Deployment checks and deferred work

Application logs contain only request ID, a fixed route category, status and elapsed
time. Real HTTP tests inspect application/native PHP dev access logs, including signed
GET, malformed/interrupted upload and error paths. Exception display/logging is disabled
in the shared entry; no raw request URI, capability, cookie, form or filesystem URI is logged.

Before any REG.RU rollout, the owner must verify Apache/nginx/proxy/PHP access and error
log formats exclude capability query strings and sensitive request fields, including
rejected/oversized requests handled before PHP. This hosting configuration cannot be
proved locally and is not declared solved. Also verify the selected next-public document
root, private storage placement/permissions, TLS/session cookies, Origin, body/time/memory
limits, WebP/GD support, streaming abort behavior and nonpublic backups/configuration.
The old production Firebase entry is unchanged; no deployment/traffic switch is performed.

No usable local Linux environment was present; no WSL/container infrastructure was installed.
Linux CI now runs a mandatory symlink preflight and the full SQL file/directory escape
branches; missing Linux symlink support fails rather than skips. Local Windows junction
protection was tested; real file-symlink validation remains mandatory before rollout.

Stages6B.1/6B.2 implement manual execution and bounded collection of photo cleanup
jobs, current-reference checks, grace/retention, leases, crash recovery and draft
reservation release with permanent identity fences; see [photo cleanup](photo-cleanup.md).
Unknown orphan candidates remain diagnostic only. Production deletion/finalization
remain disabled by default after 6B.3 pinning and diagnostic reconciliation; see
[backup/maintenance contracts](photo-backups.md). Linux/hosting/restore gates and
explicit activation remain mandatory. Permanent deletion/account lifecycle, real
cron, full application backup (stage10), migration and frontend activation require
separate instructions.
