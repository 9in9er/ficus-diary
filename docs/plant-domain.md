# Plant, wishlist, notes, archive states and preferences API

This extends b793ed2 in the isolated SQL worktree. Current React/Firebase and the deployed photo API remain unchanged. No real data is imported and no files are removed. Load this implementation only through php/next-bootstrap.php and the loopback development router. Auth and mail contracts remain in server-auth.md.

## Source behavior preserved

Compared usePlants.jsx, usePlantActions/usePlantFilters, PlantCard/PlantsPage/PlantsToolbar/WishlistDetails, wishlist.js, plantSales.js, smartWatering/soilChecks, PHP Rules, and their existing tests. The states are independent columns: trash precedes wishlist/sold/active. Restore clears deletedAt only. Acquire-wish keeps the same ID, photo, description, links, notes and raw price; it resets wishlist/pin/hidden/replanted/deletedAt, sets acquiredAt and refreshes createdAt exactly as usePlants. Sale and cancel-sale clear pin/hidden, keep acquisition fields and history. Trash clears pin/hidden but keeps sale/wishlist metadata. No bulk trash operation exists in current UI, so none was invented.

Wishlist prices remain arbitrary strings (including formatted text), separately retaining an exact nullable DECIMAL projection for parseable amounts. Acquire deliberately does not convert the raw price into a different display value. Editing an active acquisition price explicitly replaces it with a decimal string/null. Zero differs from missing price. Dates are SQL DATE and are never shifted through UTC. Omitted acquisition date during acquire uses the saved account timezone; adapters preserving the browser-local calendar should supply acquiredAt explicitly. Empty optional acquisition date becomes null. Other omitted PATCH fields remain unchanged.

The earlier source mapping already had description/links but no working mutation/receipt implementation; these are now implemented rather than assumed. Source_data remains immutable and excluded from DTOs. New names fit the existing VARCHAR255/Unicode foundation contract, while description10000 UTF16 units, link30×2000 units and wishlist price200 units keep the established bounds. No historical value is truncated to meet new write limits. An eventual importer must fill typed columns and classify over-limit/invalid legacy values, keeping the original source envelope. New-note limits are not a reason to discard historical notes.

## Routes and envelopes

Prefix /api/v1. Success uses {data,meta:{requestId}}, errors use the existing safe envelope. Every route requires an active SQL session; every write requires exact Origin, X-CSRF-Token, JSON object body and Idempotency-Key16..128 ASCII characters. Every existing-record plant mutation needs If-Match (plain or paired-quoted integer). Note edits/deletes use the **note** revision; independent note adds do not require a stale plant revision. Settings uses settings revision (0 only for an absent settings row).

| Method / path | Input / result |
|---|---|
| POST /plants |name,description?,links?,price?,acquiredAt?,isWishlisted?,wateringSettings? →201 {id,revision}; no photo creation|
| GET /plants |query below → {items,total,limit,offset,quota}|
| GET /plants/{id} |compact plant DTO with latest3 notes and notesCount|
| PATCH /plants/{id} |allowlisted editable fields → {id,revision}|
| POST /plants/{id}/acquire |acquiredAt? → {id,revision}; existing non-trash wishlist only|
| POST /plants/{id}/sale |soldAt,salePrice,fields? → {id,revision}; fields may atomically edit name/description/links/acquiredAt/price alongside sale (also for the existing sold editor)|
| DELETE /plants/{id}/sale |{} → {id,revision}; no purchase data loss|
| POST /plants/{id}/trash |{} → {id,revision}; repeated commands do not reset the original trash timestamp|
| POST /plants/{id}/restore |{} → {id,revision}; prior wishlist/sale state retained|
| DELETE /plants/{id} |{} → {id,deleted}; trash required, default-disabled feature gate|
| GET /plants/{id}/notes |limit/offset → {items,total}; original ordinal order|
| POST /plants/{id}/notes |text →201 {id,plantId,revision,plantRevision}|
| PATCH /plants/{id}/notes/{noteId} |text → {id,plantId,revision,plantRevision}|
| DELETE /plants/{id}/notes/{noteId} |{} → {id,plantId,deleted,plantRevision}|
| GET /plants/sales-summary |{count,revenue,purchase,difference,incomplete}; full non-trash/non-wishlist sold collection|
| GET /plants/quota |{used,active,limit}; all resource-consuming states counted|
| GET /settings |{timezone,preferences,revision}|
| PATCH /settings |timezone?,preferences? → {revision}; merge approved preference keys only|

