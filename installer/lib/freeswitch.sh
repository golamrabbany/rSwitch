#!/usr/bin/env bash
# FreeSWITCH for rSwitch on bare metal: build, configure, run.
#
# Sourced by install.sh, install-engine.sh, update.sh and the cutover scripts.
# Mirrors docker/freeswitch/Dockerfile exactly: the pinned source refs are read
# from that file's ARG lines, and the configuration is copied from
# docker/freeswitch/conf (the single source of truth). Every function is safe to
# run again: an existing build is kept, gateway files and recordings are never
# touched.
#
# Expects (optional) FS_INTERNAL_IP, FS_EXTERNAL_IP, FS_INTERNAL_PORT,
# FS_EXTERNAL_PORT, FREESWITCH_ESL_PASSWORD, FREESWITCH_XML_SECRET, ENGINE_PORT.

FS_PREFIX=/usr/local/freeswitch
FS_CONF_DIR=/etc/freeswitch
FS_GATEWAY_DIR=/etc/freeswitch/sip_profiles/external
FS_SOUNDS_DIR=/usr/share/freeswitch/sounds/rswitch
FS_RECORDING_DIR=/var/spool/rswitch/recording
FS_VOICE_DIR=/var/spool/rswitch/voicebroadcast
FS_ENV_FILE=/etc/default/rswitch-freeswitch
FS_SRC_DIR=/usr/src/rswitch-freeswitch
FS_VERSION=1.10.12
FS_REQUIRED_MODULES=(mod_bcg729 mod_audio_stream mod_xml_curl mod_sofia mod_event_socket)

_fs_log() { if declare -F log_info >/dev/null; then log_info "$*"; else echo "[freeswitch] $*"; fi; }

# --- platform ------------------------------------------------------------------

# Exit code 3 (and nothing changed) on platforms the FreeSWITCH build does not support.
fs_check_supported_os() {
    local id="" version=""
    if [[ -r /etc/os-release ]]; then
        # shellcheck disable=SC1091
        . /etc/os-release
        id="${ID:-}"; version="${VERSION_ID:-}"
    fi
    case "$id:$version" in
        debian:12*|ubuntu:22.04|ubuntu:24.04) return 0 ;;
    esac
    echo "FreeSWITCH install not supported on ${PRETTY_NAME:-unknown OS} (supported: Debian 12, Ubuntu 22.04/24.04)" >&2
    return 3
}

# --- build ---------------------------------------------------------------------

# Pinned refs, read from docker/freeswitch/Dockerfile so there is one place to bump them.
fs_ref() {
    local repo_root="$1" name="$2"
    sed -n "s/^ARG ${name}=//p" "$repo_root/docker/freeswitch/Dockerfile" | head -n 1
}

# Safe on a live switch (the RG cutover builds while Asterisk carries calls):
#  --no-upgrade   an already-installed package is left at its version. Without it
#                 apt upgrades libssl-dev/libtiff-dev to the candidate, which drags
#                 libssl3t64/openssl/libtiff6 along (RG, 2026-12-03).
#  NEEDRESTART_*  needrestart would then restart every service using the new
#                 library (Asterisk, MySQL, nginx, PHP-FPM): live calls drop.
# Running processes keep the library they loaded, so nothing changes until the
# services restart on their own schedule.
fs_install_build_deps() {
    DEBIAN_FRONTEND=noninteractive apt-get update -qq
    NEEDRESTART_SUSPEND=1 NEEDRESTART_MODE=l DEBIAN_FRONTEND=noninteractive \
    apt-get install -y -qq --no-install-recommends --no-upgrade \
        git ca-certificates build-essential cmake automake autoconf libtool libtool-bin \
        pkg-config libssl-dev zlib1g-dev libsqlite3-dev libcurl4-openssl-dev libpcre3-dev \
        libspeex-dev libspeexdsp-dev libedit-dev libldns-dev libsndfile1-dev libtiff-dev \
        libjpeg-dev uuid-dev yasm nasm libevent-dev >/dev/null
}

fs_is_built() {
    [[ -x "$FS_PREFIX/bin/freeswitch" ]] || return 1
    "$FS_PREFIX/bin/freeswitch" -version 2>/dev/null | grep -q "$FS_VERSION" || return 1
    local m
    for m in "${FS_REQUIRED_MODULES[@]}"; do
        [[ -f "$FS_PREFIX/lib/freeswitch/mod/$m.so" ]] || return 1
    done
}

_fs_clone_ref() { # url dir ref (tag or commit)
    rm -rf "$2" && mkdir -p "$2" && (
        cd "$2" && git init -q && git remote add origin "$1" \
        && git fetch -q --depth 1 origin "$3" && git checkout -q FETCH_HEAD
    )
}

