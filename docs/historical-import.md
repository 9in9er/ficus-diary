# Historical Firebase import

The owner accepted the SQL cutover on 2026-12-23. See the post-cutover status in the archived runbook below. The REG.RU release packages the React build and PHP API through `scripts/sql-release/package.sh`. The retired Vercel function `api/photos.js` delegated to the Firebase handler in `server/photos.cjs`.

The one-time import and its dependencies are archived at `1437b7ce77e84b7a1f30ff0a0d51b4674eff36ed`.
Use a separate, private checkout for historical review or an isolated rehearsal.

```sh
git worktree add --detach ../ficus-import 1437b7ce77e84b7a1f30ff0a0d51b4674eff36ed
cd ../ficus-import
npm ci
composer install --working-dir=php
```

Follow `docs/firebase-mysql-final-runbook.md` in that checkout. The importer entry point is `php php/bin/firebase-migration.php`. Use the documented seal, check and dry-run steps with an approved private snapshot and a disposable database. Keep credentials, snapshots and receipts outside the repository. Freeze, production import and photo transfer require separate owner approval.

For SQL recovery use the current [photo backups](photo-backups.md), [operations](beta-operations.md) and [release rollback](sql-release.md) procedures.
