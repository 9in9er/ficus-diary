#!/usr/bin/env bash
set -euo pipefail
umask 077
: "${REGRU_HOST:?}" "${REGRU_USER:?}" "${REGRU_PORT:?}" "${REGRU_KNOWN_HOSTS:?}" "${REGRU_SSH_PRIVATE_KEY:?}" "${REGRU_PRIVATE:?}"
[[ $REGRU_HOST =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]*$ && $REGRU_USER =~ ^[a-zA-Z0-9_][a-zA-Z0-9_-]*$ ]]
[[ $REGRU_PORT =~ ^[1-9][0-9]{0,4}$ && $REGRU_PORT -le 65535 ]]
[[ $REGRU_PRIVATE =~ ^(/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)+/ficus-sql-release-[a-f0-9]+/private$ ]]
[[ $ACTION =~ ^(verify|publish|rollback)$ && $REVISION =~ ^[0-9a-f]{40}$ ]]
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
printf '%s\n' "$REGRU_SSH_PRIVATE_KEY" > "$tmp/key"
printf '%s\n' "$REGRU_KNOWN_HOSTS" > "$tmp/hosts"
unset REGRU_SSH_PRIVATE_KEY REGRU_KNOWN_HOSTS
archive=.tools/sql-candidate.tgz
checksum=$(sha256sum "$archive" | cut -d' ' -f1)
remote=$(cat php/bin/php84-cli.sh scripts/sql-release/receive.sh | base64 -w0)
# Only validated arguments are interpolated. The remote script consumes the archive on stdin.
ssh -F /dev/null -p "$REGRU_PORT" -i "$tmp/key" -o BatchMode=yes -o IdentitiesOnly=yes \
  -o StrictHostKeyChecking=yes -o UserKnownHostsFile="$tmp/hosts" -o GlobalKnownHostsFile=/dev/null \
  -o ConnectTimeout=15 -o ServerAliveInterval=20 -o ForwardAgent=no -o ClearAllForwardings=yes \
  "$REGRU_USER@$REGRU_HOST" "bash -c \"\$(echo $remote | base64 -d)\" -- '$REGRU_PRIVATE' '$ACTION' '$REVISION' '$checksum'" < "$archive"
