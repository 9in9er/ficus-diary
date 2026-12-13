# SQL care foundation (incomplete stage)

This implementation is isolated and does not switch React or production routing.
It is a subset of the requested care migration, not readiness for photo migration.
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
| smartWatering/soil forecast | existing unchanged ReadOnlyForecast, 96 fixtures |
| history first/next page | bounded keyset read |
| buildCareModel / visibleCareGroups | pending |
| executeBulkCare / planBulkCare | pending |
| careStatistics / financial period summaries | pending |
| projection audit/rebuild CLI | pending |
| care write parity fixture generator | pending |

No statistics, bulk group transactions, CLI repair, performance capacity claim,
or complete-stage approval is implied. Receipts have no TTL; growth still needs
measurement. Full HTTP care tests, concurrency tests and performance scenarios
remain required before treating the requested stage as complete.
