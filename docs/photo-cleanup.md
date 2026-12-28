# Photo cleanup jobs (6B.1)

Schema13 executes and collects the existing `photo_file_jobs` queue. Backup pinning,
snapshot/copy/restore contracts and final maintenance commands are documented in
[photo backups](photo-backups.md). Production destruction remains disabled until
the required Linux/hosting/restore gates and an explicit activation instruction.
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

`PhotoBackupProtection` is the single deletion guard. It checks SQL pins inside the
shared deletion fence and blocks normal deletion until operational permission is
explicitly configured after production gates. The test exemption requires explicit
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

6B.2 implements bounded lifecycle collection below. 6B.3 implements backup pins,
the diagnostic storage audit, copying/generation verification and isolated restore
rehearsal under the shared deletion fence. Production gates remain separate. Do not collect
job history without a separate replay analysis. Permanent plant/account deletion,
cron, production migration and frontend activation require their own scope.

## Lifecycle collection (6B.2)

`PhotoLifecycle` shares `PhotoTickets::retire` and `cleanupKeys`; the deterministic
prepared-key formula remains in PhotoTickets. Retirement and all base-key jobs are
one SQL transaction under owner → parent → ticket → job locks. Expired tickets,
stale revision/generation and unavailable parents make an unfinished operation
irreversibly failed. A still-usable ticket is protected. Failed tickets can repair
missing base jobs; committed tickets collect staging only, preserving receipts and
current original/thumb. Repeated collection preserves existing jobs, leases, safe
times and eligibility. A real new mutation cannot shorten an earlier deadline.

Ticket sweeps use bounded, indexed primary-key pages, with an owner/id index for
owner scope. They also inspect active tickets: continue the cursor to avoid starving
later candidates. Finishing a sweep and restarting from its beginning discovers
expiry/staleness that happened since an earlier page. A normal ticket collector
never walks storage. It registers exact staging and shared deterministic base keys,
including keys whose prepare metadata rolled back.

`--operation=files` walks only the private plants namespace, reading metadata rather
than image contents. Each page bounds all newly visited entries, including directories
and invalid objects; directory depth is limited by the storage grammar. It never
follows symlinks/junctions. Entries classify as current, protected unfinished
operation, registered job, terminal leftover, unknown orphan candidate or unsafe.
Only proven terminal-ticket leftovers can enqueue jobs. `.part` association requires
an exact known base key plus LocalFiles' 24-hex suffix. A committed-output partial
is distinct from its current base image: references protect the exact named file;
unfinished tickets still protect the base and all its partials. The existing worker
performs the final safety checks and unlink.

Continuation is authenticated and encrypted using a domain-separated key from the
private authentication key (`FICUS_AUTH_KEY_BASE64`), bound to root/owner/operation.
Cursors disclose neither storage paths nor account identifiers. The diagnostic walk
keeps directory offsets, not a consistent storage snapshot: namespace changes can
invalidate positional continuity. Complete discovery before deletion, or start a
fresh discovery pass after mutations/deletion. Resume may replay a page on deadline;
registration is idempotent. Skipping an old directory offset uses constant memory,
observes the deadline and does not read photo contents. A large offset may require
a longer duration or a fresh pass. This is not the 6B.3 global audit.

### Draft retirement and reservation release

Expired/cancelled unpublished rows are checked for current photo/external references,
photo generation, care state/revision, archive/retired events, notes, unexpected source
data and ticket identity. Anomalies and active drafts remain untouched. Retirement
sets cancelled plus `draft_cleanup_safe_at` once and atomically retires tickets and
enqueues their outputs. Cancellation in PhotoDrafts records its safe time immediately.
Legacy cancellation/confirmed expiry without a known safe time uses collector time,
conservatively preserving a full new grace. The parent stays available to the worker.

Finalization requires cancelled state, elapsed draft grace, terminal failed tickets,
every required base job and all registered jobs done, a freshly empty plant namespace
and the backup guard. Unknown files, unsafe entries, active tickets, missing/pending/
diagnostic jobs and unexpected history block it. SQL and the plant file fence cover
the final recheck and update. Deadline expiry rolls back the current draft operation;
one parent with more than 1000 retained tickets needs manual analysis rather than an
unbounded lock/scan. Raise duration or reduce page size for large supported drafts.

The finalizer removes the form and releases its resource reservation by setting
`draft_finalized_at`. It deliberately retains a minimal cancelled parent identity
fence, rather than physically deleting the parent. This smaller alternative preserves
the existing composite owner/parent ticket FKs and worker ownership evidence without
another table, cascading deletion or weaker missing-parent checks. The permanent
plant primary key prevents reuse. All ticket/operation/job receipts remain; no TTL
or history purge is added. Ordinary resource quota excludes only finalized fences.
A schema CHECK restricts that exemption to cancelled, reference-free, retired drafts.
Published plants, including trash/sold/hidden/wishlist, keep their existing behavior.
All old create/ticket/PUT/prepare/commit/publish requests stay fenced from resurrection.
Normal operational permission blocks finalization as well as file deletion until
explicit production activation; active backup pins are additionally protected.

Schema 12 adds draft safe/finalization timestamps, candidate indexes and the finalized
fence CHECK; ticket owner/id index; job key capacity 320 for full-length partial keys.
Migrations 001–011 and all composite FKs/cascade behavior are unchanged. No table is
added and no committed metadata is deleted.

### Lifecycle CLI and checks

```sh
php php/bin/photo-lifecycle.php --operation=tickets --all --batch=100 --seconds=30
php php/bin/photo-lifecycle.php --operation=drafts --owner=synthetic_owner --apply
php php/bin/photo-lifecycle.php --operation=files --owner=synthetic_owner --apply --files=100
php php/bin/photo-lifecycle.php --operation=execute --owner=synthetic_owner --apply
php php/bin/photo-lifecycle.php --operation=finalize --owner=synthetic_owner --apply
```

All commands default to dry-run and require one owner/all scope. `execute` delegates
to PhotoCleanup, rather than implementing unlink again. `--batch` (1–500) bounds
ticket/draft/entry candidates; `--files` (1–500, default500) also caps file discovery.
`--seconds` is 1–300 (default30). Pass the returned opaque `--cursor` for the same
operation/root/scope to continue; execute does not accept a cursor. Complete a fresh
files pass before finalizing. File registration establishes a new full grace, so
execute/finalize can legitimately wait for a later run. No cron or HTTP route exists.

Aggregates describe the inspected page only: tickets checked, expired/stale,
terminal transitions, drafts checked, expired/cancelled, jobs registered/existing,
grace/protection/waiting cleanup, finalizations/reservations released, file categories,
unknown/unsafe/contradictions/diagnostics and continuation/complete. Dry-run uses
retirable/jobs_to_register/finalizable for projected changes; actual release counts
remain zero. No SQL/file/state/quota/lease/lock artifact is changed in dry-run.
Exit0 is success or a pending protected/grace page,1 configuration/execution failure,
2 invalid CLI controls,3 manual diagnostic,4 delegated worker retry. Raw SQL errors,
private paths, credentials, capabilities, owner IDs and form/photo content are omitted.

`sql-lifecycle.php` is a dedicated loopback/disposable-DB target. Both `sql-photo.php`
and the full SQL suite include lifecycle and existing cleanup tests. They cover real
process interruption, SQL rollback, concurrent collectors/photo operations/worker,
quota and replay fences, exact grace boundaries, unknown/unsafe files and continuation.
Linux preflight and mandatory file/directory symlink branches remain release gates;
Windows junction success is not a Linux file-symlink result.
