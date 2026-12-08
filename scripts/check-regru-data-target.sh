#!/usr/bin/env bash
set -euo pipefail
# Data stays on the operator computer. This Actions helper only prepares private
# receiver code and checks the existing target; it never receives Yandex credentials.
: "${REGRU_HOST:?}" "${REGRU_USER:?}" "${REGRU_BASE:?}" "${REGRU_SSH_KEY_FILE:?}" "${REGRU_KNOWN_HOSTS_FILE:?}" "${REACT_APP_FIREBASE_PROJECT_ID:?}"
[[ "$REGRU_HOST" =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]+$ && "$REGRU_USER" =~ ^[a-zA-Z0-9_-]+$ ]]
[[ "$REGRU_BASE" =~ ^(/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)+$ && "$REACT_APP_FIREBASE_PROJECT_ID" =~ ^[a-z][a-z0-9-]{4,62}$ ]]
port="${REGRU_PORT:-22}"
[[ "$port" =~ ^[0-9]{1,5}$ ]] && (( port > 0 && port < 65536 ))
ssh_options=(-i "$REGRU_SSH_KEY_FILE" -p "$port" -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o "UserKnownHostsFile=$REGRU_KNOWN_HOSTS_FILE")
remote="$REGRU_USER@$REGRU_HOST"
printf -v rsync_shell '%q ' ssh "${ssh_options[@]}"
ssh "${ssh_options[@]}" "$remote" "bash -s -- '$REGRU_BASE' '$REACT_APP_FIREBASE_PROJECT_ID'" <<'PREFLIGHT'
set -euo pipefail
base="$1"
test -f "$base/private/.ficus-deploy-target" && test ! -L "$base/private" && test ! -L "$base/private/photos"
source "$base/private/app/bin/php84-cli.sh"; ficus_select_php_cli
"$ficus_php_cli" -d display_errors=0 -d log_errors=0 "$base/private/app/bin/cli-preflight.php" "$base"
test -z "$(find "$base/private/photos" -type l -print -quit)" || { echo 'Unsafe storage links.' >&2; exit 1; }
"$ficus_php_cli" -d display_errors=0 -d log_errors=0 -r '$free=disk_free_space($argv[1]); if($free===false || $free<48*1024*1024){fwrite(STDERR,"Insufficient private storage capacity.\n");exit(1);} if(!function_exists("link")){fwrite(STDERR,"Atomic immutable publication is unavailable.\n");exit(1);}echo "Private storage capacity and immutable publication: OK\n";' "$base/private/photos"
"$ficus_php_cli" -d display_errors=0 -d log_errors=0 -r 'ob_start(static fn($v)=>""); try {$c=require $argv[1];$ok=($c["project_id"]??null)===$argv[2];} catch(Throwable){$ok=false;} ob_end_clean(); if(!$ok){fwrite(STDERR,"Target Firebase project mismatch.\n");exit(1);}echo "Target Firebase project binding: OK\n";' "$base/private/config.php" "$2"
PREFLIGHT
# Only private migration code is installed. No keys, config, receipts or photos are uploaded.
rsync -rltz --safe-links --chmod=F600 -e "$rsync_shell" php/src/MigrationVerifier.php php/src/MigrationReferenceVerifier.php php/src/PhotoCopyReceiver.php "$remote:$REGRU_BASE/private/app/src/"
rsync -rltz --safe-links --chmod=F600 -e "$rsync_shell" php/bin/receive-photos.php php/bin/regru-ssh-migration.sh php/bin/verify-migration.php "$remote:$REGRU_BASE/private/app/bin/"
ssh "${ssh_options[@]}" "$remote" "bash -s -- '$REGRU_BASE'" <<'IAM'
set -euo pipefail
base="$1"
source "$base/private/app/bin/php84-cli.sh"; ficus_select_php_cli
"$ficus_php_cli" -d display_errors=0 -d log_errors=0 -r 'ob_start(static fn($v)=>""); try {require $argv[1]."/private/app/vendor/autoload.php"; $c=(static fn($f)=>require $f)($argv[1]."/private/config.php"); Ficus\MigrationReferenceVerifier::verify($c,null);$ok=true;}catch(Throwable){$ok=false;}ob_end_clean();if(!$ok){fwrite(STDERR,"Target Firestore IAM read check failed.\n");exit(1);}echo "Target Firestore IAM read and owned key namespaces: OK\n";' "$base"
IAM
echo 'Private receiver tools prepared; no photographs copied, no source credentials transmitted, application not stopped.'
