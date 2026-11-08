#!/bin/bash
#
# rSwitch Troubleshooter
# Diagnostic tool for common issues
#
set -e

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
CYAN='\033[0;36m'
NC='\033[0m'

INSTALL_DIR="/var/www/rswitch"

ok() { echo -e "  ${GREEN}[OK]${NC} $1"; }
warn() { echo -e "  ${YELLOW}[WARN]${NC} $1"; }
fail() { echo -e "  ${RED}[FAIL]${NC} $1"; }
info() { echo -e "  ${CYAN}[INFO]${NC} $1"; }
header() { echo -e "\n${CYAN}━━━ $1 ━━━${NC}"; }

print_banner() {
    echo -e "${CYAN}"
    echo "╔══════════════════════════════════════════════════════════════════╗"
    echo "║                   rSwitch Troubleshooter                         ║"
    echo "╚══════════════════════════════════════════════════════════════════╝"
    echo -e "${NC}"
}

check_services() {
    header "Service Status"

    # PHP-FPM
    PHP_VERSION=$(php -v 2>/dev/null | head -1 | cut -d' ' -f2 | cut -d'.' -f1,2)
    if systemctl is-active --quiet php${PHP_VERSION}-fpm 2>/dev/null; then
        ok "PHP-FPM ${PHP_VERSION} is running"
    else
        fail "PHP-FPM is not running"
        info "Try: systemctl start php${PHP_VERSION}-fpm"
    fi

    # Nginx
    if systemctl is-active --quiet nginx; then
        ok "Nginx is running"
    else
        fail "Nginx is not running"
        info "Try: systemctl start nginx"
    fi

    # MySQL
    if systemctl is-active --quiet mysql; then
        ok "MySQL is running"
    else
        fail "MySQL is not running"
        info "Try: systemctl start mysql"
    fi

    # Redis
    if systemctl is-active --quiet redis-server; then
        ok "Redis is running"
    else
        fail "Redis is not running"
        info "Try: systemctl start redis-server"
    fi

    # FreeSWITCH
    if systemctl is-active --quiet freeswitch; then
        ok "FreeSWITCH is running"
    else
        warn "FreeSWITCH is not running"
        info "Try: systemctl start freeswitch   (then: journalctl -u freeswitch)"
    fi

    # Supervisor
    if systemctl is-active --quiet supervisor; then
        ok "Supervisor is running"
    else
        fail "Supervisor is not running"
        info "Try: systemctl start supervisor"
    fi
}

check_supervisor_processes() {
    header "Supervisor Processes"

    if ! command -v supervisorctl &> /dev/null; then
        fail "Supervisor not installed"
        return
    fi

    # Get supervisor status
    WORKER_STATUS=$(supervisorctl status rswitch-worker:* 2>/dev/null || echo "NOT_FOUND")
    if echo "$WORKER_STATUS" | grep -q "RUNNING"; then
        ok "Queue workers are running"
    elif echo "$WORKER_STATUS" | grep -q "NOT_FOUND"; then
        fail "Queue workers not configured"
    else
        warn "Queue workers not running"
        info "Try: supervisorctl start rswitch-worker:*"
    fi

    AGI_STATUS=$(supervisorctl status rswitch-agi 2>/dev/null || echo "NOT_FOUND")
    if echo "$AGI_STATUS" | grep -q "RUNNING"; then
        ok "AGI server is running"
    elif echo "$AGI_STATUS" | grep -q "NOT_FOUND"; then
        fail "AGI server not configured"
    else
        warn "AGI server not running"
        info "Try: supervisorctl start rswitch-agi"
    fi
}

