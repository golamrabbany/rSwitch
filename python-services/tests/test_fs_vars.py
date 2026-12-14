"""FreeSWITCH → Asterisk-name translation used by the ESL connection.

The handlers were written against Asterisk variable names. fs_vars.translate()
answers those names from FreeSWITCH channel data so the handlers keep working
unchanged; dial_status() and q850() keep CDR dispositions and hangup causes in
the same vocabulary RG's reports already use.
"""

import pytest

from call_control.fs_vars import VarsConnection, dial_status, q850, translate


@pytest.mark.parametrize("fs_disposition,expected", [
    ("SUCCESS", "ANSWER"),
    ("ORIGINATOR_CANCEL", "CANCEL"),
    ("NO_ANSWER", "NOANSWER"),
    ("NO_USER_RESPONSE", "NOANSWER"),
    ("USER_BUSY", "BUSY"),
    ("NORMAL_CIRCUIT_CONGESTION", "CONGESTION"),
    ("SWITCH_CONGESTION", "CONGESTION"),
    ("CALL_REJECTED", "CHANUNAVAIL"),
    ("NORMAL_UNSPECIFIED", "CHANUNAVAIL"),
    ("", "CHANUNAVAIL"),
])
def test_dial_status(fs_disposition, expected):
    assert dial_status(fs_disposition) == expected


@pytest.mark.parametrize("name,code", [
    ("NORMAL_CLEARING", "16"),
    ("USER_BUSY", "17"),
    ("NO_USER_RESPONSE", "18"),
    ("NO_ANSWER", "19"),
    ("SUBSCRIBER_ABSENT", "20"),
    ("CALL_REJECTED", "21"),
    ("NORMAL_UNSPECIFIED", "31"),
    ("NORMAL_CIRCUIT_CONGESTION", "34"),
    # RG history stores caller-cancel as 127 (44,760 rows); reports depend on it.
    ("ORIGINATOR_CANCEL", "127"),
    ("UNALLOCATED_NUMBER", "1"),
    ("", ""),
])
def test_q850(name, code):
    assert q850(name) == code


def test_q850_unknown_name_is_kept_rather_than_lost():
    # A FreeSWITCH-only cause with no Q.850 number is stored as its name.
    assert q850("GATEWAY_DOWN") == "GATEWAY_DOWN"


def test_local_var_wins_over_channel():
    assert translate("CDR_UUID", {"variable_CDR_UUID": "a"}, {"CDR_UUID": "b"}) == "b"


def test_plain_channel_variable_falls_through():
    assert translate("CDR_UUID", {"variable_CDR_UUID": "a"}, {}) == "a"


def test_remote_addr_has_port():
    v = {"variable_sip_network_ip": "1.2.3.4", "variable_sip_network_port": "5062"}
    assert translate("CHANNEL(pjsip,remote_addr)", v, {}) == "1.2.3.4:5062"


def test_user_agent():
    v = {"variable_sip_user_agent": "Zoiper rv2.10"}
    assert translate("PJSIP_HEADER(read,User-Agent)", v, {}) == "Zoiper rv2.10"


def test_callerid_num_and_uniqueid():
    v = {"Caller-Caller-ID-Number": "01711", "Unique-ID": "u-1"}
    assert translate("CALLERID(num)", v, {}) == "01711"
    assert translate("CHANNEL(uniqueid)", v, {}) == "u-1"


def test_billsec_truncates_like_asterisk():
    assert translate("CALL_BILLSEC", {"variable_billmsec": "61999"}, {}) == "61"


def test_duration():
    assert translate("CALL_DURATION", {"variable_duration": "73"}, {}) == "73"


def test_hangupcause_prefers_bridge_leg_cause():
    v = {"variable_hangup_cause": "NORMAL_CLEARING",
         "variable_last_bridge_hangup_cause": "USER_BUSY"}
    assert translate("HANGUPCAUSE", v, {}) == "17"


