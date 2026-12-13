# SQL care operations and dashboard

This implementation is isolated and does not switch React or production routing.
It completes the operations/bulk/dashboard substage, not the entire care migration
or readiness for photo migration.
Schema remains version 4; migrations 001–004 are unchanged.

## Commands

`POST /api/v1/plants/{id}/care` uses the existing session, CSRF, Origin,
rate limiter, `If-Match` plant revision and `Idempotency-Key`.
JSON fields: `kind` (`water`, `fertilize`, `check`, `postpone`, `delete`),
optional `at` (calendar date for water/fertilize or canonical UTC milliseconds),
`wateringAt` (required nullable cycle fence for check/postpone), `condition`
(`ready`, `slightlyMoist`, `wet`), `days` (1/2/3/5), `water` (boolean),
`eventId`, `eventRevision` (required for delete).

Default event time comes from the server. Future dates are rejected. Soil
actions require timestamps. Date-only values retain their calendar day;
timestamps store UTC and the event day in the owner's IANA zone at creation.
Changing timezone does not rewrite archive days. This choice still requires
statistics parity validation before a client adapter can use these APIs.

Active hidden plants support single care actions; wishlist, sold and trash
plants reject writes. Forecast off disables soil actions and soil deletion.
No additional frequency restriction is introduced. Existing bounded history
without an initialized archive fails with `care_archive_required`, rather than
being silently replaced. No import is performed.

The existing DomainMutations owner lock and transaction enclose archive writes,
tombstones, bounded projection rebuild, override, parent/care revision and receipt.
Water/fertilizer projections retain 8 entries, soil retains 32, archive has no
automatic expiry. Source-order projection queries use source_at and stable ID.
Deleting a referenced watering or soil check clears its current override.
Historical overrides are not automatically resurrected. Ready+water commits
both events together. Stable type/time event IDs and tombstones prevent revival
even with a different request key; that case returns event_exists (409).
Exact same-key retries return the original minimal receipt.

## History

`GET /api/v1/care/history`: optional plantId/type/from/to, limit 1–100
(default 50), cursor. From inclusive, to exclusive. Default is all history.
Owner comes exclusively from the session. Deleted events are excluded;
sold/trash plant history remains readable by its owner. Response contains
items and nullable cursor. No source envelopes are exposed.

Order is event_day DESC, plant_id DESC, id DESC. Cursor contains that tuple,
is untrusted and validated, and confers no authority. Keep filters fixed
between requests. On unchanged data pagination has no omissions or duplicates.
Concurrent inserts ahead of the cursor appear only on refresh; inserts behind
it can appear on later pages, deleted rows disappear. No frozen snapshot is
promised. State filtering is not implemented yet.

## Mapping and outstanding work

| Existing behavior | SQL implementation |
|---|---|
| mutateCare water/fertilize | care command + durable receipt |
| soilActionPatch check/postpone | cycle fence, local calendar delay, atomic ready+water |
| delete watering/fertilizer/soil | tombstone + bounded archive replenishment |
| smartWatering/soil forecast | shared ReadOnlyForecast, 96 deadline fixtures; opt-in full DTO metadata |
| history first/next page | bounded keyset read |
| buildCareModel / visibleCareGroups | GET /api/v1/care, global counts then mode/search/quick filter and page |
| executeBulkCare / planBulkCare | POST /api/v1/care/bulk, owner-scoped durable groups of five |
| careStatistics / financial period summaries | pending |
| projection audit/rebuild CLI | pending |
| care write parity fixture generator | generate-care-fixtures.cjs, drift test in test:server |

Statistics, CLI repair and full performance capacity measurements remain separate
substages. Receipts have no TTL; growth still needs measurement.

## Bulk care contract

`POST /api/v1/care/bulk` uses the same session/CSRF/Origin/rate-limit adapter.
The body operationId is the durable idempotency key (16–128 ASCII letters,
digits, dot, colon, underscore, hyphen). It is required even if an HTTP
Idempotency-Key header is sent. No client owner ID or status is accepted.

Body: operationId, ids (1–1000 entries before deduplication), kind
(`water` or `postpone`), at (canonical UTC milliseconds), optional days
(1/2/3/5, required for postpone), cycles (map of ID to nullable watering date),
maxGroups (execution budget 1–200, default 200). Keep at and cycles from the
original confirmation when retrying. Do not generate a new operationId on retry.
The maxGroups transport budget may change; all other original parameters are
hashed by DomainMutations and immutable under that operationId. Keep the
original request locally to resume; the server stores hashes and minimal results,
not plant names, full request bodies or histories.

