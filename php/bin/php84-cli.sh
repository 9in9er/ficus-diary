#!/usr/bin/env bash
# Shared by the SSH pre-transfer check and the private runtime check.
# Do not source shell profiles or evaluate aliases; accept only a verified CLI binary.
ficus_select_php_cli() {
  local candidate resolved
  ficus_php_cli=''
  if (( $# == 0 )); then
    set -- php84 php8.4 /opt/php84/bin/php /opt/php/8.4/bin/php /usr/bin/php8.4 php
  fi
  for candidate in "$@"; do
    resolved="$(type -P -- "$candidate" 2>/dev/null)" || continue
    [[ -n "$resolved" && -f "$resolved" && -x "$resolved" ]] || continue
    if "$resolved" -d display_errors=0 -d log_errors=0 -r 'exit(PHP_SAPI === "cli" && PHP_VERSION_ID >= 80400 && PHP_VERSION_ID < 80500 ? 0 : 1);' >/dev/null 2>&1; then
      ficus_php_cli="$resolved"
      return 0
    fi
  done
  echo 'No executable PHP 8.4 CLI found in the SSH session; check the hosting PHP binary location privately.' >&2
  return 1
}
