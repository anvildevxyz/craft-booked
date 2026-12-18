#!/usr/bin/env bash
#
# Live regression test for #210: an array `serviceId` must not reach the SQL.
#
# Before the fix, `serviceId[where]=1=1` on the anonymous actions
# `slot/create-lock` and `waitlist/join-waitlist` set the element query's
# `where` as raw SQL: `1=0` gave "Service not found", `1=1` created a lock, and
# `SLEEP()` delayed the response. This script posts those payloads and expects
# a plain rejection, no delay, and no new row.
#
# Prerequisites: DDEV running, waitlist enabled in the plugin settings.
# Usage (from the Craft project root):
#   bash plugins/craft-booked/tests/integration-live/array-id-injection.sh
#
set -uo pipefail
BASE="${BOOKED_BASE:-https://craft-plugin-dev.ddev.site}"
JAR="$(mktemp)"
EMAIL="array-id-210@example.test"
PASS=0; FAIL=0
ok(){ echo "  ✓ $1"; PASS=$((PASS+1)); }
bad(){ echo "  ✗ $1"; FAIL=$((FAIL+1)); }
q(){ ddev mysql -N -e "$1" 2>/dev/null; }
cleanup(){ q "DELETE FROM booked_waitlist WHERE userEmail='$EMAIL';" >/dev/null; rm -f "$JAR"; }
trap cleanup EXIT

CSRF=$(curl -sk -c "$JAR" -b "$JAR" -H 'Accept: application/json' "$BASE/actions/users/session-info" \
  | python3 -c 'import json,sys;print(json.load(sys.stdin)["csrfTokenValue"])')
DATE=$(python3 -c 'import datetime;print((datetime.date.today()+datetime.timedelta(days=10)).isoformat())')
LOCKS_BEFORE=$(q "SELECT COUNT(*) FROM booked_soft_locks;")

# post <action> <field=value>... → prints "<http code> <seconds> <body>"
post(){
  local action="$1"; shift
  local args=(--data-urlencode "CRAFT_CSRF_TOKEN=$CSRF")
  for kv in "$@"; do args+=(--data-urlencode "$kv"); done
  curl -sk -c "$JAR" -b "$JAR" -H 'Accept: application/json' -X POST \
    -w '\n%{http_code} %{time_total}' "$BASE/actions/booked/$action" "${args[@]}"
}
body(){ sed '$d' <<<"$1"; }
secs(){ tail -1 <<<"$1" | awk '{print $2}'; }
fast(){ python3 -c "import sys;sys.exit(0 if float('$1') < 1.5 else 1)"; }
rejected(){ python3 -c "import json,sys;d=json.loads(sys.argv[1]);sys.exit(0 if d.get('success') is False and 'token' not in d else 1)" "$1" 2>/dev/null; }

echo "════════ #210 array-ID injection ════════"

echo "── 1. slot/create-lock ──"
for payload in "serviceId[where]=1=1" "serviceId[where]=1=0" "serviceId[orderBy]=(SELECT SLEEP(2))" "serviceId[where]=1=1 AND SLEEP(2)" "serviceId[]=1"; do
  R=$(post slot/create-lock "date=$DATE" "startTime=10:00" "$payload")
  B=$(body "$R")
  rejected "$B" && grep -q 'Service not found' <<<"$B" && ok "$payload → rejected" || bad "$payload → $B"
  fast "$(secs "$R")" && ok "$payload → no delay ($(secs "$R")s)" || bad "$payload → took $(secs "$R")s"
done
[ "$(q "SELECT COUNT(*) FROM booked_soft_locks;")" = "$LOCKS_BEFORE" ] && ok "no soft lock created" || bad "a soft lock was created"

echo "── 2. waitlist/join-waitlist ──"
# The time-based submission limit (3 s on the dev site) applies per IP.
for payload in "serviceId[where]=1=1" "serviceId[where]=1=1 AND SLEEP(2)" "serviceId[]=1"; do
  sleep 4
  R=$(post waitlist/join-waitlist "userName=Array Probe" "userEmail=$EMAIL" "$payload")
  B=$(body "$R")
  rejected "$B" && grep -q 'Service not found' <<<"$B" && ok "$payload → rejected" || bad "$payload → $B"
  fast "$(secs "$R")" && ok "$payload → no delay ($(secs "$R")s)" || bad "$payload → took $(secs "$R")s"
done
[ "$(q "SELECT COUNT(*) FROM booked_waitlist WHERE userEmail='$EMAIL';")" = "0" ] && ok "no waitlist row created" || bad "a waitlist row was created"

echo "── 3. scalar IDs still work (no regression) ──"
SERVICE_ID=$(q "SELECT s.id FROM booked_services s JOIN elements e ON e.id=s.id WHERE e.enabled=1 AND e.dateDeleted IS NULL ORDER BY s.id LIMIT 1;")
sleep 4
R=$(post waitlist/join-waitlist "userName=Array Probe" "userEmail=$EMAIL" "serviceId=$SERVICE_ID")
grep -q '"success":true' <<<"$(body "$R")" && ok "join-waitlist with serviceId=$SERVICE_ID → accepted" || bad "join-waitlist with serviceId=$SERVICE_ID → $(body "$R")"
R=$(post slot/create-lock "date=$DATE" "startTime=10:00" "serviceId=$SERVICE_ID")
TOKEN=$(python3 -c "import json,sys;print(json.loads(sys.argv[1]).get('token',''))" "$(body "$R")" 2>/dev/null)
[ -n "$TOKEN" ] && ok "create-lock with serviceId=$SERVICE_ID → lock token" || bad "create-lock with serviceId=$SERVICE_ID → $(body "$R")"
[ -n "$TOKEN" ] && post slot/release-lock "token=$TOKEN" >/dev/null
R=$(post slot/create-lock "date=$DATE" "startTime=10:00" "serviceId=99999999")
grep -q 'Service not found' <<<"$(body "$R")" && ok "create-lock with an unknown ID → Service not found" || bad "unknown ID → $(body "$R")"

echo "════════ $PASS passed, $FAIL failed ════════"
[ "$FAIL" -eq 0 ]
