#!/bin/bash
# Tests for installer/templates/rswitch-monitor.sh (root cron, every 5 minutes).
#
# The monitor runs real commands on a live switch, so each scenario runs it against fake
# systemctl / supervisorctl / fs_cli / curl / top / free / df that only record how they
# were called. Why these cases (RG, 2026-12-04):
#   - a queue worker in its hourly self-restart (STARTING) made the old monitor run
#     `supervisorctl restart all`, restarting the engine mid-traffic: ringing calls were
#     charged 1 s;
#   - the monitor must never start or restart FreeSWITCH (a deliberate stop, e.g. a
#     rollback, would be undone) and must not touch Asterisk at all.
#
# Usage: installer/tests/test-rswitch-monitor.sh

set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
MONITOR="$HERE/../templates/rswitch-monitor.sh"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
FAILS=0

mkdir -p "$WORK/bin"
shim() { printf '#!/bin/bash\n%s\n' "$2" > "$WORK/bin/$1"; chmod +x "$WORK/bin/$1"; }
shim systemctl 'echo "systemctl $*" >> "$CALLS"
if [ "$1" = is-active ]; then svc="${@: -1}"; for d in $SHIM_INACTIVE; do [ "$d" = "$svc" ] && exit 3; done; exit 0; fi
exit 0'
shim supervisorctl 'echo "supervisorctl $*" >> "$CALLS"; [ "$1" = status ] && printf "%b" "$SHIM_SUP_STATUS"; exit 0'
shim fs_cli 'echo "fs_cli $*" >> "$CALLS"; echo "7 total."'
shim asterisk 'echo "asterisk $*" >> "$CALLS"'
shim curl 'echo "${SHIM_HTTP:-200}"'
shim top 'echo "%Cpu(s):  5.0 us,  2.0 sy"'
shim free 'echo "Mem: 1000 300 700"'
shim df 'echo "Filesystem 1K-blocks Used Available Use% Mounted"; echo "/dev/x 100 46 54 46% /"'

RUNNING='rswitch-api                      RUNNING   pid 1, uptime 1:00:00
rswitch-worker_00                RUNNING   pid 2, uptime 1:00:00
'

run() {  # run <name> ; uses SHIM_INACTIVE / SHIM_SUP_STATUS / SHIM_HTTP
    export CALLS="$WORK/$1.calls" RSWITCH_MONITOR_LOG="$WORK/$1.log" FS_CLI=fs_cli
    : > "$CALLS"
    PATH="$WORK/bin:$PATH" OUT="$(bash "$MONITOR" 2>&1)"
    printf '%s' "$OUT" > "$WORK/$1.out"
}
expect()    { grep -qE -- "$2" "$WORK/$1.calls" || { echo "FAIL [$1] expected call matching: $2"; FAILS=$((FAILS+1)); }; }
expect_no() { ! grep -qE -- "$2" "$WORK/$1.calls" || { echo "FAIL [$1] must not run: $(grep -E -- "$2" "$WORK/$1.calls" | sed -n 1p)"; FAILS=$((FAILS+1)); }; }
out_has()   { grep -qE -- "$2" "$WORK/$1.out" || { echo "FAIL [$1] output lacks: $2"; FAILS=$((FAILS+1)); }; }

# 1. A worker in its hourly self-restart is not an outage: restart nothing.
SHIM_INACTIVE="" SHIM_SUP_STATUS="${RUNNING}rswitch-worker_01                STARTING
" run worker_cycling
expect_no worker_cycling 'supervisorctl (restart|start|stop)'
expect_no worker_cycling 'systemctl (restart|start|stop)'

# 2. A program supervisor gave up on (FATAL) is started on its own — never "restart all".
SHIM_INACTIVE="" SHIM_SUP_STATUS="${RUNNING}rswitch-celery                   FATAL     Exited too quickly
" run fatal_program
expect fatal_program 'supervisorctl start rswitch-celery$'
expect_no fatal_program 'supervisorctl restart'
out_has fatal_program 'rswitch-celery'

# 3. FreeSWITCH down: alert only. Never start/restart it.
SHIM_INACTIVE="freeswitch" SHIM_SUP_STATUS="$RUNNING" run fs_down
expect_no fs_down 'systemctl (restart|start) freeswitch'
out_has fs_down 'FREESWITCH.*DOWN'

# 4. A dead web/database service is still restarted (it is already broken).
SHIM_INACTIVE="nginx" SHIM_SUP_STATUS="$RUNNING" run nginx_down
expect nginx_down 'systemctl restart nginx$'

# 5. Asterisk is gone: never checked, started or queried.
SHIM_INACTIVE="" SHIM_SUP_STATUS="$RUNNING" run healthy
expect_no healthy 'asterisk'
expect healthy 'fs_cli -x show calls count'
grep -q 'Calls:7' "$WORK/healthy.log" || { echo "FAIL [healthy] log lacks Calls:7"; FAILS=$((FAILS+1)); }
[ -s "$WORK/healthy.out" ] && { echo "FAIL [healthy] printed output (cron mail) when all is well"; FAILS=$((FAILS+1)); }

if [ "$FAILS" -eq 0 ]; then echo "rswitch-monitor: all scenarios passed"; else echo "rswitch-monitor: $FAILS failure(s)"; exit 1; fi