def test_hangupcause_falls_back_to_originate_failure_then_own_cause():
    assert translate("HANGUPCAUSE", {"variable_originate_failed_cause": "NO_ANSWER",
                                     "variable_hangup_cause": "NORMAL_CLEARING"}, {}) == "19"
    assert translate("HANGUPCAUSE", {"variable_hangup_cause": "NORMAL_CLEARING"}, {}) == "16"


def test_unknown_is_none():
    assert translate("NOPE", {}, {}) is None


def test_missing_mapped_source_is_none():
    assert translate("CALL_BILLSEC", {}, {}) is None
    assert translate("CHANNEL(pjsip,remote_addr)", {}, {}) is None


async def test_vars_connection_reads_like_a_channel():
    conn = VarsConnection({"variable_CDR_UUID": "u1", "variable_billmsec": "4500"})
    assert await conn.get_variable("CDR_UUID") == "u1"
    assert await conn.get_variable("CALL_BILLSEC") == "4"
    await conn.set_variable("X", "1")
    assert await conn.get_variable("X") == "1"


# --- recovery: finalising a CDR from the caller's hangup event alone -------------
# When the engine restarts mid-call, the flow's in-memory DIALSTATUS/ANSWEREDTIME/
# DIALEDTIME are gone; the hangup event must still answer them.

def test_dialstatus_falls_back_to_originate_disposition():
    # A real event always carries answer_epoch (live) or billmsec (engine-down store).
    answered = {"variable_originate_disposition": "SUCCESS", "variable_answer_epoch": "1794128370"}
    assert translate("DIALSTATUS", answered, {}) == "ANSWER"
    assert translate("DIALSTATUS", {"variable_originate_disposition": "USER_BUSY"}, {}) == "BUSY"
    assert translate("DIALSTATUS", {}, {}) is None


def test_answeredtime_falls_back_to_billsec_only_when_answered():
    v = {"variable_originate_disposition": "SUCCESS", "variable_billmsec": "20450"}
    assert translate("ANSWEREDTIME", v, {}) == "20"
    assert translate("ANSWEREDTIME", {"variable_originate_disposition": "NO_ANSWER",
                                      "variable_billmsec": "0"}, {}) == ""


def test_dialedtime_falls_back_to_channel_duration():
    assert translate("DIALEDTIME", {"variable_duration": "23"}, {}) == "23"


def test_flow_values_still_win():
    v = {"variable_originate_disposition": "SUCCESS", "variable_duration": "23"}
    assert translate("DIALSTATUS", v, {"DIALSTATUS": "CANCEL"}) == "CANCEL"
    assert translate("DIALEDTIME", v, {"DIALEDTIME": "21"}) == "21"


# --- hangup causes match what Asterisk stored for the same carrier answer ----------
# Measured 2026-11-08: FreeSWITCH reports a bare 480 as NO_USER_RESPONSE (18) and a
# bare 503 as NORMAL_TEMPORARY_FAILURE (41); Asterisk stored 19 and 34 (its SIP->Q.850
# table), and RG's reports and ASR analysis are built on those. A Q.850 Reason header
# from the carrier wins in both switches (480 + cause=31 -> 31 measured on FreeSWITCH).

def _failed(sip_code, fs_cause):
    return {"variable_last_bridge_hangup_cause": fs_cause,
            "variable_last_bridge_proto_specific_hangup_cause": f"sip:{sip_code}",
            "variable_hangup_cause": fs_cause}


@pytest.mark.parametrize("sip_code,fs_cause,asterisk_cause", [
    (480, "NO_USER_RESPONSE", "19"),
    (503, "NORMAL_TEMPORARY_FAILURE", "34"),
    (408, "RECOVERY_ON_TIMER_EXPIRE", "18"),
    (486, "USER_BUSY", "17"),
    (487, "ORIGINATOR_CANCEL", "127"),
    (404, "UNALLOCATED_NUMBER", "1"),
    (403, "CALL_REJECTED", "21"),
    (603, "CALL_REJECTED", "21"),
    (484, "INVALID_NUMBER_FORMAT", "28"),
    (488, "INCOMPATIBLE_DESTINATION", "58"),
    (500, "NORMAL_TEMPORARY_FAILURE", "38"),
    (502, "NETWORK_OUT_OF_ORDER", "27"),
])
def test_bare_sip_failure_uses_asterisk_cause(sip_code, fs_cause, asterisk_cause):
    assert translate("HANGUPCAUSE", _failed(sip_code, fs_cause), {}) == asterisk_cause


