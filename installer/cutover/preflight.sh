#!/usr/bin/env bash
# Is this server ready for the FreeSWITCH cutover? Read-only.
#
#   preflight.sh [app_dir=/var/www/rswitch] [snapshot_dir]
#
# With a snapshot dir it also checks what rollback.sh will need from it.
#
# Exit code = number of failed checks (0 = go). Before the window, expect the
# environment checks to fail until write-env.sh has run; Asterisk on 5060 is
# reported (INFO), not failed, until it is stopped in the window.
set -uo pipefail
APP=${1:-/var/www/rswitch}
SNAP=${2:-}
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=../lib/freeswitch.sh
source "$HERE/../lib/freeswitch.sh"

FAILS=0
ok()   { echo "  OK    $*"; }
bad()  { echo "  FAIL  $*"; FAILS=$((FAILS + 1)); }
info() { echo "  INFO  $*"; }
get()  { sed -n "s/^$1=//p" "$2" 2>/dev/null | tail -n 1 | sed -e 's/^"//' -e 's/"$//'; }
LARAVEL_ENV="$APP/.env"
ENGINE_ENV="$APP/python-services/.env"

echo "1. FreeSWITCH build"
if fs_is_built; then ok "FreeSWITCH $FS_VERSION with ${FS_REQUIRED_MODULES[*]}"
else bad "FreeSWITCH $FS_VERSION + ${FS_REQUIRED_MODULES[*]} not built: run fs_build_from_source"; fi

echo "2. FreeSWITCH configuration"
missing=()
for f in vars.xml sip_profiles/internal.xml sip_profiles/external.xml \
         sip_profiles/webrtc.xml dialplan/webrtc-listen.xml \
         autoload_configs/xml_curl.conf.xml autoload_configs/event_socket.conf.xml; do
    [[ -f "$FS_CONF_DIR/$f" ]] || missing+=("$f")
