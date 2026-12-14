# SQL photo domain: existing-plant prepare and commit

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

Implement unpublished draft creation, external HTTPS photo links, logical detach, owner-scoped
batch read links and current-reference/generation checks. Wire SQL session/CSRF/Origin
middleware and the capability file handler only after these flows have integration tests.
Finalize OpenAPI then; this checkpoint is not a public HTTP contract.

Retain superseded/uncommitted keys for stage 6B. Do not perform filesystem cleanup in a
SQL transaction. Do not enable permanent plant deletion, cron or an account deletion worker.
