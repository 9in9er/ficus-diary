# Photo cleanup jobs (6B.1)

Schema 11 executes the existing `photo_file_jobs` queue. This is a local, manually
invoked CLI implementation. It is **not ready for production** until 6B.3 implements
and verifies backup generation/manifest pinning and the required Linux gates pass.
No HTTP route, cron, frontend switch or production migration is introduced.

## Retention and queue

`FICUS_PHOTO_RETENTION_SUPERSEDED`, `FICUS_PHOTO_RETENTION_DETACHED` and
`FICUS_PHOTO_RETENTION_UNCOMMITTED` are server environment variables in seconds.
Each defaults to 86400 and accepts 1 through 31536000. Invalid configuration fails
closed. Lower values are intended for isolated tests; production policy remains 24h.
Current references have no age limit. Wishlist, sold, hidden and trash flags do not
authorize file deletion.

Mutations enqueue atomically with reference/ticket changes, recording `eligible_at`.
The worker also applies the current retention to `created_at`; for uncommitted files
it additionally uses the ticket's terminal `cleanup_safe_at`. A policy increase can
extend grace, and a decrease cannot shorten an already recorded deadline. Enqueuing
an existing key restarts grace at the actual new mutation. Schema 11 conservatively
gives legacy jobs and already terminal tickets a fresh migration-time grace period.
Migrations 001–010 are unchanged.

Jobs retain relative immutable keys, owner/parent identity, optional source ticket ID,
reason, eligibility, state, attempts, lease token/expiry, next attempt, fixed error
code and completion timestamp. States are pending, leased, done and diagnostic.
No capability, session credential, image contents or absolute path enters a job.
Completed jobs, tickets and durable operation receipts are retained.

## Deletion fence and recovery

An atomic autocommit update claims a due job for 30 seconds. The claim transaction
ends before any owner wait. Processing uses owner → parent → ticket(s) → job →
LocalFiles plant lock; mutations already use owner → parent → ticket → LocalFiles.
The final job lock prevents lease theft during unlink/acknowledgement. A reclaimed
worker with a stale token cannot delete or acknowledge. No job lock is held while
acquiring the owner fence. Lock waits in SQL are limited to one second; filesystem
lock waits observe the run deadline.

Every attempt checks identity and namespace again, globally looks up both current
reference columns and all explicit ticket key columns, and considers the stable
keys of unfinished prepares. Active tickets remain protected even after expiry;
6B.2 owns their retirement. Uncommitted jobs need a matching terminal operation and
known safe time. Missing owners/parents, contradictory ownership and unproven keys
remain diagnostic. Removing a parent is not deletion authorization.

LocalFiles deletes one exact registered regular file, optionally an exact
`.<24 hex>.part` suffix, under the canonical private root. It validates ancestor
paths, real paths, symlink/junction escapes, object type, link count and object
identity immediately before unlink. It never follows links, scans storage, decodes
photos, invokes shell deletion or recursively deletes a directory. Storage must be
private to the application; cooperating writers use the same plant lock.

SQL and files have no shared transaction. A crash before unlink leaves bytes and a
lease; a crash or SQL rollback after unlink leaves a recoverable missing file. Each
retry repeats all safety checks. Missing files become done only after those checks.
References and receipts are never restored or rewritten. Temporary SQL/filesystem
errors use at most five attempts with exponential backoff (60/120/240/480 seconds,
bounded at 3600); exhaustion becomes diagnostic. Protected-reference/operation/grace
checks do not consume the failure budget and defer at least 60 seconds.

`PhotoBackupProtection` is the single deletion guard. Its normal implementation
blocks deletion until backup pinning exists. The test exemption requires explicit
isolated test mode and a canonical, randomly named direct child of the system temp
directory. The CLI additionally requires a loopback disposable test database.
It is not a switch for bypassing production backup protection.

## CLI

Use the existing private SQL configuration (`FICUS_DB_*`, `FICUS_API_ORIGIN`) and
`FICUS_PHOTO_STORAGE_ROOT`. Do not put credentials in command arguments or logs.

```sh
php php/bin/photo-cleanup.php --owner=synthetic_owner --batch=100 --seconds=30
php php/bin/photo-cleanup.php --all --batch=100 --seconds=30
# Only an isolated synthetic database/root can currently pass the backup guard:
php php/bin/photo-cleanup.php --owner=synthetic_owner --apply --batch=100 --seconds=30
```

Exactly one of `--owner` and `--all` is required. Dry-run is the default and does not
claim jobs, modify SQL or create lock files. `--apply` is required for deletion.
Batch is 1–500 (default 100), duration 1–300 seconds (default 30). Duration stops new
work and bounds lock waits; a running SQL/filesystem system call can finish after
the cutoff. These limits are not a process-kill timeout.

JSON contains counts of inspected jobs (`found`), ready, grace, protected references,
operations and backup, deleted/missing, retry/diagnostic, and acknowledged freed
bytes. Counts describe the bounded inspected batch, not a full backlog census.
Dry-run may inspect future pending jobs; apply selects due jobs and expired leases.
Freed bytes exclude prior unlinks whose SQL acknowledgement failed. Exit codes:
0 completed, 1 execution/configuration/SQL failure, 2 invalid arguments,
3 manual diagnostic encountered, 4 retry or backup protection encountered.
Only fixed error codes and aggregates are printed.

## Validation and remaining work

`php php/tests/sql-cleanup.php` runs targeted tests against real loopback MySQL and
synthetic storage, with the same isolated-test environment as `sql-integration.php`.
Cleanup is also part of `sql-photo.php` and the full SQL suite. Linux CI's mandatory
symlink preflight and cleanup file/directory symlink branches must pass. Windows
directory junction tests do not substitute for Linux file-symlink validation.

6B.2 must separately implement bounded discovery/retirement of expired tickets,
unknown orphan/staging/partial files and expired/cancelled drafts, with reservation
and receipt/ID-fence rules. 6B.3 must implement backup pins, copying/generation
verification and restore rehearsal under the shared deletion fence. Do not collect
job history without a separate replay analysis. Permanent plant/account deletion,
cron, production migration and frontend activation require their own scope.
