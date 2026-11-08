#!/usr/bin/env bash
# Write the FreeSWITCH settings into an existing rSwitch install (cutover window).
#
#   FS_INTERNAL_IP=123.136.31.91 FS_EXTERNAL_IP=10.246.31.4 write-env.sh [app_dir=/var/www/rswitch]
#
# - Backs up .env and python-services/.env to .env.pre-freeswitch ONCE (a second
#   run never overwrites the backup rollback.sh restores).
# - Reuses secrets already written (/etc/default/rswitch-freeswitch, engine .env),
#   so running it twice changes nothing; generates them otherwise.
# - Replaces each key in place (no duplicates: phpdotenv takes the first, the
#   engine the last) and drops the Asterisk AMI/AGI keys. File owner/mode kept.
# - Writes /etc/default/rswitch-freeswitch (+ /etc/fs_cli.conf) via fs_write_env.
set -euo pipefail
APP=${1:-/var/www/rswitch}
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=../lib/freeswitch.sh
source "$HERE/../lib/freeswitch.sh"

LARAVEL_ENV="$APP/.env"
ENGINE_ENV="$APP/python-services/.env"
for f in "$LARAVEL_ENV" "$ENGINE_ENV"; do
    [[ -f "$f" ]] || { echo "missing $f" >&2; exit 1; }
done

get() { [[ -f "$2" ]] || return 0; sed -n "s/^$1=//p" "$2" | tail -n 1; }   # a missing file is "no value"

# Rewrite a file without the given keys, then append KEY=VALUE lines; keeps the
# inode, so owner and mode stay as they were.
put_keys() { # put_keys <file> <drop-regex> KEY=VALUE...
    local file=$1 drop=$2 tmp
    shift 2
    tmp=$(mktemp)
    grep -vE "^(${drop})=" "$file" > "$tmp" || true
    printf '%s\n' "$@" >> "$tmp"
    cat "$tmp" > "$file"
    rm -f "$tmp"
}

for f in "$LARAVEL_ENV" "$ENGINE_ENV"; do
    if [[ ! -f "$f.pre-freeswitch" ]]; then
        cp -p "$f" "$f.pre-freeswitch"
        echo "backup: $f.pre-freeswitch"
    else
        echo "backup kept: $f.pre-freeswitch (from an earlier run)"
    fi
done

FREESWITCH_ESL_PASSWORD=$(get FREESWITCH_ESL_PASSWORD "$FS_ENV_FILE")
FREESWITCH_ESL_PASSWORD=${FREESWITCH_ESL_PASSWORD:-$(openssl rand -hex 16)}
FREESWITCH_XML_SECRET=$(get FREESWITCH_XML_SECRET "$FS_ENV_FILE")
FREESWITCH_XML_SECRET=${FREESWITCH_XML_SECRET:-$(openssl rand -hex 32)}
LISTEN_STREAM_SECRET=$(get LISTEN_STREAM_SECRET "$ENGINE_ENV")
LISTEN_STREAM_SECRET=${LISTEN_STREAM_SECRET:-$(openssl rand -hex 32)}
# Shared by Laravel and the engine: keep whichever value already exists.
LISTEN_TOKEN_SECRET=$(get LISTEN_TOKEN_SECRET "$LARAVEL_ENV")
LISTEN_TOKEN_SECRET=${LISTEN_TOKEN_SECRET:-$(get LISTEN_TOKEN_SECRET "$ENGINE_ENV")}
LISTEN_TOKEN_SECRET=${LISTEN_TOKEN_SECRET:-$(openssl rand -hex 32)}
FREESWITCH_DOMAIN=rswitch.local
export FREESWITCH_ESL_PASSWORD FREESWITCH_XML_SECRET FREESWITCH_DOMAIN

put_keys "$LARAVEL_ENV" 'AGI_[A-Z_]+|AMI_[A-Z_]+|FREESWITCH_[A-Z_]+|RECORDING_PATH|BROADCAST_VOICE_PATH|LISTEN_TOKEN_SECRET' \
    "FREESWITCH_ESL_HOST=127.0.0.1" \
    "FREESWITCH_ESL_PORT=8021" \
    "FREESWITCH_ESL_PASSWORD=$FREESWITCH_ESL_PASSWORD" \
    "FREESWITCH_DOMAIN=$FREESWITCH_DOMAIN" \
    "FREESWITCH_GATEWAY_DIR=$FS_GATEWAY_DIR" \
    "RECORDING_PATH=$FS_RECORDING_DIR" \
    "BROADCAST_VOICE_PATH=$FS_VOICE_DIR" \
    "LISTEN_TOKEN_SECRET=$LISTEN_TOKEN_SECRET"

put_keys "$ENGINE_ENV" 'ASTERISK_AMI_[A-Z_]+|FS_[A-Z_]+|ENGINE_[A-Z_]+|RECORDING_PATH|VOICE_PATH|SOUNDS_PATH|LISTEN_TOKEN_SECRET|LISTEN_STREAM_SECRET' \
    "FS_ESL_HOST=127.0.0.1" \
    "FS_ESL_PORT=8021" \
    "FS_ESL_PASSWORD=$FREESWITCH_ESL_PASSWORD" \
    "FS_DOMAIN=$FREESWITCH_DOMAIN" \
    "FS_XML_SECRET=$FREESWITCH_XML_SECRET" \
    "ENGINE_ESL_HOST=127.0.0.1" \
    "ENGINE_ESL_PORT=8084" \
    "ENGINE_ESL_ADDR=127.0.0.1:8084" \
    "ENGINE_WS_BASE=ws://127.0.0.1:8001" \
    "RECORDING_PATH=$FS_RECORDING_DIR" \
    "VOICE_PATH=$FS_VOICE_DIR" \
    "SOUNDS_PATH=$FS_SOUNDS_DIR" \
    "LISTEN_TOKEN_SECRET=$LISTEN_TOKEN_SECRET" \
    "LISTEN_STREAM_SECRET=$LISTEN_STREAM_SECRET"

fs_write_env
echo "written: $LARAVEL_ENV, $ENGINE_ENV, $FS_ENV_FILE (phones $(get FS_INTERNAL_IP "$FS_ENV_FILE"):$(get FS_INTERNAL_PORT "$FS_ENV_FILE"), carriers $(get FS_EXTERNAL_IP "$FS_ENV_FILE"):$(get FS_EXTERNAL_PORT "$FS_ENV_FILE"))"
