# RG cutover: Asterisk → FreeSWITCH

Server: RG / pacevoice.net, `123.136.31.91` (Ubuntu 24.04, 40 CPU). Phones on
`eno1` 123.136.31.91, carrier on `eno2` 10.246.31.4 (route `10.243.0.0/16 via
10.246.31.1 dev eno2`). App in `/var/www/rswitch`. All commands run as root on RG
unless marked **(laptop)**.

Every command below was run in the Docker rehearsal
(`installer/tests/rehearse-cutover.sh`: Ubuntu 24.04 + systemd + Asterisk from
apt + MySQL), including the rollback: two consecutive full passes, 28/28 checks
each. Timings are from that rehearsal unless marked as estimates.

| Phase | Rehearsal |
|---|---|
| snapshot (6 `.deb`s saved, 11 MB with a small DB) | seconds; RG's `ps_*` dump is larger |
| `systemctl enable --now freeswitch` → both Sofia profiles RUNNING | 8 s |
| full `rollback.sh` (reinstall Asterisk from saved `.deb`s → Asterisk answering) | 15–17 s |

> **SSH:** RG bans rapid repeated logins (fail2ban). Keep ONE session open for the
> whole window (`tmux new -s cutover`), do not script many short logins.

## 0. Decide the window

- Traffic trough is 02:00–05:00 (≈0.09 new calls/s). Live calls on Asterisk drop
  when it stops: pick a moment with `asterisk -rx 'core show channels count'` low.
- Target: 30 min from "stop Asterisk" to go/no-go. Decision deadline: **20 min
  after Asterisk was stopped** → otherwise roll back (section 4).

## 1. Before the window (switch keeps running)

**1.1 (laptop) Ship the code.** Local `master` is not on GitHub; ship an archive.
RG runs `3170963` (last deploy 2026-07-30).

```bash
git archive --format=tar.gz -o /tmp/rswitch-master.tgz master
git diff --name-only --diff-filter=D 3170963 master > /tmp/rswitch-deleted.txt
scp /tmp/rswitch-master.tgz /tmp/rswitch-deleted.txt root@123.136.31.91:/root/
```

**1.2 Unpack the new code beside the app (not over it yet).**

```bash
mkdir -p /root/rswitch-master && tar xzf /root/rswitch-master.tgz -C /root/rswitch-master
```

**1.3 Build FreeSWITCH** (Asterisk keeps serving calls; uses CPU for ~30–40 min with `-j40`, estimate).

```bash
cd /root/rswitch-master
bash -c '. installer/lib/freeswitch.sh && fs_check_supported_os && fs_install_build_deps && fs_build_from_source /root/rswitch-master'
/usr/local/freeswitch/bin/freeswitch -version     # expect: FreeSWITCH version: 1.10.12-release...
```

**1.4 Stage FreeSWITCH config** (FreeSWITCH is NOT started; Asterisk still owns 5060).

```bash
bash -c '. installer/lib/freeswitch.sh && fs_setup_dirs && fs_install_config /root/rswitch-master && fs_install_systemd_unit /root/rswitch-master'
```

**1.5 Snapshot Asterisk** (read-only; writes only the snapshot dir).

```bash
/root/rswitch-master/installer/cutover/snapshot-asterisk.sh /root/fs-cutover-snapshot /var/www/rswitch
cat /root/fs-cutover-snapshot/asterisk-packages.txt   # expect: asterisk=1:20.6.0~dfsg+~cs6.13.40431414-2build5 and its modules
```

**1.6 Tag the deployed app** (rollback returns to this).

```bash
# As the repo owner (git refuses a www-data-owned repo when run as root).
cd /var/www/rswitch && sudo -u www-data git status --short    # must be empty; commit or save prod edits first
sudo -u www-data git tag -f pre-freeswitch-cutover
```

If `/var/www/rswitch` is not a git checkout, the snapshot already saved
`app.tgz` and rollback restores from it.

**1.7 Trunk From domain** (FreeSWITCH takes it from `trunks`, Asterisk had it on the endpoint).

```bash
# The migration ships with the new code; run just that file from the old app (additive column).
cd /var/www/rswitch && sudo -u www-data php artisan migrate --force --realpath \
    --path=/root/rswitch-master/database/migrations/2026_11_08_000001_add_from_domain_to_trunks.php
mysql --defaults-file=/etc/mysql/debian.cnf rswitch -e "UPDATE trunks SET from_domain='10.246.31.4' WHERE id=4"
```

**1.8 Preflight.**

```bash
/root/rswitch-master/installer/cutover/preflight.sh /var/www/rswitch; echo "failed=$?"
```

Before the window, expect failures ONLY for the environment (section 3 of the
output: keys written in 2.2) and kombu if the venv is not updated yet. Everything
else must be `OK`; Asterisk on 5060 shows as `INFO`. After 2.2 the rehearsal
printed, in full:

```
  OK    FreeSWITCH 1.10.12 with mod_bcg729 mod_audio_stream mod_xml_curl mod_sofia mod_event_socket
  OK    /etc/freeswitch rendered
  ...
  INFO  FreeSWITCH not running (expected before the window)
  OK    ESL password agrees (Laravel, engine, FreeSWITCH)
  OK    UPDATE (last_registered_at, last_registered_ip) ON sip_accounts
  OK    every Asterisk trunk From domain is set on a trunk
  INFO  port 5060: asterisk (stops in the window)
  OK    kombu 5.6.2
preflight: 0 failed
```

## 2. The window (target ≤ 30 min)

**2.1 Deploy the new code.**