Mutation responses intentionally contain IDs/revisions rather than copies of note bodies, financial documents or file URLs. This keeps idempotency receipts minimal and safe. Retrieve a DTO after a mutation where needed; collection display still needs no request per card. The read-only foundation GET /plants array contract is superseded by the paged object in the configured new API; no React consumer is connected yet. OpenAPI companion: plant-domain.openapi.yaml.

Editable plant fields: name,description,links,acquiredAt,price,pinned,hidden,replanted,wateringSettings. Owner/ID/revision, photo keys/URLs, care logs/archive, care revision, soldAt/salePrice/isWishlisted/deletedAt are never generic PATCH assignments. Specialized transitions perform state changes. Care-settings edits are allowed for active plants, validate smart/fixed/off and fixedIntervalDays1..365, and clear the current override only when settings change; they do not write care events/logs or advance the archive revision. Domain code reuses existing pure validation where applicable.

New active money inputs are decimal strings, null or empty optional value; sale price is required and zero is valid, bounded at1000000000000.00. SQL SUM performs all financial arithmetic with DECIMAL, returning strings. Difference/purchase/incomplete match salesSummary: unknown acquisition prices are excluded from profit rather than treated as known zero. Wishlist free text remains free text. Description/note HTML-looking content remains plain data, returned with JSON content type/nosniff; future React must keep text rendering, not dangerouslySetInnerHTML. Links accept the existing HTTP/HTTPS normalization, no credentials/executable schemes, no server downloading.

## Collection contract and SQL cost

Query allowlist: limit1..100 (default50), offset0..100000, search, state=active/wishlist/sold/trash/all, section=all/collection/wishlist, hidden=visible/only/all, needsReplant=true/false, due=true/false, sort and optional timezone/asOf for deterministic deadline reads. Active/wishlist default to visible; sold/trash/all include hidden by default. Search and filters run on the **whole owner collection before pagination**. The all-state resource count and active count remain separate from the filtered total.

Existing sorts: date (new additions), name, watering, check; sold recent/oldest/priceAsc/priceDesc/name. Foundation aliases newest/price remain supported. Pins precede the selected sort in active/wishlist, not sold/trash. Trash uses deletedAt descending. IDs provide stable ties; Russian UCA collation preserves Cyrillic/Latin ordering, with base sensitivity for regular cards and case/accent sensitivity for sold name sort. Requires utf8mb4_ru_0900_ai_ci/as_cs on the validated MySQL target. Search is lowercase accent-sensitive to match includes, with literal %/_ escaping. Offset pagination is deterministic for unchanged data; refresh after concurrent collection mutations rather than assuming a multi-request frozen snapshot.

Normal page: filtered count + selected rows + one bounded note-window query + quota count + owner policy read. Including auth/rate limiter this is8 SELECT statements, regardless of100/500/1000 collection size. The note query fetches only latest3/notesCount for selected IDs; no source_data or care_events archive is read. Compact DTO contains name/description/links/acquisition/sale values, independent flags, photo references, latest notes/count, bounded watering/fertilizing/soil logs, watering settings/override/version/revision and record revision.

