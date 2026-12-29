# SQL server authentication — isolated implementation

The subsequent plant-domain extension uses schema4 and adds domain routes/quotas described in [plant-domain.md](plant-domain.md). The authentication mechanisms and boundaries below remain in force; schema3 refers to the auth migration itself.

Do not copy php/dev into a public production directory.

## Runtime and configuration

PHP8.4 with pdo_mysql, sodium, mbstring and the existing dependencies; MySQL8.0.16+ (tests8.0.46). PHPMailer7.5.0 is Composer-locked; the SMTP adapter requires authenticated TLS or SMTPS and certificate verification. No HTTP call dispatches mail directly.

Keep FICUS_DB_HOST/PORT/NAME/USER/PASSWORD and FICUS_API_ORIGIN in the private server environment. Origin is an explicit canonical HTTPS origin without a trailing slash; never derive mail links or CSRF trust from Host. Generate a random32-byte key using random_bytes and store its base64 as FICUS_AUTH_KEY_BASE64 privately. It protects outbox contents with libsodium secretbox and domain-separated HMAC CSRF/rate keys. Do not copy a sample key, put it in React variables, logs, arguments or Git. All workers must use the same persistent key. Key rotation requires a planned revocation of sessions/grants and replacement of queued messages; copying an encrypted queue without its separate key is not a usable backup.

Configurable defaults:

| Environment | Default |
|---|---:|
| FICUS_SESSION_IDLE / FICUS_SESSION_ABSOLUTE |604800 /2592000 seconds (7/30days)|
| FICUS_REAUTH_SECONDS |300|
| FICUS_ANONYMOUS_SECONDS |900|
| FICUS_RESET_SECONDS |1800|
| FICUS_VERIFY_SECONDS |86400|
| FICUS_ACTIVATION_SECONDS |3600|
| FICUS_MAIL_ATTEMPTS |5|
| FICUS_AUTH_PUBLIC_MIN_MS |600 (plus0–30ms jitter)|
| FICUS_PLANT_LIMIT |1000|
| FICUS_UPLOAD_HOURLY / DAILY / PARALLEL |60 /200 /2|

Public account-dependent flows are padded to the same configurable response budget; calibrate it above measured hash+DB time on hosting. Together with generic responses and dummy password verification, this reduces timing-based enumeration. It is not a mathematical constant-time guarantee across arbitrary load/old hash costs. Hashing uses standard password_hash/verify/needs_rehash: Argon2id when available, otherwise bcrypt with explicit72-byte upper bound and no truncation. Passwords require12 Unicode characters, maximum1024 bytes (72 for bcrypt); no composition rules, no trimming. Argon parameters currently follow PHP defaults and require REG.RU resource calibration. Successful login rehashes obsolete parameters after checking the locked current user version.

Registration policy is a singleton DB row, controlled by CLI; default closed with beta_limit15. Closing it does not affect login. The cap counts all non-deleting users, including pending imported accounts, and is serialized with registration. First-admin bootstrap is an exceptional trusted server operation, not invitation registration. Invitation registration always creates a member, unverified until email confirmation, with settings+quotas in the same transaction. Existing pending_activation users cannot be claimed by registration or password reset.

## Schema and consistency

Apply explicitly with php/bin/migrate-sql.php --apply, inspect with --check. Schema version3 adds nullable anonymous sessions, opaque public session handles and fresh_until; auth_policy, user_quotas, invitations, auth_tokens and mail_outbox. Files001/002 remain unchanged from the foundation commit. DDL still has advisory lock/checksums/dirty-marker protection; never run it automatically on HTTP. The existing SQL tests were advanced to version3 without weakening old checks.

