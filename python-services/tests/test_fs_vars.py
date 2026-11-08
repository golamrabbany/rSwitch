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
