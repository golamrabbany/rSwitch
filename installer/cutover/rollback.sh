#!/usr/bin/env bash
# Put Asterisk back exactly as snapshot-asterisk.sh recorded it (cutover no-go).
#
#   rollback.sh <snapshot_dir> [app_dir=/var/www/rswitch]
#
# Prints each step and stops at the first failure (the message names the step).
#   1. stop + disable FreeSWITCH
#   2. Asterisk packages: the window only masks Asterisk, so they are normally
#      still installed (nothing to do); after a purge, reinstall the snapshotted
#      versions (saved .debs first)
#   3. restore /etc/asterisk (+ODBC, drop-ins), fail2ban, and the ps_* tables
#   4. restore Laravel + engine .env from the .env.pre-freeswitch backups
#   5. app code back to the git tag pre-freeswitch-cutover (or the snapshot's app.tgz)
#   6. start Asterisk, fail2ban, the workers; confirm Asterisk answers
# The database migration added since (trunks.from_domain) is additive: the old
# code ignores it, so nothing is rolled back in the schema.
set -euo pipefail
SNAP=${1:?usage: rollback.sh <snapshot_dir> [app_dir]}
APP=${2:-/var/www/rswitch}
STEP=0
step() { STEP=$((STEP + 1)); echo "=== [$STEP] $*"; }
trap 'echo "ROLLBACK STOPPED in step $STEP: \"$BASH_COMMAND\" failed" >&2' ERR
get() { sed -n "s/^$1=//p" "$2" | tail -n 1 | sed -e 's/^"//' -e 's/"$//'; }
export DEBIAN_FRONTEND=noninteractive

step "Check the snapshot"
cd "$SNAP"
sha256sum -c --quiet SHA256SUMS
for f in asterisk-packages.txt etc-asterisk.tgz etc-fail2ban.tgz ps-tables.sql; do [[ -s "$f" ]]; done
[[ -f "$APP/.env.pre-freeswitch" && -f "$APP/python-services/.env.pre-freeswitch" ]]
echo "snapshot OK: $(wc -l < asterisk-packages.txt) packages, $(grep -c '^INSERT' ps-tables.sql) ps_* INSERTs"

step "Stop and disable FreeSWITCH"
systemctl stop freeswitch 2>/dev/null || true
systemctl disable --quiet freeswitch 2>/dev/null || true
if systemctl is-active --quiet freeswitch; then echo "FreeSWITCH is still running" >&2; false; fi

step "Asterisk packages at the snapshotted versions"
mapfile -t PKGS < asterisk-packages.txt
installed_ok=1
for p in "${PKGS[@]}"; do
    [[ "$(dpkg-query -W -f='${db:Status-Abbrev} ${Version}' "${p%%=*}" 2>/dev/null)" == "ii  ${p#*=}" ]] || installed_ok=0
done
systemctl unmask asterisk 2>/dev/null || true
if [[ $installed_ok -eq 1 ]]; then
    echo "still installed (the window masked Asterisk): no reinstall needed"
else
    apt_opts=(-y -q --allow-downgrades -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)
    if compgen -G "$SNAP/debs/*.deb" >/dev/null; then
        chmod -R a+rX "$SNAP/debs"   # apt's sandbox user reads them
        apt-get install "${apt_opts[@]}" "$SNAP"/debs/*.deb
    else
        apt-get update -q
        apt-get install "${apt_opts[@]}" "${PKGS[@]}"
    fi
    for p in "${PKGS[@]}"; do
        have=$(dpkg-query -W -f='${Version}' "${p%%=*}")
        [[ "$have" == "${p#*=}" ]] || { echo "${p%%=*} is $have, wanted ${p#*=}" >&2; false; }
    done
    systemctl stop asterisk 2>/dev/null || true   # the package started it on stock config
fi

step "Restore /etc/asterisk, fail2ban and the ps_* tables"
tar xzf etc-asterisk.tgz -C / --no-same-owner
chown -R asterisk:asterisk /etc/asterisk
rm -f /etc/fail2ban/jail.d/freeswitch.conf /etc/fail2ban/filter.d/freeswitch.conf
tar xzf etc-fail2ban.tgz -C / --no-same-owner
DBENV="$APP/.env.pre-freeswitch"
MYSQL_PWD=$(get DB_PASSWORD "$DBENV") mysql -h "$(get DB_HOST "$DBENV")" -P "$(get DB_PORT "$DBENV")" \
    -u "$(get DB_USERNAME "$DBENV")" "$(get DB_DATABASE "$DBENV")" < ps-tables.sql
echo "ps_* tables restored"

step "Restore Laravel and engine .env"
cat "$APP/.env.pre-freeswitch" > "$APP/.env"   # keeps owner and mode
cat "$APP/python-services/.env.pre-freeswitch" > "$APP/python-services/.env"

step "App code back to pre-freeswitch-cutover"
if [[ -d "$APP/.git" ]]; then
    # As the repo's owner (www-data on RG), never as root: git refuses a repo
    # owned by someone else ("dubious ownership"), and root must not run hooks
    # or config from a tree the web user can write. Hooks are disabled too.
    owner=$(stat -c %U "$APP/.git")
    rgit() { sudo -u "$owner" git -c core.hooksPath=/dev/null -c core.fsmonitor=false -C "$APP" "$@"; }
    rgit rev-parse -q --verify refs/tags/pre-freeswitch-cutover >/dev/null
    rgit checkout -q -f pre-freeswitch-cutover
    echo "app at $(rgit describe --tags --always)"
elif [[ -s "$SNAP/app.tgz" ]]; then
    tar xzf "$SNAP/app.tgz" -C "$APP"
    echo "app restored from $SNAP/app.tgz"
else
    echo "no git tag and no app.tgz: restore the app code by hand" >&2
    false
fi
if command -v php >/dev/null && [[ -f "$APP/artisan" ]]; then
    (cd "$APP" && sudo -u www-data php artisan optimize:clear >/dev/null && sudo -u www-data php artisan config:cache >/dev/null)
fi

step "Start Asterisk, fail2ban and the workers"
systemctl enable --quiet asterisk
systemctl restart asterisk
for _ in $(seq 1 30); do asterisk -rx 'core show version' >/dev/null 2>&1 && break; sleep 1; done
asterisk -rx 'core show version'
# fail2ban refuses to start a jail whose log file is missing, and the purge
# deleted /var/log/asterisk: recreate the Asterisk jails' log files first. A
# fail2ban that is down also leaves sshd unprotected, so that stops the rollback.
{ grep -hsE '^\s*logpath\s*=\s*/var/log/asterisk/' /etc/fail2ban/jail.local /etc/fail2ban/jail.d/* || true; } \
    | sed -E 's/^\s*logpath\s*=\s*//' | while read -r log; do
        [[ -e "$log" ]] || install -D -o asterisk -g asterisk -m 0640 /dev/null "$log"
    done
systemctl restart fail2ban
for _ in $(seq 1 15); do fail2ban-client ping >/dev/null 2>&1 && break; sleep 1; done
fail2ban-client status
if supervisorctl status >/dev/null 2>&1 || [[ $? -eq 3 ]]; then
    supervisorctl restart all
fi

trap - ERR
echo "ROLLBACK COMPLETE. Next: asterisk -rx 'pjsip show endpoints'; watch phones re-register;"
echo "SIP accounts created or changed during the FreeSWITCH window need Re-sync from the admin page."