fs_build_from_source() {
    local repo_root="$1" jobs
    jobs="$(nproc)"
    if fs_is_built; then
        _fs_log "FreeSWITCH $FS_VERSION already built (with ${FS_REQUIRED_MODULES[*]}); skipping build"
        return 0
    fi
    _fs_log "Building FreeSWITCH $FS_VERSION from source (-j$jobs)..."
    mkdir -p "$FS_SRC_DIR"
    (
        set -e
        cd "$FS_SRC_DIR"
        _fs_clone_ref https://github.com/freeswitch/spandsp spandsp "$(fs_ref "$repo_root" SPANDSP_REF)"
        (cd spandsp && ./bootstrap.sh && ./configure && make -j"$jobs" && make install) >/dev/null
        _fs_clone_ref https://github.com/freeswitch/sofia-sip sofia-sip "$(fs_ref "$repo_root" SOFIA_SIP_REF)"
        (cd sofia-sip && ./bootstrap.sh && ./configure && make -j"$jobs" && make install) >/dev/null
        ldconfig
        _fs_clone_ref https://github.com/signalwire/freeswitch freeswitch "$(fs_ref "$repo_root" FREESWITCH_REF)"
        cp "$repo_root/docker/freeswitch/build-modules.conf" freeswitch/modules.conf
        (cd freeswitch && ./bootstrap.sh -j \
            && ./configure --prefix="$FS_PREFIX" --disable-debug --enable-core-pgsql-support=no \
            && make -j"$jobs" && make install) >/dev/null
        _fs_clone_ref https://github.com/xadhoom/mod_bcg729 mod_bcg729 "$(fs_ref "$repo_root" MOD_BCG729_REF)"
        (cd mod_bcg729 && make FS_INCLUDES="$FS_PREFIX/include/freeswitch" \
            && install -m 0755 mod_bcg729.so "$FS_PREFIX/lib/freeswitch/mod/mod_bcg729.so") >/dev/null
        _fs_clone_ref https://github.com/amigniter/mod_audio_stream mod_audio_stream "$(fs_ref "$repo_root" MOD_AUDIO_STREAM_REF)"
        (cd mod_audio_stream && git submodule update --init --depth 1 && mkdir -p build && cd build \
            && PKG_CONFIG_PATH="$FS_PREFIX/lib/pkgconfig" cmake -DCMAKE_BUILD_TYPE=Release -DUSE_TLS=OFF .. \
            && make -j"$jobs" \
            && install -m 0755 mod_audio_stream.so "$FS_PREFIX/lib/freeswitch/mod/mod_audio_stream.so") >/dev/null
    ) || { echo "FreeSWITCH build failed" >&2; return 1; }
    ln -sf "$FS_PREFIX/bin/freeswitch" /usr/local/bin/freeswitch
    ln -sf "$FS_PREFIX/bin/fs_cli" /usr/local/bin/fs_cli
    fs_is_built || { echo "FreeSWITCH build incomplete" >&2; return 1; }
    _fs_log "FreeSWITCH $FS_VERSION built"
}

# --- layout ----------------------------------------------------------------------

fs_setup_dirs() {
    getent group freeswitch >/dev/null || groupadd -r freeswitch
    id freeswitch >/dev/null 2>&1 || useradd -r -g freeswitch -d /var/lib/freeswitch -s /usr/sbin/nologin freeswitch
    getent group www-data >/dev/null || groupadd -r www-data
    id www-data >/dev/null 2>&1 || useradd -r -g www-data -d /var/www -s /usr/sbin/nologin www-data
    # Laravel writes gateway files under /etc/freeswitch (0750 root:freeswitch).
    usermod -aG freeswitch www-data
    mkdir -p "$FS_CONF_DIR" /var/log/freeswitch /var/lib/freeswitch/db "$FS_SOUNDS_DIR" \
        "$FS_GATEWAY_DIR" "$FS_RECORDING_DIR" "$FS_VOICE_DIR"
    chown -R freeswitch:freeswitch /var/log/freeswitch /var/lib/freeswitch
    # Laravel writes gateways and voice files; FreeSWITCH reads them (files are 0640).
    chown www-data:freeswitch "$FS_GATEWAY_DIR" "$FS_VOICE_DIR"
    # FreeSWITCH writes recordings; Laravel reads them.
    chown freeswitch:www-data "$FS_RECORDING_DIR"
    chmod 2750 "$FS_GATEWAY_DIR" "$FS_RECORDING_DIR" "$FS_VOICE_DIR"
    fs_allow_fpm_gateway_writes
}

