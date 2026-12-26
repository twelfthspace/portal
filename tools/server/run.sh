#!/bin/sh
# Tests the server version on this machine, with a stand-in for the old Supabase project. sh tools/server/run.sh
cd "$(dirname "$0")" || exit 1
D=$(mktemp -d); export PORTAL_DATA="$D/data" PORTAL_OLD=http://127.0.0.1:8792 PORTAL_REAL=1 PORTAL_LEADS=http://127.0.0.1:8793/api/referral
node old.js 8792 & A=$!
PHP_CLI_SERVER_WORKERS=6 php -d error_log="$D/php.log" -S 127.0.0.1:8791 -t ../../site >/dev/null 2>&1 & B=$!
trap 'kill $A $B; rm -rf "$D"' EXIT; sleep 1
php upgrade.php || exit 1
node "${1:-rules.js}" http://127.0.0.1:8791 "$PORTAL_OLD" "$PORTAL_DATA" "$2"; R=$?
[ -s "$D/php.log" ] && cat "$D/php.log"
exit $R