For check sorting/due filtering, ReadOnlyForecast reads all **operative projections** matching the owner SQL filters, evaluates the existing calendar algorithm, then selects the requested page and hydrates only its notes. No archive/full notes are fetched for off-page cards. It has96 synthetic parity fixtures generated from unchanged smartWatering.ts/soilChecks.ts in UTC/Moscow/Los_Angeles, including DST and overrides. This is only a read-only deadline helper; full care mutations and statistics remain the next stage. Its bounded O(collection) work must be measured for unusually large individual quota overrides; do not silently cap the user's collection or history.

## Transactions, idempotency and deletion

Migration004_plant_domain.sql adds domain_operations and file_cleanup_intents;001..003 are unchanged. DomainMutations first derives owner outside the transaction, then locks that user's row before the first transaction consistent read and rechecks session/status/auth_version. This ordering avoids a stale REPEATABLE READ count after waiting for another creator. It serializes same-owner mutations, not the entire table or different users. Parent row locks and revision fences protect state; note additions allocate ordinals/count/budget under the same owner/parent locks. Deadlock/lock-timeout retries are bounded at2 retries and reuse the same request key; there are no filesystem side effects to repeat.

Receipts bind owner + route hash + request key + canonical body/revision hash. A replay returns the same committed IDs/status before rechecking now-stale resource revisions; a changed body under the same key returns409. Receipts commit with the operation, so ambiguous create, note, sale, trash and delete retries cannot duplicate effects. They are currently durable and contain only minimal identifiers/revisions, no copied user text or passwords. Do not add a TTL that permits re-creation after a replay/permanent delete without a reviewed durable operation-ID replacement. Future account deletion cascades owner receipts.

Permanent delete is implemented but disabled by default (FICUS_PERMANENT_DELETE_ENABLED must explicitly equal1). Enabled operations require trash and owner/revision checks, store a held cleanup intent with owner ID, plant ID, both file keys, external reference and original source envelope in the same SQL transaction, then delete the SQL parent/notes/archive. Intents deliberately have no parent/user FK, so ownership can survive parent removal. There is **no file worker, unlink, remote storage request or physical cleanup**. Held intents are private deferred references, not permission to delete files; next photo stage must validate lifecycle/grace/current references and eventually purge the snapshot under the retention policy. The existing photo API is untouched. Account deletion remains deferred.

## Notes, preferences and quotas

Notes retain ID/createdAt/ordinal on edit; edits use an independent revision and append does not overwrite an array. Dates for new notes use DB UTC. Latest3 cards are ordered by createdAt descending then ordinal/ID; full list preserves original ordinal with a deterministic ID tie-breaker. New writes default to100 notes,4096 bytes each and65536 total bytes per plant, configurable with FICUS_NOTES_COUNT/FICUS_NOTE_BYTES/FICUS_NOTES_BYTES. Over-limit historical notes remain readable intact; new growth is blocked, shrinking/deletion can release budget. Mutations of sold/trash notes remain unavailable as in the current card UI. No automatic trimming or migration occurs.

Settings inventory: plantsSortMode,wishlistSortMode, plantsGridColumns,wishlistGridColumns,plantsMobileCompact. Their values can be explicitly synchronized between devices; mobile compact and desktop grids remain separate keys. Existing device values are not automatically uploaded: old local grid6/7 is normalized by the current UI to8 before any future opt-in sync. Device viewport/capability preferences may stay local. Search, due/hidden/replant filters, archive tab, draft text and sales sort are transient component state. Auth tokens never become preferences. PATCH validates known enums/booleans/grid values, IANA timezone and revision, merges keys, and rejects arbitrary localStorage contents.

Effective plant quota is users.plant_limit_override when present, otherwise current FICUS_PLANT_LIMIT (1000 default). user_quotas.plant_limit is the provisioning snapshot from the auth stage, not a second override source; the current effective limit is always returned explicitly. All states count, including trash, wishlist and sold. Moving to trash cannot bypass quota; editing/restoring/deleting existing plants does not consult the creation limit. Never delete over-limit user data. Trusted CLI supports `php php/bin/auth.php plant-quota --uid=REVIEWED_UID --limit=2000` and `--limit=default`; no HTTP role grants access to other owners.

