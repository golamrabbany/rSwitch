#!/usr/bin/env bash
# End-to-end SIP calls through FreeSWITCH + the rSwitch engine, asserted on CDRs.
#
#   ./vendor/bin/sail up -d && docker/sipp/run-e2e.sh
#
# Starts three SIPp containers on the compose network (a carrier, a carrier that
# always answers 503, and a phone), creates an isolated test tenant through the
# real Laravel provisioning (docker/sipp/e2e_fixture.php), runs the scenarios below,
# and removes the tenant again. Assertions read call_records and FreeSWITCH, never
# SIPp's exit code: SIPp can exit 0 on a timeout with no call counted.
set -uo pipefail
cd "$(dirname "$0")/../.."

dc() { docker compose "$@"; }  # a function: callers run under IFS=tab, which would stop a string splitting
NET=rswitch_sail
IMG=rswitch/sipp:test
PASS=0
FAIL=0
RESULTS=()

ip_of() { docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$1"; }
sql() { dc exec -T -e Q="$1" mysql sh -c 'mysql -usail -p"$MYSQL_PASSWORD" rswitch -N -e "$Q"' 2>/dev/null | tr -d '\r'; }
fixture() { dc exec -T laravel.test php docker/sipp/e2e_fixture.php "$@"; }
sipp_in() { local c=$1; shift; docker exec "$c" sipp "$@" >/dev/null 2>&1; }
sipp_bg() { local c=$1; shift; docker exec -d "$c" sipp "$@"; }
# First codec payload in the first SDP a SIPp container received (its -message_file).
# The carrier takes the first codec it is offered: RG's carrier ends up on G.711
# because Asterisk offers it first. FreeSWITCH must offer G.711 first too.
first_offered_payload() { docker exec "$1" sh -c "grep -m1 '^m=audio' $2 2>/dev/null" | awk '{print $4}' | tr -d '\r'; }

# The engine's Active Calls API, as Laravel reads it.
active_calls() { dc exec -T laravel.test curl -s http://python-api:8000/api/active-calls 2>/dev/null; }
jq_py() { python3 -c "import json,sys; d=json.loads(sys.argv[1] or '{}'); print($2)" "$1" 2>/dev/null; }

# Newest CDR for the test client, with a column list.
latest() { sql "SELECT $1 FROM call_records WHERE user_id=$CLIENT_ID AND call_start >= NOW() - INTERVAL 1 HOUR ORDER BY id DESC LIMIT 1"; }
cdr_count() { sql "SELECT COUNT(*) FROM call_records WHERE user_id=$CLIENT_ID AND call_start >= NOW() - INTERVAL 1 HOUR"; }

# Wait until the newest CDR is no longer in_progress (call_end ran), up to 15 s.
settle() {
  for _ in $(seq 1 30); do
    [ "$(latest status)" != "in_progress" ] && return 0
    sleep 0.5
  done
}

check() { # check "<scenario>" "<description>" <expected> <actual> [detail]
  local detail=${5:+ [$5]}
  if [ "$3" = "$4" ]; then
    PASS=$((PASS + 1)); RESULTS+=("PASS  $1: $2$detail")
  else
    FAIL=$((FAIL + 1)); RESULTS+=("FAIL  $1: $2 (expected '$3', got '$4')$detail")
  fi
}

cleanup() {
  fixture down >/dev/null 2>&1
  docker rm -f e2e-carrier e2e-carrier503 e2e-phone >/dev/null 2>&1
}
trap cleanup EXIT

# --- setup ------------------------------------------------------------------------
cleanup
# Docker Desktop can lose the nested gateway bind mount (e.g. after `git switch` rewrites
# files under docker/freeswitch/conf). Without it every outbound call fails INVALID_GATEWAY.
if ! dc exec -T freeswitch test -d /etc/freeswitch/sip_profiles/external; then
  echo "FreeSWITCH cannot see its gateway directory; run: docker compose restart freeswitch" >&2
  exit 2
fi
for c in e2e-carrier e2e-carrier503 e2e-phone; do
  docker run -d --name "$c" --network "$NET" --entrypoint sleep "$IMG" infinity >/dev/null
done
CARRIER_IP=$(ip_of e2e-carrier)
CARRIER503_IP=$(ip_of e2e-carrier503)
FS_IP=$(ip_of rswitch-freeswitch-1)
eval "$(fixture up "$CARRIER_IP" "$CARRIER503_IP")" || { echo "fixture up failed"; exit 1; }
sleep 2   # gateways rescan + reloadacl
echo "carrier=$CARRIER_IP carrier503=$CARRIER503_IP freeswitch=$FS_IP client=$CLIENT_ID trunk=$TRUNK_ID"

phone_call() { # phone_call <scenario.xml> <number> <user> <password> [talk_ms]
  sipp_in e2e-phone -sf "/scenarios/$1" -s "$2" -key caller "$3" -au "$3" -ap "$4" \
    -d "${5:-1000}" -m 1 -timeout 40s "$FS_IP:5060"
}

# --- 1. outbound answered -----------------------------------------------------------
docker exec e2e-carrier rm -f /tmp/s1.log
sipp_bg e2e-carrier -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 40s -trace_msg -message_file /tmp/s1.log
phone_call uac_call.xml 99912345 "$SIP_A" "$SIP_A_PW" 5000 &
PHONE_PID=$!
sleep 4   # ring 2 s + answered
during=$(active_calls)
wait "$PHONE_PID"
settle
check 1 "Active Calls: one row while up" "1" "$(jq_py "$during" "len(d['calls'])")"
check 1 "Active Calls: phone, answered" "7770001 answered" "$(jq_py "$during" "d['calls'][0]['caller']+' '+d['calls'][0]['state'] if d['calls'] else ''")"
check 1 "Active Calls: monitor connected" "True" "$(jq_py "$during" "d['ami_connected']")"
check 1 "Active Calls: empty after hangup" "0" "$(jq_py "$(active_calls)" "len(d['calls'])")"
IFS=$'\t' read -r disp billsec duration flow rx_c rx_t <<<"$(latest "disposition, billsec, duration, call_flow, IFNULL(rtp_cust_rx_count,-1), IFNULL(rtp_trunk_rx_count,-1)")"
check 1 "answered" "ANSWERED" "$disp"
check 1 "carrier offered G.711 (PCMU) first" "0" "$(first_offered_payload e2e-carrier /tmp/s1.log)"
check 1 "billsec 4..6" "1" "$([ "${billsec:-0}" -ge 4 ] && [ "${billsec:-0}" -le 6 ] && echo 1 || echo 0)" "billsec=$billsec"
check 1 "duration >= billsec + 2 (ring)" "1" "$([ "${duration:-0}" -ge $(( ${billsec:-0} + 2 )) ] && echo 1 || echo 0)" "duration=$duration"
check 1 "call_flow" "sip_to_trunk" "$flow"
check 1 "customer leg RTP captured" "1" "$([ "${rx_c:--1}" -gt 0 ] && echo 1 || echo 0)" "rx=$rx_c"
check 1 "trunk leg RTP captured" "1" "$([ "${rx_t:--1}" -gt 0 ] && echo 1 || echo 0)" "rx=$rx_t"
# Quality columns the QoS report reads: loss + MES on both legs. Jitter and RTT stay
# NULL on FreeSWITCH (no RFC 3550 jitter or RTT in its hangup stats; see rtp_qos.py).
check 1 "QoS loss+MES captured on both legs" "4" "$(latest "(rtp_cust_rx_loss IS NOT NULL)+(rtp_cust_rx_mes IS NOT NULL)+(rtp_trunk_rx_loss IS NOT NULL)+(rtp_trunk_rx_mes IS NOT NULL)")"
# Exact talk time kept for trunk cost; billsec is it rounded DOWN (customer billing).
IFS=$'\t' read -r bms bs <<<"$(latest "IFNULL(billmsec,-1), billsec")"
check 1 "billmsec stored, billsec = floor(billmsec/1000)" "1" "$([ "${bms:--1}" -gt 0 ] && [ $(( bms / 1000 )) -eq "${bs:-0}" ] && echo 1 || echo 0)" "billmsec=$bms billsec=$bs"
for _ in $(seq 1 20); do [ "$(latest "total_cost > 0")" = "1" ] && break; sleep 0.5; done
check 1 "rated (total_cost > 0)" "1" "$(latest "total_cost > 0")"

# --- 2. busy -------------------------------------------------------------------------
sipp_bg e2e-carrier -sf /scenarios/uas_busy.xml -p 5060 -m 1 -timeout 20s
phone_call uac_call_fail.xml 99912345 "$SIP_A" "$SIP_A_PW"
settle
IFS=$'\t' read -r disp cause <<<"$(latest "disposition, hangup_cause")"
check 2 "busy" "BUSY" "$disp"
check 2 "cause 17" "17" "$cause"

# --- 3. no answer (carrier 480, as RG's carrier signals cause 19) ---------------------
sipp_bg e2e-carrier -sf /scenarios/uas_480.xml -p 5060 -m 1 -timeout 20s
phone_call uac_call_fail.xml 99912345 "$SIP_A" "$SIP_A_PW"
settle
IFS=$'\t' read -r disp cause <<<"$(latest "disposition, hangup_cause")"
check 3 "no answer" "NO ANSWER" "$disp"
check 3 "cause 19 (as Asterisk stored a bare 480)" "19" "$cause"

# --- 4. caller cancels while ringing --------------------------------------------------
sipp_bg e2e-carrier -sf /scenarios/uas_noanswer.xml -p 5060 -m 1 -timeout 20s
phone_call uac_cancel.xml 99912345 "$SIP_A" "$SIP_A_PW"
settle
IFS=$'\t' read -r disp cause <<<"$(latest "disposition, hangup_cause")"
check 4 "cancel" "CANCEL" "$disp"
check 4 "cause 127 (as RG history)" "127" "$cause"

# --- 5. failover: primary 503, secondary answers ---------------------------------------
sipp_bg e2e-carrier503 -sf /scenarios/uas_503.xml -p 5060 -m 1 -timeout 20s
sipp_bg e2e-carrier -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 30s
phone_call uac_call.xml 99951234 "$SIP_A" "$SIP_A_PW" 3000
settle
IFS=$'\t' read -r disp trunk rx_t <<<"$(latest "disposition, outgoing_trunk_id, IFNULL(rtp_trunk_rx_count,-1)")"
check 5 "answered on failover" "ANSWERED" "$disp"
# The call went out through the failover trunk, so its trunk cost must be priced
# on it (Asterisk kept the primary id: wrong carrier rate on every failover call).
check 5 "CDR trunk = the failover trunk that carried the call" "$TRUNK_ID" "$trunk"
check 5 "trunk RTP from the answering leg" "1" "$([ "${rx_t:--1}" -gt 0 ] && echo 1 || echo 0)" "rx=$rx_t"

# --- 6. inbound DID to a registered phone ---------------------------------------------
# Register, then answer with a separate UAS run on the same port: one SIPp scenario
# cannot do both, because FreeSWITCH's INVITE has a new Call-ID that SIPp would
# not map to the REGISTER "call" and would discard.
sipp_in e2e-phone -sf /scenarios/uac_register.xml -s "$SIP_A" -au "$SIP_A" -ap "$SIP_A_PW" \
  -p 5070 -m 1 -timeout 15s "$FS_IP:5060"
sipp_bg e2e-phone -sf /scenarios/uas_answer.xml -p 5070 -m 1 -timeout 40s
sleep 2
check 6 "phone registered" "1" "$(dc exec -T freeswitch fs_cli -x 'sofia status profile internal reg' 2>/dev/null | grep -c "User:.*$SIP_A@")"
# One account's password must not register another account's AOR (would steal its calls).
sipp_in e2e-phone -sf /scenarios/uac_register.xml -s "$SIP_B" -au "$SIP_A" -ap "$SIP_A_PW" \
  -p 5072 -m 1 -timeout 10s "$FS_IP:5060"
check 6 "registering another account's AOR is refused" "0" \
  "$(dc exec -T freeswitch fs_cli -x 'sofia status profile internal reg' 2>/dev/null | grep -c "User:.*$SIP_B@")"
PHONE_IP=$(ip_of e2e-phone)
check 6 "last_registered_ip written" "$PHONE_IP" "$(sql "SELECT last_registered_ip FROM sip_accounts WHERE username='$SIP_A'")"
contacts=$(dc exec -T laravel.test curl -s -X POST -H 'Content-Type: application/json' \
  -d "{\"usernames\":[\"$SIP_A\"]}" http://python-api:8000/api/contacts/status 2>/dev/null)
check 6 "/api/contacts/status reports it" "$PHONE_IP" "$(jq_py "$contacts" "d.get('$SIP_A', {}).get('ip', '')")"
sipp_in e2e-carrier -sf /scenarios/uac_call_trunk.xml -s "$DID" -key caller 8801711000000 \
  -d 3000 -m 1 -timeout 40s "$FS_IP:5080"
settle
IFS=$'\t' read -r disp flow <<<"$(latest "disposition, call_flow")"
check 6 "answered" "ANSWERED" "$disp"
check 6 "call_flow" "trunk_to_sip" "$flow"

# --- 7. unknown source IP on the carrier port --------------------------------------------
before=$(cdr_count)
docker exec e2e-phone sh -c "sipp -sf /scenarios/uac_call_trunk.xml -s $DID -key caller 1 -m 1 -timeout 8s \
  -trace_msg -message_file /tmp/u.log $FS_IP:5080 >/dev/null 2>&1; grep -c '^SIP/2.0 403' /tmp/u.log" >/tmp/e2e_403 2>/dev/null
check 7 "403 from FreeSWITCH" "1" "$([ "$(cat /tmp/e2e_403 2>/dev/null || echo 0)" -ge 1 ] && echo 1 || echo 0)"
check 7 "no CDR" "$before" "$(cdr_count)"

# --- 8. no balance: rejected with the prompt and a FAILED CDR -----------------------------
# A prepaid call is admitted only if the balance pays at least the first billable
# block at the destination's rate. Exactly 0 is refused (it used to get a free 60 s).
for bal in 0 -1; do
  fixture balance "$bal"
  phone_call uac_call_fail.xml 99912345 "$SIP_A" "$SIP_A_PW"
  sleep 3
  IFS=$'\t' read -r disp cause <<<"$(latest "disposition, hangup_cause")"
  check 8 "balance $bal rejected" "FAILED" "$disp"
  check 8 "balance $bal reason NO_BALANCE" "NO_BALANCE" "$cause"
done
fixture balance 100

# --- 9. recording ------------------------------------------------------------------------
sipp_bg e2e-carrier -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 40s
phone_call uac_call.xml 99912345 "$SIP_B" "$SIP_B_PW" 4000
settle
uuid=$(latest uuid)
# FreeSWITCH finalises the WAV when the channel closes, which can be a couple of
# seconds after the CDR is written: poll instead of checking once.
for _ in $(seq 1 20); do
  size=$(dc exec -T freeswitch sh -c "stat -c %s /var/spool/rswitch/recording/$uuid.wav 2>/dev/null || echo 0" | tr -d '\r')
  [ "${size:-0}" -gt 40000 ] && break
  sleep 0.5
done
check 9 "recording > 40 KB" "1" "$([ "${size:-0}" -gt 40000 ] && echo 1 || echo 0)" "size=$size"

# --- 10. engine restart mid-call: the call survives and is still billed ---------------------
# Under Asterisk, restarting rswitch-api never touched established calls. FreeSWITCH also
# keeps the bridge up, but the CDR must then be finalised from the caller's hangup event.
# The call (30 s) must outlast the restart: a hangup DURING the engine's downtime is
# still missed (open Plan 2 item: have FreeSWITCH hold it until the engine is back).
sipp_bg e2e-carrier -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 90s
phone_call uac_call.xml 99912345 "$SIP_A" "$SIP_A_PW" 30000 &
PHONE_PID=$!
sleep 5
dc restart python-api >/dev/null 2>&1
wait "$PHONE_PID"
for _ in $(seq 1 40); do [ "$(latest "call_end IS NOT NULL")" = "1" ] && break; sleep 0.5; done
IFS=$'\t' read -r disp billsec ended <<<"$(latest "disposition, billsec, call_end IS NOT NULL")"
check 10 "CDR finalised after engine restart" "1" "$ended"
check 10 "answered" "ANSWERED" "$disp"
check 10 "full talk time billed" "1" "$([ "${billsec:-0}" -ge 28 ] && echo 1 || echo 0)" "billsec=$billsec"

# --- 11. blocked reseller: the running call is hung up over ESL -----------------------------
sipp_bg e2e-carrier -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 60s
phone_call uac_call.xml 99912345 "$SIP_A" "$SIP_A_PW" 30000 &
PHONE_PID=$!
sleep 7   # ring 2 s + ~5 s talk
summary=$(dc exec -T python-worker python -c "from billing.tasks import hangup_reseller_calls; import json; print(json.dumps(hangup_reseller_calls($RESELLER_ID)))" 2>/dev/null | tail -n 1)
for _ in $(seq 1 12); do [ "$(latest "call_end IS NOT NULL")" = "1" ] && break; sleep 0.5; done
IFS=$'\t' read -r ended billsec <<<"$(latest "call_end IS NOT NULL, billsec")"
check 11 "task reports one call hung up" "1" "$(jq_py "$summary" "d.get('hung_up')")"
check 11 "call ended within 6 s" "1" "$ended"
check 11 "billed up to the kill" "1" "$([ "${billsec:-0}" -ge 4 ] && [ "${billsec:-0}" -le 7 ] && echo 1 || echo 0)" "billsec=$billsec"
wait "$PHONE_PID" 2>/dev/null

# --- 12. the caller hangs up while the engine is DOWN: still billed ---------------------------
# FreeSWITCH keeps each call's hangup details (api_reporting_hook -> mod_hash) until the
# engine reconnects and sweeps them.
sipp_bg e2e-carrier -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 60s
phone_call uac_call.xml 99912345 "$SIP_A" "$SIP_A_PW" 8000 &
PHONE_PID=$!
sleep 5
dc stop python-api >/dev/null 2>&1
wait "$PHONE_PID"          # BYE at ~10 s, engine down
CDR12=$(latest uuid)
dc start python-api >/dev/null 2>&1
for _ in $(seq 1 60); do [ "$(latest "call_end IS NOT NULL")" = "1" ] && break; sleep 0.5; done
IFS=$'\t' read -r disp billsec ended <<<"$(latest "disposition, billsec, call_end IS NOT NULL")"
check 12 "CDR finalised after the engine came back" "1" "$ended"
check 12 "answered" "ANSWERED" "$disp"
check 12 "talk time billed" "1" "$([ "${billsec:-0}" -ge 7 ] && [ "${billsec:-0}" -le 9 ] && echo 1 || echo 0)" "billsec=$billsec"
for _ in $(seq 1 20); do [ "$(latest "total_cost > 0")" = "1" ] && break; sleep 0.5; done
check 12 "rated" "1" "$(latest "total_cost > 0")"
check 12 "FreeSWITCH forgot it" "0" "$(dc exec -T freeswitch fs_cli -x 'hash_dump all rswitch_cdr' 2>/dev/null | grep -c "$CDR12")"

# --- 12b. early media only, the switch ends it while the engine is DOWN: never billed ----------
# RG 14 Dec 2026: the credit cap (sched_hangup ALLOTTED_TIMEOUT) ended ringing calls during an
# engine restart; the store kept no answer_epoch, so 183-only calls (originate_disposition
# SUCCESS) were restored as ANSWERED and billed the 1 s minimum.
sipp_bg e2e-carrier -sf /scenarios/uas_early_media.xml -p 5060 -m 1 -timeout 40s
phone_call uac_early_wait.xml 99912345 "$SIP_A" "$SIP_A_PW" >/dev/null 2>&1 &
PHONE_PID=$!
sleep 4
dc stop python-api >/dev/null 2>&1
ALEG=$(dc exec -T freeswitch fs_cli -x 'show channels' 2>/dev/null | awk -F, -v u="sofia/internal/$SIP_A" 'index($0, u) {print $1; exit}')
dc exec -T freeswitch fs_cli -x "uuid_kill $ALEG ALLOTTED_TIMEOUT" >/dev/null 2>&1
wait "$PHONE_PID" 2>/dev/null
CDR12B=$(latest uuid)
sleep 1
STORED=$(dc exec -T freeswitch fs_cli -x 'hash_dump all rswitch_cdr' 2>/dev/null | tr -d '\r' | grep "$CDR12B" | cut -d/ -f3-)
dc start python-api >/dev/null 2>&1
for _ in $(seq 1 60); do [ "$(latest "call_end IS NOT NULL")" = "1" ] && break; sleep 0.5; done
IFS=$'\t' read -r disp billsec cost ended <<<"$(latest "disposition, billsec, COALESCE(total_cost, 0) > 0, call_end IS NOT NULL")"
check 12b "the call reached early media and was ended by the switch" "1" "$([ -n "$ALEG" ] && echo 1 || echo 0)" "a-leg=$ALEG"
check 12b "store kept answer_epoch (0 = never answered)" "0" "${STORED##*|}" "stored=$STORED"
check 12b "CDR finalised after the engine came back" "1" "$ended"
check 12b "not answered" "1" "$([ "$disp" != "ANSWERED" ] && echo 1 || echo 0)" "disposition=$disp"
check 12b "no talk time billed" "0" "$billsec"
check 12b "no charge" "0" "$cost"

# --- 13. live listening: both sides' audio reaches the listener; the call is untouched -------
sipp_bg e2e-carrier -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 60s
phone_call uac_call.xml 99912345 "$SIP_A" "$SIP_A_PW" 12000 &
PHONE_PID=$!
sleep 4
LINKED=$(jq_py "$(active_calls)" "d['calls'][0]['linked_id'] if d['calls'] else ''")
heard=$(dc exec -T python-api python scripts/e2e_listen_client.py "$LINKED" 3 2>/dev/null | tail -n 1)
check 13 "listener told it is stereo" "True" "$(jq_py "$heard" "any(m.get('type') == 'listening' and m.get('stereo') is True for m in d['json'])")"
check 13 "caller audio arrived" "1" "$(jq_py "$heard" "1 if d['left'] >= 50 else 0")" "left=$(jq_py "$heard" "d['left']")"
check 13 "callee audio arrived" "1" "$(jq_py "$heard" "1 if d['right'] >= 50 else 0")" "right=$(jq_py "$heard" "d['right']")"
check 13 "call still up after listening stopped" "1" "$(jq_py "$(active_calls)" "len(d['calls'])")"
wait "$PHONE_PID"
settle
IFS=$'\t' read -r disp billsec <<<"$(latest "disposition, billsec")"
check 13 "call completed normally" "ANSWERED" "$disp"
check 13 "full talk time" "1" "$([ "${billsec:-0}" -ge 11 ] && echo 1 || echo 0)" "billsec=$billsec"

# --- 14. voice broadcast through FreeSWITCH originate ----------------------------------------
docker run --rm -v rswitch_rswitch-voice:/v --entrypoint sox "$IMG" -n -r 8000 -c 1 -b 16 /v/e2e_voice.wav synth 2 sine 600 2>/dev/null
bq() { sql "SELECT $1 FROM broadcast_numbers WHERE id=$NUMBER_ID"; }
run_broadcast() { dc exec -T python-worker python -c "from broadcast.tasks import process_broadcast; process_broadcast.delay($BROADCAST_ID)" >/dev/null 2>&1; }

# (a) simple message, answered
docker exec e2e-carrier rm -f /tmp/s14.log
sipp_bg e2e-carrier -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 60s -trace_msg -message_file /tmp/s14.log
eval "$(fixture broadcast simple 30)"; run_broadcast
for _ in $(seq 1 60); do [ "$(bq status)" = "completed" ] && break; sleep 0.5; done
check 14 "simple: number completed" "completed" "$(bq status)"
# No caller leg to inherit from: the profile's order decides.
check 14 "simple: carrier offered G.711 (PCMU) first" "0" "$(first_offered_payload e2e-carrier /tmp/s14.log)"
for _ in $(seq 1 30); do [ "$(sql "SELECT status FROM broadcasts WHERE id=$BROADCAST_ID")" = "completed" ] && break; sleep 0.5; done
check 14 "simple: broadcast completed" "completed" "$(sql "SELECT status FROM broadcasts WHERE id=$BROADCAST_ID")"
check 14 "simple: CDR billed" "1" "$(sql "SELECT COUNT(*) FROM call_records WHERE broadcast_id=$BROADCAST_ID AND call_start >= NOW() - INTERVAL 1 HOUR AND total_cost > 0")"

# (b) survey: the callee presses 1
sipp_bg e2e-carrier -sf /scenarios/uas_answer_dtmf1.xml -p 5060 -m 1 -timeout 60s
eval "$(fixture broadcast survey 30)"; run_broadcast
for _ in $(seq 1 60); do [ "$(bq status)" = "completed" ] && break; sleep 0.5; done
check 14 "survey: DTMF 1 recorded" '{"q1": "1"}' "$(bq survey_response)"

# (c) nobody answers: stays queued, then the existing sweep fails it
sipp_bg e2e-carrier -sf /scenarios/uas_noanswer.xml -p 5060 -m 1 -timeout 30s
eval "$(fixture broadcast simple 5)"; run_broadcast
sleep 10
check 14 "no answer: not completed" "queued" "$(bq status)"
sql "UPDATE broadcast_numbers SET updated_at = NOW() - INTERVAL 6 MINUTE WHERE id=$NUMBER_ID" >/dev/null
dc exec -T python-worker python -c "from broadcast.tasks import cleanup_stuck_broadcast_numbers as c; c()" >/dev/null 2>&1
check 14 "no answer: swept to failed" "failed|No answer after retries" "$(bq "CONCAT(status,'|',error_reason)")"

# --- 15. phone to phone (P2P) -------------------------------------------------------------
# Registration is FreeSWITCH's (sofia_contact), not Asterisk's ps_contacts table.
# (a) to a registered phone: rings it, answered, flow sip_to_sip
sipp_in e2e-phone -sf /scenarios/uac_register.xml -s "$SIP_A" -au "$SIP_A" -ap "$SIP_A_PW" \
  -p 5070 -m 1 -timeout 15s "$FS_IP:5060"
sipp_bg e2e-phone -sf /scenarios/uas_answer.xml -p 5070 -m 1 -timeout 40s
sleep 1
phone_call uac_call.xml "$SIP_A" "$SIP_B" "$SIP_B_PW" 2000
settle
IFS=$'\t' read -r disp flow callee <<<"$(latest "disposition, call_flow, callee")"
check 15 "registered: answered" "ANSWERED" "$disp"
check 15 "registered: call_flow" "sip_to_sip" "$flow"
check 15 "registered: callee" "$SIP_A" "$callee"
# (b) to a phone that is not registered: prompt, FAILED CDR with the reason
phone_call uac_call_fail.xml "$SIP_B" "$SIP_A" "$SIP_A_PW"
sleep 3
IFS=$'\t' read -r disp cause <<<"$(latest "disposition, hangup_cause")"
check 15 "unregistered: rejected" "FAILED" "$disp"
check 15 "unregistered: reason" "CALLEE_NOT_REGISTERED" "$cause"

# --- 16. time-restricted route outside its window ----------------------------------------
# 9997... has a specific route (dials '55'+number) allowed only UTC now+2h..+3h. Now
# it must be skipped and the generic '999' route used: the number goes out unprefixed.
phone_call uac_call_fail.xml 99971234 "$SIP_A" "$SIP_A_PW"
settle
check 16 "outside its window: generic route dialled" "99971234" "$(latest "destination")"

# --- 17. dialer behind NAT advertising a private SDP address ------------------------------
# RG's dialer (Grandstream BT100 UA, really Asterisk behind CGNAT) puts the private
# 10.113.1.1 in its SDP. On Asterisk 7.4% of its answered calls were one-way: RG has
# two default routes and no fixed media address, so its answer sometimes advertised
# the carrier-side 10.246.31.4, which the dialer cannot reach (proved by capture
# 2026-12-03). FreeSWITCH must answer with the phone profile's own IP and still
# take the dialer's audio from wherever it really arrives.
docker exec e2e-phone rm -f /tmp/s17.log
sipp_bg e2e-carrier -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 40s
sipp_in e2e-phone -sf /scenarios/uac_call_nat.xml -s 99912345 -key caller "$SIP_A" -au "$SIP_A" -ap "$SIP_A_PW" \
  -d 4000 -m 1 -timeout 40s -trace_msg -message_file /tmp/s17.log "$FS_IP:5060"
settle
answer_ip=$(docker exec e2e-phone sh -c "grep '^c=IN IP4' /tmp/s17.log | grep -v 10.113.1.1 | tail -n 1" | awk '{print $3}' | tr -d '\r')
check 17 "answer SDP advertises the phone profile IP" "$FS_IP" "$answer_ip"
IFS=$'\t' read -r disp rx_c <<<"$(latest "disposition, IFNULL(rtp_cust_rx_count,-1)")"
check 17 "answered" "ANSWERED" "$disp"
check 17 "dialer audio received despite private SDP" "1" "$([ "${rx_c:--1}" -gt 0 ] && echo 1 || echo 0)" "rx=$rx_c"

# --- 18. per-SIP channel limit (sip_accounts.max_channels, counted by FreeSWITCH) ---------
# Enforce: with max_channels=1 a second simultaneous call gets 486 + a FAILED CHANNEL_LIMIT
# CDR, the first call is untouched and billed, and FreeSWITCH's count returns to 0.
# Log only: the same second call goes through and the engine logs "would reject".
limit_mode() { sql "UPDATE system_settings SET value='$1' WHERE \`key\`='sip_channel_limit_mode'"; sleep 16; }  # engine caches 15 s
SIP_A_ID=$(sql "SELECT id FROM sip_accounts WHERE username='$SIP_A'")
sql "UPDATE sip_accounts SET max_channels=1 WHERE id=$SIP_A_ID"
limit_mode enforce
sipp_bg e2e-carrier -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 40s
phone_call uac_call.xml 99912345 "$SIP_A" "$SIP_A_PW" 8000 &
FIRST_PID=$!
sleep 4
during_usage=$(dc exec -T freeswitch fs_cli -x "limit_usage hash rswitch_sip $SIP_A_ID" 2>/dev/null | tr -d '\r\n')
phone_call uac_call_fail.xml 99912345 "$SIP_A" "$SIP_A_PW"
sleep 2
IFS=$'\t' read -r disp cause bill <<<"$(latest "disposition, hangup_cause, IFNULL(total_cost,0)")"
check 18 "enforce: FreeSWITCH counts the running call" "1" "$during_usage"
check 18 "enforce: 2nd call refused" "FAILED" "$disp"
check 18 "enforce: reason CHANNEL_LIMIT" "CHANNEL_LIMIT" "$cause"
check 18 "enforce: refused call costs nothing" "1" "$(awk -v b="$bill" 'BEGIN{print (b+0==0)?1:0}')"
wait "$FIRST_PID"
FIRST_Q="FROM call_records WHERE user_id=$CLIENT_ID AND call_start >= NOW() - INTERVAL 1 HOUR AND NOT (hangup_cause <=> 'CHANNEL_LIMIT') ORDER BY id DESC LIMIT 1"
for _ in $(seq 1 30); do [ "$(sql "SELECT status <> 'in_progress' $FIRST_Q")" = "1" ] && break; sleep 0.5; done
IFS=$'\t' read -r disp billsec <<<"$(sql "SELECT disposition, billsec FROM call_records WHERE user_id=$CLIENT_ID AND call_start >= NOW() - INTERVAL 1 HOUR AND NOT (hangup_cause <=> 'CHANNEL_LIMIT') ORDER BY id DESC LIMIT 1")"
check 18 "enforce: 1st call answered as usual" "ANSWERED" "$disp"
check 18 "enforce: 1st call billsec 7..9" "1" "$([ "${billsec:-0}" -ge 7 ] && [ "${billsec:-0}" -le 9 ] && echo 1 || echo 0)" "billsec=$billsec"
for _ in $(seq 1 20); do [ "$(sql "SELECT total_cost > 0 FROM call_records WHERE user_id=$CLIENT_ID AND call_start >= NOW() - INTERVAL 1 HOUR AND NOT (hangup_cause <=> 'CHANNEL_LIMIT') ORDER BY id DESC LIMIT 1")" = "1" ] && break; sleep 0.5; done
check 18 "enforce: 1st call rated" "1" "$(sql "SELECT total_cost > 0 FROM call_records WHERE user_id=$CLIENT_ID AND call_start >= NOW() - INTERVAL 1 HOUR AND NOT (hangup_cause <=> 'CHANNEL_LIMIT') ORDER BY id DESC LIMIT 1")"
check 18 "enforce: count back to 0 after hangup" "0" "$(dc exec -T freeswitch fs_cli -x "limit_usage hash rswitch_sip $SIP_A_ID" 2>/dev/null | tr -d '\r\n')"

limit_mode log
SINCE=$(date +%s)
sipp_bg e2e-carrier -sf /scenarios/uas_answer.xml -p 5060 -m 2 -timeout 40s
phone_call uac_call.xml 99912345 "$SIP_A" "$SIP_A_PW" 6000 &
FIRST_PID=$!
sleep 3
phone_call uac_call.xml 99912345 "$SIP_A" "$SIP_A_PW" 1000
wait "$FIRST_PID"
settle
check 18 "log only: both calls answered" "2" "$(sql "SELECT COUNT(*) FROM call_records WHERE user_id=$CLIENT_ID AND call_start >= NOW() - INTERVAL 15 SECOND AND disposition='ANSWERED'")"
check 18 "log only: 'would reject' logged" "1" "$(docker logs --since "$SINCE" rswitch-python-api-1 2>&1 | grep -c "CHANNEL_LIMIT would reject sip=$SIP_A usage=2 max=1")"
sql "UPDATE sip_accounts SET max_channels=2 WHERE id=$SIP_A_ID"

# --- 18b. account channel limit (users.max_channels: all the client's SIP accounts together) ---
# SIP limit 5, account limit 1, both enforced: a second call is refused by the ACCOUNT limit
# (486, FAILED ACCOUNT_CHANNEL_LIMIT CDR), and it gives its SIP slot back.
acct_mode() { sql "UPDATE system_settings SET value='$1' WHERE \`key\`='account_channel_limit_mode'"; }
ACCT_MAX_BEFORE=$(sql "SELECT max_channels FROM users WHERE id=$CLIENT_ID")
sql "UPDATE sip_accounts SET max_channels=5 WHERE id=$SIP_A_ID"
sql "UPDATE users SET max_channels=1 WHERE id=$CLIENT_ID"
acct_mode enforce
limit_mode enforce   # waits 16 s: both modes re-read
sipp_bg e2e-carrier -sf /scenarios/uas_answer.xml -p 5060 -m 1 -timeout 40s
phone_call uac_call.xml 99912345 "$SIP_A" "$SIP_A_PW" 8000 &
FIRST_PID=$!
sleep 4
acct_usage=$(dc exec -T freeswitch fs_cli -x "limit_usage hash rswitch_acct $CLIENT_ID" 2>/dev/null | tr -d '\r\n')
phone_call uac_call_fail.xml 99912345 "$SIP_A" "$SIP_A_PW"
sleep 2
sip_usage=$(dc exec -T freeswitch fs_cli -x "limit_usage hash rswitch_sip $SIP_A_ID" 2>/dev/null | tr -d '\r\n')
IFS=$'\t' read -r disp cause bill <<<"$(latest "disposition, hangup_cause, IFNULL(total_cost,0)")"
check 18b "account: FreeSWITCH counts the client's running call" "1" "$acct_usage"
check 18b "account: 2nd call refused" "FAILED" "$disp"
check 18b "account: reason ACCOUNT_CHANNEL_LIMIT" "ACCOUNT_CHANNEL_LIMIT" "$cause"
check 18b "account: refused call costs nothing" "1" "$(awk -v b="$bill" 'BEGIN{print (b+0==0)?1:0}')"
check 18b "account: refused call gave its SIP slot back" "1" "$sip_usage"
wait "$FIRST_PID"
ACCT_Q="FROM call_records WHERE user_id=$CLIENT_ID AND call_start >= NOW() - INTERVAL 1 HOUR AND NOT (hangup_cause <=> 'CHANNEL_LIMIT') AND NOT (hangup_cause <=> 'ACCOUNT_CHANNEL_LIMIT') ORDER BY id DESC LIMIT 1"
for _ in $(seq 1 30); do [ "$(sql "SELECT status <> 'in_progress' $ACCT_Q")" = "1" ] && break; sleep 0.5; done
IFS=$'\t' read -r disp billsec <<<"$(sql "SELECT disposition, billsec $ACCT_Q")"
check 18b "account: 1st call answered and billed as usual" "1" "$([ "$disp" = ANSWERED ] && [ "${billsec:-0}" -ge 7 ] && [ "${billsec:-0}" -le 9 ] && echo 1 || echo 0)" "disp=$disp billsec=$billsec"
check 18b "account: both counts back to 0" "0 0" "$(dc exec -T freeswitch fs_cli -x "limit_usage hash rswitch_acct $CLIENT_ID" 2>/dev/null | tr -d '\r\n') $(dc exec -T freeswitch fs_cli -x "limit_usage hash rswitch_sip $SIP_A_ID" 2>/dev/null | tr -d '\r\n')"
acct_mode log
limit_mode log
sql "UPDATE users SET max_channels=$ACCT_MAX_BEFORE WHERE id=$CLIENT_ID"
sql "UPDATE sip_accounts SET max_channels=2 WHERE id=$SIP_A_ID"

# --- report ------------------------------------------------------------------------------
printf '%s\n' "${RESULTS[@]}"
echo "passed=$PASS failed=$FAIL"
[ "$FAIL" -eq 0 ]