```bash
cd /var/www/rswitch
tar xzf /root/rswitch-master.tgz -C /var/www/rswitch
xargs -a /root/rswitch-deleted.txt -I{} rm -f "/var/www/rswitch/{}"
chown -R www-data:www-data /var/www/rswitch
sudo -u www-data composer install --no-dev --optimize-autoloader --no-interaction
python-services/venv/bin/pip install -q -r python-services/requirements.txt
```

**2.2 Write the FreeSWITCH settings** (backs up both `.env` to `.env.pre-freeswitch` once).

```bash
FS_INTERNAL_IP=123.136.31.91 FS_EXTERNAL_IP=10.246.31.4 /var/www/rswitch/installer/cutover/write-env.sh /var/www/rswitch
sudo -u www-data php artisan optimize:clear && sudo -u www-data php artisan config:cache
/var/www/rswitch/installer/cutover/preflight.sh /var/www/rswitch; echo "failed=$?"    # expect failed=0
```

**2.3 Stop Asterisk.** Note the time: the 20-min clock starts.

```bash
date
systemctl stop asterisk && systemctl disable asterisk
apt-get purge -y 'asterisk*'
```

**2.4 Engine and workers first** (the engine serves FreeSWITCH its directory, ACLs
and call control, so it must be up before phones re-register).

```bash
supervisorctl restart rswitch-api rswitch-celery rswitch-celery-beat
supervisorctl status
curl -s http://127.0.0.1:8001/api/health
```

**2.4b Start FreeSWITCH.**

```bash
systemctl enable --now freeswitch
fs_cli -x 'sofia status'            # expect: internal + external RUNNING
```

**2.5 Trunk gateways** (what the admin Trunks page's re-provision button calls; there is no Artisan command).

```bash
cd /var/www/rswitch && sudo -u www-data php artisan tinker --execute="app(App\Services\TrunkProvisioningService::class)->provisionAll();"
fs_cli -x 'sofia status gateway'    # expect: trunk-both-4 ... REGED/NOREG, State UP after a qualify
```

Changing a Sofia *profile* parameter later needs `fs_cli -x 'sofia profile <name> restart'`
(drops that profile's calls); `rescan` only adds gateways.

**2.6 fail2ban** (Asterisk jails off, FreeSWITCH jail on; sshd stays).

```bash
/var/www/rswitch/installer/cutover/fail2ban-to-freeswitch.sh
```

**2.7 nginx: keep the internal audio socket private.** In
`/etc/nginx/sites-available/rswitch`, before `location /ws/ {`:

```nginx
    location /ws/fs-audio/ {
        return 403;
    }
```

```bash
nginx -t && systemctl reload nginx
```

## 3. Go / no-go (≈10 min)

All must hold:

1. `fs_cli -x 'sofia status'` → 2 profiles RUNNING; `fs_cli -x 'sofia status gateway'` → `trunk-both-4` UP.
2. Phones re-registering, climbing towards the ~4,000 seen in `ps_contacts`:
   `fs_cli -x 'sofia status profile internal reg' | grep -c '^User:'`.
3. One test call each way: a test SIP account → mobile, and the carrier → a test DID.
4. Admin → Active Calls shows both while up.
5. CDRs `ANSWERED` with billsec and `total_cost`:
   `mysql rswitch -e "SELECT id, call_flow, disposition, billsec, total_cost FROM call_records WHERE call_start >= NOW() - INTERVAL 15 MINUTE ORDER BY id DESC LIMIT 5"`.
6. `fail2ban-client status freeswitch` → jail present.

## 4. No-go → roll back

```bash
/var/www/rswitch/installer/cutover/rollback.sh /root/fs-cutover-snapshot /var/www/rswitch
asterisk -rx 'pjsip show endpoints' | tail -3
```

It stops at the first failed step and names it (`ROLLBACK STOPPED in step N`).
It also refuses to finish with fail2ban down (that would leave sshd unprotected):
the purge deletes `/var/log/asterisk`, so it recreates the Asterisk jails' log
files before restarting fail2ban. It reinstalls the exact Asterisk
packages (from the `.deb`s saved in the snapshot), restores `/etc/asterisk`,
ODBC, fail2ban and the `ps_*` tables, both `.env` files and the tagged app, then
starts Asterisk and the workers. The `trunks.from_domain` column stays (old code
ignores it). SIP accounts created or changed during the window need **Re-sync**
from the admin page.

## 5. After a go

- Daily for 3 days: reconcile with the carrier's CDRs (CSV `callee,start,billsec`):

  ```bash
  cd /var/www/rswitch/python-services
  venv/bin/python scripts/reconcile_carrier.py --carrier /root/carrier-YYYYMMDD.csv \
      --from "YYYY-MM-DD 00:00:00" --to "YYYY-MM-DD 00:00:00" --trunk 4 [--offset -70]
  ```

  Pass: `share_plus_one ≥ 0.85` (Asterisk era: 89 % of calls billed exactly
  billsec + 1). Otherwise `billing/cost_basis.py`'s +1 needs re-tuning — a
  decision, not something to change in the window.
- Call Quality report: MES is now FreeSWITCH's quality %; jitter/RTT columns stay NULL.
- Keep `/root/fs-cutover-snapshot` until the reconciliation passes.
- Review the deferred minors from Plans 1–3.

## Not yet done on RG

`snapshot-asterisk.sh` and `preflight.sh` have only run in the rehearsal. Running
them on RG (both read-only) is the first step of section 1 and needs an explicit
go-ahead; its preflight failures become the pre-window to-do list.
