#!/bin/bash
#
# rSwitch Updater
# Updates the application to the latest version
#
set -e

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
CYAN='\033[0;36m'
NC='\033[0m'

INSTALL_DIR="/var/www/rswitch"

log_info() { echo -e "${CYAN}[INFO]${NC} $1"; }
log_success() { echo -e "${GREEN}[SUCCESS]${NC} $1"; }
log_warning() { echo -e "${YELLOW}[WARNING]${NC} $1"; }
log_error() { echo -e "${RED}[ERROR]${NC} $1"; }

check_root() {
    if [[ $EUID -ne 0 ]]; then
        log_error "This script must be run as root"
        exit 1
    fi
}

print_banner() {
    echo -e "${CYAN}"
    echo "╔══════════════════════════════════════════════════════════════════╗"
    echo "║                      rSwitch Updater                             ║"
    echo "╚══════════════════════════════════════════════════════════════════╝"
    echo -e "${NC}"
}

check_installation() {
    if [[ ! -d "$INSTALL_DIR" ]]; then
        log_error "rSwitch not found at $INSTALL_DIR"
        exit 1
    fi

    if [[ ! -f "$INSTALL_DIR/.env" ]]; then
        log_error "Environment file not found"
        exit 1
    fi
}

backup_application() {
    log_info "Creating backup..."

    BACKUP_DIR="/root/rswitch-backups"
    BACKUP_FILE="$BACKUP_DIR/rswitch-$(date +%Y%m%d_%H%M%S).tar.gz"

    mkdir -p $BACKUP_DIR

    # Backup application files (excluding vendor and node_modules)
    tar -czf $BACKUP_FILE \
        --exclude="$INSTALL_DIR/vendor" \
        --exclude="$INSTALL_DIR/node_modules" \
        --exclude="$INSTALL_DIR/storage/logs/*" \
        -C $(dirname $INSTALL_DIR) \
        $(basename $INSTALL_DIR)

    # Backup database
    if [[ -f /root/rswitch-credentials.txt ]]; then
        DB_PASS=$(grep "^Password:" /root/rswitch-credentials.txt | head -1 | awk '{print $2}')
        mysqldump -u rswitch -p"$DB_PASS" rswitch > "$BACKUP_DIR/rswitch-db-$(date +%Y%m%d_%H%M%S).sql"
    fi

    log_success "Backup created: $BACKUP_FILE"
}

enable_maintenance() {
    log_info "Enabling maintenance mode..."
    cd $INSTALL_DIR
    sudo -u www-data php artisan down --retry=60 --refresh=15
}

disable_maintenance() {
    log_info "Disabling maintenance mode..."
    cd $INSTALL_DIR
    sudo -u www-data php artisan up
}

