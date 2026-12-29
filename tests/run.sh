#!/usr/bin/env bash
# Runs every test, or the ones named: tests/run.sh [platform] [pos] [finance] [mail] [rooms] [times] [upgrade] [themes] [updates]
# Needs a local MySQL account in HMS_DB_USER/HMS_DB_PASSWORD that may create and drop schemas called hms_*_test.
set -euo pipefail
cd "$(dirname "$0")/.."
: "${HMS_DB_USER:?Set HMS_DB_USER to a local test account}"
export HMS_DB_HOST="${HMS_DB_HOST:-127.0.0.1}" HMS_ALLOW_LOOPBACK_HTTP=1 PHP_CLI_SERVER_WORKERS=4
unset HMS_DEMO_MODE HMS_DEMO_SECRET HMS_UPDATE_DIR
work=$(mktemp -d)
trap 'pkill -P $$ 2>/dev/null || true; rm -rf "$work"' EXIT

fresh_schema() {
  php -r 'mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT); $db = new mysqli(getenv("HMS_DB_HOST"), getenv("HMS_DB_USER"), (string)getenv("HMS_DB_PASSWORD"), "", (int)(getenv("HMS_DB_PORT") ?: 3306));
    $db->query("DROP DATABASE IF EXISTS `$argv[1]`"); $db->query("CREATE DATABASE `$argv[1]` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");' "$1"
}

run_http() { # name port
  export HMS_DB_NAME="hms_$1_test" HMS_TEST_URL="http://127.0.0.1:$2/"
  fresh_schema "$HMS_DB_NAME"
  HMS_TEST_TOKEN=$(php bin/hms.php prepare | tail -1); export HMS_TEST_TOKEN
  php -S "127.0.0.1:$2" -t public >"$work/$1-server.log" 2>&1 & local server=$!
  for _ in $(seq 50); do (exec 3<>"/dev/tcp/127.0.0.1/$2") 2>/dev/null && break; sleep 0.1; done
  local status=0; php "tests/$1-http.php" || status=$?
  if [ $status -ne 0 ]; then grep -v -E 'Accepted|Closing|\[(200|303)\]' "$work/$1-server.log" | tail -15 >&2; fi
  pkill -P $server 2>/dev/null || true; kill $server 2>/dev/null || true
  return $status
}

# A stand-in mail server on this machine keeps every message in a folder. Nothing leaves the machine.
run_mail() {
  export HMS_MAIL_HOST=127.0.0.1 HMS_MAIL_PORT=8196 HMS_MAIL_SECURITY=none HMS_MAIL_USER=mailer HMS_MAIL_PASSWORD=synthetic HMS_MAIL_FROM=reports@hotel.test HMS_APP_URL=http://127.0.0.1:8194 HMS_TEST_MAILBOX="$work/mailbox"
  mkdir "$HMS_TEST_MAILBOX"
  php tests/mail-server.php & local sink=$!
  local status=0; run_http mail 8194 || status=$?
  kill $sink 2>/dev/null || true
  return $status
}

run_upgrade() { export HMS_DB_NAME=hms_upgrade_test; fresh_schema "$HMS_DB_NAME"; php tests/upgrade.php; }

# Needs an account that may also create a database account and grant rights to it.
run_updates() { export HMS_DB_NAME=hms_updates_test; fresh_schema "$HMS_DB_NAME"; php tests/updates.php; }

[ $# -gt 0 ] || set -- platform pos finance mail rooms times upgrade themes updates
declare -A jobs
for name in "$@"; do
  case $name in
    platform) run_http platform 8191 & ;;
    pos) run_http pos 8192 & ;;
    finance) run_http finance 8193 & ;;
    mail) run_mail & ;;
    rooms) run_http rooms 8198 & ;;
    times) run_http times 8199 & ;;
    upgrade) run_upgrade & ;;
    themes) php tests/themes.php & ;;
    updates) run_updates & ;;
    *) echo "Unknown test: $name" >&2; exit 2 ;;
  esac
  jobs[$name]=$!
done
failed=0
for name in "${!jobs[@]}"; do wait "${jobs[$name]}" || { echo "FAILED: $name" >&2; failed=1; }; done
exit $failed
