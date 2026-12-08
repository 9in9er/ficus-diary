#!/usr/bin/env bash
set -euo pipefail
umask 077
# Run on the trusted CI runner. Remote target is a dedicated BASE with public/ and private/.
: "${REGRU_HOST:?}" "${REGRU_USER:?}" "${REGRU_BASE:?}" "${REGRU_SSH_KEY_FILE:?}" "${REGRU_KNOWN_HOSTS_FILE:?}"
port="${REGRU_PORT:-22}"
[[ "$REGRU_HOST" =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]+$ ]] || { echo 'Invalid REGRU_HOST format.' >&2; exit 1; }
[[ "$REGRU_USER" =~ ^[a-zA-Z0-9_-]+$ ]] || { echo 'Invalid REGRU_USER format.' >&2; exit 1; }
[[ "$port" =~ ^[0-9]{1,5}$ ]] && (( port > 0 && port < 65536 )) || { echo 'Invalid REGRU_PORT format.' >&2; exit 1; }
[[ "$REGRU_BASE" =~ ^(/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)+$ ]] || { echo 'Invalid REGRU_BASE: use an absolute path with named segments.' >&2; exit 1; }
test -f build/index.html
test -f php/vendor/autoload.php
test -f php/composer.lock
ssh_options=(-i "$REGRU_SSH_KEY_FILE" -p "$port" -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o "UserKnownHostsFile=$REGRU_KNOWN_HOSTS_FILE")
remote="$REGRU_USER@$REGRU_HOST"
# Pre-created marker prevents deploying into an accidental home/document-root path.
# No remote delete is used. Secrets, photos, locks and migration manifests are never synced.
ssh "${ssh_options[@]}" "$remote" "bash -s -- '$REGRU_BASE'" <<'PREFLIGHT'
set -euo pipefail
umask 077
base="$1"
test -f "$base/private/.ficus-deploy-target" || { echo 'Deployment target marker is missing.' >&2; exit 1; }
test -d "$base/public" && test ! -L "$base/public" || { echo 'Deployment public directory is missing or unsafe.' >&2; exit 1; }
test -d "$base/private" && test ! -L "$base/private" || { echo 'Deployment private directory is missing or unsafe.' >&2; exit 1; }
test -f "$base/private/config.php" || { echo 'Private configuration file is missing.' >&2; exit 1; }
test ! -L "$base/private/app" || { echo 'Deployment application directory is unsafe.' >&2; exit 1; }
mkdir -p "$base/private/app"
command -v php84 >/dev/null 2>&1 || { echo 'Required PHP 8.4 CLI command php84 is unavailable in the SSH session.' >&2; exit 1; }
php84 -d display_errors=0 -d log_errors=0 -r 'echo "Deployment CLI: PHP ".PHP_VERSION." (php84)\n"; if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80500) { fwrite(STDERR, "Deployment requires PHP 8.4 CLI.\n"); exit(1); }'
echo 'SSH deployment target verified; private application directory is ready.'
PREFLIGHT
stage="$(mktemp -d)"
trap 'rm -rf -- "$stage"' EXIT
mkdir -p "$stage/app" "$stage/public"
cp -R php/src php/vendor php/bin "$stage/app/"
cp php/bootstrap.php php/composer.json php/composer.lock "$stage/app/"
cp -R build/. "$stage/public/"
# CRA source maps and asset manifest are not needed for serving; do not publish source maps.
find "$stage/public" -type f -name '*.map' -delete
cp deploy/regru/public/.htaccess deploy/regru/public/.user.ini deploy/regru/public/api.php "$stage/public/"
# GHA does not need Node or Composer on the hosting server.
printf -v rsync_shell '%q ' ssh "${ssh_options[@]}"
rsync -rltz --safe-links --chmod=D700,F600 -e "$rsync_shell" "$stage/app/" "$remote:$REGRU_BASE/private/app/"
rsync -rltz --safe-links --chmod=D755,F644 --exclude=/index.html -e "$rsync_shell" "$stage/public/" "$remote:$REGRU_BASE/public/"
rsync -rltz --safe-links --chmod=F644 -e "$rsync_shell" "$stage/public/index.html" "$remote:$REGRU_BASE/public/index.html"
echo 'Deployment files transferred. Private configuration and photos were not synchronized.'
ssh "${ssh_options[@]}" "$remote" "bash -s -- '$REGRU_BASE'" < scripts/check-regru-runtime.sh
