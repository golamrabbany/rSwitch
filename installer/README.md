# rSwitch Installer

Automated installation scripts for rSwitch VoIP Billing & Routing Platform.

## System Requirements

### Supported Operating Systems
- Ubuntu 22.04 LTS
- Ubuntu 24.04 LTS
- Debian 12 (Bookworm)

FreeSWITCH is built from source with the same pinned versions as
`docker/freeswitch/Dockerfile`; the installer stops before changing anything on
any other OS. Single server only: the split App/Engine installers are retired
(see `install-engine.sh`).

### Minimum Hardware
- **CPU:** 4 cores
- **RAM:** 8 GB
- **Storage:** 40 GB SSD
- **Network:** 1 Gbps

### Recommended Hardware (1000+ concurrent calls)
- **CPU:** 16+ cores
- **RAM:** 32+ GB
- **Storage:** 100+ GB SSD
- **Network:** 1 Gbps with low latency

### Software Components Installed
- PHP 8.3 + FPM + extensions
- MySQL 8.x
- Redis 7.x
- Nginx
- Node.js 20.x
- Composer
- FreeSWITCH 1.10.12 (built from source, with mod_bcg729 + mod_audio_stream)
- Python 3.12 + FastAPI + Celery (Billing Engine + Call Control + Live Monitoring)
- Supervisor (process management)
- Fail2Ban (SSH + SIP + Nginx protection)
- UFW Firewall
- Let's Encrypt SSL (optional)
- Monitoring + Backup scripts

## Quick Start

### 1. Download and Extract

```bash
# Clone or download rSwitch to your server
cd /tmp
git clone https://github.com/your-repo/rswitch.git
cd rswitch/installer
```

### 2. Run Installer

```bash
chmod +x install.sh
sudo ./install.sh
```

### 3. Follow Prompts

The installer will ask for:
- **Domain name:** Your FQDN (e.g., `voip.example.com`)
- **Admin email:** Email for the admin account
- **Admin password:** Leave empty to auto-generate
- **IP for phones / SIP accounts:** the address phones register to (default: first IP)
- **IP for carrier trunks:** the address carriers send to (default: same IP; carriers then use port 5080)
- **Installation directory:** Default `/var/www/rswitch`

The first install compiles FreeSWITCH (about 30-40 minutes on 8 cores); later runs reuse the build.

### 4. Post-Installation

After installation completes:

```bash
# Obtain SSL certificate
sudo certbot --nginx -d your-domain.com

# Check FreeSWITCH (the installer starts it once the engine is up)
sudo fs_cli -x 'sofia status'

# Verify all services
sudo ./troubleshoot.sh
```

## What Gets Installed

| Component | Version | Description |
|-----------|---------|-------------|
| PHP | 8.3 | With FPM and extensions |
| Composer | Latest | PHP dependency manager |
| Node.js | 20.x | JavaScript runtime |
| MySQL | 8.0 | Database server |
| Redis | Latest | Cache and queue |
| Nginx | Latest | Web server |
| FreeSWITCH | 1.10.12 | SIP switch (built from source) |
| Supervisor | Latest | Process manager |
| Certbot | Latest | SSL certificate |
| Fail2Ban | Latest | Security |
| UFW | Latest | Firewall |

## Directory Structure

```
/var/www/rswitch/          # Application directory
├── app/                   # Laravel application
├── public/                # Web root
├── storage/               # Logs, cache, uploads
│   └── logs/
│       ├── laravel.log    # Application log
│       └── worker.log     # Queue worker log
├── python-services/       # Billing engine + call control (FreeSWITCH talks to it)
└── .env                   # Configuration

/etc/freeswitch/           # FreeSWITCH configuration (from docker/freeswitch/conf)
├── vars.xml               # Reads /etc/default/rswitch-freeswitch
├── sip_profiles/
│   ├── internal.xml       # Phones (SIP accounts)
│   ├── external.xml       # Carriers
│   └── external/          # Trunk gateways, written by Laravel (trunk-*.xml)
└── autoload_configs/      # Modules, event socket, xml_curl -> engine

/etc/default/rswitch-freeswitch   # IPs, ports and secrets FreeSWITCH reads
/usr/local/freeswitch/            # FreeSWITCH binaries and modules
/var/spool/rswitch/recording/     # Call recordings
/var/spool/rswitch/voicebroadcast/ # Voice broadcast files
/var/log/freeswitch/freeswitch.log

/etc/nginx/sites-available/rswitch   # Nginx config
/etc/supervisor/conf.d/rswitch.conf  # Supervisor config
/root/rswitch-credentials.txt        # Installation credentials
```

## Scripts

### install.sh
Main installation script. Installs all components and configures the system.

```bash
sudo ./install.sh
```

### update.sh
Updates the application to the latest version. Creates a backup first.

```bash
sudo ./update.sh
```

### uninstall.sh
Removes rSwitch. Offers options to keep/remove database and FreeSWITCH.

```bash
sudo ./uninstall.sh
```

### troubleshoot.sh
Diagnostic tool that checks all services and common issues.

```bash
sudo ./troubleshoot.sh
```

