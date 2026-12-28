# SQL care operations, history, dashboard and statistics

This implementation is isolated and does not switch React or production routing.
It completes operations/bulk/dashboard and history/statistics substages, not the entire care migration
or readiness for photo migration.
Schema version 6 adds generated validation/condition columns and covering owner/plant
read indexes. Migrations 001–004 are unchanged. Applying 005–006 to a large existing
archive requires a separately measured maintenance plan for DDL time and disk space.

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

`GET /api/v1/care/history`: optional plantId/type/state/period/from/to, limit 1–100
(default 50), cursor. From inclusive, to exclusive. Default is all history.
Owner comes exclusively from the session. Deleted and invalid legacy dates are excluded;
sold/trash plant history remains readable by its owner. Response contains
items and nullable cursor. No source envelopes are exposed.

Order is event_day DESC, date/instant time key DESC, plant_id DESC, id DESC.
Date-only entries precede instants in ascending chronological order on a day;
timestamps on that day sort by UTC occurred_at. Cursor v2 contains that tuple
and a normalized owner/filter hash, authenticated with a domain-separated HMAC.
Old unsigned cursors are rejected. Cursor is untrusted and confers no authority. Keep filters fixed
between requests. On unchanged data pagination has no omissions or duplicates.
Concurrent inserts ahead of the cursor appear only on refresh; inserts behind
it can appear on later pages, deleted rows disappear. No frozen snapshot is
promised. Changing owner, filters or effective period invalidates the cursor (422).
Page size may change. Prefer fixed explicit from/to across a midnight rollover.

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
| careStatistics / financial period summaries | GET /care/statistics, /plants/{id}/statistics and period-aware /plants/sales-summary |
| projection audit/rebuild CLI | pending |
| care write parity fixture generator | generate-care-fixtures.cjs, drift test in test:server |

CLI repair and full performance/retention measurements remain separate substages.
Receipts have no TTL; growth still needs measurement.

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

## History and statistics filters

GET `/api/v1/care/statistics` (collection or optional plantId) and
`/api/v1/plants/{id}/statistics` accept period/from/to/state/type. The alias
does not accept an additional plantId. GET history accepts the same filters and
limit/cursor. Query values must be strings; unsupported keys, including owner,
sort/grouping expressions, are rejected. Type is all (default) or one of the four
CARE_TYPES. States are all, active (including hidden), visible, hidden (active
hidden only), sold, wishlist, trash. All state predicates use current plant state,
not an invented historical state as of the event.

History defaults to all current states and unbounded dates. Plant statistics
default to all states and 90 days, preserving the existing plant dialog. Collection
statistics default to visible active plants and 30 days, preserving CareStatistics.
Explicit state overrides remain owner-scoped. Hidden/sold/trash/wishlist archive
is retained and available for owned plants; missing and foreign plant IDs both
return 404. No admin bypass exists.

period=7|30|90|365|all uses saved IANA timezone and ends tomorrow at local calendar
day (exclusive), as periodBounds. Explicit from/to are inclusive/exclusive date-only
bounds; one omitted bound uses 1000-01-01 or 9999-12-31. Do not mix period with
explicit dates. Invalid/reversed/empty periods return 422. All-time is supported
for both collection and plant; no 365-day cutoff or client confirmation requirement
is imposed by this server contract. Default history without period includes future
legacy records; period=all, like the UI period selector, ends at tomorrow.

Statistics returns counts for all four CARE_TYPES, conditions (ready/slightlyMoist/wet),
uniquePlants, days (sparse day→type counters when daily), intervals ({at,days}),
average/median/min/max, months ({month,average}), intervalChart ({label,value}),
intervalsComplete, intervalChartGrouping, activity, activityGrouping, activityFrom,
from/to/state/timezone/calendar. Intervals are in calendar days; metrics are
nonmonetary numbers. Empty counts are zero, empty collections are empty arrays/maps,
and insufficient interval metrics are null, never fabricated zero intervals.
historyIncomplete counts eligible parents whose care_history_version is not 1;
historyCoverageComplete is false when this existing UI warning applies. Aggregates
cover all available archive rows, not unknowable events lost before initialization.

SQL LAG partitions by plant and excludes tombstones and invalid canonical source
dates before ordering. The prior valid watering before from participates in the
first in-period interval. Same-day waterings remain counted events but contribute
no zero-length interval; the last same-day event still becomes the predecessor.
Counts and activity are period-filtered. Means use total interval days / count;
median is selected exactly from the frequency distribution of individual interval values using cumulative window sums. Monthly averages never stand in for the overall mean or median.
Forecast algorithms remain separate and continue using bounded operative logs.
For a plant response, forecast contains ReadOnlyForecast's full derived DTO from
that parent's bounded state in the same snapshot. Its baseIntervalDays/intervalDays
and informativeCycles support the existing smart/adapted interval cards. Collection
forecast is null. Archive statistics never substitute for the forecast algorithm.

The saved event_day is authoritative for history membership, grouping and interval
calendar differences. It is not rewritten or recomputed after a timezone change.
Source at strings and stored UTC instants are returned unchanged. This intentionally
preserves the agreed SQL calendar contract: the original eventDay(at) previously
reinterpreted timestamps in the current viewer zone. TS parity is checked in each
event's creation zone; timezone-change tests verify the SQL persisted-day contract
separately. Date-only values never shift. MySQL timezone tables are not required.

