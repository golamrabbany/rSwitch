#!/usr/bin/env bash
# Rehearse the RG cutover (Asterisk -> FreeSWITCH) and its rollback, in Docker.
#   installer/tests/rehearse-cutover.sh
#
# An Ubuntu 24.04 container running systemd (as RG does) gets Asterisk from apt,
# a MySQL with ps_* sample rows, and an rSwitch app dir under git. Then, as the
# runbook does: snapshot-asterisk.sh -> FreeSWITCH config + write-env.sh ->
# preflight.sh (0 failures) -> stop + purge Asterisk -> start FreeSWITCH ->
# rollback.sh. Exit 0 only if Asterisk comes back at the snapshotted version
# with its config and ps_* rows, and the app and .env files are the old ones.
#
# The FreeSWITCH build is cached in the image rswitch/rehearse-cutover:1 (a layer
# keyed on installer/lib/freeswitch.sh and the pinned refs), so reruns are fast.
set -uo pipefail
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
NET=fs-cutover-net
BOX=fs-cutover
DB=fs-cutover-db
IMG=rswitch/rehearse-cutover:1
FAIL=0
pass() { echo "PASS  $*"; }
fail() { echo "FAIL  $*"; FAIL=$((FAIL + 1)); }
inside() { docker exec "$BOX" bash -c "$1"; }
sqlr() { docker exec -e MYSQL_PWD=root "$DB" mysql -uroot rswitch -N -e "$1" 2>/dev/null; }
timed() { local t0=$SECONDS; "$@"; local rc=$?; echo "      (${1}: $((SECONDS - t0)) s)"; return $rc; }

cleanup() { docker rm -f "$BOX" "$DB" >/dev/null 2>&1; docker network rm "$NET" >/dev/null 2>&1; }
cleanup
trap cleanup EXIT

# --- image: Ubuntu 24.04 + systemd + FreeSWITCH built by the installer library ----------
ctx=$(mktemp -d)
mkdir -p "$ctx/installer/lib" "$ctx/docker/freeswitch"
cp "$REPO/installer/lib/freeswitch.sh" "$ctx/installer/lib/"
cp "$REPO/docker/freeswitch/Dockerfile" "$REPO/docker/freeswitch/build-modules.conf" "$ctx/docker/freeswitch/"
cat > "$ctx/Dockerfile" <<'EOF'
FROM ubuntu:24.04
ENV DEBIAN_FRONTEND=noninteractive
RUN apt-get update -qq && apt-get install -y -qq --no-install-recommends \
      systemd systemd-sysv dbus ca-certificates curl git mysql-client python3 python3-venv \
      supervisor iproute2 fail2ban sudo procps >/dev/null && apt-get clean
COPY installer/lib/freeswitch.sh /build/installer/lib/freeswitch.sh
COPY docker/freeswitch/Dockerfile docker/freeswitch/build-modules.conf /build/docker/freeswitch/
RUN bash -c '. /build/installer/lib/freeswitch.sh && fs_install_build_deps && fs_build_from_source /build'
# Docker's Ubuntu image forbids package scripts from starting services; RG does not.
RUN rm -f /usr/sbin/policy-rc.d
STOPSIGNAL SIGRTMIN+3
CMD ["/sbin/init"]
EOF
echo "--- image (FreeSWITCH build is cached after the first run)"
if docker build -q -t "$IMG" "$ctx" >/tmp/fs-cutover-build.log 2>&1; then pass "rehearsal image"; else fail "image build (see /tmp/fs-cutover-build.log)"; exit 1; fi
cp -r "$ctx" /tmp/fs-cutover-ctx-last 2>/dev/null; rm -rf "$ctx"

# --- MySQL with the ps_* sample and the engine user --------------------------------------
docker network create "$NET" >/dev/null
docker run -d --name "$DB" --network "$NET" -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=rswitch \
  -e MYSQL_USER=rswitch -e MYSQL_PASSWORD=apppw mysql:8.4 >/dev/null
for _ in $(seq 1 60); do sqlr "SELECT 1" >/dev/null && break; sleep 2; done
sqlr "$(cat "$REPO/installer/tests/fixtures/cutover_sample.sql")" && pass "sample DB loaded" || fail "sample DB"
PS_COUNTS_BEFORE=$(sqlr "SELECT CONCAT_WS(',',(SELECT COUNT(*) FROM ps_endpoints),(SELECT COUNT(*) FROM ps_auths),(SELECT COUNT(*) FROM ps_aors),(SELECT COUNT(*) FROM ps_contacts),(SELECT COUNT(*) FROM ps_endpoint_id_ips))")

# --- the "RG" box: systemd, Asterisk from apt, app under git ----------------------------
docker run -d --name "$BOX" --hostname rg-rehearsal --network "$NET" --privileged --cgroupns=host \
  -v /sys/fs/cgroup:/sys/fs/cgroup:rw --tmpfs /run --tmpfs /run/lock -v "$REPO":/repo:ro "$IMG" >/dev/null
