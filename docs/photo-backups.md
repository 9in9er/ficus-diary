# Photo backup protection and maintenance (6B.3)

Schema13 adds file backup manifests/pins, isolated copy/restore rehearsal and
bidirectional diagnostic inventory. **This is not a full application/database backup.**
Production deletion is disabled by default even when pinning is implemented.
No cron, deployment, migration or frontend activation is performed by these tools.

## Manifest and snapshot boundary

`photo_backups` stores a UUID, capturing/ready/verified/released/cancelled state,
manifest SHA-256, item count, creation/seal/verification/finish times and fixed error
code. `photo_backup_items` records relative immutable key, owner/parent, generation,
original/thumbnail variant, size, SHA-256 and copy acknowledgement. There are no
photo bytes, credentials, capabilities or absolute private paths in SQL. Rows have
no TTL. Snapshot owner/parent identities deliberately have no cascading live-parent
FK; a historical manifest must survive future authorized account/plant lifecycle.
Items belong to a backup via an FK. SQL triggers retain manifest rows, prevent
identity/hash/generation mutation and reject item insertion after sealing.

Capture uses a short database-scoped advisory deletion fence. Inside it, a single
REPEATABLE READ transaction reads all published plants and hashes both required
local files. Wishlist/hidden/sold/trash plants are included. External URLs are never
fetched. Missing/invalid keys, incomplete pairs, unavailable files, deadlines or a
row-limit overrun abort sealing rather than silently produce a partial manifest.
The diagnostic capturing header remains retryable; partial item inserts roll back.
The items and sealed header commit atomically before the fence releases.

Photo commit/replacement need not wait for this fence: capture uses consistent reads
and **never acquires owner/parent/ticket/plant-file locks**. A concurrent commit can
change live refs; capture keeps the older read view, pins its immutable keys and
prevents their deletion until copy/release. Owner mutations still serialize normally.
This avoids a fence → owner versus owner → fence deadlock.

The stage10 SQL exporter contract is `capture(..., snapshotExporter)` with apply.
It receives **the same PDO/read transaction**, backup ID and manifest hash. The
callback sees the sealed header/items as its own transaction's writes, together
with the consistent application-data read view. It must export through that PDO
using consistent InnoDB reads only: no DDL, commit, locking owner reads, different
connection/mysqldump snapshot or messages. It must finish before this transaction
commits. Capture failure invalidates an export candidate; the stage10 backup envelope
must be marked complete only after successful capture commit, file verification and
SQL-export integrity verification. A separate-connection dump is not certified by
this manifest. The CLI currently exports no database; callback rehearsal uses only
synthetic photo-reference fixtures. Full SQL backup automation belongs to stage10.

Capture defaults to at most1000 published rows (including rows with no local image),
up to5000, and a 1–300 second deadline. It is an atomic bounded capture, not a cursor
over different SQL snapshots. Larger environments need the stage10 snapshot/export
extension; exceeding the bound is a diagnostic failure. Only capture/registration
and source hash verification hold the deletion fence, never the long destination copy.

## Deletion fence and operational permission

The existing worker/finalizer take owner → parent → ticket → job → file locks, then
the deletion fence. Inside it they perform a **current locking pin read**, not a
possibly old RR snapshot read, before unlink/finalization. An acquired worker lease
does not bypass new pins. Fence contention preserves the file without consuming
the failure budget; pin protection likewise defers without consuming attempts.
Unavailable SQL/protection cannot authorize unlink. Existing grace is not shortened.
No parent/file locks are taken by capture while it holds this fence. Operation-level
backup mutexes serialize a single backup ID; independent backups retain independent pins.

Normal permission is `PhotoBackupProtection::environment()`, disabled unless the
private server setting `FICUS_PHOTO_DELETION_AUTHORIZATION` explicitly equals
`approved-after-production-gates`. **Do not configure it until the owner's separate
production activation instruction and every gate below.** This implementation does
not set it. Tests use the existing isolated root/loopback disposable DB exemption.
Completing local pinning does not turn production cleanup on.

## Copy, verification and pin lifetime

`FICUS_PHOTO_BACKUP_ROOT` is a private destination separate from, and not nested in,
the source root. Each UUID has its own generation directory and immutable manifest.json.
Keys are validated against owner/parent and the LocalFiles namespace. Canonical paths,
symlinks/junctions, regular-file type, link count and storage-root boundaries are checked.
64KiB chunks bound image memory. Temporary exclusive files, size/SHA-256 checks,
flush/fsync and immutable publish precede acknowledgement. Existing files are rehashed;
a mismatching existing object is not overwritten. Source photos are never modified.
Handled write errors remove only the exact temporary file. After a hard crash an
unpublished destination partial may remain; resume safely rechecks complete files
and uses a new exclusive temporary file. Unknown destination artifacts are not
automatically deleted; stage10 private archive housekeeping must inspect them.

Copy batches are1–500; opaque cursors bind backup/source/destination and conceal keys.
Whole manifest metadata is bounded at10000 items for identity validation; image
contents are never accumulated. `verify` rechecks every required destination size/
SHA-256 and manifest against the sealed SQL hash (default max2000, configurable to
10000, deadline1–300 seconds). No count-only/file-exists success is accepted. A bound
or integrity failure keeps pins and records a fixed error; a failed prior verification
returns to ready rather than claiming verified. Retry is safe after interruption.

