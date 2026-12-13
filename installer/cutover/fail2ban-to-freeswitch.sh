#!/usr/bin/env bash
# Cutover window: disable every Asterisk fail2ban jail, enable the FreeSWITCH one.
#
#   fail2ban-to-freeswitch.sh
#
# Why it matters: once Asterisk is purged its log files go, and a jail whose log
# is missing can stop fail2ban from starting at all -- the sshd jail with it.
# Asterisk jails ([asterisk], [asterisk-pjsip], ...) are switched to
# `enabled = false` wherever they are enabled (jail.local, jail.d/*). rollback.sh
# restores /etc/fail2ban from the snapshot, so this is undone there.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=../lib/freeswitch.sh
source "$HERE/../lib/freeswitch.sh"

python3 - <<'PY'
import glob, re
files = ["/etc/fail2ban/jail.local"] + sorted(glob.glob("/etc/fail2ban/jail.d/*.conf")) \
      + sorted(glob.glob("/etc/fail2ban/jail.d/*.local"))
for path in files:
    try:
        lines = open(path).read().split("\n")
    except FileNotFoundError:
        continue
    out, section, changed, pending = [], None, False, False
    for line in lines:
        header = re.match(r"\s*\[([^\]]+)\]", line)
        if header:
            if pending:                      # previous asterisk section had no enabled=
                out.append("enabled = false")
                changed = True
            section = header.group(1).strip()
            pending = section.startswith("asterisk")
            out.append(line)
            continue
        if section and section.startswith("asterisk") and re.match(r"\s*enabled\s*=", line):
            pending = False
            if not re.match(r"\s*enabled\s*=\s*false\s*$", line):
                line, changed = "enabled = false", True
        out.append(line)
    if pending:
        out.append("enabled = false")
        changed = True
    if changed:
        open(path, "w").write("\n".join(out))
        print(f"disabled Asterisk jail(s) in {path}")
PY

fs_install_fail2ban "$(cd "$HERE/../.." && pwd)"
# The jail needs its log file to exist (FreeSWITCH creates it on first start).
if [[ ! -f /var/log/freeswitch/freeswitch.log ]]; then
    install -o freeswitch -g freeswitch -m 0640 /dev/null /var/log/freeswitch/freeswitch.log
fi
fail2ban-client -t >/dev/null
systemctl restart fail2ban
for _ in $(seq 1 15); do fail2ban-client status freeswitch >/dev/null 2>&1 && break; sleep 1; done
fail2ban-client status
fail2ban-client status freeswitch >/dev/null
# Listed is not enough: under the systemd backend the jail watches nothing.
if ! fail2ban-client get freeswitch logpath | grep -q /var/log/freeswitch/freeswitch.log; then
    echo "fail2ban: the freeswitch jail is not reading /var/log/freeswitch/freeswitch.log" >&2
    exit 1
fi
echo "fail2ban: freeswitch jail active and reading freeswitch.log, Asterisk jails disabled"
