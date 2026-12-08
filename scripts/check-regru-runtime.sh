#!/usr/bin/env bash
set -euo pipefail
umask 077
# Run through the verified SSH connection. No writes to Firebase, S3 or configuration.
# No credentials, account names, IPs, response bodies or server paths are printed.
base="${1:?Supply the dedicated deployment base}"
command -v php84 >/dev/null 2>&1 || { echo 'Required PHP 8.4 CLI command php84 is unavailable in the SSH session.' >&2; exit 1; }
php84 -d display_errors=0 -d log_errors=0 "$base/private/app/bin/cli-preflight.php" "$base"

scratch="$(mktemp -d)"
trap 'rm -rf -- "$scratch"' EXIT
read -r client_ip client_port server_ip server_port <<< "${SSH_CONNECTION:?SSH connection metadata missing}"
resolved_ip="$server_ip"
if [[ "$server_ip" == *:* ]]; then resolved_ip="[$server_ip]"; fi
origin=https://ficus-diary.ru
port=443
request() {
  local method="$1" route="$2"
  status="$(curl --noproxy '*' --silent --show-error --connect-timeout 10 --max-time 25 \
    --resolve "ficus-diary.ru:$port:$resolved_ip" --request "$method" \
    --header 'Content-Type: application/json' --output "$scratch/body" --write-out '%{http_code}' \
    "$origin$route" 2> "$scratch/curl-error")"
}
if request GET /; then
  echo 'HTTPS certificate verification and connection to the hosting server: OK'
else
  # Only unauthenticated checks may use HTTP. Never relax TLS verification for login.
  echo '::warning::HTTPS is not ready on the hosting server; do not sign in until a valid certificate is installed.'
  origin=http://ficus-diary.ru
  port=80
  if ! request GET /; then echo 'HTTP virtual host check unavailable; verify the web IP and document root in the hosting panel.'; exit 1; fi
fi
expected="$(sha256sum "$base/public/index.html" | cut -d ' ' -f1)"
matches_index() { [[ "$(sha256sum "$scratch/body" | cut -d ' ' -f1)" == "$expected" ]]; }
if [[ "$status" != 200 ]] || ! matches_index; then
  echo 'Web root check failed; the hosting virtual host must serve the deployed public/index.html.'
  exit 1
fi
echo 'Deployed index.html served by the hosting virtual host: OK'
request GET /__regru_spa_probe
[[ "$status" == 200 ]] && matches_index || { echo 'SPA routing check failed.'; exit 1; }
echo 'SPA routing: OK'
for specification in 'GET /api/photos 405' 'POST /api/photos 401' 'GET /api/files 403' 'POST /api/runtime 404'; do
  read -r method route expected_status <<< "$specification"
  request "$method" "$route"
  if [[ "$status" != "$expected_status" ]] || ! php84 -d display_errors=0 -d log_errors=0 -r '$body=json_decode(file_get_contents($argv[1]),true); exit(is_array($body) && is_string($body["error"] ?? null) ? 0 : 1);' "$scratch/body"; then
    echo "Unauthenticated API check failed: $method $route (HTTP $status)."
    exit 1
  fi
  echo "Unauthenticated API check: $method $route -> $status OK"
done
for route in '/.env' '/.htaccess' '/.user.ini' '/.git/config' '/private/config.php' '/private/firebase-service-account.json'; do
  request GET "$route"
  if [[ "$status" != 403 && "$status" != 404 ]] && { [[ "$status" != 200 ]] || ! matches_index; }; then
    echo 'Private-file exposure check failed; inspect the virtual host configuration privately.'
    exit 1
  fi
done
echo 'Private and hidden files are not served: OK'
echo 'Read-only web checks completed; no authenticated API operation or data migration was performed.'
