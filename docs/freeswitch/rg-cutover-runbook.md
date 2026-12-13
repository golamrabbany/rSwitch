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
| `systemctl enable --now freeswitch` → both Sofia profiles RUNNING | 8 s (plus up to 60 s if the engine is not answering yet: the unit waits for it) |
| `rollback.sh` after the window (Asterisk masked, still installed) | 9 s |
| `rollback.sh` after a purge (reinstall from the saved `.deb`s) | 18 s |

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

**1.4 Stage FreeSWITCH config** (not started and NOT enabled: Asterisk still owns
5060, and a reboot before the window must not start FreeSWITCH).

```bash
bash -c '. installer/lib/freeswitch.sh && fs_setup_dirs && fs_install_config /root/rswitch-master && fs_install_systemd_unit /root/rswitch-master --no-enable'
systemctl is-enabled freeswitch      # expect: disabled
```

**1.5 Snapshot Asterisk** (read-only; writes only the snapshot dir).

```bash
/root/rswitch-master/installer/cutover/snapshot-asterisk.sh /root/fs-cutover-snapshot /var/www/rswitch
cat /root/fs-cutover-snapshot/asterisk-packages.txt   # expect: asterisk=1:20.6.0~dfsg+~cs6.13.40431414-2build5 and its modules
```

**1.6 Commit what is running, then tag it** (rollback runs
`git checkout -f pre-freeswitch-cutover`: the tag must be the code RG runs NOW,
not the last commit made there).

RG is a git checkout, but deploys copy files over it without committing. Seen
2026-12-03: HEAD `2cac5fc` (2026-06-06) with **117 modified files**, the
July QoS work among them. Tagging HEAD as it stands would make a rollback restore
June's code. Commit the working tree first: it is the deployed state.

```bash
# As the repo owner (git refuses a www-data-owned repo when run as root).
cd /var/www/rswitch
sudo -u www-data git status --short | wc -l                        # 2026-12-03: 117
sudo -u www-data git status --short --untracked-files=all | grep '^??'
```

Read the untracked list before adding it. It must hold only code (new
migrations, views, scripts). Nothing with secrets or customer data: `.env*`,
`*.sql`, `*.csv`, recordings, `python-services/venv`. Anything like that goes in
`.git/info/exclude` first. On RG that meant `storage/cybernest_*.csv` (SIP/login
passwords from bulk provisioning), ~50 `*.bak*` copies from live edits and
macOS `._*` files:

```bash
sudo -u www-data tee -a .git/info/exclude <<'X'
*.csv
._*
*.bak
*.bak[.-]*
X
```

Root-owned files inside `.git` (79 on RG: `refs/heads/master`, objects, from a
past `git` run as root) make `git add` fail with "insufficient permission".
Give them back to the repo owner first. It touches only git's own files:

```bash
find .git ! -user www-data | wc -l          # expect 0; else:
chown -R www-data:www-data .git
```

Then commit and tag. **Run this as one `set -e` block: if the commit fails, the
tag must not be created.** On 2026-12-03 a script without `set -e` tagged the
old June HEAD after `git add` failed, and preflight still said OK, because it
only checks that the tag exists.

```bash
set -e
sudo -u www-data git add -A
sudo -u www-data git diff --cached --name-only | grep -iE '\.csv$|\.sql$|\.env|\.bak|/\._' && false   # expect: nothing
sudo -u www-data git -c user.name='RG production' -c user.email='root@localhost' \
    commit -q -m "RG production state before the FreeSWITCH cutover"
test "$(sudo -u www-data git status --short | wc -l)" -eq 0
sudo -u www-data git tag pre-freeswitch-cutover
sudo -u www-data git diff --stat pre-freeswitch-cutover | wc -l   # expect: 0 (tag == running code)
set +e
```

**Done on RG 2026-12-03:** tag `pre-freeswitch-cutover` = `00bb224` (55 files on
top of `2cac5fc`; no csv/bak/`._` in it). The original `.git` owners are listed
in `/root/rswitch-git-owners-before-2026-12-03.txt`.

**RG's checkout HAS a remote**: `origin` = `git@github.com:golamrabbany/rSwitch.git`
(public). Never `git push` from RG: this commit is RG-only. If
`/var/www/rswitch` is not a git checkout, the snapshot already saved `app.tgz`
and rollback restores from it.