done
[[ ${#missing[@]} -eq 0 ]] && ok "$FS_CONF_DIR rendered" || bad "$FS_CONF_DIR missing: ${missing[*]} (fs_install_config)"
[[ -f "$FS_ENV_FILE" ]] && ok "$FS_ENV_FILE present" || bad "$FS_ENV_FILE missing (write-env.sh)"
[[ -f /etc/systemd/system/freeswitch.service ]] && ok "systemd unit installed" || bad "systemd unit missing (fs_install_systemd_unit)"
perm=$(stat -c "%U:%G %a" "$FS_GATEWAY_DIR" "$FS_RECORDING_DIR" "$FS_VOICE_DIR" 2>/dev/null | tr '\n' ' ')
[[ "$perm" == "www-data:freeswitch 2750 freeswitch:www-data 2750 www-data:freeswitch 2750 " ]] \
    && ok "gateway/recording/voice directory ownership" || bad "directory ownership: '${perm}' (fs_setup_dirs)"
id -nG www-data 2>/dev/null | grep -qw freeswitch && ok "www-data in group freeswitch" || bad "www-data not in group freeswitch (fs_setup_dirs)"
if systemctl is-active --quiet freeswitch 2>/dev/null; then
    fs_cli -x status >/dev/null 2>&1 && ok "fs_cli reaches the running FreeSWITCH" || bad "FreeSWITCH running but fs_cli cannot connect (/etc/fs_cli.conf)"
else
    info "FreeSWITCH not running (expected before the window)"
fi

echo "3. Environment"
for k in FREESWITCH_ESL_HOST FREESWITCH_ESL_PORT FREESWITCH_ESL_PASSWORD FREESWITCH_GATEWAY_DIR \
         RECORDING_PATH BROADCAST_VOICE_PATH LISTEN_TOKEN_SECRET; do
    [[ -n "$(get "$k" "$LARAVEL_ENV")" ]] || bad "Laravel .env: $k missing"
done
for k in ENGINE_ESL_HOST ENGINE_WS_BASE FS_ESL_HOST FS_ESL_PASSWORD FS_XML_SECRET \
         LISTEN_STREAM_SECRET LISTEN_TOKEN_SECRET; do
    [[ -n "$(get "$k" "$ENGINE_ENV")" ]] || bad "engine .env: $k missing"
done
esl_l=$(get FREESWITCH_ESL_PASSWORD "$LARAVEL_ENV"); esl_e=$(get FS_ESL_PASSWORD "$ENGINE_ENV")
esl_f=$(get FREESWITCH_ESL_PASSWORD "$FS_ENV_FILE")
[[ -n "$esl_f" && "$esl_l" == "$esl_f" && "$esl_e" == "$esl_f" ]] && ok "ESL password agrees (Laravel, engine, FreeSWITCH)" \
    || bad "ESL password differs between Laravel .env, engine .env and $FS_ENV_FILE"
xml_e=$(get FS_XML_SECRET "$ENGINE_ENV"); xml_f=$(get FREESWITCH_XML_SECRET "$FS_ENV_FILE")
[[ -n "$xml_f" && "$xml_e" == "$xml_f" ]] && ok "xml_curl secret agrees (engine, FreeSWITCH)" || bad "FS_XML_SECRET differs from $FS_ENV_FILE"
[[ -n "$(get LISTEN_TOKEN_SECRET "$LARAVEL_ENV")" && "$(get LISTEN_TOKEN_SECRET "$LARAVEL_ENV")" == "$(get LISTEN_TOKEN_SECRET "$ENGINE_ENV")" ]] \
    && ok "LISTEN_TOKEN_SECRET agrees (Laravel, engine)" || bad "LISTEN_TOKEN_SECRET differs between Laravel and engine"

# MySQL as the app (Laravel .env) and as the engine (DATABASE_URL).
DB_HOST=$(get DB_HOST "$LARAVEL_ENV"); DB_PORT=$(get DB_PORT "$LARAVEL_ENV")
DB_NAME=$(get DB_DATABASE "$LARAVEL_ENV")
app_sql() { MYSQL_PWD=$(get DB_PASSWORD "$LARAVEL_ENV") mysql -h "${DB_HOST:-127.0.0.1}" -P "${DB_PORT:-3306}" \
    -u "$(get DB_USERNAME "$LARAVEL_ENV")" "$DB_NAME" -N -B -e "$1"; }   # stderr shown: errors must be visible
# The URL (it holds the engine's DB password) goes through the environment, not argv.
read -r ENG_USER ENG_PASS ENG_HOST ENG_PORT < <(RSWITCH_DB_URL="$(get DATABASE_URL "$ENGINE_ENV")" python3 - <<'PY'
import os
from urllib.parse import urlsplit, unquote
u = urlsplit(os.environ["RSWITCH_DB_URL"])
print(unquote(u.username or "-"), unquote(u.password or "-"), u.hostname or "127.0.0.1", u.port or 3306)
PY
)

echo "4. Engine database grants ($ENG_USER)"
grants=$(MYSQL_PWD="$ENG_PASS" mysql -h "$ENG_HOST" -P "$ENG_PORT" -u "$ENG_USER" -N -B -e "SHOW GRANTS" 2>/dev/null)
if [[ -z "$grants" ]]; then
    bad "cannot log in as the engine's DB user (DATABASE_URL in $ENGINE_ENV)"
else
    while read -r verdict need; do
        [[ "$verdict" == ok ]] && ok "$need" || bad "missing grant: $need"
    done < <(python3 - "$DB_NAME" "$grants" <<'PY'
import re, sys
db, text = sys.argv[1], sys.argv[2]
need = [("SELECT", "sip_accounts", ()), ("SELECT", "users", ()), ("SELECT", "trunks", ()),
        ("UPDATE", "sip_accounts", ("last_registered_at", "last_registered_ip")),
        ("UPDATE", "call_records", ())]

def privileges(spec):
    """'SELECT, UPDATE (`a`, `b`)' -> [('SELECT', set()), ('UPDATE', {'a', 'b'})]"""
    out, depth, cur = [], 0, ""
    for ch in spec + ",":
        if ch == "(": depth += 1
        if ch == ")": depth -= 1
        if ch == "," and depth == 0:
            m = re.match(r"\s*([A-Z ]+?)\s*(?:\((.*)\))?\s*$", cur)
            if m:
                out.append((m.group(1), {c.strip(" `") for c in (m.group(2) or "").split(",") if c.strip()}))
            cur = ""
        else:
            cur += ch
    return out

grants = []
for line in text.splitlines():
    m = re.match(r"GRANT (.+) ON (\S+) TO ", line)
    if m:
        grants.append((privileges(m.group(1)), m.group(2).replace("`", "")))

def has(priv, table, cols):
    for privs, obj in grants:
        if obj not in ("*.*", f"{db}.*", f"{db}.{table}"):
            continue
        for name, granted_cols in privs:
            if name == "ALL PRIVILEGES" or (name == priv and not granted_cols):
                return True          # database- or table-wide
            if name == priv and cols and set(cols) <= granted_cols:
                return True          # column grant covering every needed column
    return False

for priv, table, cols in need:
    label = f"{priv}{' (' + ', '.join(cols) + ')' if cols else ''} ON {table}"
    print("ok" if has(priv, table, cols) else "missing", label)
PY
)
fi

echo "5. Trunk From domain"
# A carrier that needs a From domain had it on its Asterisk endpoint; FreeSWITCH
# takes it from trunks.from_domain. Matched on the value, not the endpoint name.
# Every query's exit status is checked: empty output from a FAILED query (no DB
# access, or the from_domain migration not run yet) is not "nothing to fix".
# RG on 2026-12-03 passed this check with the column missing (error 1054 hidden).
if ! has_ps=$(app_sql "SHOW TABLES LIKE 'ps_endpoints'"); then
    bad "cannot query the app database as the Laravel .env user"
elif [[ -z "$has_ps" ]]; then
    info "no ps_endpoints table (nothing to carry over)"
elif ! has_col=$(app_sql "SHOW COLUMNS FROM trunks LIKE 'from_domain'") || [[ -z "$has_col" ]]; then
    bad "trunks.from_domain column missing: run migration 2026_11_08_000001_add_from_domain_to_trunks (runbook 1.7)"
elif ! lost=$(app_sql "SELECT DISTINCT e.from_domain FROM ps_endpoints e
        WHERE COALESCE(e.from_domain, '') <> ''
          AND e.id NOT IN (SELECT username FROM sip_accounts)
          AND NOT EXISTS (SELECT 1 FROM trunks t WHERE t.from_domain = e.from_domain)"); then
    bad "From domain query failed"
elif [[ -z "$lost" ]]; then
    ok "every Asterisk trunk From domain is set on a trunk"
else
    bad "From domain(s) not on any trunk: $(echo "$lost" | tr '\n' ' ')(set trunks.from_domain)"
fi

echo "5b. CDR millisecond column"
# The FreeSWITCH engine writes call_records.billmsec when a call ends: without the
# column every CDR finalisation fails. Runbook 2.2a adds it.
if ! col=$(app_sql "SHOW COLUMNS FROM call_records LIKE 'billmsec'"); then
    bad "cannot query call_records"
elif [[ -z "$col" ]]; then
    bad "call_records.billmsec missing (runbook 2.2a)"
else
    ok "call_records.billmsec present"
fi

echo "6. Ports"
listeners=$(ss -ltnupH 2>/dev/null)
for port in 5060 8021 8084; do
    procs=$(echo "$listeners" | awk -v p=":$port" '$5 ~ p"$"' | grep -o 'users:(("[^"]*"' | sed -e 's/users:(("//' -e 's/"$//' | sort -u | tr '\n' ' ')
    others=$(echo "$procs" | tr ' ' '\n' | grep -vE '^(freeswitch|asterisk|python3?(\.[0-9]+)?|uvicorn)?$' | tr '\n' ' ')
    if [[ -z "$procs" ]]; then ok "port $port free"
    elif [[ -n "$others" ]]; then bad "port $port held by: $others"
    else
        [[ "$procs" == *asterisk* ]] && info "port $port: asterisk (stops in the window)" || ok "port $port: $procs"
    fi
done

echo "7. Python dependencies"
kv=$("$APP/python-services/venv/bin/python" -c "import kombu; print(kombu.__version__)" 2>/dev/null)
[[ "$kv" == "5.6.2" ]] && ok "kombu 5.6.2" || bad "kombu '${kv:-not importable}' (requirements.txt pins 5.6.2)"

echo "8. Disk"
free_gb=$(df -BG --output=avail / | tail -n 1 | tr -dc '0-9')
[[ "${free_gb:-0}" -ge 5 ]] && ok "${free_gb} GB free on /" || bad "only ${free_gb:-0} GB free on / (need 5)"

if [[ -n "$SNAP" ]]; then
    echo "9. Rollback prerequisites ($SNAP)"
    (cd "$SNAP" 2>/dev/null && sha256sum -c --quiet SHA256SUMS >/dev/null 2>&1) \
        && ok "snapshot checksums" || bad "snapshot missing or altered (run snapshot-asterisk.sh)"
    compgen -G "$SNAP/debs/*.deb" >/dev/null && ok "Asterisk .debs saved ($(ls "$SNAP"/debs/*.deb | wc -l))" \
        || bad "no .debs in $SNAP/debs: a rollback after a purge would need the Ubuntu archive"
    if [[ -d "$APP/.git" ]]; then
        sudo -u "$(stat -c %U "$APP/.git")" git -c core.hooksPath=/dev/null -C "$APP" \
            rev-parse -q --verify refs/tags/pre-freeswitch-cutover >/dev/null 2>&1 \
            && ok "git tag pre-freeswitch-cutover" || bad "git tag pre-freeswitch-cutover missing"
    else
        [[ -s "$SNAP/app.tgz" ]] && ok "app.tgz in the snapshot" || bad "no git checkout and no app.tgz to roll the app back to"
    fi
fi

echo "preflight: $FAILS failed"
exit "$FAILS"