Statistics queries share one REPEATABLE READ, READ ONLY consistent snapshot.
Concurrent care writes do not acquire any statistics write locks. The next request
sees newly committed data; separate requests/pages do not share a frozen snapshot.
History pages also use a read-only snapshot for their parent/filter check and read.

## Response and execution budgets

FICUS_STATISTICS_BUDGET_MS defaults to 5000 (1–60000); it limits total read processing
and the remaining time is passed to each SELECT via MySQL MAX_EXECUTION_TIME.
MySQL interruption and overall deadline expiry return 503 statistics_budget_exceeded.
FICUS_STATISTICS_POINTS defaults to 2000 (1–5000). A dense interval series uses
monthly averages in intervalChart with intervalsComplete=false and intervals=[];
all aggregate metrics still cover every individual interval. Otherwise the event
series is complete. months is always the exact monthly interval average.

Activity uses daily/monthly/yearly buckets according to the chart window and point
budget. For all-time, activityFrom starts at the first event rather than year 1000.
Missing buckets mean zero events and can be filled from activityFrom/to by the
adapter. Missing interval months mean no interval data, not zero. Each series is
bounded; a series still exceeding its budget returns 503 statistics_response_budget,
never truncated totals. Both errors advise a smaller period. There are no permanent
aggregates, queues or caches. History page limit is 1–100 and payload is restricted
to bounded condition/wateringAt/until fields, with nullable wateringAt preserved.

## Statistics mapping and validation

| Existing source | SQL/API rule | Validation |
|---|---|---|
| CareStatistics activeIds | visible active default; plant dialog all states | TS state matrix |
| careStatistics counts/conditions/uniquePlants | SQL SUM/COUNT/DISTINCT over complete selected set | TS fixtures, HTTP |
| careStatistics intervals | LAG per plant, prior boundary event, positive calendar differences | TS same-day/boundary/DST cases |
| average/min/max/median | full SQL population, exact sum/count finishing | TS fixtures and chart compression checks |
| interval and monthly charts | complete bounded events or explicit monthly series | TS month means and full-metric equality |
| Activity heatmap | sparse complete calendar bucket counts, zero fill by adapter | TS days and long-range grouping |
| loadHistoryPage/History | authenticated keyset, state/type/calendar filters | TS ordered pages, signed cursor HTTP |
| salesSummary/readPrice | shared FinancialStatistics, decimal strings, period predicates | TS finance fixtures and exact cents |

generate-statistics-fixtures.cjs loads unchanged careHistory/soilChecks/plantSales
references through the existing fixture loader. Drift tests cover 3 zones, 99
statistics cases, 84 history cases, finance, leap dates, DST, midnight/month/year
boundaries, missing/zero/legacy prices, invalid source dates and tombstones.
Concurrent second-connection insertion verifies counts and charts use one snapshot.
Basic 14,600-event SQL measurements and actual EXPLAIN ANALYZE queries are included
in the isolated integration suite. Full 100/500/1000 × 1/3/5-year matrix and
projection audit/rebuild CLI remain stage 5Г.


## Projection maintenance (stage 5G)

CLI only: php/bin/care-projections.php --mode=check --owner=SYNTHETIC_OWNER
(or --plant=SYNTHETIC_PLANT, optional owner; or --all). Explicit scope is required.
Rebuild defaults to dry-run: --mode=rebuild. Applying additionally requires --apply
and server environment FICUS_CARE_REBUILD_ENABLED=1. Never enable against real data
without the owner's separately authorized maintenance procedure.

Reports contain counters/categories only. Exit 0: selected scope consistent or repaired;
1: operational error; 2: unresolved discrepancies. --limit=N bounds parent processing,
reports limitReached, and is not proof of a complete audit. Rerunning the same scope
skips consistent parents. Each repair locks owner then parent, changes only projection
and revisions, and commits independently. Archive, settings and override are preserved.
Ambiguous/incomplete archives and overrides require analysis and are never repaired.
Check uses nonlocking read snapshots per parent; it is not one frozen database snapshot.
Global ownership checking scans bounded metadata pages. Archive completeness cannot
be proven solely from initialized markers where both archive and projection lost data.

Statistics batches at most 100 parents per window working set above 100 eligible parents.
Disjoint batches merge counts, interval frequency distributions and monthly sum/count
in one read snapshot under the same deadline. Median remains exact; monthly medians
are never averaged. Small event charts fetch bounded source labels separately after
cardinality is known; large charts keep monthly averages. SELECT count grows per
100-parent batch, not per card. No cache or persistent aggregates were added.
Stage 5G local validation is complete. Mixed-owner writes, same-parent revision races,
snapshot reads during tombstoning, forced CLI interruption inside a transaction,
restart/idempotency and the integrated care lifecycle were checked on synthetic data.
The global audit found no inconsistent parents or ownership discrepancies.
An artificial daily-event stress returned the bounded actionable statistics error;
ordinary care remained available afterwards. Durable receipts remain without TTL.
Local validation permits development of the next stage, not production migration.
Hosting validation must separately cover shared CPU/IO, temporary-table spill, lock
waits, HTTP/TLS latency, migration space/time and backup/restore. Monitor archive and
receipt allocated bytes and forecast quota exhaustion before planning retention changes.
