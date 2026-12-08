#!/usr/bin/env bash
# End-to-end: the media watchdog (python-services/monitoring/media_watchdog.py)
# against real calls through the Docker FreeSWITCH.
#
#   ./vendor/bin/sail up -d && docker/sipp/run-media-watchdog.sh
#
# A phone calls a carrier through FreeSWITCH. The "silent" phone sends no RTP at
# all (uac_call.xml without its rtp_stream), as RG's dialler does on abandoned
# calls; the carrier keeps streaming. The watchdog runs inside python-api with a
# 20 s window (production: 300 s) so it acts long before FreeSWITCH's own 120 s
# rtp-timeout. Assertions read FreeSWITCH and call_records, not exit codes.
set -uo pipefail
cd "$(dirname "$0")/../.."
dc() { docker compose "$@" 2>/dev/null; }
NET=rswitch_sail
IMG=rswitch/sipp:test
WD="--window 20 --interval 5"
PASS=0
FAIL=0
RESULTS=()
ip_of() { docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$1"; }
sql() { dc exec -T -e Q="$1" mysql sh -c 'mysql -usail -p"$MYSQL_PASSWORD" rswitch -N -e "$Q"' | tr -d '\r'; }
fixture() { dc exec -T laravel.test php docker/sipp/e2e_fixture.php "$@"; }
fs() { dc exec -T freeswitch fs_cli -x "$1" | tr -d '\r'; }
live_calls() { fs 'show calls count' | grep -oE '^[0-9]+'; }
answered() { fs 'show calls as json' | python3 -c 'import json,sys; r=json.load(sys.stdin).get("rows") or []; print(sum(1 for c in r if c.get("callstate")=="ACTIVE" and c.get("b_callstate")=="ACTIVE"))' 2>/dev/null; }
latest() { sql "SELECT $1 FROM call_records WHERE user_id=$CLIENT_ID AND call_start >= NOW() - INTERVAL 1 HOUR ORDER BY id DESC LIMIT 1"; }
check() { # check "<scenario>" "<description>" <expected> <actual> [detail]
  local detail=${5:+ [$5]}
  if [ "$3" = "$4" ]; then
    PASS=$((PASS + 1)); RESULTS+=("PASS  $1: $2$detail")
  else
    FAIL=$((FAIL + 1)); RESULTS+=("FAIL  $1: $2 (expected '$3', got '$4')$detail")
  fi
}
cleanup() {
  dc exec -T python-api pkill -f monitoring.media_watchdog >/dev/null 2>&1
  fs 'hupall NORMAL_CLEARING' >/dev/null
  fixture down >/dev/null 2>&1
  docker rm -f e2e-carrier e2e-carrier503 e2e-phone >/dev/null 2>&1
}
trap cleanup EXIT

# watchdog <seconds> [--enforce]: run it in the engine container, log to /tmp/wd.log there.
watchdog() { dc exec -d python-api sh -c "python -m monitoring.media_watchdog $WD --run-for $1 ${2:-} > /tmp/wd.log 2>&1"; }
wdlog() { dc exec -T python-api cat /tmp/wd.log | tr -d '\r'; }
# place silent|talking: carrier answers and streams; the phone streams only when talking.
place() {
  local scen=/scenarios/uac_call.xml
  [ "$1" = silent ] && scen=/tmp/uac_call_silent.xml
  docker exec -d e2e-carrier sipp -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 1000s
  docker exec -d e2e-phone sipp -sf "$scen" -s 99912345 -key caller "$SIP_A" -au "$SIP_A" \
    -ap "$SIP_A_PW" -d 300000 -m 1 -timeout 1000s "$FS_IP:5060"
  for _ in $(seq 1 30); do [ "$(answered)" = 1 ] && return 0; sleep 0.5; done
  return 1
}
end_all() {
  dc exec -T python-api pkill -f monitoring.media_watchdog >/dev/null 2>&1
  fs 'hupall NORMAL_CLEARING' >/dev/null
  docker exec e2e-phone pkill sipp >/dev/null 2>&1
  docker exec e2e-carrier pkill sipp >/dev/null 2>&1
  for _ in $(seq 1 20); do [ "$(live_calls)" = 0 ] && break; sleep 0.5; done
  sleep 1
}

docker rm -f e2e-carrier e2e-carrier503 e2e-phone >/dev/null 2>&1
fs 'hupall NORMAL_CLEARING' >/dev/null
sleep 1
check setup "no calls left over from earlier runs" "0" "$(live_calls)"
for c in e2e-carrier e2e-carrier503 e2e-phone; do
  docker run -d --name "$c" --network "$NET" --entrypoint sleep "$IMG" infinity >/dev/null
done
docker exec e2e-phone sh -c "sed '/rtp_stream/d' /scenarios/uac_call.xml > /tmp/uac_call_silent.xml"
FS_IP=$(ip_of rswitch-freeswitch-1)
eval "$(fixture up "$(ip_of e2e-carrier)" "$(ip_of e2e-carrier503)")" || { echo "fixture up failed"; exit 1; }
fixture balance 100000 >/dev/null
sleep 2
docker exec e2e-phone sipp -sf /scenarios/uac_register.xml -s "$SIP_A" -au "$SIP_A" -ap "$SIP_A_PW" \
  -p 5070 -m 1 -timeout 15s "$FS_IP:5060" >/dev/null 2>&1
check setup "silent scenario has no rtp_stream" "0" "$(docker exec e2e-phone grep -c rtp_stream /tmp/uac_call_silent.xml)"

# --- 1. log only: a silent call is reported, not cut -------------------------------------
check log-only "silent call answered" "0" "$(place silent; echo $?)"
watchdog 32
sleep 35
check log-only "call still up after the window" "1" "$(answered)"
check log-only "reported as WOULD CUT (caller side)" "1" "$(wdlog | grep -c 'WOULD CUT.*caller side')"
end_all

# --- 2. enforce: a talking call is left alone ---------------------------------------------
check talking "talking call answered" "0" "$(place talking; echo $?)"
watchdog 32 --enforce
sleep 35
check talking "call still up after the window" "1" "$(answered)"
check talking "nothing cut" "0" "$(wdlog | grep -c 'CUT')"
end_all

# --- 3. enforce: a silent call is hung up -------------------------------------------------
check silent "silent call answered" "0" "$(place silent; echo $?)"
START=$(date +%s)
watchdog 50 --enforce
for _ in $(seq 1 100); do [ "$(live_calls)" = 0 ] && break; sleep 0.5; done
TOOK=$(( $(date +%s) - START ))
check silent "call hung up by the watchdog" "0" "$(live_calls)" "after ${TOOK}s"
check silent "well before FreeSWITCH's own 120 s rtp-timeout" "1" "$([ "$TOOK" -lt 60 ] && echo 1 || echo 0)" "${TOOK}s"
check silent "logged as CUT (caller side)" "1" "$(wdlog | grep -c '^.* CUT .*caller side')"
for _ in $(seq 1 30); do [ "$(latest status)" != "in_progress" ] && break; sleep 0.5; done
CDR=$(latest "CONCAT_WS(' ', status, disposition, billsec, hangup_cause)")
check silent "CDR closed and answered" "1" "$(echo "$CDR" | grep -cE '^(charged|completed) ANSWERED')" "$CDR"
check silent "CDR says why: MEDIA_TIMEOUT" "MEDIA_TIMEOUT" "$(latest hangup_cause)"
end_all

echo
printf '%s\n' "${RESULTS[@]}"
echo "passed=$PASS failed=$FAIL"
[ "$FAIL" = 0 ]
