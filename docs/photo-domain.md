# SQL photo domain: ticket foundation checkpoint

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

## Remaining before stage 6A completion

Implement the complete upload/prepare/commit transaction boundary and crash recovery,
unpublished draft creation, external HTTPS photo links, logical detach, owner-scoped
batch read links and current-reference/generation checks. Wire SQL session/CSRF/Origin
middleware and the capability file handler only after these flows have integration tests.
Finalize OpenAPI then; this checkpoint is not a public HTTP contract.

Retain superseded/uncommitted keys for stage 6B. Do not perform filesystem cleanup in a
SQL transaction. Do not enable permanent plant deletion, cron or an account deletion worker.