**1.7 Trunk From domain** (FreeSWITCH takes it from `trunks`, Asterisk had it on the endpoint).

```bash
# The migration ships with the new code; run just that file from the old app (additive column).
cd /var/www/rswitch && sudo -u www-data php artisan migrate --force --realpath \
    --path=/root/rswitch-master/database/migrations/2026_11_08_000001_add_from_domain_to_trunks.php
mysql --defaults-file=/etc/mysql/debian.cnf rswitch -e "UPDATE trunks SET from_domain='10.246.31.4' WHERE id=4"
```

**1.7b Widen `trunk_routes.days_of_week`** (20 -> 30: six or seven days did not
fit). Additive and in place (no table rebuild); the old code is unaffected.

```bash
mysql --defaults-file=/etc/mysql/debian.cnf rswitch -e "SET SESSION lock_wait_timeout=3;
  ALTER TABLE trunk_routes MODIFY days_of_week VARCHAR(30) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  ALGORITHM=INPLACE, LOCK=NONE;
  INSERT INTO migrations (migration, batch) SELECT '2026_12_03_000001_widen_days_of_week_on_trunk_routes',
  COALESCE(MAX(batch),0)+1 FROM migrations WHERE NOT EXISTS (SELECT 1 FROM migrations
  WHERE migration='2026_12_03_000001_widen_days_of_week_on_trunk_routes');"
```

**1.8 Preflight.**

```bash
/root/rswitch-master/installer/cutover/preflight.sh /var/www/rswitch /root/fs-cutover-snapshot; echo "failed=$?"
```