Only random session bearer digests are stored in SQL. Pre-auth foundation test sessions are not accepted by the new keyed HTTP auth; clear their cookie and bootstrap afresh. Anonymous IDs are replaced on login; authenticated IDs are replaced on reauth. A reauth rotation preserves original created_at/absolute expiry, so it cannot reset the30-day clock. Idle refresh writes at most once per5minutes, and fresh reads issue no UPDATE at all. Every session access checks status/auth_version, keyed CSRF binding and expiration; sensitive writes recheck them inside the transaction under user→session locks. Login/password changes compare the current locked hash/version with the verified snapshot. Concurrent rotation accepts one operation and rejects the stale SID; stale responses never emit a replacement cookie. No alias/grace bearer is retained for old IDs.

Cookie __Host-ficus_session has Path=/, Secure, HttpOnly, SameSite=Lax, no Domain. Authenticated requests derive owner from server session only. CSRF is a standard HMAC-derived synchronizer value whose digest is bound to the session; GET bootstrap can recover the same value for multiple tabs without rotating it on each read. Unsafe methods require both X-CSRF-Token and exact Origin. After another tab rotates the session, refresh bootstrap using the browser's current cookie before retrying a rejected CSRF request. After a401, logout can clear an expired cookie (Origin still required) before a new anonymous bootstrap. Do not clear cookies from a stale401 response blindly.

One-time grants are random_bytes32, digest-only in auth_tokens/invitations, bound to user/email/purpose/expiry. Lock scope is discovered without trust, then user→token locks revalidate consumption. Password reset, change, email confirmation, block and revoke-all increase auth_version/revoke sessions; credential-changing actions also revoke pending auth tokens. Reset never logs in. Change email leaves the old address until proof of the new address, queues a request notification and completion notification to the old address, and revokes sessions at confirmation. No idempotency receipts contain passwords or tokens; one-time consumption handles replay.

## HTTP contract

Prefix /api/v1. JSON object bodies only, max256KiB, strict field allowlists/string bounds; unknown role/userId fields are never assignments. Success: {data,meta:{requestId}}. Error: {error:{code,message},requestId}; no upstream exceptions, DB data or mail contents. Private responses are no-store, no-referrer, nosniff. Account and session DTO timestamps use UTC ISO strings. Session bearer is only in Set-Cookie, never JSON/localStorage. csrfToken is intentionally returned to same-origin code.

All POST/PATCH/DELETE routes below require a bootstrapped anonymous or authenticated session with CSRF+Origin, including login/register/reset/token consumption. R means authenticated fresh reauth≤5min; a normal login does not itself grant R. GET auth/session creates anonymous session only if no cookie exists; an invalid/rotated cookie returns401 without Set-Cookie.

| Method / route | Input → data / policy |
|---|---|
| GET /auth/session |user/null,csrfToken,expiresAt; may issue anonymous cookie|
| POST /auth/login |email,password → user,csrfToken; new cookie, generic401 credentials|
| POST /auth/register |invitationToken,email,password,consentAccepted (boolean true),consentVersion (current consent edition) →202 accepted; same response for invalid/used/expired/revoked/closed/full/existing email|
| POST /auth/email/verify |token → confirmed; no auto login|
| POST /auth/email/resend |email →202 accepted for all account states|
| POST /auth/password/forgot |email →202 accepted for all account states|
| POST /auth/password/reset |token,newPassword → reset; revoke all sessions, no auto login|
| POST /auth/reauth |password → reauthenticated,csrfToken,validUntil; new cookie, original absolute expiry|
| POST /auth/logout |{} → loggedOut, clear cookie; expired session may be cleared with valid Origin|
| GET /account |id,email,emailVerified,status,role,revision; authenticated|
| PATCH /account/password |currentPassword,newPassword → changed, clear cookie; R|
| POST /account/email-change |newEmail →202 accepted; R; old email remains|
| POST /auth/email-change/confirm |token → changed; revoke sessions|
| GET /account/sessions |opaque id,createdAt,lastSeenAt,expiresAt,current; no bearer/hash/IP|
| DELETE /account/sessions/{id} |{} → revoked,current; R; owner-scoped, absent/foreign returns same result|
| POST /account/sessions/revoke-all |{} → revoked, clear cookie; R|
| POST /auth/activation/start |grant,email →202 accepted; requires pending owner grant and queues email proof|
| POST /auth/activation/finish |grant,emailToken,newPassword → activated; preserves UID, consumes both proofs, no auto login|

