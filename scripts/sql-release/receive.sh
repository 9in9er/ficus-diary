#!/usr/bin/env bash
set -euo pipefail
umask 077
private=$1
[[ -d $private && $(realpath "$private") == "$private" ]]
ficus_select_php_cli
stage=$(mktemp -d "$private/.incoming.XXXXXXXX")
trap 'rm -rf -- "$stage"' EXIT
cd "$stage"
cat > payload.tgz
printf '%s  payload.tgz\n' "$4" | sha256sum --quiet -c -
# The private staging directory is 0700. Keep normal access modes inside the release.
umask 022
tar --no-same-owner -xzf payload.tgz
sha256sum --quiet -c SHA256SUMS
umask 077
"$ficus_php_cli" -d display_errors=0 -d log_errors=0 switch.php "$private" "$2" "$3"
