# SQL photo domain: local photos and unpublished creation

This is an incomplete stage 6A checkpoint. No SQL photo HTTP routes are registered.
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
future file endpoint. No signing keys are stored in SQL receipts or frontend config.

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
write a file. The returned relative URL is preparatory data, not a registered route.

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
migration runner. The runtime compatibility check now expects schema 9.

Run the isolated, synthetic SQL photo suite with `php php/tests/sql-photo.php` using
the same loopback-only test environment as `sql-integration.php`. It reuses ticket/PUT
fixtures and tests file/SQL failures, concurrent tickets and process interruption.

## Remaining before stage 6A completion

Implement external HTTPS photo links, logical detach, owner-scoped
batch read links and current-reference/generation checks. Wire SQL session/CSRF/Origin
middleware and the capability file handler only after these flows have integration tests.
Finalize OpenAPI then; this checkpoint is not a public HTTP contract.

Retain superseded/uncommitted keys for stage 6B. Do not perform filesystem cleanup in a
SQL transaction. Do not enable permanent plant deletion, cron or an account deletion worker.

## Unpublished creation contract (stage 6A.4)

The internal `PhotoDrafts` service coordinates creation with a local photo. These
operations describe the future HTTP/React contract; no photo routes are registered.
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
