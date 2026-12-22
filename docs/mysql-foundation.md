# MySQL foundation (isolated development)

**План перехода:** этап 9Б.2 принят владельцем, checkpoint `0f0863f`. Подготовка этапа 9В и условия допуска к окончательному переносу описаны в [runbook Firebase → MySQL](firebase-mysql-final-runbook.md). Production продолжает работать в прежнем режиме. Этап 10 выполняется только по отдельному согласованию владельца.

This document records the c6a4c9a foundation baseline. The subsequent implemented auth extension, schema version3, current routes, environment and CLI contracts are described in [server-auth.md](server-auth.md); it supersedes the deferred-auth paragraphs below. The field mapping and collection contract remain applicable.

This foundation is dormant. The React app, Firebase initialization, deployed PHP photo API, Firestore Rules, deployment workflow and private production configuration are unchanged. Only the dedicated loopback router loads `php/next-bootstrap.php`. Nothing applies migrations during HTTP requests. Do not copy the development router into a public document root.

## Running the isolated tests

SQL application and CLI commands share `Ficus\Next\Config::environment()` and `Connection::open()`. For TCP, set `FICUS_DB_HOST` and optionally `FICUS_DB_PORT` (default 3306). For a local Unix socket, set `FICUS_DB_SOCKET` to the absolute socket path and leave both host and port unset. A missing socket or mixed configuration fails closed. Keep database credentials and the actual socket path in private configuration. Future database dump/restore commands must use the same selected transport: `--protocol=SOCKET --socket` for socket deployments, or `--protocol=TCP --host --port` for TCP deployments. Use interactive or private client credential handling.

Requirements: PHP 8.4 with pdo_mysql/mbstring and the existing Composer dependencies, MySQL 8.0.16+ (validated here against 8.0.46). The hosting database version remains an independent release gate; MariaDB is deliberately rejected by the migration runner until separately validated.

```sh
composer install --working-dir=php
docker compose -f compose.mysql-test.yml up -d --wait
FICUS_SQL_TESTS=isolated FICUS_TEST_HOST=127.0.0.1 FICUS_TEST_PORT=33316 \
  FICUS_TEST_USER=root FICUS_TEST_PASSWORD=disposable-local-only \
  php php/tests/sql-integration.php
docker compose -f compose.mysql-test.yml down
```

The displayed password belongs only to the disposable loopback container. Do not reuse it on hosting. Tests refuse non-loopback hosts, require explicit opt-in, generate `ficus_test_<random>` themselves, and remove only that database in finally. They do not read application database configuration. CI uses a separate MySQL service and synthetic records; it has no deployment job, Firebase connection or production secrets. Existing CI and Firebase tests remain intact.

For a developer-created empty database, set server-side environment variables `FICUS_DB_HOST`, `FICUS_DB_PORT`, `FICUS_DB_NAME`, `FICUS_DB_USER`, `FICUS_DB_PASSWORD`, `FICUS_API_ORIGIN`. Never use REACT_APP variables for these. Config accepts separate fields rather than arbitrary DSN fragments. Then explicitly run:

```sh
php php/bin/migrate-sql.php --apply
php php/bin/migrate-sql.php --check
php -S 127.0.0.1:8081 php/dev/next-router.php
```

Use separate migration/application DB credentials in staging. The app user should have DML permissions only; the migration command needs DDL and advisory locks. No HTTP session-issuance endpoint exists yet: integration tests issue synthetic sessions through the internal repository. The development router is for HTTP adapter work, not a way to log in real users.

## Structure and migration semantics

`php/src/Next` is a separate PSR-4 namespace using the existing autoloader. Config/Connection implement native PDO prepares, utf8mb4, UTC, strict SQL mode, no persistent connections and an explicit transaction helper. Repositories own SQL; PlantService owns request policy; Api is the HTTP controller/router with auth middleware, error envelopes and whitelist logging. No ORM or simulated Firestore API is introduced.

