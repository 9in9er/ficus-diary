#!/usr/bin/env bash
set -euo pipefail
umask 077
# Can be an authorized_keys forced command. No evaluation of the remote command.
base="$(cd "$(dirname "$0")/../../.." && pwd -P)"
mode="${SSH_ORIGINAL_COMMAND:-${1:-}}"
case "$mode" in preflight|copy|verify) ;; *) echo 'Only migration protocol operations are allowed.' >&2; exit 1 ;; esac
test -f "$base/private/.ficus-deploy-target" && test ! -L "$base/private" && test ! -L "$base/private/photos"
source "$base/private/app/bin/php84-cli.sh"
ficus_select_php_cli
exec "$ficus_php_cli" -d display_errors=0 -d log_errors=0 "$base/private/app/bin/receive-photos.php" "$base/private/config.php" "$mode"