update_application() {
    log_info "Updating application..."
    cd $INSTALL_DIR

    # Pull latest code from git
    GIT_REPO="https://github.com/golamrabbany/rSwitch.git"
    if [[ -d "$INSTALL_DIR/.git" ]]; then
        log_info "Pulling latest code from git..."
        git fetch origin master 2>&1
        git reset --hard origin/master 2>&1
        log_success "Code updated from git ($(git rev-parse --short HEAD))"
    else
        log_info "Initializing git repository..."
        git init
        git config --global --add safe.directory "$INSTALL_DIR"
        # Check if token is provided or prompt for it
        if [[ -f /root/.rswitch-git-token ]]; then
            GIT_TOKEN=$(cat /root/.rswitch-git-token)
            GIT_REPO="https://golamrabbany:${GIT_TOKEN}@github.com/golamrabbany/rSwitch.git"
        else
            log_warning "No git token found. Create /root/.rswitch-git-token with your GitHub PAT"
            log_info "Or run: echo 'ghp_YOUR_TOKEN' > /root/.rswitch-git-token"
        fi
        git remote add origin "$GIT_REPO"
        git fetch origin master 2>&1
        git reset --hard origin/master 2>&1
        log_success "Git repository initialized and code pulled"
    fi

    # Clear caches
    log_info "Clearing caches..."
    sudo -u www-data php artisan optimize:clear

    # Update Composer dependencies
    log_info "Updating Composer dependencies..."
    sudo -u www-data composer install --no-dev --optimize-autoloader --no-interaction

    # Update NPM dependencies
    log_info "Updating NPM dependencies..."
    sudo -u www-data npm ci

    # Build assets
    log_info "Building frontend assets..."
    sudo -u www-data npm run build

    # Run migrations
    log_info "Running database migrations..."
    sudo -u www-data php artisan migrate --force

    # Cache configuration
    log_info "Caching configuration..."
    sudo -u www-data php artisan config:cache
    sudo -u www-data php artisan route:cache
    sudo -u www-data php artisan view:cache

    # Update MySQL tuning if template exists
    if [[ -f "$INSTALL_DIR/installer/templates/mysql-tuning.cnf.template" ]]; then
        TOTAL_RAM_MB=$(free -m | awk '/^Mem:/{print $2}')
        BUFFER_POOL_MB=$((TOTAL_RAM_MB * 65 / 100))
        BUFFER_POOL_SIZE="${BUFFER_POOL_MB}M"

        if [[ -d "/etc/mysql/mysql.conf.d" ]]; then
            MYSQL_CONF_DIR="/etc/mysql/mysql.conf.d"
        else
            MYSQL_CONF_DIR="/etc/my.cnf.d"
        fi

        sed "s/__BUFFER_POOL_SIZE__/${BUFFER_POOL_SIZE}/" \
            "$INSTALL_DIR/installer/templates/mysql-tuning.cnf.template" \
            > "${MYSQL_CONF_DIR}/rswitch-tuning.cnf"

        systemctl restart mysql 2>/dev/null || systemctl restart mysqld 2>/dev/null
        log_info "MySQL tuning updated (buffer_pool=${BUFFER_POOL_SIZE})"
    fi

    # Ensure CDR archive directory exists
    mkdir -p /var/backups/rswitch/cdr
    chown www-data:www-data /var/backups/rswitch/cdr 2>/dev/null || true

    # FreeSWITCH: refresh its configuration from docker/freeswitch/conf.
    # Never restarts FreeSWITCH (that drops every call): XML and ACLs reload live,
    # trunk gateway files and recordings are left alone.
    if [[ -f "$INSTALL_DIR/installer/lib/freeswitch.sh" && -x /usr/local/freeswitch/bin/freeswitch ]]; then
        # shellcheck source=lib/freeswitch.sh
        source "$INSTALL_DIR/installer/lib/freeswitch.sh"
        log_info "Updating FreeSWITCH configuration..."
        fs_setup_dirs
        fs_install_config "$INSTALL_DIR"
        fs_install_systemd_unit "$INSTALL_DIR" --no-enable
        fs_install_fail2ban "$INSTALL_DIR"
        systemctl reload fail2ban 2>/dev/null || true
        if fs_cli -x status >/dev/null 2>&1; then
            fs_cli -x reloadxml >/dev/null
            fs_cli -x reloadacl >/dev/null
            fs_cli -x "sofia profile external rescan" >/dev/null
        fi
        log_success "FreeSWITCH configuration updated (XML + ACLs reloaded)"
        log_warning "Changed Sofia profile parameters apply only after 'fs_cli -x \"sofia profile <internal|external> restart\"', which drops that profile's calls: do it in a quiet window."
    else
        log_warning "FreeSWITCH is not installed: run install.sh, or follow docs/freeswitch/rg-cutover-runbook.md on a server being migrated."
    fi

    mkdir -p "$INSTALL_DIR/storage/app/private/voice-files"
    chown www-data:www-data "$INSTALL_DIR/storage/app/private/voice-files"

    # Ensure PYTHON_API_URL is in .env (added in v2.x for registration status)
    if ! grep -q 'PYTHON_API_URL' "$INSTALL_DIR/.env" 2>/dev/null; then
        echo -e "\n# Python Billing API (bare metal = localhost:8001)\nPYTHON_API_URL=http://127.0.0.1:8001" >> "$INSTALL_DIR/.env"
        log_success "Added PYTHON_API_URL to .env"
    fi

    # Ensure LISTEN_TOKEN_SECRET is present (added for live call listening).
    # On an all-in-one box this same value must be in BOTH the Laravel .env and
    # the Python engine .env. Generate once if missing and sync both.
    if ! grep -q '^LISTEN_TOKEN_SECRET=' "$INSTALL_DIR/.env" 2>/dev/null; then
        LISTEN_TOKEN_SECRET=$(openssl rand -hex 32)
        echo -e "\n# Live-listen token secret (shared with Python engine)\nLISTEN_TOKEN_SECRET=${LISTEN_TOKEN_SECRET}" >> "$INSTALL_DIR/.env"
        log_success "Added LISTEN_TOKEN_SECRET to Laravel .env"
    else
        LISTEN_TOKEN_SECRET=$(grep '^LISTEN_TOKEN_SECRET=' "$INSTALL_DIR/.env" | head -n1 | cut -d= -f2)
    fi
    # Sync into the engine .env (all-in-one box only; split deploys manage the
    # engine .env on the other machine).
    if [[ -f "$INSTALL_DIR/python-services/.env" ]]; then
        if ! grep -q '^LISTEN_TOKEN_SECRET=' "$INSTALL_DIR/python-services/.env" 2>/dev/null; then
            echo "LISTEN_TOKEN_SECRET=${LISTEN_TOKEN_SECRET}" >> "$INSTALL_DIR/python-services/.env"
            log_success "Added LISTEN_TOKEN_SECRET to engine .env"
        fi
    fi

    # Ensure the engine DB user can write live-listen stop-audit rows.
    # Older all-in-one installs granted python_svc SELECT-only on audit_logs.
    # (engine-only installs already grant ALL, so this is a no-op there.)
    DB_NAME_U=$(grep '^DB_DATABASE=' "$INSTALL_DIR/.env" 2>/dev/null | head -n1 | cut -d= -f2)
    if [[ -n "$DB_NAME_U" ]]; then
        GRANT_SQL="GRANT INSERT ON \`${DB_NAME_U}\`.audit_logs TO 'python_svc'@'localhost'; FLUSH PRIVILEGES;"
        if [[ -f /etc/mysql/debian.cnf ]]; then
            mysql --defaults-file=/etc/mysql/debian.cnf -e "$GRANT_SQL" 2>/dev/null && \
                log_success "Granted python_svc INSERT on audit_logs" || true
        else
            mysql -u root -e "$GRANT_SQL" 2>/dev/null && \
                log_success "Granted python_svc INSERT on audit_logs" || true
        fi

        # Ensure the engine can record SIP registrations. Without this the
        # UPDATE in monitoring/fs_monitor.py fails with MySQL 1142 on every
        # registration and last_registered_at/_ip stay NULL forever, so the
        # "is this phone alive" indicator is dead across every portal.
        REG_GRANT_SQL="GRANT UPDATE (last_registered_at, last_registered_ip) ON \`${DB_NAME_U}\`.sip_accounts TO 'python_svc'@'localhost'; FLUSH PRIVILEGES;"
        if [[ -f /etc/mysql/debian.cnf ]]; then
            mysql --defaults-file=/etc/mysql/debian.cnf -e "$REG_GRANT_SQL" 2>/dev/null && \
                log_success "Granted python_svc UPDATE on sip_accounts registration columns" || true
        else
            mysql -u root -e "$REG_GRANT_SQL" 2>/dev/null && \
                log_success "Granted python_svc UPDATE on sip_accounts registration columns" || true
        fi

        # Voice broadcast: the engine updates campaign and number status
        # (broadcast/tasks.py, call_control/broadcast_handler.py). Without these the
        # cleanup task fails with MySQL 1142 every few minutes and campaigns never advance.
        BC_GRANT_SQL="GRANT SELECT, UPDATE ON \`${DB_NAME_U}\`.broadcasts TO 'python_svc'@'localhost'; GRANT SELECT, UPDATE ON \`${DB_NAME_U}\`.broadcast_numbers TO 'python_svc'@'localhost'; FLUSH PRIVILEGES;"
        if [[ -f /etc/mysql/debian.cnf ]]; then
            mysql --defaults-file=/etc/mysql/debian.cnf -e "$BC_GRANT_SQL" 2>/dev/null && \
                log_success "Granted python_svc UPDATE on broadcast tables" || true
        else
            mysql -u root -e "$BC_GRANT_SQL" 2>/dev/null && \
                log_success "Granted python_svc UPDATE on broadcast tables" || true
        fi
    fi

    # Ensure ffmpeg is installed (needed for voice file conversion)
    if ! command -v ffmpeg &>/dev/null; then
        log_info "Installing ffmpeg (required for voice broadcast)..."
        apt-get update -qq && apt-get install -y -qq ffmpeg >/dev/null 2>&1 || \
        yum install -y -q ffmpeg >/dev/null 2>&1 || \
        log_warning "Could not install ffmpeg — voice file upload will not work"
    fi

    # Apply kernel tuning if not already present
    if [[ ! -f /etc/sysctl.d/99-rswitch-voip.conf ]]; then
        log_info "Applying kernel tuning..."
        cat > /etc/sysctl.d/99-rswitch-voip.conf << 'SYSEOF'
net.core.rmem_max = 26214400
net.core.wmem_max = 26214400
net.core.rmem_default = 1048576
net.core.wmem_default = 1048576
net.core.somaxconn = 4096
net.core.netdev_max_backlog = 5000
net.ipv4.tcp_max_syn_backlog = 4096
net.ipv4.tcp_tw_reuse = 1
net.ipv4.tcp_fin_timeout = 15
net.ipv4.udp_mem = 65536 131072 262144
net.ipv4.udp_rmem_min = 8192
net.ipv4.udp_wmem_min = 8192
fs.file-max = 262144
SYSEOF
        sysctl -p /etc/sysctl.d/99-rswitch-voip.conf 2>/dev/null || true
        log_success "Kernel tuning applied"
    fi

    # Ensure FreeSWITCH runs (start only: a restart would drop live calls)
    if [[ -f /etc/systemd/system/freeswitch.service ]]; then
        # Only a FreeSWITCH that is meant to run (enabled): before a cutover the
        # unit is installed but disabled, and starting it would fight Asterisk for 5060.
        if systemctl is-enabled --quiet freeswitch && ! systemctl is-active --quiet freeswitch; then
            systemctl start freeswitch
            log_success "FreeSWITCH started"
        fi
    fi

    # Update Python services
    log_info "Updating Python billing + call control services..."
    if [[ -d "$INSTALL_DIR/python-services" ]]; then
        cd "$INSTALL_DIR/python-services"
        if [[ -d "venv" ]]; then
            source venv/bin/activate
            pip install -r requirements.txt --quiet 2>/dev/null
            deactivate
        else
            log_warning "Python venv not found — creating..."
            python3 -m venv venv
            source venv/bin/activate
            pip install --upgrade pip --quiet
            pip install -r requirements.txt --quiet
            deactivate
        fi
        chown -R www-data:www-data "$INSTALL_DIR/python-services"
        log_success "Python services updated"
    fi

    # Update supervisor config (add broadcast queue if missing)
    if [[ -f "$INSTALL_DIR/installer/templates/supervisor.conf.template" ]]; then
        SUPERVISOR_CONF="/etc/supervisor/conf.d/rswitch.conf"
        [[ ! -f "$SUPERVISOR_CONF" ]] && SUPERVISOR_CONF="/etc/supervisord.d/rswitch.conf"
        if [[ -f "$SUPERVISOR_CONF" ]] && ! grep -q "broadcast" "$SUPERVISOR_CONF"; then
            log_info "Adding broadcast queue to Celery worker..."
            sed -i 's/-Q billing,monitoring/-Q billing,monitoring,broadcast/' "$SUPERVISOR_CONF"
        fi
    fi

    # Restart all supervisor services
    log_info "Restarting all services..."
    supervisorctl reread 2>/dev/null || true
    supervisorctl update 2>/dev/null || true
    supervisorctl restart rswitch-worker:* 2>/dev/null || true
    supervisorctl restart rswitch-api 2>/dev/null || true
    supervisorctl restart rswitch-celery 2>/dev/null || true
    supervisorctl restart rswitch-celery-beat 2>/dev/null || true

    log_success "Application updated"
}

main() {
    print_banner
    check_root
    check_installation

    echo ""
    log_warning "This will update rSwitch to the latest version."
    log_info "A backup will be created before updating."
    echo ""
    read -p "Continue with update? (Y/n): " -n 1 -r
    echo
    if [[ $REPLY =~ ^[Nn]$ ]]; then exit 0; fi

    backup_application
    enable_maintenance
    update_application
    disable_maintenance

    echo ""
    log_success "rSwitch has been updated successfully!"
    echo ""
}

main "$@"
