#!/usr/bin/env bash
# Snapshot everything rollback.sh needs to bring Asterisk back, before the
# FreeSWITCH cutover. Read-only on the system: it writes only into <dir>.
#
#   snapshot-asterisk.sh <dir> [app_dir=/var/www/rswitch]
#
# <dir> gets (mode 0700, it holds a DB dump):
#   etc-asterisk.tgz        /etc/asterisk, ODBC config, Asterisk's systemd drop-ins
#   etc-fail2ban.tgz        /etc/fail2ban (the asterisk jails come back on rollback)
#   asterisk-packages.txt   installed asterisk* packages as name=version (apt input)
#   asterisk-packages-dpkg.txt   `dpkg -l 'asterisk*'`, for people
#   debs/                   those exact .debs, so rollback works even if the
#                           archive has moved on (best effort; needs apt network)
#   ps-tables.sql           the five ps_* tables (rollback restores these)
#   reference-tables.sql    trunks + sip_accounts as of now (forensics only; never
#                           restored: that would undo accounts created since)
#   asterisk-version.txt    `asterisk -rx 'core show version'`
#   env-laravel.txt / env-engine.txt   .env KEYS only, values redacted
#   app.tgz                 the app code, only when <app_dir> is not a git checkout
#   supervisor.conf, fail2ban-jails.txt, ip-routes.txt, SHA256SUMS
set -euo pipefail
DIR=${1:?usage: snapshot-asterisk.sh <dir> [app_dir]}
APP=${2:-/var/www/rswitch}

step() { echo "--- $*"; }
env_value() { sed -n "s/^$1=//p" "$2" | tail -n 1 | sed -e 's/^"//' -e 's/"$//'; }

[[ -f "$APP/.env" ]] || { echo "no $APP/.env" >&2; exit 1; }
umask 077
mkdir -p "$DIR"
chmod 700 "$DIR"

step "Asterisk config -> etc-asterisk.tgz"
paths=(etc/asterisk)
for p in etc/odbc.ini etc/odbcinst.ini etc/systemd/system/asterisk.service.d etc/security/limits.d/asterisk.conf; do
    [[ -e "/$p" ]] && paths+=("$p")
done
tar czf "$DIR/etc-asterisk.tgz" -C / "${paths[@]}"

step "fail2ban config -> etc-fail2ban.tgz"
tar czf "$DIR/etc-fail2ban.tgz" -C / etc/fail2ban

step "Asterisk packages"
dpkg -l 'asterisk*' > "$DIR/asterisk-packages-dpkg.txt" 2>/dev/null || true
dpkg-query -W -f='${db:Status-Abbrev} ${binary:Package}=${Version}\n' 'asterisk*' 2>/dev/null \
    | awk '$1 == "ii" {print $2}' | sed 's/:[a-z0-9]*=/=/' > "$DIR/asterisk-packages.txt"
[[ -s "$DIR/asterisk-packages.txt" ]] || { echo "no installed asterisk packages found" >&2; exit 1; }
cat "$DIR/asterisk-packages.txt"
mkdir -p "$DIR/debs"
( cd "$DIR/debs" && xargs -a "$DIR/asterisk-packages.txt" apt-get download -qq ) >/dev/null 2>&1 \
    && echo "downloaded $(ls "$DIR/debs" | wc -l) .deb files" \
    || echo "WARNING: could not download the .debs; rollback will install these versions from the archive"
chmod -R go-rwx "$DIR/debs"

step "Asterisk version"
asterisk -rx 'core show version' > "$DIR/asterisk-version.txt" 2>/dev/null || echo "(asterisk not running)" > "$DIR/asterisk-version.txt"
cat "$DIR/asterisk-version.txt"

step "Database: ps_* tables (+ reference copy of trunks, sip_accounts)"
DB_HOST=$(env_value DB_HOST "$APP/.env"); DB_PORT=$(env_value DB_PORT "$APP/.env")
DB_NAME=$(env_value DB_DATABASE "$APP/.env"); DB_USER=$(env_value DB_USERNAME "$APP/.env")
export MYSQL_PWD
MYSQL_PWD=$(env_value DB_PASSWORD "$APP/.env")
dump() { mysqldump -h "${DB_HOST:-127.0.0.1}" -P "${DB_PORT:-3306}" -u "$DB_USER" --single-transaction \
    --no-tablespaces --skip-triggers "$DB_NAME" "$@"; }
dump ps_endpoints ps_auths ps_aors ps_contacts ps_endpoint_id_ips > "$DIR/ps-tables.sql"
dump trunks sip_accounts > "$DIR/reference-tables.sql"
echo "ps-tables.sql: $(grep -c '^INSERT' "$DIR/ps-tables.sql") INSERT statements"

step "Environment keys (values redacted)"
sed -E 's/^([A-Za-z_][A-Za-z0-9_]*)=.*/\1=<redacted>/' "$APP/.env" > "$DIR/env-laravel.txt"
if [[ -f "$APP/python-services/.env" ]]; then
    sed -E 's/^([A-Za-z_][A-Za-z0-9_]*)=.*/\1=<redacted>/' "$APP/python-services/.env" > "$DIR/env-engine.txt"
else
    echo "(no python-services/.env)" > "$DIR/env-engine.txt"
fi

if [[ ! -d "$APP/.git" ]]; then
    step "App code -> app.tgz (no git here: rollback restores from this)"
    tar czf "$DIR/app.tgz" -C "$APP" --exclude=./node_modules --exclude=./python-services/venv \
        --exclude=./storage --exclude=./.env --exclude=./python-services/.env --exclude='./.env.*' .
fi

step "Supervisor, fail2ban, network"
cat /etc/supervisor/conf.d/*.conf > "$DIR/supervisor.conf" 2>/dev/null || echo "(no supervisor config)" > "$DIR/supervisor.conf"
{ fail2ban-client status 2>/dev/null || echo "(fail2ban not running)"; ls -l /etc/fail2ban/jail.d 2>/dev/null; } > "$DIR/fail2ban-jails.txt"
{ ip -4 addr; echo; ip route; } > "$DIR/ip-routes.txt" 2>/dev/null

step "Checksums"
( cd "$DIR" && find . -type f ! -name SHA256SUMS -print0 | sort -z | xargs -0 sha256sum > SHA256SUMS )
echo "snapshot complete: $DIR ($(du -sh "$DIR" | cut -f1))"
