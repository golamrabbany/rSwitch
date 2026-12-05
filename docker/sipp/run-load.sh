#!/usr/bin/env bash
# Local step load test: phone (SIPp UAC) -> FreeSWITCH -> engine -> carrier (SIPp UAS,
# answers after 2 s), against the Docker stack only - never a live server.
#
#   docker/sipp/run-load.sh <calls_per_second> <calls> <talk_ms> <outdir>
#   e.g. docker/sipp/run-load.sh 30 900 10000 /tmp/load30
#
# Every 2 s it samples FreeSWITCH channels, the test client's CDRs and, when py-spy is
# installed in python-api (pip install py-spy), the engine's main-thread stack: a
# frozen engine shows the same stack in every sample (5 Dec 2026: Celery's result
# subscribe froze every call for ~110 s at 20 calls/s). Results: <outdir>/cdr_summary
# (disposition, status, calls, avg/max duration, avg billsec), samples.log, stacks.log.
# Uses the e2e fixture tenant (removed and recreated at the start; remove it after
# with: docker compose exec laravel.test php docker/sipp/e2e_fixture.php down).
set -uo pipefail
cd "$(dirname "$0")/../.."
CPS=$1; N=$2; TALK=$3; OUT=$4; mkdir -p "$OUT"
dc() { docker compose "$@" 2>/dev/null; }
sql() { dc exec -T -e Q="$1" mysql sh -c 'mysql -usail -p"$MYSQL_PASSWORD" rswitch -N -e "$Q"' 2>/dev/null | tr -d '\r'; }
fs() { dc exec -T freeswitch fs_cli -x "$1" 2>/dev/null | tr -d '\r'; }
ip_of() { docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$1"; }
docker rm -f lt-carrier lt-phone >/dev/null 2>&1
dc exec -T laravel.test php docker/sipp/e2e_fixture.php down >/dev/null 2>&1
for c in lt-carrier lt-phone; do docker run -d --name $c --network rswitch_sail --entrypoint sleep rswitch/sipp:test infinity >/dev/null; done
CARRIER=$(ip_of lt-carrier); FS_IP=$(ip_of rswitch-freeswitch-1)
# The uvicorn worker (a multiprocessing child under --reload), for py-spy.
ENGINE_PID=$(dc exec -T python-api sh -c 'for p in /proc/[0-9]*; do case "$(tr "\0" " " < $p/cmdline 2>/dev/null)" in *spawn_main*) echo ${p#/proc/};; esac; done' | tr -d '\r' | sed -n 1p)
eval "$(dc exec -T laravel.test php docker/sipp/e2e_fixture.php up "$CARRIER" "$CARRIER")"
sleep 3
echo "client=$CLIENT_ID carrier=$CARRIER fs=$FS_IP  cps=$CPS calls=$N talk=${TALK}ms" | tee "$OUT/info"
T0=$(sql 'SELECT NOW()')
docker exec -d lt-carrier sipp -nostdin -sf /scenarios/uas_answer.xml -p 5060 -m $N -timeout 600s -trace_stat -stf /tmp/uas.csv -fd 2
docker exec -d lt-phone sipp -nostdin -sf /scenarios/uac_call.xml -s 99912345 -au "$SIP_A" -ap "$SIP_A_PW" -key caller "$SIP_A" \
  -r $CPS -m $N -d $TALK -l 100000 -timeout 600s -trace_stat -stf /tmp/uac.csv -fd 2 -trace_err -error_file /tmp/uac_err.log "$FS_IP:5060"
# sample every 2 s: FS sessions, engine stack, pool, CDRs
end=$(( $(date +%s) + N / CPS + 60 + TALK/1000 ))
while [ "$(date +%s)" -lt "$end" ]; do
  ts=$(date +%T)
  sess=$(fs 'show channels count' | grep -oE '^[0-9]+')
  cdr=$(sql "SELECT COUNT(*), SUM(status='in_progress'), SUM(billsec>0) FROM call_records WHERE user_id=$CLIENT_ID AND call_start >= '$T0'")
  echo "$ts channels=$sess cdr(total,inprog,answered)=$cdr" >> "$OUT/samples.log"
  dc exec -T python-api py-spy dump --pid "$ENGINE_PID" 2>/dev/null | sed -n '/MainThread/,/^$/p' | sed -n 2,14p | sed "s/^/$ts /" >> "$OUT/stacks.log"
  docker top lt-phone 2>/dev/null | grep -q 'sipp ' || { [ "${done_at:-}" ] || done_at=$(date +%s); }
  [ "${done_at:-}" ] && [ $(( $(date +%s) - done_at )) -gt 20 ] && break
  sleep 2
done
docker exec lt-phone sh -c 'tail -n1 /tmp/uac.csv' > "$OUT/uac_last.csv" 2>/dev/null; docker exec lt-phone sh -c 'head -n1 /tmp/uac.csv' > "$OUT/uac_head.csv" 2>/dev/null
docker exec lt-phone sh -c 'sort /tmp/uac_err.log | uniq -c | sort -rn | sed -n 1,5p' > "$OUT/uac_err" 2>/dev/null
sql "SELECT disposition, status, COUNT(*), ROUND(AVG(duration)), MAX(duration), AVG(billsec) FROM call_records WHERE user_id=$CLIENT_ID AND call_start >= '$T0' GROUP BY 1,2" > "$OUT/cdr_summary"
fs 'show channels count' > "$OUT/fs_left"
dc logs --since 15m python-api 2>/dev/null | grep -vE "ESL call: script|INFO" | sed -n 1,60p > "$OUT/engine_errors.log"
echo "CLIENT_ID=$CLIENT_ID T0='$T0'" > "$OUT/env"