With the snapshot dir it also checks what a rollback needs: checksums, the saved
`.deb`s, the `pre-freeswitch-cutover` tag. Before the window, expect failures ONLY for the environment (section 3 of the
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
/var/www/rswitch/installer/cutover/preflight.sh /var/www/rswitch /root/fs-cutover-snapshot; echo "failed=$?"    # expect failed=0
```

**2.2a Refresh the FreeSWITCH config** from the deployed code (G.711 first to the carrier).
`call_records.billmsec` was ALREADY ADDED on RG on 2026-12-03 22:38 (migrations batch 10,
with the `ps_endpoints` timers record). Do NOT run that ALTER again. Lesson: on this
222-partition table `ADD COLUMN ... ALGORITHM=INSTANT` took **40 s and blocked new CDR
INSERTs** the whole time (`lock_wait_timeout` only limits the wait to acquire the lock,
not how long the DDL then holds it). New calls stalled in setup: 31 of the 43 delayed
attempts were cancelled, ~7 answered calls lost. Any future DDL on `call_records`:
inside a window with the switch stopped, never under traffic.

```bash
bash -c '. /var/www/rswitch/installer/lib/freeswitch.sh && fs_install_config /var/www/rswitch'
grep -c 'PCMU,PCMA,G729' /etc/freeswitch/sip_profiles/external.xml   # expect 2
```

**2.3 Stop Asterisk** (masked, NOT purged: rollback is then "start it again" —
9 s in the rehearsal, no package manager. Purge only after section 5 passes).
Note the time: the 20-min clock starts.

```bash
date
systemctl stop asterisk && systemctl disable asterisk && systemctl mask asterisk
```

**2.4 Engine and workers first** (the engine serves FreeSWITCH its directory, ACLs
and call control, so it must be up before phones re-register).

```bash
supervisorctl restart all            # engine, Celery, and the PHP queue workers (new code)
systemctl restart php8.3-fpm         # FPM workers pick up www-data's new freeswitch group
supervisorctl status
curl -s http://127.0.0.1:8001/api/health
```

Without the FPM restart, saving a trunk in the web UI fails intermittently
(EACCES on the gateway dir) depending on which worker takes the request.

**2.4b Start FreeSWITCH.**

```bash
systemctl enable --now freeswitch
fs_cli -x 'sofia status'            # expect: internal + external RUNNING
```

**2.5 Trunk gateways** (what the admin Trunks page's re-provision button calls; there is no Artisan command).

```bash
cd /var/www/rswitch && sudo -u www-data php artisan tinker --execute="app(App\Services\TrunkProvisioningService::class)->provisionAll();"
fs_cli -x 'sofia status gateway'    # expect: trunk-both-4 listed (NOREG). Gateways are written
                                    # with ping=0, so no qualify runs: do not wait for a state change.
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

1. `fs_cli -x 'sofia status'` → 2 profiles RUNNING; `fs_cli -x 'sofia status gateway'` → `trunk-both-4` listed.
2. Phones re-registering: on 2026-12-03 only **5** were registered on Asterisk
   (the dialer `100.66.0.108`/`.103` x3, re-registering every <=2 min, + 2 phones at
   60 min or more), not thousands. Expect the dialer within ~2 min; the others when their
   registration expires (inbound calls to them wait for that; their outbound calls
   work at once, each INVITE is authenticated on its own):
   `fs_cli -x 'sofia status profile internal reg' | grep -c '^User:'`.
   The real test is the dialer's own traffic: answered calls with `rtp_cust_rx_count > 0`.
3. One test call each way: a test SIP account → mobile, and the carrier → a test DID.
4. Admin → Active Calls shows both while up.
5. CDRs `ANSWERED` with billsec and `total_cost`:
   `mysql rswitch -e "SELECT id, call_flow, disposition, billsec, total_cost FROM call_records WHERE call_start >= NOW() - INTERVAL 15 MINUTE ORDER BY id DESC LIMIT 5"`.
6. `fail2ban-client get freeswitch logpath` → lists `/var/log/freeswitch/freeswitch.log`
   (a listed jail can still watch nothing under Ubuntu's systemd backend default).

## 4. No-go → roll back

```bash
/var/www/rswitch/installer/cutover/rollback.sh /root/fs-cutover-snapshot /var/www/rswitch
asterisk -rx 'pjsip show endpoints' | tail -3
```

After the window Asterisk is only masked, so rollback unmasks and restarts it
(no reinstall). It stops at the first failed step and names it (`ROLLBACK STOPPED in step N`).
It also refuses to finish with fail2ban down (that would leave sshd unprotected):
the purge deletes `/var/log/asterisk`, so it recreates the Asterisk jails' log
files before restarting fail2ban. Only if Asterisk was purged does it reinstall the exact packages (from the
`.deb`s saved in the snapshot). It restores `/etc/asterisk`,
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

  Pass: `match_rate ≥ 0.9` (most of our answered calls are in the carrier's file —
  otherwise the window, the CSV columns or the time basis is wrong; say whether the
  carrier's `start` is seizure or answer time) **and** `share_basis_match ≥ 0.85`
  (the carrier billed exactly the seconds we accrue trunk cost on: `ceil(billmsec)`
  on FreeSWITCH, `billsec + 1` on Asterisk-era rows, where 89 % matched). MNP-routed
  numbers match on the form the carrier sees. Otherwise read `diff_histogram` before
  touching `billing/cost_basis.py` — a decision, not something to change in the window.
- One-way audio from the dialer should fall from 7.4 % (Asterisk, 7 days to
  2026-12-03). Cause, proved by capture: Asterisk sometimes answered the dialer with
  the carrier-side `10.246.31.4` in its SDP (two default routes, no fixed media
  address); FreeSWITCH pins each profile's `rtp-ip`. Check daily:

  ```bash
  mysql --defaults-file=/etc/mysql/debian.cnf rswitch -e "SELECT DATE(call_start) d,
    COUNT(*) answered, ROUND(100*SUM(rtp_cust_rx_count=0 AND rtp_trunk_rx_count>0)/COUNT(*),1) one_way_pct
    FROM call_records WHERE call_start >= CURDATE() - INTERVAL 3 DAY
    AND call_flow='sip_to_trunk' AND billsec>0 GROUP BY d"
  ```

  Still several percent: capture one (headers only) and compare the SDP addresses.
- Call Quality report: MES is now FreeSWITCH's quality %; jitter/RTT columns stay NULL.
- Ops scripts (backup, monitor, status, disk-guard, logrotate) still describe
  Asterisk; replace them, then check the backup now saves FreeSWITCH:

  ```bash
  /var/www/rswitch/installer/cutover/install-ops.sh /var/www/rswitch
  rswitch-backup.sh && ls -l /var/backups/rswitch/freeswitch_*.tar.gz | tail -1
  ```

- Once the reconciliation has passed for 3 days, remove Asterisk for good:
  `apt-get purge -y 'asterisk*'`. Keep `/root/fs-cutover-snapshot` (with its
  `.deb`s, rollback still works after the purge: 18 s in the rehearsal).
- Review the deferred minors from Plans 1–3.

## Status on RG

**2026-12-03: first read-only `preflight.sh` on RG** (no snapshot dir; scripts
in `/root/fs-preflight/`; 33 live calls before and after, Asterisk uptime
unbroken). 19 failures, all of them pre-window work:

| Section | Result | Fixed by |
|---|---|---|
| 1–2 FreeSWITCH build and config | 6 FAIL | 1.3, 1.4 |
| 3 Environment | 13 FAIL (only `LISTEN_TOKEN_SECRET` OK) | 2.2 `write-env.sh` |
| 4 Engine grants (`python_svc`) | all OK | — |
| 5 Trunk From domain | reported OK, really FAIL: `trunks.from_domain` did not exist (query error was hidden; check fixed since) | 1.7 |
| 6 Ports | 8021, 8084 free; 5060 asterisk (INFO) | the window |
| 7 kombu | 5.6.2 OK | — |
| 8 Disk | 53 GB free | — |

Also found then: the app checkout's HEAD is June's (see 1.6), and Asterisk had
been restarted by hand at 06:12 that morning (the server itself was up 249 days).

**2026-12-03, later: 1.5 and 1.6 done on RG**, with 32–33 live calls up
throughout and Asterisk's uptime unbroken.
- Snapshot in `/root/fs-cutover-snapshot` (13 MB): 7 `.deb`s
  (`asterisk=1:20.6.0~dfsg+~cs6.13.40431414-2build5` and modules), `ps-tables.sql`
  1.3 MB. No `app.tgz`, because the app is a git checkout.
- Tag `pre-freeswitch-cutover` = `00bb224`.
- Preflight re-run with the snapshot dir: section 9 all OK. 20 failures in
  sections 1–3 and 5; all are fixed by 1.3, 1.4, 1.7 and 2.2.
- Note: the snapshot was taken BEFORE 1.3/1.4. Take it again just before the
  window if `/etc/asterisk`, `ps_*` or fail2ban change in between.

**2026-12-03, later still: 1.1–1.4 and 1.7 done on RG.** 35–38 live calls up
throughout; Asterisk, MySQL, nginx, PHP-FPM and supervisor never restarted.
- The build packages were installed with `--no-upgrade` and
  `NEEDRESTART_SUSPEND=1`: 22 new, 0 upgraded. Plain `apt-get install` would
  have upgraded `libssl3t64`/`openssl`/`libtiff`, and needrestart could then
  restart Asterisk and MySQL mid-day. `fs_install_build_deps` now sets both.
- 1.3 ran as `systemd-run --unit=rswitch-fs-build -p CPUQuota=2000% -p Nice=19
  -p IOSchedulingClass=idle`: **4.5 min** (not 30–40), load peak 3.4. Result
  `FreeSWITCH 1.10.12-release … git a88d069`. Asterisk's `res_fax_spandsp`
  still links the system `libspandsp.so.2`; the build installed `.so.4` in
  `/usr/local/lib`.
- 1.7 ran as a direct `ALTER … ALGORITHM=INSTANT` with `lock_wait_timeout=3`
  (MySQL 8.0.46), plus a `migrations` row (batch 8). Trunk 4 is `MMCL-001`.
- Preflight: **14 failed, all in sections 2–3 (`write-env.sh`, step 2.2)**.
  Everything else is OK. Next step: the window.

**2026-12-03, evening: code re-shipped.** `/root/rswitch-master` = `064b238`
(previous copy kept as `/root/rswitch-master.prev-6c0a051`); FreeSWITCH config
re-staged from it (external profile G.711 first), FreeSWITCH still disabled/inactive.
38-39 live calls, nothing restarted. Same commit pushed to `rswitch-FS` (PR #1).

**2026-12-03 22:38: `call_records.billmsec` added on RG** (+ migration records for it and
the already-present `ps_endpoints` timers columns, batch 10). The ALTER held the table
40 s: new-call setup stalled, ~7 answered calls lost (see 2.2a). Preflight now 14
FAILs, all `write-env.sh` settings.