Verification alone keeps pins. Release re-verifies the whole destination before a
short fenced state change. Cancel is a separate explicit operation and marks the
copy cancelled, never successful. Releasing/cancelling one operation does not release
another's pins. There is no automatic expiration of unfinished operations. Bounded
`status` reports states/errors/stale-active age; the diagnostic age threshold is
`FICUS_PHOTO_BACKUP_STALE_SECONDS` (default86400), not a retention/permission deadline.
No backup or manifest history is purged.

## Restore policy and rehearsal

Restore bytes into a different private root; verify manifest identity and every
required key/size/hash, then publish a complete SQL pair atomically into a separate
database. Preserve UID, plant ID, generation and immutable keys. Do not write refs
to missing bytes. Rehearsal tests restore every original/thumbnail and read them
through existing PhotoReads with newly issued synthetic sessions, including an old
generation replaced during backup. Missing thumbnail prevents partial SQL publication.
Neither source DB/storage nor the verified archive is used as the restore destination.

Stage10 full restore must preserve durable receipts, committed ticket metadata,
done jobs and minimal parent fences. Unpublished/staging/partial bytes are excluded
from this published-photo manifest: restored unfinished tickets/drafts must be
quarantined/retired, never resumed against missing files. Assign a conservative new
safe time and register exact cleanup jobs before enabling writes; preserve forms
privately or cancel/finalize using the existing fences. Old PUT/prepare/commit must
remain fenced. Reset/recover worker leases with fresh safety checks. Reconcile
restored backup metadata with the trusted archive catalog before releasing pins.
Revoke restored live sessions/tokens and apply the deletion journal before activation;
do not send mail from rehearsal. Complete auth/config/key backup, encryption, off-host
storage, rotation/RPO/RTO, delete-journal restore and full DB rehearsal are stage10 work.

## Diagnostic inventory and orchestration

`audit-references` checks SQL → files, reporting missing current files, incomplete
pairs and ownership contradictions across all published states. `audit-files` reuses
PhotoFileInventory for files → SQL: current variants, active tickets, prepared/staging/
partials, terminal leftovers, pending/diagnostic/done jobs, backup pins, unknown and
unsafe entries. `--hashes` additionally verifies recorded backup/ticket digests without
decoding images. Hash work reaching its deadline is deferred/replayed, not labelled
corruption. More than1000 retained tickets for one parent remains diagnostic.

Unknown/legacy keys are neither deleted nor moved and receive no destructive jobs.
Keep the private observations, establish identity against the migration catalog,
check references/tickets/receipts/pins, and obtain an explicit owner decision before
any future repair. Do not copy private inventories or real keys into Git or public logs.

Live directory-offset cursors are not atomic snapshots; changes can affect one
pass's completeness. Repeat fresh passes after mutations/deletions and compare
aggregates; absence in a changing walk never authorizes deletion. For future migration,
establish a separately owner-approved quiescent window, verify write fencing in the
target environment and perform both directions plus hash reconciliation against the
sealed manifest/SQL snapshot. The CLI does not freeze production or claim atomic
whole-storage audit. Normal weekly diagnostics need no long maintenance freeze.

Maintenance delegates tickets → drafts → known leftovers → worker → finalizer, with
one bounded database-scoped maintenance mutex excluding overlapping passes only.
It does not block ordinary photo operations for the entire pass. Per-stage cursors
and fixed aggregate output permit safe retry; unknown entries remain untouched.
Recommended intervals are hourly lifecycle and weekly diagnostic inventory, configurable
with `FICUS_PHOTO_LIFECYCLE_INTERVAL_SECONDS` and `FICUS_PHOTO_INVENTORY_INTERVAL_SECONDS`.
No cron is installed, and no daily database-backup scheduler is implemented.

```sh
php php/bin/photo-maintenance.php --operation=schedule
php php/bin/photo-maintenance.php --operation=capture --backup=<uuid> --apply
php php/bin/photo-maintenance.php --operation=copy --backup=<uuid> --apply --batch=100
php php/bin/photo-maintenance.php --operation=verify --backup=<uuid> --apply
php php/bin/photo-maintenance.php --operation=release --backup=<uuid> --apply
php php/bin/photo-maintenance.php --operation=cancel --backup=<uuid> --confirm-cancel=<uuid> --apply
php php/bin/photo-maintenance.php --operation=status --batch=100
php php/bin/photo-maintenance.php --operation=audit-references --all --hashes
php php/bin/photo-maintenance.php --operation=audit-files --all --batch=100 --cursor=<opaque>
php php/bin/photo-maintenance.php --operation=maintenance --all --apply --seconds=30
```

Apply is opt-in. Diagnostic operations reject apply. Dry-run changes no rows, files,
leases, quotas or lock artifacts; advisory SQL mutexes are transient. Source/destination,
credentials and authentication key use private environment configuration, never CLI
arguments or frontend variables. JSON omits user identities, storage keys, private
paths, capabilities, credentials and photo contents. Exit0 success,1 execution/config/
integrity failure,2 invalid controls. Inspect diagnostic aggregates and stage results;
protected/waiting work is not evidence that deletion ran. Deadlines stop new work and
bound lock waits, not an already running kernel/SQL syscall.

## Mandatory production gates

Successful mandatory Linux file/directory symlink CI; verified private source and
destination roots/permissions; REG.RU MySQL/PHP/GD/WebP/fsync/stream semantics and
limits; cron configuration/non-overlap; access/error log privacy for capabilities;
destination durability and target-environment backup/restore rehearsal; real migration
readiness and an explicit owner activation instruction. Local Windows junction tests
do not satisfy Linux CI. No push is performed merely to run CI. Production remains off.
