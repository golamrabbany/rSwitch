#!/bin/bash
# rSwitch Server Monitor — runs every 5 minutes via cron (root).
# Checks CPU, RAM, disk, services, supervisor programs, FreeSWITCH and the Python API.
# Prints only when something needs attention (cron mail / logger); logs every run.
#
# What it may restart, and why so little (RG, 2026-12-04):
#   - nginx / php-fpm / mysql / redis: only when systemd says the service is DOWN —
#     it is already broken, so a restart cannot make things worse.
#   - supervisor programs: only one that supervisor itself gave up on (FATAL), by name.
#     Supervisor restarts crashed programs on its own; the Laravel queue workers also
#     exit every hour by design (--max-time). The old `supervisorctl restart all` on
#     "anything not RUNNING" caught a worker mid-respawn and restarted the call-control
#     engine under traffic — every ringing call was charged 1 s.
#   - FreeSWITCH: NEVER. A stopped switch may be deliberate (maintenance, rollback);
#     restarting it drops every call. It is reported only.

LOG=${RSWITCH_MONITOR_LOG:-/var/log/rswitch-monitor.log}
FS_CLI=${FS_CLI:-/usr/local/freeswitch/bin/fs_cli}
PHP_FPM=${PHP_FPM_SERVICE:-php8.3-fpm}
TIMESTAMP=$(date '+%Y-%m-%d %H:%M:%S')
ALERTS=""

CPU_WARN=80
RAM_WARN=85
DISK_WARN=85

# ── CPU / RAM / Disk ──
CPU_USAGE=$(top -bn1 | grep 'Cpu(s)' | awk '{print int($2 + $4)}')
[ "${CPU_USAGE:-0}" -gt "$CPU_WARN" ] && ALERTS+="[CPU] Usage at ${CPU_USAGE}% (threshold: ${CPU_WARN}%)\n"
RAM_USAGE=$(free | grep Mem | awk '{print int($3/$2 * 100)}')
[ "${RAM_USAGE:-0}" -gt "$RAM_WARN" ] && ALERTS+="[RAM] Usage at ${RAM_USAGE}% (threshold: ${RAM_WARN}%)\n"
DISK_USAGE=$(df / | tail -1 | awk '{print int($5)}')
[ "${DISK_USAGE:-0}" -gt "$DISK_WARN" ] && ALERTS+="[DISK] Usage at ${DISK_USAGE}% (threshold: ${DISK_WARN}%)\n"

# ── Web / database services: restart only when actually down ──
for SVC in nginx "$PHP_FPM" mysql redis-server; do
    if ! systemctl is-active --quiet "$SVC" 2>/dev/null; then
        ALERTS+="[SERVICE] ${SVC} is DOWN — restarting\n"
        systemctl restart "$SVC" 2>/dev/null
        if systemctl is-active --quiet "$SVC" 2>/dev/null; then
            ALERTS+="[SERVICE] ${SVC} restarted OK\n"
        fi
    fi
done

# ── Supervisor: start only programs supervisor gave up on ──
FATAL=$(supervisorctl status 2>/dev/null | awk '$2 == "FATAL" {print $1}')
for PROG in $FATAL; do
    ALERTS+="[SUPERVISOR] ${PROG} is FATAL — starting it\n"
    supervisorctl start "$PROG" >/dev/null 2>&1
done

# ── FreeSWITCH: report only, never restart ──
ACTIVE_CALLS=0
if systemctl is-active --quiet freeswitch 2>/dev/null; then
    # "show calls count" prints "<N> total."
    ACTIVE_CALLS=$("$FS_CLI" -x 'show calls count' 2>/dev/null | awk '/total/ {print $1}')
else
    ALERTS+="[FREESWITCH] FreeSWITCH is DOWN — not restarting automatically (calls cannot be made)\n"
fi

# ── Python API ──
HTTP_CODE=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8001/api/health 2>/dev/null)
if [ "$HTTP_CODE" != "200" ]; then
    ALERTS+="[PYTHON-API] Health check HTTP ${HTTP_CODE}\n"
fi

echo "[$TIMESTAMP] CPU:${CPU_USAGE}% RAM:${RAM_USAGE}% Disk:${DISK_USAGE}% Calls:${ACTIVE_CALLS:-0}" >> "$LOG"

if [ -n "$ALERTS" ]; then
    echo "[$TIMESTAMP] ALERTS:" >> "$LOG"
    echo -e "$ALERTS" >> "$LOG"
    echo "=== rSwitch Alert [$TIMESTAMP] ==="
    echo -e "$ALERTS"
fi

# Keep log manageable
tail -10000 "$LOG" > "${LOG}.tmp" && mv "${LOG}.tmp" "$LOG" 2>/dev/null
