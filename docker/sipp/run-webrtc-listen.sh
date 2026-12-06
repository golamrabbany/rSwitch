#!/usr/bin/env bash
# End-to-end WebRTC live listening: headless Chromium listens to a real call.
#
#   ./vendor/bin/sail up -d && docker/sipp/run-webrtc-listen.sh
#
# A SIPp phone calls a SIPp carrier through FreeSWITCH (tone both ways, ~15 min max),
# the super admin's Active Calls page runs in mcr.microsoft.com/playwright behind a
# throwaway nginx that mirrors RG's /listen-sip + auth_request, and listens over
# WebRTC. docker/webrtc-test/listen.mjs asserts the browser side (audio, signalling,
# limit, lifecycle); this script asserts the rest (nginx auth, the internal profile,
# the directory request on the wire, audit rows, the carrier, an abruptly killed
# browser). Exit 0 only if every assertion passes. Needs internet for npm and the
# JsSIP CDN (the page loads JsSIP from jsdelivr with SRI, as in production).
set -uo pipefail
cd "$(dirname "$0")/../.."

dc() { docker compose "$@" 2>/dev/null; }
NET=rswitch_sail
IMG=rswitch/sipp:test
PW_IMG=mcr.microsoft.com/playwright:v1.49.1-noble
PASS=0
FAIL=0
RESULTS=()
SURVIVE_S=${SURVIVE_S:-155}   # how long the page's listen is held (must outlast a 120 s session timer)
CONTAINERS="e2e-carrier e2e-carrier503 e2e-phone e2e-nginx e2e-pw e2e-pw-kill e2e-sniff"