## Configuration Templates

The `templates/` directory contains reference configurations:

```
templates/
├── nginx.conf.template           # Nginx site configuration
├── supervisor.conf.template      # Supervisor processes
├── freeswitch.service.template   # systemd unit
├── fail2ban-freeswitch.conf.template  # SIP auth-failure jail
└── logrotate.conf.template
```

FreeSWITCH's own configuration is not templated here: it is copied from
`docker/freeswitch/conf/`, the same files the Docker stack and the end-to-end
tests run (`installer/lib/freeswitch.sh`).

## Firewall Ports

The installer configures UFW with these rules:

| Port | Protocol | Description |
|------|----------|-------------|
| 22 | TCP | SSH |
| 80 | TCP | HTTP |
| 443 | TCP | HTTPS |
| 5060 | UDP/TCP | SIP signaling (phones; carriers too when they have their own IP) |
| 5080 | UDP/TCP | SIP signaling for carriers (single-IP servers) |
| 10000-40000 | UDP | RTP media |
| 8021, 8084 | TCP | Denied from outside: FreeSWITCH event socket and engine call sockets are localhost-only |

## Services Management

```bash
# Check all services
systemctl status php8.3-fpm nginx mysql redis-server freeswitch supervisor

# Restart services
sudo systemctl restart php8.3-fpm
sudo systemctl restart nginx
# FreeSWITCH: a restart drops every call. Reload instead where possible:
sudo fs_cli -x reloadxml

# Supervisor processes
sudo supervisorctl status
sudo supervisorctl restart rswitch-worker:*
sudo supervisorctl restart rswitch-api   # engine: call control + billing

# View logs
tail -f /var/www/rswitch/storage/logs/laravel.log
tail -f /var/log/freeswitch/freeswitch.log
```

## Troubleshooting

### Database Connection Failed
```bash
# Check MySQL status
systemctl status mysql

# Test connection
mysql -u rswitch -p -e "SELECT 1"

# Check .env credentials
cat /var/www/rswitch/.env | grep DB_
```

### Queue Workers Not Running
```bash
# Check supervisor status
supervisorctl status

# Restart workers
supervisorctl restart rswitch-worker:*

# View worker logs
tail -f /var/www/rswitch/storage/logs/worker.log
```

### FreeSWITCH Not Running
```bash
systemctl status freeswitch
journalctl -u freeswitch -n 50

# Both Sofia profiles must be RUNNING (internal = phones, external = carriers)
fs_cli -x "sofia status"

# fs_cli refused? Its password (/etc/fs_cli.conf) must match the ESL password
grep ESL_PASSWORD /etc/default/rswitch-freeswitch
```

### SIP Registration Failed
```bash
# Registered phones (ask Sofia; the "show registrations" table can be stale)
fs_cli -x "sofia xmlstatus profile internal reg"

# Directory comes from the engine: is it up?
curl -s http://127.0.0.1:8001/api/health

# Watch auth failures (these also feed the fail2ban freeswitch jail)
grep "SIP auth failure" /var/log/freeswitch/freeswitch.log | tail
```

### Calls Not Routing
```bash
# Engine call-control socket FreeSWITCH connects to for every call
ss -tlnp | grep 8084
supervisorctl status rswitch-api

# Carrier gateways written by Laravel
fs_cli -x "sofia status gateway"
```

### Permission Issues
```bash
# Fix storage permissions
sudo chown -R www-data:www-data /var/www/rswitch/storage
sudo chmod -R 775 /var/www/rswitch/storage

# Fix bootstrap cache
sudo chown -R www-data:www-data /var/www/rswitch/bootstrap/cache
sudo chmod -R 775 /var/www/rswitch/bootstrap/cache
```

## SSL Certificate

Obtain a free SSL certificate with Certbot:

```bash
# Install certificate
sudo certbot --nginx -d your-domain.com

# Test renewal
sudo certbot renew --dry-run

# Auto-renewal is configured automatically
```

## Backup

### Manual Backup
```bash
# Backup application
tar -czf rswitch-backup-$(date +%Y%m%d).tar.gz \
    --exclude=/var/www/rswitch/vendor \
    --exclude=/var/www/rswitch/node_modules \
    /var/www/rswitch

# Backup database
mysqldump -u rswitch -p rswitch > rswitch-db-$(date +%Y%m%d).sql
```

### Automated Backup
Add to crontab:
```bash
0 2 * * * /path/to/backup-script.sh
```

## Security Recommendations

1. **Change default passwords** stored in `/root/rswitch-credentials.txt`
2. **Delete credentials file** after saving information securely
3. **Enable 2FA** for admin accounts
4. **Configure Fail2Ban** thresholds based on your needs
5. **Regularly update** the system and application
6. **Monitor logs** for suspicious activity
7. **Keep ports 8021/8084 closed** to the outside (FreeSWITCH event socket, engine call sockets)

## Support

For issues and feature requests, please visit:
- GitHub Issues: https://github.com/your-repo/rswitch/issues
- Documentation: https://docs.rswitch.io

## License

rSwitch is proprietary software. See LICENSE file for details.
