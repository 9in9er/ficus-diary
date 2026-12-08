#!/usr/bin/env bash
set -euo pipefail
# Pinned upstream release and checksum. CI uses Linux x64; local hooks use installed Gitleaks.
destination="${1:?Supply an existing private tool directory}"
test -d "$destination"
archive="$destination/gitleaks.tar.gz"
curl --fail --silent --show-error --location \
  https://github.com/gitleaks/gitleaks/releases/download/v8.30.1/gitleaks_8.30.1_linux_x64.tar.gz \
  --output "$archive"
printf '%s  %s\n' 551f6fc83ea457d62a0d98237cbad105af8d557003051f41f3e7ca7b3f2470eb "$archive" | sha256sum --check --status
tar -xzf "$archive" -C "$destination" gitleaks
chmod 700 "$destination/gitleaks"