for _ in $(seq 1 30); do inside 'systemctl is-system-running 2>/dev/null | grep -qE "running|degraded"' && break; sleep 1; done
inside 'systemctl is-system-running' >/dev/null 2>&1; pass "systemd up ($(inside 'systemctl is-system-running' 2>/dev/null))"

echo "--- Asterisk from apt (as on RG)"
if inside 'apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq asterisk >/dev/null 2>&1 && systemctl is-active --quiet asterisk'; then
  pass "Asterisk installed and running"
else
  fail "Asterisk install"
fi
AST_VERSION=$(inside "asterisk -rx 'core show version'" 2>/dev/null | awk '/^Asterisk/{print $2}')
echo "      asterisk $AST_VERSION"
inside 'echo "; rSwitch marker" >> /etc/asterisk/pjsip.conf'
# fail2ban as on RG: Asterisk jails reading Asterisk's own log files.
inside 'cat > /etc/fail2ban/jail.d/asterisk.conf <<EOF
[asterisk]
enabled = true
port = 5060
filter = asterisk
logpath = /var/log/asterisk/messages
backend = auto
EOF
touch /var/log/asterisk/messages; systemctl restart fail2ban; sleep 2'
inside 'fail2ban-client status | grep -q "asterisk"' && pass "fail2ban: asterisk jail active (RG-like)" || fail "fail2ban asterisk jail setup"

# App dir: the deployed (old) version tagged, then the new code on top; both .env files.
inside 'set -e
  mkdir -p /var/www/rswitch/python-services && cd /var/www/rswitch
  git init -q && git config user.email r@t && git config user.name r
  echo old > VERSION && git add VERSION && git commit -qm old && git tag pre-freeswitch-cutover
  echo new > VERSION && git commit -qam new
  printf "APP_NAME=rSwitch\nDB_HOST=fs-cutover-db\nDB_PORT=3306\nDB_DATABASE=rswitch\nDB_USERNAME=rswitch\nDB_PASSWORD=apppw\nAMI_SECRET=old\n" > .env
  printf "DATABASE_URL=mysql+pymysql://python_svc:pypw@fs-cutover-db:3306/rswitch\nASTERISK_AMI_SECRET=old\n" > python-services/.env
  python3 -m venv python-services/venv && python-services/venv/bin/pip install -q kombu==5.6.2
  chown -R www-data:www-data /var/www/rswitch   # as on RG: root must not run git in it' >/dev/null 2>&1 \
  && pass "app dir under git, tag pre-freeswitch-cutover" || fail "app dir setup"

echo "--- before the window"
inside 'SNAP=/root/fs-cutover-snapshot; /repo/installer/cutover/snapshot-asterisk.sh $SNAP /var/www/rswitch' > /tmp/fs-cutover-snap.log 2>&1 \
  && pass "snapshot-asterisk.sh" || fail "snapshot-asterisk.sh (see /tmp/fs-cutover-snap.log)"
inside 'cd /root/fs-cutover-snapshot && sha256sum -c --quiet SHA256SUMS && test -s etc-asterisk.tgz && test -s ps-tables.sql && grep -q "^asterisk=" asterisk-packages.txt && ! grep -q "apppw\|pypw" env-laravel.txt env-engine.txt' \
  && pass "snapshot complete, checksummed, secrets redacted" || fail "snapshot contents"
[ "$(inside 'systemctl is-active asterisk')" = active ] && pass "snapshot left Asterisk running" || fail "snapshot disturbed Asterisk"

inside '. /repo/installer/lib/freeswitch.sh && fs_setup_dirs && fs_install_config /repo && fs_install_systemd_unit /repo' >/dev/null 2>&1 \
  && pass "FreeSWITCH config staged (switch not started)" || fail "FreeSWITCH config"
inside 'FS_INTERNAL_IP=127.0.0.1 FS_EXTERNAL_IP=127.0.0.1 FS_EXTERNAL_PORT=5080 /repo/installer/cutover/write-env.sh /var/www/rswitch' > /tmp/fs-cutover-env.log 2>&1 \
  && pass "write-env.sh" || fail "write-env.sh (see /tmp/fs-cutover-env.log)"
inside 'FS_INTERNAL_IP=127.0.0.1 FS_EXTERNAL_IP=127.0.0.1 FS_EXTERNAL_PORT=5080 /repo/installer/cutover/write-env.sh /var/www/rswitch' >/dev/null 2>&1
[ "$(inside 'cat /var/www/rswitch/.env.pre-freeswitch | grep -c AMI_SECRET=old')" = 1 ] && pass "write-env.sh twice keeps the original .env backup" || fail "pre-freeswitch backup overwritten"
inside '/repo/installer/cutover/preflight.sh /var/www/rswitch' > /tmp/fs-cutover-preflight.log 2>&1
rc=$?
[ "$rc" -eq 0 ] && pass "preflight.sh: 0 failures" || fail "preflight.sh: $rc failures (see /tmp/fs-cutover-preflight.log)"