`001_foundation.sql` defines users/settings/plants/notes/care_events. `002_session_primitives.sql` defines sessions/rate_buckets. The migration runner creates schema_migrations, stores file SHA-256, locks the database-specific advisory lock, validates the entire recorded history before any new DDL, and verifies the supported range 1..2 on bootstrap. Same completed files are safe to rerun. Missing/unknown/drifted/incomplete versions fail closed. DDL is not wrapped in a pretend transaction: state=applying is committed before the first statement. If interrupted after partial DDL, a subsequent apply refuses to guess which statements completed. Inspect privately and restore the isolated DB or ship a reviewed repair; never blindly mark it applied. SQL files use plain semicolon-separated DDL, without stored routines or semicolons inside string literals.

The migration CLI reports a fixed diagnostic object with migration number, stage, one-based SQL operation (when known), SQLSTATE, numeric MySQL error code and a coarse classification. Upstream messages and SQL are omitted. An incomplete history blocks application and compatibility checks. Use trusted read-only SQL access to inspect metadata before restoring an isolated schema.

Deferred tables include invitations, single-use verification/reset/activation grants, quotas/reservations, photo tickets/jobs, idempotency receipts, mail outbox and migration import runs. They remain part of the target design; creating them now would imply operations not yet implemented. users includes `revision`, `auth_version`, pending/active/blocked/deleting states, member/admin role, email_verified_at and nullable plant_limit_override. This supports later sensitive operations without treating generic role updates as current APIs. No roles, invitation or activation mutation is exposed yet.

## Field mapping against the current application

Checked against origin/main 9c4b534: usePlants.jsx, usePlantDraft.js, wishlist.js, plantSales.js, smartWatering.ts, soilChecks.ts, careHistory.js, plantPhotos.js, plantPhotoCache.js, AuthContext/AccountPage, usePlantFilters.js, PlantsPage/PlantCard/WishlistDetails, PHP Rules/PhotoService, and Firestore Rules. This is a source-model mapping, not an export or a claim that arbitrary historical documents pass current validation.

| Source | SQL representation / preservation policy |
|---|---|
| plant document ID, userId | plants.id/user_id; unchanged ASCII IDs up to128, binary comparison; unknown/out-of-range IDs quarantine in a future importer, never remap silently |
| name | name Unicode varchar255; original retained in source_data; overlength historical values require explicit decision |
| description | description TEXT, retained for active/acquired wishes too; not only wishlist JSON |
| links | links JSON array preserving order and original strings; current app accepts HTTP and HTTPS and normalizes display; migration must not silently enforce a new HTTPS-only policy |
| price | Numeric amount → DECIMAL(15,2), accepts current maximum 1000000000000.00; API uses string. Wishlist/formatted legacy text → price_raw JSON preserving number/string/null type; numeric parse is optional derived value and must never replace original text |
| acquiredAt, soldAt | DATE nullable, source_data distinguishes missing/null/empty; no timezone conversion of calendar dates |
| salePrice | DECIMAL(15,2) nullable; null differs from zero; no float roundtrip for incoming amounts |
| createdAt, deletedAt | UTC DATETIME(6) where valid instant; exact original string/type also in source_data; JS milliseconds preserved, six-digit SQL precision supported; malformed/offset/high-precision historical values must be explicitly classified by future importer |
| isWishlisted, pinned, hidden, replanted | Independent booleans. replanted is the existing needs-replant flag; it is not evidence of a past repot event |
| soldAt + deletedAt + isWishlisted | Preserve all together: display precedence trash→wishlist→sold→active; restore does not erase original sale/wishlist state |
| wateringSettings | watering_settings JSON: mode smart/fixed/off and optional fixedIntervalDays (1..365); preserve absent vs explicit via source_data |
| wateringCheckOverride | watering_check_override JSON: until, wateringAt, reason soilCheck/postponed, createdAt; no automatic timezone rewriting |
| wateringLog, fertilizingLog, soilCheckLog | care_state JSON projection with original strings/objects; eventual mutations must atomically update projection+archive, keeping current windows (8,8,32); complete history lives in care_events |
| careHistoryVersion, careHistoryRevision | Separate nullable version and bigint revision; record revision is distinct. No automatic version=1 for uninitialized history |
| notes[].id,text,createdAt + array position | notes row id/body/created_at/ordinal/source_data; order retained independently of timestamps; exact source kept. Card selection uses newest created_at, then ordinal/id deterministic tie-breaker, not just append order |
| photoKey, photoThumbKey | Existing key strings retained unchanged; no requirement that legacy thumb exists just to import a record |
| photo | external_photo_url for external URL; legacy base64/unrecognized value stays in source_data and is a migration blocker requiring review, not silently discarded |
| _photoDeleting and other server-only photo metadata | Retained in source_data; reconcile lifecycle/locks before future final import; no client-writable counterpart today |
| Unknown/historical plant or note fields | source_data JSON retains them including explicit null; no dropping by a field allowlist. It is not returned in compact DTO. Future importer emits a private unknown-field inventory and blocks unreviewed loss |
| careEvents document ID + plantId/userId | Composite key plant_id,id and owner-parent FK; IDs preserved, no new events invented |
| type | Exactly watering/fertilizing/soilCheck/checkPostponed; no invented repotting type |
| at | source_at raw string plus date/instant discriminator; date-only has NULL occurred_at, timestamp has UTC microseconds. event_day stores source calendar day as an index hint, not a universal timezone grouping |
| condition, wateringAt, until | payload JSON with unchanged original date strings and nulls; source_data retains full original event |
| deleted | Boolean tombstone, without fabricating a deletion timestamp; ordinary history excludes deleted, archive retrieval can include them |
| Unknown historical event fields | source_data; unrecognized type or invalid at must be quarantined by future importer, never dropped/normalized silently |
| Firebase Auth uid/email/emailVerified/disabled | users.id/email/email_normalized/email_verified_at/status after explicit owner decisions; **all existing accounts initially pending**, including accounts with verified email |
| Auth displayName/photoURL/providerData/creationTime/lastSignInTime/custom claims if present | Only explicitly reviewed, non-sensitive profile metadata may enter users.source_data. Claims do not automatically become roles. No whole Auth response dump |
| Password hash/salt/tokens/hash configuration/Auth secrets | Not imported or stored in source_data. A future exporter must use a strict Auth allowlist |
| _photoUploads / _careHistoryRollout | Not user settings; deferred lifecycle/import concerns. Expired tickets are not grants for the new system and do not authorize deleting files |