Token consumption failures use422 invalid_token. Session failures401, CSRF/Origin/fresh403, input errors400/415/422, limits429 with actual remaining fixed-window Retry-After, transient backend503. Invalid public input does not reveal account existence. Existing foundation /session and /plants reads remain protected. Full account deletion and any HTTP admin role/block mutation remain intentionally absent until domain/photo lifecycle completion; admin role provides no cross-owner plant access.

Synthetic request fixtures are in php/tests/fixtures/auth-contract.json. An isolated browser action client lives under php/dev and handles fragment-based email links; it immediately removes the fragment, never stores tokens, uses no third-party resources and is served with restrictive CSP/no-referrer/no-store. Use an HTTPS loopback proxy with matching canonical origin for browser cookies; raw loopback HTTP tests deliberately send the Secure cookie manually to inspect wire attributes. This is not a weakening of production cookies. Current React auth screens remain untouched.

## Rate limits and logs

SQL fixed-window buckets are keyed with HMAC, never raw email/IP. Native REMOTE_ADDR is the peer; arbitrary X-Forwarded-For is ignored. Behind a proxy, forwarding support requires an explicit future trusted-proxy allowlist. Defaults: login5 failed credentials/account and30 attempts/IP per15min; reauth5/account and30/IP per15min; register3/account and6/IP perhour; reset/resend3/account and10/IP perhour each; token checks10/IP/min; activation5/grant and10/IP/15min; anonymous bootstrap60/IP/hour; email change3/account/day and20/IP/day; password change5/account/hour and20/IP/hour. Public mail requests additionally share100/hour global ceiling. A correct password for an active verified user can pass an exhausted failed-account bucket, while its peer limit still applies: knowledge of an email cannot keep the owner locked out on another device. No account lock flag or indefinitely extended deadline is set. Boundary bursts and shared-NAT peer limits remain properties to tune on measured hosting load.

Application logs contain only requestId, generic route group/template, status,durationMs. Never log query strings, bodies, cookies, CSRF, tokens, recipients, SMTP details or exceptions. Mail links use canonical origin plus fragment, not query tokens; no analytics/Referer propagation is allowed on auth pages. Configure the eventual web server/access logs consistently; this branch does not modify hosting logs or current production analytics.

## Mail and cron

MailQueue encrypts recipient, subject and full text with libsodium secretbox using a fresh nonce and the private key. Russian plain-text templates cover invitation, verify/reset, email change, password/email notification and activation proof. The independent identity grant itself is never emailed: CLI delivers it through the previously trusted channel; the mail proves control of the selected email. Rows hold token digests and can cancel delivery of expired/revoked/consumed grants.

Worker leases jobs with FOR UPDATE SKIP LOCKED, sends after releasing SQL locks, acknowledges by lease ID, retries temporary SMTP errors with bounded exponential delay, purges payload after send/permanent error/max attempts/expiry. Five-minute lease supports crash recovery. Delivery is at-least-once: a crash after SMTP accepted but before SQL ack may duplicate an email, not grant reuse. Cleanup deletes expired sessions/tokens/invitations/rate buckets and stale mail rows in batches≤1000; repeat as needed for backlog.

SMTP is opt-in only: FICUS_SMTP_SEND_ENABLED=1 and private FICUS_SMTP_HOST/PORT/USERNAME/PASSWORD/FROM/ENCRYPTION (tls or smtps). No plaintext fallback, debug output or certificate bypass. Local/CI tests use SyntheticMail, force sending disabled, and only example.invalid addresses. No real mail server or recipient was used. PHPMailer is installed, but actual REG.RU SMTP connectivity/deliverability is not established by fake transport tests.

Future authorized cron configuration (not installed by this task): run php php/bin/auth.php mail-work once perminute and cleanup hourly, using an explicit PHP8.4 executable and private environment loader. Only generic exit status/counts should enter scheduler logs. A separate DB user and a low mail batch bound20 keep jobs small. Monitor failed queue age/count without content. Confirm provider limits, SPF/DKIM/DMARC and actual regional storage/backups before launch; no DNS modifications are included.

