#!/usr/bin/env bash
set -euo pipefail
umask 077
# Run through the verified SSH connection. No writes to Firebase, S3 or configuration.
# No credentials, account names, IPs, response bodies or server paths are printed.
base="${1:?Supply the dedicated deployment base}"
php -r '
ini_set("display_errors", "0"); ini_set("log_errors", "0");
try {
    $base = $argv[1];
    if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80500) throw new RuntimeException();
    foreach (["curl", "openssl", "gd", "fileinfo", "mbstring", "sodium", "iconv"] as $extension) {
        if (!extension_loaded($extension)) throw new RuntimeException();
    }
    if (!(gd_info()["WebP Support"] ?? false)) throw new RuntimeException();
    $file = $base."/private/config.php";
    $config = require $file;
    if ($config["storage_root"] !== $base."/private/photos" || $config["service_account_file"] !== $base."/private/firebase-service-account.json") throw new RuntimeException();
    foreach ([$file, $config["service_account_file"], $base."/private", $config["storage_root"]] as $private) {
        if (!file_exists($private) || is_link($private) || (fileperms($private) & 0077) !== 0) throw new RuntimeException();
    }
    if (($config["enable_permanent_delete"] ?? null) !== false || ($config["diagnostic_token"] ?? null) !== "" || ($config["diagnostic_until"] ?? null) !== 0) throw new RuntimeException();
    $_SERVER["DOCUMENT_ROOT"] = $base."/public";
    $create = require $base."/private/app/bootstrap.php";
    $app = $create($file);
    if ($app->handle(["REQUEST_URI"=>"/api/photos", "REQUEST_METHOD"=>"POST"], [], "{}")[0] !== 401) throw new RuntimeException();
    echo "CLI runtime, private permissions and application bootstrap: OK\n";
} catch (Throwable) { fwrite(STDERR, "CLI preflight failed; check PHP extensions, private permissions and configuration privately.\n"); exit(1); }
' "$base"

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
  if [[ "$status" != "$expected_status" ]] || ! php -r '$body=json_decode(file_get_contents($argv[1]),true); exit(is_array($body) && is_string($body["error"] ?? null) ? 0 : 1);' "$scratch/body"; then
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