No importer is implemented at this stage. Repository create methods are deliberately small typed primitives for synthetic data, not a lossy Firestore converter. Their optional source_data is a preservation envelope, not a substitute for filling typed columns. The future importer must populate every mapping column, preserve raw source representations, classify invalid/overprecision data and verify roundtrip digests before touching real data. Source JSON must originate from a typed export that preserves precision; converting arbitrary JSON numbers through PHP float is not an acceptable migration strategy. Decimal validation here uses integer cents on 64-bit PHP, never floating point.

The existing UI preferences are browser-local, not Firestore documents: plantsSortMode, wishlistSortMode, plantsGridColumns, wishlistGridColumns, plantsMobileCompact. Store their validated values under user_settings.preferences only when the user explicitly synchronizes them; do not pretend a server backup currently contains them. Search strings, hidden/replant/due filters, salesSort and archive tabs are component state and stay transient. timezone is new explicit preference; preserve the viewer's calendar semantics, including mixed date-only/instant history and DST. Date-only entries do not shift on timezone changes. Long-range statistics must cover all history, computed server-side in periods if needed; no 366-day data-retention cap is introduced.

## Compact collection contract

Current read-only GET `/api/v1/plants` supports owner-scoped state, global name search and name/newest/price sort, limit<=100 and offset. Filtering/sorting happens before SQL pagination, never on a truncated client page. Offset is adequate for the initial 1000-plant model; keyset paging is deferred until the full endpoint contract. Two SQL queries regardless of page size fetch the card fields and latest3 notes for all selected IDs with window functions. notesCount enables the later “all notes” UI. source_data and full archive are excluded. The query-count integration test measures MySQL Com_select, rather than mocking PDO.