# The web app (PHP-FPM) writes trunk gateway files into $FS_GATEWAY_DIR. Distro
# php-fpm units run with ProtectSystem=full, which makes all of /etc read-only to
# the pool: every trunk save from the web then failed with "Read-only file system"
# (a CLI/su test does not see it: only the service is sandboxed). Allow exactly
# this directory; '-' = a missing directory never stops php-fpm from starting.
# php-fpm is restarted only when the override changed (reload does not apply it);
# a php-fpm restart does not touch calls.
fs_allow_fpm_gateway_writes() {
    command -v systemctl >/dev/null 2>&1 || return 0
    local unit conf want
    want=$'[Service]\nReadWritePaths=-'"$FS_GATEWAY_DIR"
    for unit in $(systemctl list-unit-files --type=service --no-legend 2>/dev/null | awk '{print $1}' | grep -E '^php([0-9.]+)?-fpm\.service$'); do
        conf="/etc/systemd/system/${unit}.d/rswitch-gateway-dir.conf"
        [[ -f "$conf" && "$(cat "$conf")" == "$want" ]] && continue
        mkdir -p "$(dirname "$conf")"
        printf '%s\n' "$want" > "$conf"
        systemctl daemon-reload
        systemctl try-restart "$unit" || true
        _fs_log "$unit may now write $FS_GATEWAY_DIR"
    done
}

# Copy the configuration (never the generated tls/ keys, never existing gateway files).
fs_install_config() {
    local repo_root="$1" src="$1/docker/freeswitch/conf"
    (cd "$src" && find . -type f ! -path './tls/*' ! -path './sip_profiles/external/*' -print0) |
        while IFS= read -r -d '' f; do
            install -D -m 0640 -o root -g freeswitch "$src/$f" "$FS_CONF_DIR/$f"
        done
    install -d -o root -g freeswitch -m 0750 "$FS_CONF_DIR"
    cp -r "$repo_root/docker/freeswitch/sounds/." "$FS_SOUNDS_DIR/"
    chmod -R a+rX "$FS_SOUNDS_DIR"
}

# Environment the configuration reads (vars.xml uses printenv), as docker-entrypoint.sh sets.
fs_write_env() {
    local first_ip internal external external_port old_umask
    first_ip="$(hostname -I 2>/dev/null | awk '{print $1}')"
    internal="${FS_INTERNAL_IP:-$first_ip}"
    external="${FS_EXTERNAL_IP:-$internal}"
    # Two profiles cannot share an ip:port. With separate phone and carrier IPs
    # (RG: eno1 / eno2) both use 5060; on a single-IP server carriers get 5080.
    if [[ -n "${FS_EXTERNAL_PORT:-}" ]]; then external_port="$FS_EXTERNAL_PORT"
    elif [[ "$external" != "$internal" ]]; then external_port=5060
    else external_port=5080; fi
    old_umask=$(umask)
    umask 077   # secrets: never world-readable, not even for a moment
    cat > "$FS_ENV_FILE" <<EOF
FREESWITCH_DOMAIN=${FREESWITCH_DOMAIN:-rswitch.local}
FREESWITCH_ESL_PASSWORD=${FREESWITCH_ESL_PASSWORD:?FREESWITCH_ESL_PASSWORD must be set}
FREESWITCH_XML_SECRET=${FREESWITCH_XML_SECRET:?FREESWITCH_XML_SECRET must be set}
FREESWITCH_XML_URL=http://127.0.0.1:${ENGINE_PORT:-8001}/freeswitch/xml
ENGINE_ESL_ADDR=127.0.0.1:8084
FS_INTERNAL_IP=$internal
FS_INTERNAL_PORT=${FS_INTERNAL_PORT:-5060}
FS_EXTERNAL_IP=$external
FS_EXTERNAL_PORT=$external_port
EOF
    chmod 0640 "$FS_ENV_FILE"
    chgrp freeswitch "$FS_ENV_FILE"
    # fs_cli otherwise tries the stock password "ClueCon" (root only: it is the ESL secret).
    printf '[default]\npassword => %s\n' "$FREESWITCH_ESL_PASSWORD" > /etc/fs_cli.conf
    chmod 0600 /etc/fs_cli.conf
    umask "$old_umask"   # the installer sourcing this keeps its own umask
}

# fs_install_systemd_unit <repo_root> [--no-enable]
# --no-enable installs/refreshes the unit but leaves its enabled state alone: used
# before a cutover (Asterisk still owns 5060, a reboot must not start FreeSWITCH)
# and by update.sh.
fs_install_systemd_unit() {
    local repo_root="$1" mode="${2:-}"
    install -m 0644 "$repo_root/installer/templates/freeswitch.service.template" /etc/systemd/system/freeswitch.service
    if [[ -d /run/systemd/system ]]; then
        systemctl daemon-reload
        [[ "$mode" == --no-enable ]] || systemctl enable freeswitch >/dev/null 2>&1
    fi
}

# fail2ban: filter.d gets the [Definition] section, jail.d the [freeswitch] section.
fs_install_fail2ban() {
    local repo_root="$1" tpl="$1/installer/templates/fail2ban-freeswitch.conf.template"
    mkdir -p /etc/fail2ban/filter.d /etc/fail2ban/jail.d
    awk '/^\[/{s=$0} s=="[Definition]"' "$tpl" > /etc/fail2ban/filter.d/freeswitch.conf
    awk '/^\[/{s=$0} s=="[freeswitch]"' "$tpl" > /etc/fail2ban/jail.d/freeswitch.conf
}