check_database() {
    header "Database Connection"

    if [[ ! -f "$INSTALL_DIR/.env" ]]; then
        fail "Environment file not found"
        return
    fi

    # Get database credentials from .env
    DB_HOST=$(grep "^DB_HOST=" "$INSTALL_DIR/.env" | cut -d'=' -f2)
    DB_NAME=$(grep "^DB_DATABASE=" "$INSTALL_DIR/.env" | cut -d'=' -f2)
    DB_USER=$(grep "^DB_USERNAME=" "$INSTALL_DIR/.env" | cut -d'=' -f2)
    DB_PASS=$(grep "^DB_PASSWORD=" "$INSTALL_DIR/.env" | cut -d'=' -f2)

    if mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" -e "SELECT 1" "$DB_NAME" &>/dev/null; then
        ok "Database connection successful"

        # Check table count
        TABLE_COUNT=$(mysql -h "$DB_HOST" -u "$DB_USER" -p"$DB_PASS" -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME'" 2>/dev/null)
        info "Tables in database: $TABLE_COUNT"
    else
        fail "Cannot connect to database"
        info "Check database credentials in $INSTALL_DIR/.env"
    fi
}

check_redis() {
    header "Redis Connection"

    if redis-cli ping 2>/dev/null | grep -q "PONG"; then
        ok "Redis connection successful"
        REDIS_KEYS=$(redis-cli DBSIZE 2>/dev/null | grep -oP '\d+')
        info "Keys in Redis: $REDIS_KEYS"
    else
        fail "Cannot connect to Redis"
    fi
}

check_freeswitch() {
    header "FreeSWITCH Status"

    if [[ ! -x /usr/local/freeswitch/bin/freeswitch ]]; then
        fail "FreeSWITCH not installed (/usr/local/freeswitch)"
        return
    fi

    if ! systemctl is-active --quiet freeswitch; then
        warn "FreeSWITCH is not running"
        return
    fi

    if ! fs_cli -x status >/dev/null 2>&1; then
        fail "fs_cli cannot reach the event socket"
        info "Check the password in /etc/fs_cli.conf against /etc/default/rswitch-freeswitch"
        return
    fi

    # Sofia profiles: internal (phones) and external (carriers)
    PROFILES=$(fs_cli -x "sofia status" 2>/dev/null | grep -c "RUNNING" || true)
    if [[ "${PROFILES:-0}" -ge 2 ]]; then
        ok "Sofia profiles running: $PROFILES"
    else
        fail "Only ${PROFILES:-0} Sofia profile(s) RUNNING (need internal + external)"
        info "Check FS_INTERNAL_IP / FS_EXTERNAL_IP in /etc/default/rswitch-freeswitch"
    fi

    # Directory + ACLs come from the engine (mod_xml_curl)
    if fs_cli -x "module_exists mod_xml_curl" 2>/dev/null | grep -q true; then
        ok "mod_xml_curl loaded (directory + ACLs from the engine)"
    else
        fail "mod_xml_curl not loaded: phones cannot register"
    fi

    # Carrier gateways written by Laravel
    GATEWAYS=$(fs_cli -x "sofia status gateway" 2>/dev/null | grep -c "trunk-" || true)
    info "Trunk gateways loaded: ${GATEWAYS:-0}"

    # Registered phones (the core registrations table goes stale; ask Sofia)
    REGS=$(fs_cli -x "sofia xmlstatus profile internal reg" 2>/dev/null | grep -c "<registration>" || true)
    info "Registered SIP contacts: ${REGS:-0}"

    CALLS=$(fs_cli -x "show calls count" 2>/dev/null | awk '/total/ {print $1}')
    info "Active calls: ${CALLS:-0}"
}

check_permissions() {
    header "File Permissions"

    if [[ ! -d "$INSTALL_DIR" ]]; then
        fail "Application directory not found: $INSTALL_DIR"
        return
    fi

    # Check storage directory
    if [[ -w "$INSTALL_DIR/storage" ]]; then
        ok "Storage directory is writable"
    else
        fail "Storage directory is not writable"
        info "Try: chown -R www-data:www-data $INSTALL_DIR/storage"
    fi

    # Check bootstrap/cache
    if [[ -w "$INSTALL_DIR/bootstrap/cache" ]]; then
        ok "Bootstrap cache is writable"
    else
        fail "Bootstrap cache is not writable"
        info "Try: chown -R www-data:www-data $INSTALL_DIR/bootstrap/cache"
    fi

    # Check .env file
    if [[ -r "$INSTALL_DIR/.env" ]]; then
        ok ".env file exists and is readable"
    else
        fail ".env file not found or not readable"
    fi
}

check_ports() {
    header "Port Status"

    # Check web ports
    if ss -tuln | grep -q ":80 "; then
        ok "Port 80 (HTTP) is listening"
    else
        warn "Port 80 (HTTP) is not listening"
    fi

    if ss -tuln | grep -q ":443 "; then
        ok "Port 443 (HTTPS) is listening"
    else
        warn "Port 443 (HTTPS) is not listening"
    fi

    # Check SIP ports
    if ss -tuln | grep -q ":5060 "; then
        ok "Port 5060 (SIP) is listening"
    else
        warn "Port 5060 (SIP) is not listening"
    fi

    # FreeSWITCH event socket (localhost only)
    if ss -tln | grep -q ":8021 "; then
        ok "Port 8021 (FreeSWITCH ESL) is listening"
    else
        warn "Port 8021 (FreeSWITCH ESL) is not listening"
    fi
}

check_logs() {
    header "Recent Errors"

    # Laravel log
    if [[ -f "$INSTALL_DIR/storage/logs/laravel.log" ]]; then
        LARAVEL_ERRORS=$(grep -c "ERROR\|CRITICAL\|EMERGENCY" "$INSTALL_DIR/storage/logs/laravel.log" 2>/dev/null || echo "0")
        if [[ "$LARAVEL_ERRORS" -gt 0 ]]; then
            warn "Found $LARAVEL_ERRORS error(s) in Laravel log"
            info "Last error:"
            grep -E "ERROR|CRITICAL|EMERGENCY" "$INSTALL_DIR/storage/logs/laravel.log" | tail -1
        else
            ok "No errors in Laravel log"
        fi
    else
        info "Laravel log file not found"
    fi

    # Nginx error log
    if [[ -f "/var/log/nginx/error.log" ]]; then
        NGINX_ERRORS=$(tail -100 /var/log/nginx/error.log 2>/dev/null | grep -c "error\|crit\|alert" || echo "0")
        if [[ "$NGINX_ERRORS" -gt 0 ]]; then
            warn "Found $NGINX_ERRORS recent error(s) in Nginx log"
        else
            ok "No recent errors in Nginx log"
        fi
    fi
}

check_disk_space() {
    header "Disk Space"

    DISK_USAGE=$(df -h / | awk 'NR==2 {print $5}' | tr -d '%')
    if [[ "$DISK_USAGE" -lt 80 ]]; then
        ok "Disk usage: ${DISK_USAGE}%"
    elif [[ "$DISK_USAGE" -lt 90 ]]; then
        warn "Disk usage: ${DISK_USAGE}% (consider cleanup)"
    else
        fail "Disk usage: ${DISK_USAGE}% (critical)"
    fi

    # Storage directory size
    if [[ -d "$INSTALL_DIR/storage" ]]; then
        STORAGE_SIZE=$(du -sh "$INSTALL_DIR/storage" 2>/dev/null | cut -f1)
        info "Storage directory size: $STORAGE_SIZE"
    fi
}

run_artisan_check() {
    header "Laravel Application Check"

    if [[ ! -d "$INSTALL_DIR" ]]; then
        fail "Application not found"
        return
    fi

    cd $INSTALL_DIR

    # Check if artisan can run
    if sudo -u www-data php artisan --version &>/dev/null; then
        ok "Artisan command works"
    else
        fail "Artisan command failed"
        return
    fi

    # Check environment
    APP_ENV=$(sudo -u www-data php artisan env 2>/dev/null || echo "unknown")
    info "Environment: $APP_ENV"

    # Check route caching
    if [[ -f "$INSTALL_DIR/bootstrap/cache/routes-v7.php" ]]; then
        ok "Routes are cached"
    else
        info "Routes are not cached"
    fi

    # Check config caching
    if [[ -f "$INSTALL_DIR/bootstrap/cache/config.php" ]]; then
        ok "Configuration is cached"
    else
        info "Configuration is not cached"
    fi
}

show_quick_fixes() {
    header "Quick Fix Commands"

    echo ""
    echo "  Clear all caches:"
    echo "    cd $INSTALL_DIR && sudo -u www-data php artisan optimize:clear"
    echo ""
    echo "  Restart all services:"
    echo "    systemctl restart php*-fpm nginx mysql redis-server supervisor"\n    echo "  (FreeSWITCH: restarting it drops every call; reload instead: fs_cli -x reloadxml)"
    echo ""
    echo "  Restart queue workers:"
    echo "    supervisorctl restart all"
    echo ""
    echo "  View Laravel logs:"
    echo "    tail -f $INSTALL_DIR/storage/logs/laravel.log"
    echo ""
    echo "  View FreeSWITCH log:"
    echo "    tail -f /var/log/freeswitch/freeswitch.log"
    echo ""
    echo "  FreeSWITCH console:"
    echo "    fs_cli"
    echo ""
}

check_python_services() {
    header "Python Billing + Call Control"

    # Check Python API
    HTTP_CODE=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8001/api/health 2>/dev/null)
    if [ "$HTTP_CODE" = "200" ]; then
        ok "Python API responding (HTTP 200)"
        HEALTH=$(curl -s http://127.0.0.1:8001/api/health 2>/dev/null)
        echo "    Health: $HEALTH"
    else
        fail "Python API not responding (HTTP $HTTP_CODE)"
        echo "    Check: supervisorctl status rswitch-api"
        echo "    Logs:  tail /var/log/rswitch-python-api.err.log"
    fi

    # Per-call sockets FreeSWITCH connects to (call routing + billing)
    if ss -tlnp | grep -q '127.0.0.1:8084'; then
        ok "Call-control socket listening on 127.0.0.1:8084"
    else
        fail "Call-control socket NOT listening on 127.0.0.1:8084"
        echo "    The Python API must be running for call routing to work"
    fi

    # Check Celery workers
    CELERY_STATUS=$(supervisorctl status rswitch-celery 2>/dev/null | awk '{print $2}')
    if [ "$CELERY_STATUS" = "RUNNING" ]; then
        ok "Celery billing workers running"
    else
        fail "Celery billing workers: $CELERY_STATUS"
    fi

    # Check Python venv
    INSTALL_DIR="/var/www/rswitch"
    if [ -f "$INSTALL_DIR/python-services/venv/bin/python3" ]; then
        ok "Python venv exists"
    else
        fail "Python venv missing — run: cd $INSTALL_DIR/python-services && python3 -m venv venv && source venv/bin/activate && pip install -r requirements.txt"
    fi

    echo ""
}

main() {
    print_banner

    check_services
    check_supervisor_processes
    check_database
    check_redis
    check_freeswitch
    check_python_services
    check_permissions
    check_ports
    check_disk_space
    check_logs
    run_artisan_check
    show_quick_fixes
}

main "$@"
