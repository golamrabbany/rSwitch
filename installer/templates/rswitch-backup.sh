#!/bin/bash
# rSwitch Daily Backup Script — runs at 2 AM via cron
# Backs up: MySQL database, FreeSWITCH config + trunk gateways, environment files
#
# HISTORY: this script silently produced 20-byte (empty) database dumps for
# weeks. mysqldump was invoked with NO credentials, so it failed with
# "Access denied for user 'root'@'localhost'", stderr was sent to /dev/null,
# and `gzip` of empty input exited 0 — leaving a valid-looking .sql.gz and a
# "Backup complete" line in the log. The result was no recoverable database
# backup at all, discovered only when one was needed.
#
# Hence the rules below: authenticate explicitly, never discard stderr, use
# pipefail so a failed mysqldump is not masked by a successful gzip, and
# VERIFY the artifact rather than trusting the exit code.
set -uo pipefail
# The dump holds every account and balance, the env files and FreeSWITCH config hold
# passwords (DB, ESL, trunks): root-only, never world-readable.
umask 077

# Backups live on their own volume when the server has one (RG: LV ubuntu-vg/backup
# at /backup), so a growing backup set can never fill the disk MySQL and FreeSWITCH
# run on (21 Jul 2026: a full root disk took the site down). If /backup is listed
# in fstab but NOT mounted, it is just an empty directory on the root disk: refuse,
# rather than silently filling / with dumps.
if mountpoint -q /backup; then
    BACKUP_DIR=/backup/rswitch
elif grep -qE '^[^#]*[[:space:]]/backup[[:space:]]' /etc/fstab; then
    echo "[$(date)] Backup FAILED — /backup is in fstab but not mounted; refusing to write to the root disk" >&2
    logger -p daemon.err -t rswitch-backup "rSwitch backup FAILED — /backup volume not mounted"
    exit 1
else
    BACKUP_DIR=/var/backups/rswitch
fi
DATE=$(date +%Y-%m-%d_%H%M)
KEEP_DAYS=14
# Smallest plausible real dump. An empty gzip is ~20 bytes; a schema-only dump
# of this app is tens of KB. Anything under this means the dump did not happen.
MIN_DB_BYTES=100000

mkdir -p "$BACKUP_DIR"
# 711, not 700: other users may pass through but not list it. Without /backup this is
# /var/backups/rswitch, whose cdr/ subfolder belongs to the engine (www-data):
# partition_maintenance archives old CDR partitions there and stops on its first line
# if it cannot reach it, so no future partitions get created either (5 Dec 2026).
# The dumps themselves stay root-only: umask 077 makes every file 0600.
chmod 711 "$BACKUP_DIR"
rc=0

echo "[$(date)] Starting rSwitch backup..."

# ── MySQL database dump ────────────────────────────────────────────────────
# --defaults-file supplies credentials; without it cron's root has no MySQL
# grant on this host and the dump fails.
DB_FILE="${BACKUP_DIR}/db_${DATE}.sql.gz"
if mysqldump --defaults-file=/etc/mysql/debian.cnf \
       --single-transaction --routines --triggers rswitch | gzip > "$DB_FILE"; then
    size=$(stat -c%s "$DB_FILE" 2>/dev/null || echo 0)
    if [ "$size" -lt "$MIN_DB_BYTES" ]; then
        echo "  DB: FAILED — dump is only ${size} bytes (expected >= ${MIN_DB_BYTES})." >&2
        echo "      Treating as failure; keeping the file for inspection." >&2
        rc=1
    else
        echo "  DB: OK $(du -h "$DB_FILE" | awk '{print $1}')"
        # Prove it is a readable dump, not just a non-empty file.
        if ! gzip -t "$DB_FILE" 2>/dev/null; then
            echo "  DB: FAILED — archive is corrupt (gzip -t)." >&2
            rc=1
        fi
    fi
else
    echo "  DB: FAILED — mysqldump exited non-zero (see error above)." >&2
    rc=1
fi

# ── FreeSWITCH config (includes the trunk gateway files Laravel writes) ──────
if tar czf "${BACKUP_DIR}/freeswitch_${DATE}.tar.gz" -C /etc freeswitch/ default/rswitch-freeswitch; then
    echo "  FreeSWITCH config: OK"
else
    echo "  FreeSWITCH config: FAILED" >&2
    rc=1
fi

# ── Environment files ──────────────────────────────────────────────────────
if tar czf "${BACKUP_DIR}/env_${DATE}.tar.gz" \
        /var/www/rswitch/.env \
        /var/www/rswitch/python-services/.env; then
    echo "  Environment files: OK"
else
    echo "  Environment files: FAILED" >&2
    rc=1
fi

# ── Cleanup old backups ────────────────────────────────────────────────────
# Only prune once we know today's database dump is good, so a run of failures
# can never age out the last usable backup.
if [ "$rc" -eq 0 ]; then
    # Top level only: /var/backups/rswitch/cdr holds the CDR partition archives
    # (billing/tasks.py), which may be the only copy of dropped partitions.
    find "$BACKUP_DIR" -maxdepth 1 -type f -name '*.gz' -mtime +${KEEP_DAYS} -delete
    echo "  Cleaned backups older than ${KEEP_DAYS} days"
else
    echo "  SKIPPING cleanup — this run failed, retaining all existing backups" >&2
fi

if [ "$rc" -eq 0 ]; then
    echo "[$(date)] Backup complete"
else
    echo "[$(date)] Backup FAILED — see errors above" >&2
    logger -p daemon.err -t rswitch-backup "rSwitch backup FAILED — no usable database dump"
fi
exit "$rc"