ip_of() { docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$1"; }
sql() { dc exec -T -e Q="$1" mysql sh -c 'mysql -usail -p"$MYSQL_PASSWORD" rswitch -N -e "$Q"' 2>/dev/null | tr -d '\r'; }
fixture() { dc exec -T laravel.test php docker/sipp/e2e_fixture.php "$@"; }
admin() { dc exec -T laravel.test php docker/webrtc-test/admin.php "$@" | tr -d '\r'; }
fs() { dc exec -T freeswitch fs_cli -x "$1" | tr -d '\r'; }
limit_usage() { fs 'limit_usage hash webrtc_listen global' | tr -dc '0-9'; }
in_laravel() { dc exec -T laravel.test "$@" | tr -d '\r'; }
active_calls() { in_laravel curl -s http://python-api:8000/api/active-calls; }
jq_py() { python3 -c "import json,sys; d=json.loads(sys.argv[1] or '{}'); print($2)" "$1" 2>/dev/null; }

check() { # check "<group>" "<description>" <expected> <actual> [detail]
  local detail=${5:+ [$5]}
  if [ "$3" = "$4" ]; then
    PASS=$((PASS + 1)); RESULTS+=("PASS  $1: $2$detail")
  else
    FAIL=$((FAIL + 1)); RESULTS+=("FAIL  $1: $2 (expected '$3', got '$4')$detail")
  fi
}

SETTING_BEFORE=""
SESSION_ID=""
cleanup() {
  # The test call (and its listeners) must not outlive the SIPp containers.
  fs 'hupall MANAGER_REQUEST sip_from_user 7770001' >/dev/null 2>&1
  [ -n "$SESSION_ID" ] && admin logout "$SESSION_ID" >/dev/null 2>&1
  [ -n "$SETTING_BEFORE" ] && admin setting "$SETTING_BEFORE" >/dev/null 2>&1
  fixture down >/dev/null 2>&1
  docker rm -f $CONTAINERS >/dev/null 2>&1
}
trap cleanup EXIT

# --- setup ------------------------------------------------------------------------
cleanup
if ! dc exec -T freeswitch test -d /etc/freeswitch/sip_profiles/external; then
  echo "FreeSWITCH cannot see its gateway directory; run: docker compose restart freeswitch" >&2
  exit 2
fi
# artisan serve hands the web server only .env, not the container environment.
if ! grep -q '^LISTEN_TOKEN_SECRET=..*' .env || ! grep -q '^PYTHON_API_URL=..*' .env; then
  echo ".env needs LISTEN_TOKEN_SECRET (= the python-api one, default change-me-token) and PYTHON_API_URL=http://python-api:8000" >&2
  exit 2
fi
if ! fs 'sofia status profile webrtc' | grep -q 'WS-BIND-URL.*:5066'; then
  echo "FreeSWITCH webrtc profile is not listening on 5066" >&2
  exit 2
fi
for c in e2e-carrier e2e-carrier503 e2e-phone; do
  docker run -d --name "$c" --network "$NET" --entrypoint sleep "$IMG" infinity >/dev/null
done
docker run -d --name e2e-nginx --network "$NET" \
  -v "$PWD/docker/webrtc-test/nginx.conf:/etc/nginx/conf.d/default.conf:ro" nginx:alpine >/dev/null
CARRIER_IP=$(ip_of e2e-carrier)
FS_IP=$(ip_of rswitch-freeswitch-1)
FS_DOMAIN=$(dc exec -T python-api printenv FS_DOMAIN | tr -d '\r')
eval "$(fixture up "$CARRIER_IP" "$(ip_of e2e-carrier503)")" || { echo "fixture up failed"; exit 1; }
fixture balance 100000
SETTING_BEFORE=$(admin setting)
admin setting 1 >/dev/null
eval "$(admin session)"
COOKIE="$COOKIE_NAME=$COOKIE_VALUE"
sleep 2
echo "carrier=$CARRIER_IP freeswitch=$FS_IP domain=$FS_DOMAIN client=$CLIENT_ID admin=$ADMIN_ID setting_before=$SETTING_BEFORE"

# --- nginx /listen-sip in front of the WebSocket ---------------------------------------
ws_status() { # ws_status [cookie] -> HTTP status of a WebSocket upgrade to /listen-sip
  in_laravel curl -s -o /dev/null -w '%{http_code}' --max-time 3 ${1:+-H "Cookie: $1"} \
    -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' \
    -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' -H 'Sec-WebSocket-Protocol: sip' \
    http://e2e-nginx/listen-sip
}
check nginx "guest upgrade to /listen-sip refused" "401" "$(ws_status)"
check nginx "super admin upgrade to /listen-sip switches protocols" "101" "$(ws_status "$COOKIE")"
admin setting 0 >/dev/null
check nginx "switch off: super admin refused" "403" "$(ws_status "$COOKIE")"
admin setting 1 >/dev/null

# --- the phone registers on internal, then holds a call with the carrier ----------------
docker exec e2e-phone sipp -sf /scenarios/uac_register.xml -s "$SIP_A" -au "$SIP_A" -ap "$SIP_A_PW" \
  -p 5070 -m 1 -timeout 15s "$FS_IP:5060" >/dev/null 2>&1
check 3 "phone registered on internal (its user is now in FreeSWITCH's cache)" "1" \
  "$(fs 'sofia status profile internal reg' | grep -c "User:.*$SIP_A@")"
docker exec -d e2e-carrier sipp -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 1000s \
  -trace_msg -message_file /tmp/carrier.log
docker exec -d e2e-phone sipp -sf /scenarios/uac_call.xml -s 99912345 -key caller "$SIP_A" \
  -au "$SIP_A" -ap "$SIP_A_PW" -d 900000 -m 1 -timeout 1000s "$FS_IP:5060"
for _ in $(seq 1 30); do
  [ "$(jq_py "$(active_calls)" "d['calls'][0]['state'] if d['calls'] else ''")" = "answered" ] && break
  sleep 0.5
done
LINKED=$(jq_py "$(active_calls)" "d['calls'][0]['linked_id'] if d['calls'] else ''")
check setup "call answered and live" "1" "$([ -n "$LINKED" ] && echo 1 || echo 0)" "linked_id=$LINKED"

# --- (f) a listen credential on the internal profile (5060) -------------------------------
TOKEN=$(admin token "$LINKED")
CRED=$(in_laravel curl -s -X POST -H 'Content-Type: application/json' -d "{\"token\":\"$TOKEN\"}" \
  http://python-api:8000/api/webrtc-listen/credential)
WL_F=$(jq_py "$CRED" "d['user']"); WL_F_PW=$(jq_py "$CRED" "d['password']")
check 3 "engine mints a wl- credential for a valid token" "1" "$([[ "$WL_F" =~ ^wl-[0-9a-f]{16}$ ]] && echo 1 || echo 0)" "$WL_F"
check 3 "engine refuses a forged token" "401" \
  "$(in_laravel curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' \
      -d '{"token":"eyJ4IjoxfQ.forged"}' http://python-api:8000/api/webrtc-listen/credential)"
docker exec e2e-phone sh -c "rm -f /tmp/f*.log; \
  sipp -sf /scenarios/uac_register.xml -s $WL_F -au $WL_F -ap $WL_F_PW -p 5074 -m 1 -timeout 8s \
    -trace_msg -message_file /tmp/freg.log $FS_IP:5060 >/dev/null 2>&1; \
  sipp -sf /scenarios/uac_call_fail.xml -s 99912345 -key caller $WL_F -au $WL_F -ap $WL_F_PW -p 5076 -m 1 -timeout 8s \
    -trace_msg -message_file /tmp/finv.log $FS_IP:5060 >/dev/null 2>&1"
got_403() { docker exec e2e-phone sh -c "grep -q '^SIP/2.0 403' $1 && ! grep -q '^SIP/2.0 200' $1" && echo 1 || echo 0; }
check 3 "(f) wl- credential REGISTER on internal -> 403" "1" "$(got_403 /tmp/freg.log)"
check 3 "(f) wl- credential INVITE on internal -> 403" "1" "$(got_403 /tmp/finv.log)"
check 3 "(f) the internal profile did not consume it (still in Redis)" "1" \
  "$(dc exec -T redis redis-cli EXISTS "rswitch:webrtc_listen:$WL_F" | tr -d '\r')"

# --- the browser ---------------------------------------------------------------------
# Watch the engine's side of the wire for FreeSWITCH's directory lookups of wl- users.
docker run -d --name e2e-sniff --net container:rswitch-python-api-1 \
  -v "$PWD/docker/webrtc-test/sniff_directory.py:/sniff.py:ro" --entrypoint python \
  rswitch/python-api:1.0 -u /sniff.py 900 >/dev/null
sleep 1
pw_run() { # pw_run <name> <mode> [docker run flags...]
  local name=$1 mode=$2; shift 2
  docker run "$@" --name "$name" --network "$NET" --init \
    -v "$PWD/docker/webrtc-test:/work" -v rswitch-webrtc-test-node-modules:/work/node_modules -w /work \
    -e MODE="$mode" -e BASE=http://e2e-nginx -e COOKIE_NAME="$COOKIE_NAME" -e COOKIE_VALUE="$COOKIE_VALUE" \
    -e SURVIVE_S="$SURVIVE_S" -e FS_DOMAIN="$FS_DOMAIN" -e SIP_USER="$SIP_A" -e SIP_PW="$SIP_A_PW" \
    -e ENDED_USER="$ENDED_USER" -e ENDED_PW="$ENDED_PW" \
    -e ESL_PW="$(dc exec -T python-api printenv FS_ESL_PASSWORD | tr -d '\r')" \
    "$PW_IMG" sh -c 'npm install --no-audit --no-fund --no-update-notifier --loglevel=error >/dev/null 2>&1 && node listen.mjs'
}
# A listen credential whose target call does not exist (ended): the dialplan must
# refuse it before answer. Seeded the way the engine mints one (monitoring/webrtc_listen.py).
ENDED_USER="wl-$(openssl rand -hex 8)"; ENDED_PW=$(openssl rand -hex 32)
dc exec -T redis redis-cli SET "rswitch:webrtc_listen:$ENDED_USER" \
  "{\"password\": \"$ENDED_PW\", \"target_uuid\": \"$(python3 -c 'import uuid; print(uuid.uuid4())')\", \"admin_id\": $ADMIN_ID, \"linked_id\": \"e2e-ended\"}" \
  EX 900 >/dev/null
PW_OUT=$(mktemp)
pw_run e2e-pw main 2>&1 | tee "$PW_OUT"
PW_RC=${PIPESTATUS[0]}
while read -r status rest; do
  [ "$status" = PASS ] && { PASS=$((PASS + 1)); RESULTS+=("PASS  browser $rest"); }
  [ "$status" = FAIL ] && { FAIL=$((FAIL + 1)); RESULTS+=("FAIL  browser $rest"); }
done < <(grep -E '^(PASS|FAIL) ' "$PW_OUT")
grep -q '^RESULT ' "$PW_OUT" || { FAIL=$((FAIL + 1)); RESULTS+=("FAIL  browser: listen.mjs did not finish (rc=$PW_RC)"); }
PAGE_WL=$(awk '/^PAGE_WL_USER /{print $2}' "$PW_OUT")

# --- 1. the directory request carried the webrtc profile and the listen domain ------------
DIR_LINE=$(docker logs e2e-sniff 2>&1 | grep "^DIRECTORY user=$PAGE_WL " | sed -n 1p)
check 1 "directory lookup of the page's wl- user: sip_profile=webrtc, domain=listen.$FS_DOMAIN" "1" \
  "$(echo "$DIR_LINE" | grep -q "domain=listen.$FS_DOMAIN sip_profile=webrtc" && echo 1 || echo 0)" "$DIR_LINE"
check 1 "no wl- directory lookup ever came from another profile" "0" \
  "$(docker logs e2e-sniff 2>&1 | grep '^DIRECTORY' | grep -vc 'sip_profile=webrtc')"

# --- 5. audit rows ------------------------------------------------------------------------
audit_count() { sql "SELECT COUNT(*) FROM audit_logs WHERE action='$1' AND created_at >= NOW() - INTERVAL 1 HOUR AND JSON_UNQUOTE(JSON_EXTRACT(new_values,'$.wl_user'))='$2'"; }
for _ in $(seq 1 10); do [ "$(audit_count call.listen.stop "$PAGE_WL")" = "1" ] && break; sleep 0.5; done
check 5 "(c) audit call.listen.request (Laravel) for $PAGE_WL" "1" "$(audit_count call.listen.request "$PAGE_WL")"
check 5 "(c) audit call.listen.start (engine) for $PAGE_WL" "1" "$(audit_count call.listen.start "$PAGE_WL")"
check 5 "(c) audit call.listen.stop (engine) for $PAGE_WL" "1" "$(audit_count call.listen.stop "$PAGE_WL")"
STOP_ROW=$(sql "SELECT CONCAT(user_id,' ',new_values) FROM audit_logs WHERE action='call.listen.stop' AND created_at >= NOW() - INTERVAL 1 HOUR AND JSON_UNQUOTE(JSON_EXTRACT(new_values,'$.wl_user'))='$PAGE_WL'")
check 5 "stop row: the super admin, the call, a duration >= $((SURVIVE_S - 5)) s" "1" \
  "$(python3 -c "import sys,json; u,j=sys.argv[1].split(' ',1); d=json.loads(j); print(1 if u=='$ADMIN_ID' and d.get('duration_seconds',0)>=$SURVIVE_S-5 and d.get('linked_id')=='$LINKED' else 0)" "$STOP_ROW" 2>/dev/null)" "$STOP_ROW"
check 5 "listen audit rows exist (the password check below is not vacuous)" "1" \
  "$([ "$(sql "SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'call.listen.%' AND created_at >= NOW() - INTERVAL 1 HOUR")" -gt 0 ] && echo 1 || echo 0)"
check 5 "the password is never written to a listen audit row" "0" \
  "$(sql "SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'call.listen.%' AND created_at >= NOW() - INTERVAL 1 HOUR AND (new_values LIKE '%password%' OR new_values LIKE '%$ENDED_PW%')")"
check 5 "the refused listen of an ended call was never audited as started" "0" "$(audit_count call.listen.start "$ENDED_USER")"

# --- (g) the carrier saw one INVITE only ---------------------------------------------------
check 3 "(g)/(f) carrier received exactly one INVITE (the real call)" "1" \
  "$(docker exec e2e-carrier sh -c "grep -c '^INVITE sip:' /tmp/carrier.log")"

# --- 4. a browser that vanishes without BYE --------------------------------------------------
[ -n "$PAGE_WL" ] && pw_run e2e-pw-kill kill -d >/dev/null
[ -n "$PAGE_WL" ] && for _ in $(seq 1 120); do docker logs e2e-pw-kill 2>&1 | grep -q '^LIVE ' && break; sleep 1; done
KILL_WL=$(docker logs e2e-pw-kill 2>&1 | awk '/^LIVE /{print $2}')
check 4 "kill test: listener live" "1" "$([ -n "$KILL_WL" ] && limit_usage || echo none)" "$KILL_WL"
[ -z "$KILL_WL" ] && docker logs e2e-pw-kill 2>&1 | grep -E '^(INFO|FAIL)' | sed 's/^/  kill: /'
docker network disconnect -f "$NET" e2e-pw-kill >/dev/null 2>&1   # no FIN, no BYE: it just goes silent
docker kill e2e-pw-kill >/dev/null 2>&1
KILLED_AT=$(date +%s)
RELEASED=""
[ -n "$KILL_WL" ] && for _ in $(seq 1 120); do
  [ "$(limit_usage)" = "0" ] && { RELEASED=$(( $(date +%s) - KILLED_AT )); break; }
  sleep 2
done
echo "INFO  slot released ${RELEASED:-never (>240 s)} s after the browser vanished"
KILL_HANGUP=$(dc exec -T freeswitch sh -c "grep -F 'Hangup sofia/webrtc/$KILL_WL@' /var/log/freeswitch/freeswitch.log | tail -n 1" | tr -d '\r' | grep -o '[a-z_]*\.c:[0-9]* Hangup.*')
echo "INFO  vanished browser's hangup: ${KILL_HANGUP:-none}"
check 4 "vanished browser hung up by FreeSWITCH itself (no BYE from it, no manager kill)" "1" \
  "$([ -n "$KILL_HANGUP" ] && ! echo "$KILL_HANGUP" | grep -q 'MANAGER_REQUEST' && echo 1 || echo 0)" "$KILL_HANGUP"
# FreeSWITCH (not the refresher) hangs up ~140 s after the dialog's last refresh
# (session-timeout 120 + sofia's grace); JsSIP refreshes every 60 s, so a vanished
# browser's slot comes back 80-140 s later. Killed right after answering: ~140 s.
check 4 "vanished browser's slot freed within the session-timer window (<= 150 s)" "1" \
  "$([ -n "$RELEASED" ] && [ "$RELEASED" -le 150 ] && echo 1 || echo 0)" "released after ${RELEASED:-never} s"
for _ in $(seq 1 10); do [ "$(audit_count call.listen.stop "$KILL_WL")" = "1" ] && break; sleep 0.5; done
check 5 "vanished browser's listen audited as stopped" "1" "$(audit_count call.listen.stop "$KILL_WL")"

# --- the call itself was never touched -----------------------------------------------------
check setup "the listened call is still up, alone, after everything" "1" "$(jq_py "$(active_calls)" "len(d['calls'])")"

# --- report --------------------------------------------------------------------------------
echo
printf '%s\n' "${RESULTS[@]}"
echo "passed=$PASS failed=$FAIL"
rm -f "$PW_OUT"
[ "$FAIL" -eq 0 ]