echo "--- the window"
t0=$SECONDS
inside 'systemctl stop asterisk && systemctl disable --quiet asterisk && DEBIAN_FRONTEND=noninteractive apt-get purge -y -qq "asterisk*" >/dev/null 2>&1 && systemctl enable --now --quiet freeswitch' \
  && pass "Asterisk stopped + purged, FreeSWITCH enabled" || fail "window commands"
inside '/repo/installer/cutover/fail2ban-to-freeswitch.sh' > /tmp/fs-cutover-f2b.log 2>&1 && pass "fail2ban-to-freeswitch.sh" || fail "fail2ban-to-freeswitch.sh (see /tmp/fs-cutover-f2b.log)"
sleep 2
inside 'fail2ban-client status' > /tmp/fs-cutover-f2b-status.txt 2>&1
grep -q "freeswitch" /tmp/fs-cutover-f2b-status.txt && ! grep -q "asterisk" /tmp/fs-cutover-f2b-status.txt && grep -q "sshd" /tmp/fs-cutover-f2b-status.txt \
  && pass "fail2ban running: freeswitch + sshd jails, no asterisk jail" || fail "fail2ban after swap: $(tr '\n' ' ' < /tmp/fs-cutover-f2b-status.txt)"
for _ in $(seq 1 30); do [ "$(inside 'fs_cli -x "sofia status" 2>/dev/null | grep -c RUNNING')" = 2 ] && break; sleep 1; done
[ "$(inside 'fs_cli -x "sofia status" 2>/dev/null | grep -c RUNNING')" = 2 ] && pass "FreeSWITCH: 2 Sofia profiles RUNNING ($((SECONDS - t0)) s)" || fail "FreeSWITCH profiles"
inside 'command -v asterisk' >/dev/null 2>&1 && fail "asterisk binary still present" || pass "asterisk binary gone"

echo "--- rollback"
t0=$SECONDS
inside '/repo/installer/cutover/rollback.sh /root/fs-cutover-snapshot /var/www/rswitch' > /tmp/fs-cutover-rollback.log 2>&1 \
  && pass "rollback.sh ($((SECONDS - t0)) s)" || fail "rollback.sh (see /tmp/fs-cutover-rollback.log)"
for _ in $(seq 1 20); do inside "asterisk -rx 'core show version'" >/dev/null 2>&1 && break; sleep 1; done
got=$(inside "asterisk -rx 'core show version'" 2>/dev/null | awk '/^Asterisk/{print $2}')
[ -n "$got" ] && [ "$got" = "$AST_VERSION" ] && pass "Asterisk back at $got" || fail "Asterisk version after rollback: '$got' (want $AST_VERSION)"
inside 'grep -q "; rSwitch marker" /etc/asterisk/pjsip.conf' && pass "/etc/asterisk restored" || fail "/etc/asterisk not restored"
sleep 2
inside 'fail2ban-client status' > /tmp/fs-cutover-f2b-status.txt 2>&1
grep -q "asterisk" /tmp/fs-cutover-f2b-status.txt && ! grep -q "freeswitch" /tmp/fs-cutover-f2b-status.txt \
  && pass "fail2ban back to the asterisk jail" || fail "fail2ban after rollback: $(tr '\n' ' ' < /tmp/fs-cutover-f2b-status.txt)"
[ "$(inside 'stat -c %U /etc/asterisk/pjsip.conf')" = asterisk ] && pass "/etc/asterisk owned by asterisk" || fail "/etc/asterisk ownership"
[ "$(inside 'systemctl is-enabled asterisk' 2>/dev/null)" = enabled ] && pass "asterisk enabled" || fail "asterisk not enabled"
[ "$(inside 'systemctl is-active freeswitch' 2>/dev/null)" != active ] && [ "$(inside 'systemctl is-enabled freeswitch' 2>/dev/null)" != enabled ] \
  && pass "FreeSWITCH stopped and disabled" || fail "FreeSWITCH still running/enabled"
PS_COUNTS_AFTER=$(sqlr "SELECT CONCAT_WS(',',(SELECT COUNT(*) FROM ps_endpoints),(SELECT COUNT(*) FROM ps_auths),(SELECT COUNT(*) FROM ps_aors),(SELECT COUNT(*) FROM ps_contacts),(SELECT COUNT(*) FROM ps_endpoint_id_ips))")
[ "$PS_COUNTS_AFTER" = "$PS_COUNTS_BEFORE" ] && pass "ps_* row counts match the snapshot ($PS_COUNTS_AFTER)" || fail "ps_* counts $PS_COUNTS_AFTER != $PS_COUNTS_BEFORE"
[ "$(inside 'cat /var/www/rswitch/VERSION')" = old ] && pass "app back at tag pre-freeswitch-cutover" || fail "app not rolled back"
inside 'grep -q "^AMI_SECRET=old$" /var/www/rswitch/.env && grep -q "^ASTERISK_AMI_SECRET=old$" /var/www/rswitch/python-services/.env && ! grep -q FREESWITCH_ESL /var/www/rswitch/.env' \
  && pass "both .env files restored" || fail ".env files not restored"

echo "failed=$FAIL"
[ "$FAIL" -eq 0 ]
