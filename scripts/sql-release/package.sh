#!/usr/bin/env bash
set -euo pipefail

# Pin the complete schema, including the contents of existing migrations.
[[ $(git rev-parse HEAD:php/migrations) == ccfe75fc47b510c242102dc6d37514537cd230ae ]] || {
  echo 'Schema change requires separate owner approval.' >&2
  exit 1
}
stage=.tools/sql-candidate
test ! -e "$stage/php"
mkdir -p "$stage/php/dev" "$stage/php/bin"
cp -R php/src php/vendor php/migrations php/composer.{json,lock} php/next-{bootstrap,http}.php "$stage/php/"
cp php/bin/php84-cli.sh "$stage/php/bin/"
cp php/dev/auth-action.{js,html} "$stage/php/dev/"
cp php/bin/{account-deletion,auth,care-projections,care-retention,photo-cleanup,photo-lifecycle,photo-maintenance,operations}.php "$stage/php/bin/"
# Exclude upstream documentation containing example signing keys.
find "$stage/php/vendor" -type f -iname 'readme*' -delete
cp scripts/sql-release/switch.php "$stage/"
git rev-parse HEAD:php > "$stage/backend"
git rev-parse HEAD > "$stage/revision"
# Initial production may contain only the SQL subset of src.
git ls-tree -r 8e628c53c2335fa6f69e26049cb8c3f8a85b1ce7 -- php/next-bootstrap.php php/next-http.php php/src/Next php/src/LocalFiles.php php/dev/auth-action.js php/dev/auth-action.html > "$stage/baseline"
test -s "$stage/baseline"
grep -q 'content="sql-local"' "$stage/web/index.html"
grep -q 'https://ficus-diary.ru' "$stage"/web/static/js/main.*.js
test -f "$stage/php/vendor/autoload.php"
cd "$stage"
test -z "$(find web php -type l -print -quit)"
find web php backend revision baseline switch.php -type f -print0 | sort -z | xargs -0 sha256sum > SHA256SUMS
sha256sum --quiet -c SHA256SUMS
tar -czf ../sql-candidate.tgz web php backend revision baseline switch.php SHA256SUMS