DTO includes id/name/description/links, price/raw wishlist price, acquisition/sale dates and price, created/deleted timestamps, wishlist/hidden/pinned/replanted flags, latest notes+notesCount, wateringLog/fertilizingLog/soilCheckLog, settings/override/version/revision, photoKey/photoThumbKey/external photo, record revision. UTC DTO timestamps include Z. Photo keys remain owner-scoped internal references; future photo-link generation still verifies ownership.

Before frontend connection, extend the collection contract with global hidden/replant/check-due filters and watering/check sort using the existing pure algorithms. For the care page, use one owner-scoped compact collection index (all active projection rows up to configured per-user quota, not archive/notes). This allows global care computation on the same fixtures, without one HTTP request per card or filtering only the current page. Full notes/history use separate paged resources. This stage does not claim that existing JSX can be pointed at the new endpoint unchanged: its “all notes” disclosure must request the remainder using notesCount. No frontend changes were made.

## Authentication boundaries and configurable limits

SessionRepository issues fresh random_bytes(32) tokens, stores only SHA-256 digests, binds auth_version and rejects pending/blocked/deleting users. Existing session IDs are never accepted as a requested ID for issuance. Both idle7d and absolute30d are enforced by DB time. Idle refresh is throttled to5min and capped at absolute expiry. Tokens/CSRF are delivered only to the internal caller this stage. cookieOptions supplies __Host-compatible Secure/HttpOnly/SameSite=Lax/Path=/, no Domain. AuthMiddleware derives owner only from the session, checks synchronizer CSRF digest and canonical Origin on unsafe methods. LocalStorage authentication tokens are not introduced. Passwords uses password_hash/verify/needs_rehash (Argon2id when available, bcrypt otherwise with explicit 72-byte rejection, no truncation). No custom encryption or password scheme is used.

These are components for the next stage, not a complete login system. Before exposing issuance implement login/rotation/revocation workflows, anonymous CSRF bootstrap, enumeration resistance, dummy verification, fresh reauth5min, persistent one-time token consumption and email handling. Validate account status/auth_version again inside sensitive write transactions to close races with blocking. Add integration tests for fixation, concurrent revocation/login and token use. Existing read-only SQL routes expose no password or role mutation.

Server config: FICUS_SESSION_IDLE=604800, FICUS_SESSION_ABSOLUTE=2592000; FICUS_PLANT_LIMIT=1000, FICUS_UPLOAD_HOURLY=60, FICUS_UPLOAD_DAILY=200, FICUS_UPLOAD_PARALLEL=2. users.plant_limit_override permits individual increases. Limits are configurable policy defaults, not measured capacity. Photo issuance/quota enforcement is deferred because the existing photo API is untouched. RateLimiter is an atomic SQL fixed-window primitive shared across workers, with hash/HMAC bucket keys and expiry indexes; fixed-window boundary bursts must be considered when designing login limits. No Redis is required. Add scheduled expiration cleanup with the later auth rollout, not a public cleanup endpoint.

For existing owner activation prefer a trusted **server CLI** on the new private environment: owner identity confirmed independently by project owner, exact UID selected from a private reviewed mapping; CLI creates a random owner-bound, purpose-bound, expiring single-use grant stored only as digest. Deliver via the previously trusted channel. Consume under row lock to set password and activate only that UID, then revoke grant. CLI must not auto-activate by email, print grants to logs or create public diagnostic scripts. No Firebase claim bridge is needed for five manually reviewed accounts. This CLI/grant table is specified for the next auth stage and is not implemented here. Other accounts remain pending; Firebase password hashes never move.

## Hosting check for the owner (ISPmanager)

Through the existing authorized control panel, open Databases: record server MySQL/MariaDB version, InnoDB availability, whether an isolated test DB can be created within the current tariff, DB/files quota sharing, max connections and query timeout. Do not create a production database. In PHP settings, inspect web version8.4 and pdo_mysql; via trusted shell obtain only PDO drivers, password_algos and PHP limits, not phpinfo/env/config. Ask support for PHP workers/CPU/RAM, cron frequency, SMTP TLS/rate quotas, backup retention/restore and actual regions of DB/files/backups. Test row locks/transactions only in a separately authorized synthetic test DB. No hosting access was available during this implementation; local MySQL results do not prove hosting compatibility.