def test_carrier_reason_header_wins():
    # 480 with "Reason: Q.850;cause=31": FreeSWITCH reports NORMAL_UNSPECIFIED, not its 480 default.
    assert translate("HANGUPCAUSE", _failed(480, "NORMAL_UNSPECIFIED"), {}) == "31"


def test_no_sip_code_keeps_freeswitch_cause():
    assert translate("HANGUPCAUSE", {"variable_hangup_cause": "NORMAL_CLEARING"}, {}) == "16"


def test_unlisted_sip_codes_follow_asterisks_ranges():
    assert translate("HANGUPCAUSE", _failed(499, "NORMAL_UNSPECIFIED"), {}) == "127"
    assert translate("HANGUPCAUSE", _failed(599, "NORMAL_UNSPECIFIED"), {}) == "34"


def test_answered_msec_is_the_raw_billmsec_when_answered():
    v = {"variable_originate_disposition": "SUCCESS", "variable_billmsec": "61999"}
    assert translate("ANSWEREDMSEC", v, {}) == "61999"


def test_answered_msec_is_empty_when_not_answered():
    v = {"variable_originate_disposition": "NO_ANSWER", "variable_billmsec": "0"}
    assert translate("ANSWEREDMSEC", v, {}) == ""


# A bridge that only reached early media (183, no 200 OK) reports SUCCESS too; the
# caller's hangup event says it was never answered (answer_epoch 0).
def test_fallback_early_media_without_answer_is_not_answered():
    v = {"variable_originate_disposition": "SUCCESS", "variable_answer_epoch": "0",
         "variable_billmsec": "0", "variable_last_bridge_hangup_cause": "NORMAL_CLEARING"}
    assert translate("DIALSTATUS", v, {}) == "NOANSWER"
    assert translate("ANSWEREDTIME", v, {}) == ""
    assert translate("ANSWEREDMSEC", v, {}) == ""


def test_fallback_answered_call_still_answered():
    v = {"variable_originate_disposition": "SUCCESS", "variable_answer_epoch": "1794128370",
         "variable_billmsec": "7139"}
    assert translate("DIALSTATUS", v, {}) == "ANSWER"
    assert translate("ANSWEREDMSEC", v, {}) == "7139"


# The engine-down store (hash_dump) saved no answer_epoch before 14 Dec 2026, so a
# restored early-media call (SUCCESS, billmsec 0) looked answered and was billed the
# 1 s minimum (RG 14 Dec 14:20: ~12 never-connected calls). With answer_epoch
# missing, talk time decides: none means never answered.
@pytest.mark.parametrize("billmsec", ["0", None])
def test_fallback_without_answer_epoch_and_no_talk_is_not_answered(billmsec):
    v = {"variable_originate_disposition": "SUCCESS", "variable_hangup_cause": "ALLOTTED_TIMEOUT",
         "variable_duration": "6"}
    if billmsec is not None:
        v["variable_billmsec"] = billmsec
    assert translate("DIALSTATUS", v, {}) != "ANSWER"
    assert translate("ANSWEREDTIME", v, {}) == ""
    assert translate("ANSWEREDMSEC", v, {}) == ""


def test_fallback_without_answer_epoch_but_talk_time_is_answered():
    v = {"variable_originate_disposition": "SUCCESS", "variable_billmsec": "5039"}
    assert translate("DIALSTATUS", v, {}) == "ANSWER"
    assert translate("ANSWEREDMSEC", v, {}) == "5039"
