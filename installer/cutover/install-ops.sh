#!/usr/bin/env bash
# After a go: replace the Asterisk-era ops scripts with the FreeSWITCH ones.
#
#   install-ops.sh [app_dir=/var/www/rswitch]
#
# The backup / monitor / status / disk-guard scripts were installed by hand on
# RG, so their paths are not recorded anywhere. Each installed copy is found by
# name (PATH, /usr/local/{bin,sbin}, /root, /opt/rswitch), backed up next to
# itself as <name>.pre-freeswitch, and replaced. A script that is not installed
# is reported, not invented. The logrotate config goes to /etc/logrotate.d/rswitch.
#
# Without this the nightly backup keeps tarring /etc/asterisk (fails once the
# package is purged) and never saves /etc/freeswitch, the trunk gateways or the
# FreeSWITCH secrets; the monitor reports a missing Asterisk.
set -euo pipefail
APP=${1:-/var/www/rswitch}
TPL="$(cd "$(dirname "${BASH_SOURCE[0]}")/../templates" && pwd)"

for name in rswitch-backup rswitch-monitor rswitch-status rswitch-disk-guard; do
    found=()
    while IFS= read -r f; do found+=("$f"); done < <(
        { command -v "$name" "$name.sh" 2>/dev/null || true
          ls /usr/local/bin/"$name"{,.sh} /usr/local/sbin/"$name"{,.sh} /root/"$name"{,.sh} \
             /opt/rswitch/"$name"{,.sh} 2>/dev/null || true; } | sort -u)
    if [[ ${#found[@]} -eq 0 ]]; then
        echo "not installed: $name (left alone)"
        continue
    fi
    for f in "${found[@]}"; do
        real=$(readlink -f "$f")
        [[ -e "$real.pre-freeswitch" ]] || cp -p "$real" "$real.pre-freeswitch"
        sed "s|{{INSTALL_DIR}}|$APP|g" "$TPL/$name.sh" > "$real.new"
        chmod 0755 "$real.new" && mv "$real.new" "$real"
        echo "replaced: $real (old copy: $real.pre-freeswitch)"
    done
done

# Security updates must not restart FreeSWITCH (and every other daemon) under traffic.
if [[ -d /etc/needrestart/conf.d ]]; then
    install -m 0644 "$TPL/needrestart-rswitch.conf" /etc/needrestart/conf.d/rswitch.conf
    echo "needrestart: list-only (/etc/needrestart/conf.d/rswitch.conf)"
fi

sed "s|{{INSTALL_DIR}}|$APP|g" "$TPL/logrotate.conf.template" > /etc/logrotate.d/rswitch
logrotate -d /etc/logrotate.d/rswitch >/dev/null 2>&1 && echo "logrotate: /etc/logrotate.d/rswitch valid" \
    || { echo "logrotate rejects /etc/logrotate.d/rswitch" >&2; exit 1; }
echo "Now run the backup once and check it saved freeswitch_*.tar.gz (see the runbook, section 5)."