Domain rate limits default120 reads/min and60 writes/min per user, configured with FICUS_DOMAIN_READ_PER_MINUTE/FICUS_DOMAIN_WRITE_PER_MINUTE. Temporal rate errors return actual Retry-After. Resource quota errors429 have a quota-specific code and no invented time-to-resolution. Other errors:404 foreign/missing resource,409 revision/key/state/gate conflict,422 validation,401 invalid/blocked session,403 CSRF/Origin. Logger stays whitelist-only; keys, note text, bodies, cookies and upstream SQL details are not logged.

## Validation and release boundary

Run php php/tests/sql-integration.php on the same isolated loopback MySQL setup. It includes all previous auth/foundation checks, API/HTTP plant tests, real child-process quota/create/note/sale races, real SQL retry faults, migration replay/dirty state, note legacy preservation and100/500/1000-row collection measurements. The latter prints only synthetic sizes/query counts/timings; these are not REG.RU capacity claims. Existing frontend/Node/PHP/Rules/build/audit/Gitleaks checks remain required.

Remaining stages: care projection audit/rebuild CLI and full load/retention validation (5Г), file upload/replace/lifecycle and account deletion, then isolated React integration and migration rehearsals. Actual REG.RU DB/collations/extensions/limits and backup/restore remain release gates. No current work authorizes production changes, real migration/freeze/copy, sending real mail, push, merge or deployment.

## Period-aware financial summary

GET `/api/v1/plants/sales-summary` reuses FinancialStatistics and the existing SQL
DECIMAL(15,2) price projections. PlantDomainService.sales returns the original
five-field projection from that same reader; there is one financial implementation.
No money is converted to floating point. Legacy display price_raw is preserved
and never reparsed differently by summary queries; the existing validated numeric
projection is used. Wishlist prices are excluded, even when a numeric projection
exists. Zero is known, null is unknown.

Parameters: period=7|30|90|365|all, or from/to inclusive/exclusive calendar dates.
Do not combine period with explicit dates. No parameters retains the existing
unbounded all-sales behavior. period=all ends tomorrow in the saved IANA zone,
matching periodBounds. Explicit ranges filter sales by sold_at and acquisitions
by acquired_at, independently. Date-only acquisition/sale dates never shift with
timezone. Hidden plants are included; wishlist and trash are excluded. Cancelled
sales are excluded from sales while their acquisitions remain.

Original fields remain: count, revenue, purchase, difference, incomplete (number
of sold plants lacking purchase price, equivalent to TS incomplete boolean >0).
revenue includes known sale prices, purchase sums known purchase prices of those
sold plants, difference sums sale minus purchase only for known purchase prices.
For legacy missing sale prices the TS salesSummary convention contributes zero
to that arithmetic; missingSalePrice and incompleteData explicitly flag the gap.
This corrects the former SQL NULL subtraction mismatch for such legacy records.
Difference is not net profit and does not include other expenses.

Additional fields: acquiredCount, acquisitionCost, missingAcquisitionPrice,
missingAcquisitionDate, missingSalePrice, incompleteData, from/to. Acquisition
totals use all eligible acquired plants, including those subsequently sold.
Undated acquisitions are included for no-query/all-time; explicit periods cannot
assign them to a date. missingAcquisitionDate always reports that unallocated
eligible population so period results can disclose incomplete date coverage.
An empty acquisition set costs '0.00'; a nonempty set with no known prices has
null acquisitionCost. A partly known sum includes only known values and is flagged
incomplete. Monetary sums remain decimal strings, including negative difference.

All queries in one response share a nonlocking read-only consistent snapshot and
the statistics execution budget documented in care-domain.md. No finance caches,
aggregate tables, extra financial KPIs or frontend integration are introduced.