IDs are deduplicated preserving caller order, then partitioned into groups of
five. Locks within each group use sorted IDs. Each group has one transaction
and receipt, using the existing owner/session lock and bounded deadlock retries.
Internal CareService.apply participates in that transaction; it never begins a
nested transaction. Each group resolves the current session again. Successfully
committed and skipped results persist even if the response is lost.

Response data: succeeded (IDs), skipped (objects with id/reason), failed (IDs
from the failed group onward), groups (index and durable succeeded/skipped),
complete (boolean), optional pending (remaining IDs after maxGroups budget),
optional error (safe code for interrupted groups). This is cumulative progress
for the supplied operation. Use maxGroups=1 and repeat the same request to
update progress after each commit. Stop on error; retry transient failures with
the original parameters after resolving the cause. Successful prior groups are
replayed, then processing resumes. Group errors return partial progress in the
normal data envelope; failures before operation admission use standard errors.

Skip reasons mirror planBulkCare: unavailable (hidden/sold/trash/wishlist,
missing or foreign), changed (newer care/override or changed supplied cycle),
unsupported (off/unplanned forecast on postpone), later (already scheduled
later than the proposed delay). Missing and foreign IDs are indistinguishable.
Existing type/time archive records, including tombstones, are treated as already
processed, without revival. Future request times are rejected. No frequency
limit is added. A future care schema causes group rollback and stops further
groups. State and settings are read freshly in every group.

Admission allows at most 16 unfinished operations created in the last seven
days per owner. The first receipt fixes a seven-day continuation deadline.
After expiration, already committed group receipts remain replayable but new
groups return bulk_expired. Expired operations release admission capacity and
are terminal for new writes. Completed operations remain replayable indefinitely.
Manifest hashes, completion and group receipts are retained; no TTL or automatic
deletion weakens replay guarantees. There are no background queues or workers.
The 1000-ID limit bounds one operation, not a user's total collection: larger
collections can be processed using multiple distinct operations.

## Dashboard contract

`GET /api/v1/care` query: mode=attention|all|upcoming (default attention),
filter=overdue|today|upcoming|wateredToday (optional), search, limit=1..100
(default 50), offset=0..100000. All dates use the saved IANA timezone; response
includes timezone and server asOf. Client-provided forecasts/asOf/owner are not
accepted. UTC timestamps remain timestamps; date-only entries remain local dates.

Counts are always global over active plants: overdue, today, upcoming (1–7 days),
wateredToday, attention, total. Hidden plants contribute to wateredToday, as in
buildCareModel, but not task groups. Sold/trash/wishlist are excluded. Search and
quick filters do not change these counters. groups contains filtered counts by
selected group; total is filtered global result count before paging. Upcoming
mode includes all future tasks; upcoming quick filter limits them to seven days.

Items follow overdue/today/upcoming/unplanned group order as selected by mode.
Within a group they sort by daysUntilCheck (null last), Russian name and stable
ID tie-break. Global search is trimmed Unicode case-insensitive substring search.
Pagination applies after grouping/filtering/sorting. Concurrent writes require
refresh; offset pages are not a frozen collection snapshot.

Each item contains group, id, name, photoThumbKey/photoKey/photo, bounded
watering/fertilizing/soil journals, wateringAt (cycle), settings, override,
plant/care revisions, full derived forecast, nextCheck calendar day, wateredToday,
and action flags water/fertilize/check/bulkPostpone. Full forecast supplies the
existing state/count/lastWatering/elapsedDays/intervals/min/max/intervalDays,
nextCheck UTC instant at local midnight, daysUntilCheck/progress/mode and optional
soil adaptation/override metadata. An adapter may reconstruct Date objects for
existing render functions; strings are JSON data. Logs preserve original event
date strings. Statistics and full history are fetched through separate contracts.

There are exactly two dashboard SELECTs independent of page size (timezone,
compact active collection). No archive, notes or source envelopes are read.
Collection forecast evaluation remains O(collection) in PHP and is not persisted.

## Verification

generate-care-fixtures.cjs loads the unchanged pure TS/JS functions. It covers
UTC/Moscow/Los_Angeles, DST boundary dates, smart/fixed/off, multiple waterings
on one day, 8/32 projection caps, soil conditions, ready with/without water,
1/2/3/5 postponement, deletion/backfill and override clearing. The SQL integration
suite compares state and full forecast after every operation, and dashboard
counts/group ordering. The Node drift test regenerates and compares fixtures.
Real HTTP and parallel PHP/MySQL scenarios exercise shared security, revision
fences, same-key replay, group faults, partial resume and projection invariants.
