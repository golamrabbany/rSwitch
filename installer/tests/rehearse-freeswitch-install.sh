#!/usr/bin/env bash
# Rehearse the FreeSWITCH install on a clean Ubuntu 24.04 (RG's OS) in Docker, twice.
#   installer/tests/rehearse-freeswitch-install.sh
# Exit 0 only if: it builds, both Sofia profiles run with the rSwitch modules, a second
# run neither rebuilds nor touches gateways/recordings, AlmaLinux is refused cleanly,
# and the fail2ban filter matches FreeSWITCH's real auth-failure lines.
set -uo pipefail
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
FAIL=0
pass() { echo "PASS  $*"; }
fail() { echo "FAIL  $*"; FAIL=$((FAIL + 1)); }

docker rm -f fs-rehearse >/dev/null 2>&1
docker run -d --name fs-rehearse -v "$REPO":/repo:ro ubuntu:24.04 sleep infinity >/dev/null
inside() { docker exec fs-rehearse bash -c "$1"; }

run_install='
  set -e
  . /repo/installer/lib/freeswitch.sh
  fs_check_supported_os
  fs_install_build_deps
  fs_build_from_source /repo
  fs_setup_dirs
  fs_install_config /repo
  umask 022
  FREESWITCH_ESL_PASSWORD=Rehearse4ESL FREESWITCH_XML_SECRET=x fs_write_env
  test "$(umask)" = 0022 || { echo "fs_write_env changed the caller umask to $(umask)"; exit 1; }
  fs_install_systemd_unit /repo
'

echo "--- first install (builds; takes a while)"
if inside "$run_install" > /tmp/fs-rehearse-1.log 2>&1; then pass "first install"; else fail "first install (see /tmp/fs-rehearse-1.log)"; fi

start_fs='set -a; . /etc/default/rswitch-freeswitch; set +a; FS_INTERNAL_IP=127.0.0.1 FS_EXTERNAL_IP=127.0.0.1 FS_EXTERNAL_PORT=5080 \
  su -s /bin/bash freeswitch -c "/usr/local/freeswitch/bin/freeswitch -nonat -nc -conf /etc/freeswitch -log /var/log/freeswitch -db /var/lib/freeswitch/db -sounds /usr/share/freeswitch/sounds" >/dev/null 2>&1
  for i in $(seq 1 30); do
    s=$(fs_cli -x "sofia status" 2>/dev/null); n=0
    for p in internal external webrtc; do echo "$s" | grep -Eq "^ *$p[[:space:]]+profile.*RUNNING" && n=$((n + 1)); done
    [ "$n" -eq 3 ] && exit 0; sleep 1
  done; exit 1'
if inside "$start_fs"; then pass "FreeSWITCH starts, Sofia profiles internal, external and webrtc RUNNING (fs_cli via /etc/fs_cli.conf, non-default ESL password)"; else fail "FreeSWITCH did not come up"; fi
[ "$(inside 'stat -c "%U %a" /etc/fs_cli.conf')" = "root 600" ] && pass "/etc/fs_cli.conf is root-only" || fail "/etc/fs_cli.conf mode"
# Laravel (www-data) writes trunk gateways that FreeSWITCH must read, and reads recordings.
inside 'su -s /bin/sh www-data -c "umask 027; echo \"<include/>\" > /etc/freeswitch/sip_profiles/external/trunk-both-77.xml" \
  && su -s /bin/sh freeswitch -c "cat /etc/freeswitch/sip_profiles/external/trunk-both-77.xml" >/dev/null \
  && rm /etc/freeswitch/sip_profiles/external/trunk-both-77.xml' \
  && pass "www-data writes a gateway, freeswitch reads it" || fail "gateway dir not usable by www-data -> freeswitch"
inside 'su -s /bin/sh freeswitch -c "echo r > /var/spool/rswitch/recording/probe.wav" && su -s /bin/sh www-data -c "cat /var/spool/rswitch/recording/probe.wav" >/dev/null && rm /var/spool/rswitch/recording/probe.wav' \
  && pass "freeswitch writes a recording, www-data reads it" || fail "recording dir not readable by www-data"
mods=$(inside 'fs_cli -x "show modules" 2>/dev/null' | grep -cE 'mod_audio_stream|mod_bcg729|mod_xml_curl')
[ "${mods:-0}" -ge 3 ] && pass "modules loaded ($mods interface lines)" || fail "modules missing ($mods)"
inside 'fs_cli -x "fsctl shutdown" >/dev/null 2>&1; sleep 3' || true

echo "--- second install (must not rebuild or touch data)"
inside 'echo "<include/>" > /etc/freeswitch/sip_profiles/external/trunk-both-9.xml; echo rec > /var/spool/rswitch/recording/keep.wav'
inside "$run_install" > /tmp/fs-rehearse-2.log 2>&1 || fail "second install exited non-zero"
grep -q "already built" /tmp/fs-rehearse-2.log && pass "second run skipped the build" || fail "second run rebuilt"
inside 'test -f /etc/freeswitch/sip_profiles/external/trunk-both-9.xml' && pass "gateway file kept" || fail "gateway file lost"
inside 'test -f /var/spool/rswitch/recording/keep.wav' && pass "recording kept" || fail "recording lost"
inside 'stat -c "%U:%G %a" /etc/freeswitch/sip_profiles/external /var/spool/rswitch/recording /var/spool/rswitch/voicebroadcast' > /tmp/fs-rehearse-perm.txt
[ "$(cat /tmp/fs-rehearse-perm.txt | tr '\n' ' ')" = "www-data:freeswitch 2750 freeswitch:www-data 2750 www-data:freeswitch 2750 " ] \
  && pass "directory ownership" || fail "directory ownership: $(tr '\n' ' ' < /tmp/fs-rehearse-perm.txt)"

echo "--- fail2ban filter against FreeSWITCH's real lines"
inside 'DEBIAN_FRONTEND=noninteractive apt-get install -y -qq fail2ban >/dev/null 2>&1; . /repo/installer/lib/freeswitch.sh; fs_install_fail2ban /repo
  fail2ban-regex /repo/installer/tests/fixtures/fs_auth_failure.log /etc/fail2ban/filter.d/freeswitch.conf' > /tmp/fs-rehearse-f2b.txt 2>&1
grep -qE "^Lines: 2 lines, 0 ignored, 2 matched" /tmp/fs-rehearse-f2b.txt && pass "fail2ban matches both auth failures" || fail "fail2ban filter ($(grep -E '^Lines:' /tmp/fs-rehearse-f2b.txt))"
docker rm -f fs-rehearse >/dev/null 2>&1

echo "--- unsupported OS"
out=$(docker run --rm -v "$REPO":/repo:ro almalinux:9 bash -c '. /repo/installer/lib/freeswitch.sh; fs_check_supported_os; echo "exit=$?"; test -d /usr/local/freeswitch && echo touched || echo untouched' 2>&1)
echo "$out" | grep -q "exit=3" && echo "$out" | grep -q "not supported on" && echo "$out" | grep -q untouched \
  && pass "AlmaLinux refused before changing anything" || fail "AlmaLinux: $out"

echo "failed=$FAIL"
[ "$FAIL" -eq 0 ]