## Trusted CLI

Commands are server-only (PHP_SAPI=cli), never HTTP. Configure the same private DB/origin/key. Real credentials must never appear in arguments or shell history. Examples use placeholders/synthetic addresses:

```text
php php/bin/auth.php first-admin --email=operator@example.invalid --identity-confirmed
php php/bin/auth.php invite --email=member@example.invalid
php php/bin/auth.php revoke-invite --handle=INVITATION_HANDLE
php php/bin/auth.php registration --state=open --limit=15
php php/bin/auth.php registration --state=closed
php php/bin/auth.php block --uid=REVIEWED_UID
php php/bin/auth.php unblock --uid=REVIEWED_UID
php php/bin/auth.php revoke-sessions --uid=REVIEWED_UID
php php/bin/auth.php activation --uid=REVIEWED_UID --email=owner@example.invalid --identity-confirmed --output=activation.txt
php php/bin/auth.php cleanup
php php/bin/auth.php mail-work
```

First-admin requires an independently confirmed identity and password from a private stdin pipe/password manager; TTY input is refused to avoid echo. It cannot run again once any admin exists, cannot overwrite an existing account, has no default password, and the last active admin cannot be blocked. Invitation creation queues mail and prints only a non-bearer handle for revoke. No actual first administrator was created outside the disposable synthetic test DB.

Activation requires independently confirmed owner identity and exact reviewed UID. FICUS_CLI_PRIVATE_DIR must be a pre-existing private directory (0700 on POSIX), and FICUS_PUBLIC_ROOT must identify the real public directory. Output is a new0600 file, not stdout, inside the private directory outside public root. Check Windows ACLs explicitly; chmod is not a Windows ACL guarantee. Deliver the grant through the existing trusted channel; /activation/start sends a separate email proof; /finish requires both, sets a new password and activates only that UID atomically. No real pending accounts are touched.

## Verification and release gates

php php/tests/sql-integration.php runs the foundation, auth-service, actual parallel PHP-process, HTTP and CLI suites against a disposable loopback DB. It checks cross-owner FKs/reads, rollback/row-lock/revision conflicts, invitation races/cap/closure, all token purposes/replay/expiry, pending takeover rejection, session rotation/revocation/fresh expiry, cookie wire properties, unknown-account responses, rate limits/forwarded-header distrust, encrypted queue and SMTP failures/retries, actual CLI and secret-free logs. No mock PDO is used for integrity tests. mysql-foundation workflow additionally loads sodium.

Before any real migration/deployment: confirm actual REG.RU database compatibility, PDO/sodium/Argon2 in web and CLI, CPU/RAM/hash timing/worker limits, SMTP TLS/rate quota, cron/private environment, canonical HTTPS redirect and access-log policy. Private backups need the outbox key separately and restore tests. Then integrate the existing React screens via the fixtures (no localStorage bearer), and extend plant/domain endpoints under the same owner/session invariants. This branch is ready for that development, not authorization to migrate data, send real mail, push, merge or deploy.

References: [PHP password API](https://www.php.net/password-hash), [OWASP session management](https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html), [OWASP recovery guidance](https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html), [PHPMailer](https://packagist.org/packages/phpmailer/phpmailer). These inform the mechanisms; they do not prove this installation's hosting configuration.

### Registration consent

Public draft URLs use `/legal/{privacy|terms|consent}/<edition>`. The unversioned paths resolve to the current edition.
Keep prior texts in `src/sql/documentEditions.js`. For a consent revision, add an edition and change both its current key and `AuthService::CONSENT_VERSION` in the same release.
Missing, false, non-boolean or stale consent returns 422 before account creation. The user INSERT records the server version and UTC time in `users.source_data.registrationConsent.{version,acceptedAt}`. This receipt follows the account deletion lifecycle. Existing accounts have no inferred receipt.
