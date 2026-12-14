"""Answer Asterisk variable names from FreeSWITCH channel data.

The handlers ask for Asterisk names (DIALSTATUS, HANGUPCAUSE, CHANNEL(...)).
`translate()` answers them from a FreeSWITCH channel's headers so the handler
code does not change. Lookup order:

1. `local_vars` — anything the engine itself set during this call wins.
2. The explicit table below, for names whose meaning has a FreeSWITCH source.
3. `variable_<name>` on the channel — plain channel variables pass straight through.

`dial_status()` and `q850()` keep CDR dispositions and hangup causes in the same
vocabulary the CDR history already uses, so reports and ASR do not shift when
the switch changes.
"""

import logging
from typing import Optional

from call_control.rtp_qos import summary_from_freeswitch

logger = logging.getLogger(__name__)

# FreeSWITCH originate/bridge result → Asterisk DIALSTATUS. Anything not listed
# is CHANUNAVAIL, which call_end_handler maps to FAILED, as Asterisk did.
_DIAL_STATUS = {
    "SUCCESS": "ANSWER",
    "ORIGINATOR_CANCEL": "CANCEL",
    "NO_ANSWER": "NOANSWER",
    "NO_USER_RESPONSE": "NOANSWER",
    "USER_BUSY": "BUSY",
    "NORMAL_CIRCUIT_CONGESTION": "CONGESTION",
    "SWITCH_CONGESTION": "CONGESTION",
}

# FreeSWITCH cause name → Q.850 code as stored in call_records.hangup_cause.
_Q850 = {
    "UNALLOCATED_NUMBER": 1, "NO_ROUTE_TRANSIT_NET": 2, "NO_ROUTE_DESTINATION": 3,
    "CHANNEL_UNACCEPTABLE": 6, "CALL_AWARDED_DELIVERED": 7, "NORMAL_CLEARING": 16,
    "USER_BUSY": 17, "NO_USER_RESPONSE": 18, "NO_ANSWER": 19, "SUBSCRIBER_ABSENT": 20,
    "CALL_REJECTED": 21, "NUMBER_CHANGED": 22, "REDIRECTION_TO_NEW_DESTINATION": 23,
    "EXCHANGE_ROUTING_ERROR": 25, "DESTINATION_OUT_OF_ORDER": 27,
    "INVALID_NUMBER_FORMAT": 28, "FACILITY_REJECTED": 29,
    "RESPONSE_TO_STATUS_ENQUIRY": 30, "NORMAL_UNSPECIFIED": 31,
    "NORMAL_CIRCUIT_CONGESTION": 34, "NETWORK_OUT_OF_ORDER": 38,
    "NORMAL_TEMPORARY_FAILURE": 41, "SWITCH_CONGESTION": 42, "ACCESS_INFO_DISCARDED": 43,
    "REQUESTED_CHAN_UNAVAIL": 44, "PRE_EMPTED": 45, "FACILITY_NOT_SUBSCRIBED": 50,
    "OUTGOING_CALL_BARRED": 52, "INCOMING_CALL_BARRED": 54, "BEARERCAPABILITY_NOTAUTH": 57,
    "BEARERCAPABILITY_NOTAVAIL": 58, "SERVICE_UNAVAILABLE": 63,
    "BEARERCAPABILITY_NOTIMPL": 65, "CHAN_NOT_IMPLEMENTED": 66,
    "FACILITY_NOT_IMPLEMENTED": 69, "SERVICE_NOT_IMPLEMENTED": 79,
    "INVALID_CALL_REFERENCE": 81, "INCOMPATIBLE_DESTINATION": 88,
    "INVALID_MSG_UNSPECIFIED": 95, "MANDATORY_IE_MISSING": 96,
    "MESSAGE_TYPE_NONEXIST": 97, "WRONG_MESSAGE": 98, "IE_NONEXIST": 99,
    "INVALID_IE_CONTENTS": 100, "WRONG_CALL_STATE": 101, "RECOVERY_ON_TIMER_EXPIRE": 102,
    "MANDATORY_IE_LENGTH_ERROR": 103, "PROTOCOL_ERROR": 111, "INTERWORKING": 127,
    # Asterisk recorded a caller hanging up during ring as 127 (44,760 RG rows);
    # FreeSWITCH calls it ORIGINATOR_CANCEL (SIP 487). Keep the stored value stable.
    "ORIGINATOR_CANCEL": 127,
}


def dial_status(fs_disposition: str) -> str:
    """FreeSWITCH `originate_disposition` → Asterisk DIALSTATUS."""
    return _DIAL_STATUS.get((fs_disposition or "").upper(), "CHANUNAVAIL")


# A bridge that only reached early media (183 + SDP, then a failure and no 200 OK)
# still reports originate_disposition=SUCCESS: SUCCESS means "bridged", not
# "answered". Asterisk's DIALSTATUS=ANSWER meant a real answer, so such a call is
# classed by the carrier leg's cause instead, as Asterisk stored it on RG
# (cause 16/19 -> NO ANSWER, 17 -> BUSY, 127 -> CANCEL, anything else FAILED).
_UNANSWERED_STATUS = {
    "NORMAL_CLEARING": "NOANSWER",
    "NO_ANSWER": "NOANSWER",
    "NO_USER_RESPONSE": "NOANSWER",
    "USER_BUSY": "BUSY",
    "ORIGINATOR_CANCEL": "CANCEL",
}


def unanswered_status(v: dict) -> str:
    """DIALSTATUS for a bridge whose caller was never answered."""
    cause = _first(v, "variable_last_bridge_hangup_cause", "variable_bridge_hangup_cause",
                   "variable_originate_failed_cause", "variable_hangup_cause") or ""
    return _UNANSWERED_STATUS.get(cause.upper(), "CHANUNAVAIL")


def _fallback_dial_status(v: dict) -> Optional[str]:
    if not v.get("variable_originate_disposition"):
        return None
    status = dial_status(v["variable_originate_disposition"])
    if status != "ANSWER":
        return status
    # The caller's hangup event: answer_epoch is "0" when it was never answered.
    epoch = v.get("variable_answer_epoch")
    if epoch in ("0", ""):
        return unanswered_status(v)
    # No answer_epoch at all: an entry the engine-down store saved before it kept
    # one. Talk time decides; none means the call never got past early media.
    if epoch is None and not (v.get("variable_billmsec") or "0").strip("0"):
        return unanswered_status(v)
    return status


def q850(cause_name: str) -> str:
    """FreeSWITCH cause name → Q.850 code string.

    A FreeSWITCH-only cause with no Q.850 number (GATEWAY_DOWN, MEDIA_TIMEOUT...)
    is returned as its name: information in the CDR beats a blank.
    """
    if not cause_name:
        return ""
    code = _Q850.get(cause_name.upper())
    return str(code) if code is not None else cause_name


def _first(channel_vars: dict, *keys: str) -> Optional[str]:
    for key in keys:
        value = channel_vars.get(key)
        if value:
            return value
    return None


def _remote_addr(v: dict) -> Optional[str]:
    ip = v.get("variable_sip_network_ip")
    if not ip:
        return None
    port = v.get("variable_sip_network_port")
    return f"{ip}:{port}" if port else ip


def _billsec(v: dict) -> Optional[str]:
    # Whole seconds rounded DOWN: what the customer is billed on (unchanged from
    # Asterisk). The exact billmsec is stored too (ANSWEREDMSEC) for trunk cost,
    # which rounds up like the carrier (billing/cost_basis.py).
    raw = v.get("variable_billmsec")
    if raw is None or raw == "":
        return None
    try:
        return str(int(raw) // 1000)
    except ValueError:
        return None


# FreeSWITCH's own cause for a bare SIP failure (sofia_glue_sip_cause_to_freeswitch).
# When the reported cause equals this, the carrier sent no Q.850 Reason header.
_FS_SIP_DEFAULT = {
    401: "CALL_REJECTED", 402: "CALL_REJECTED", 403: "CALL_REJECTED", 407: "CALL_REJECTED",
    603: "CALL_REJECTED", 608: "CALL_REJECTED", 404: "UNALLOCATED_NUMBER",
    485: "NO_ROUTE_DESTINATION", 604: "NO_ROUTE_DESTINATION", 408: "RECOVERY_ON_TIMER_EXPIRE",
    504: "RECOVERY_ON_TIMER_EXPIRE", 410: "NUMBER_CHANGED", 413: "INTERWORKING",
    414: "INTERWORKING", 416: "INTERWORKING", 420: "INTERWORKING", 421: "INTERWORKING",
    423: "INTERWORKING", 505: "INTERWORKING", 513: "INTERWORKING", 480: "NO_USER_RESPONSE",
    400: "NORMAL_TEMPORARY_FAILURE", 481: "NORMAL_TEMPORARY_FAILURE",
    500: "NORMAL_TEMPORARY_FAILURE", 503: "NORMAL_TEMPORARY_FAILURE", 486: "USER_BUSY",
    600: "USER_BUSY", 484: "INVALID_NUMBER_FORMAT", 488: "INCOMPATIBLE_DESTINATION",
    606: "INCOMPATIBLE_DESTINATION", 502: "NETWORK_OUT_OF_ORDER", 405: "SERVICE_UNAVAILABLE",
    406: "SERVICE_NOT_IMPLEMENTED", 415: "SERVICE_NOT_IMPLEMENTED", 501: "SERVICE_NOT_IMPLEMENTED",
    482: "EXCHANGE_ROUTING_ERROR", 483: "EXCHANGE_ROUTING_ERROR", 487: "ORIGINATOR_CANCEL",
}

# Asterisk's ast_sip_hangup_sip2cause: what RG stored for a bare SIP failure.
# Checked against RG history: 480->19, 503->34, 408->18, 486->17, 487->127 (caller
# cancel), 404->1, 403/603->21, 484->28.
_ASTERISK_SIP2CAUSE = {
    401: 21, 403: 21, 404: 1, 405: 127, 407: 21, 408: 18, 409: 41, 410: 22, 411: 127,
    413: 127, 414: 127, 415: 127, 420: 3, 480: 19, 481: 127, 482: 127, 483: 19, 484: 28,
    485: 1, 486: 17, 487: 127, 488: 58, 491: 127, 493: 127, 500: 38, 501: 29, 502: 27,
    503: 34, 504: 102, 505: 127, 600: 17, 603: 21, 604: 1, 606: 58,
}


def _asterisk_sip2cause(code: int) -> str:
    if code in _ASTERISK_SIP2CAUSE:
        return str(_ASTERISK_SIP2CAUSE[code])
    if 400 <= code < 500:
        return "127"
    if 500 <= code < 600:
        return "34"
    if 600 <= code < 700:
        return "1"
    return "16"


def _sip_code(v: dict) -> Optional[int]:
    raw = _first(v, "variable_last_bridge_proto_specific_hangup_cause",
                 "variable_proto_specific_hangup_cause") or ""
    if raw.startswith("sip:") and raw[4:].isdecimal():
        return int(raw[4:])
    return None


def _hangup_cause(v: dict) -> Optional[str]:
    # The dialled leg's cause first (what HANGUPCAUSE meant after Dial()), then
    # why the originate failed, then this channel's own cause.
    name = _first(v, "variable_last_bridge_hangup_cause", "variable_bridge_hangup_cause",
                  "variable_originate_failed_cause", "variable_hangup_cause")
    if not name:
        return None
    # A bare SIP failure: store what Asterisk stored for it, so cause-based reports
    # and the ASR analysis stay continuous. A carrier Q.850 Reason header (the
    # reported cause differs from FreeSWITCH's default for that code) wins, as it
    # did on Asterisk.
    code = _sip_code(v)
    if code is not None and _FS_SIP_DEFAULT.get(code, "NORMAL_UNSPECIFIED") == name.upper():
        return _asterisk_sip2cause(code)
    return q850(name)


def _rtp_summary(v: dict) -> Optional[str]:
    # Each leg's own hangup event carries its own stats, so RTP_CUST_ALL (A leg)
    # and RTP_TRUNK_ALL (trunk leg event) resolve the same way.
    return summary_from_freeswitch(v) or None


def _answeredmsec(v: dict) -> Optional[str]:
    """Talk time in milliseconds, exact (for trunk cost); "" when not answered."""
    if not v.get("variable_originate_disposition"):
        return None
    if _fallback_dial_status(v) != "ANSWER":
        return ""
    raw = v.get("variable_billmsec")
    return raw if raw and raw.isdecimal() else "0"


def _answeredtime(v: dict) -> Optional[str]:
    if not v.get("variable_originate_disposition"):
        return None
    if _fallback_dial_status(v) != "ANSWER":
        return ""
    return _billsec(v) or "0"


# DIALSTATUS / ANSWEREDTIME / DIALEDTIME are normally set by the flow runner
# (local_vars win). These fallbacks answer them from the caller's hangup event
# alone, so leg_events can finalise a CDR if the engine restarted mid-call.
_TABLE = {
    "DIALSTATUS": _fallback_dial_status,
    "ANSWEREDTIME": _answeredtime,
    "ANSWEREDMSEC": _answeredmsec,
    "DIALEDTIME": lambda v: v.get("variable_duration") or None,
    "CALLERID(num)": lambda v: v.get("Caller-Caller-ID-Number"),
    "CHANNEL(uniqueid)": lambda v: v.get("Unique-ID"),
    "CHANNEL(pjsip,remote_addr)": _remote_addr,
    "PJSIP_HEADER(read,User-Agent)": lambda v: v.get("variable_sip_user_agent"),
    "HANGUPCAUSE": _hangup_cause,
    "CALL_BILLSEC": _billsec,
    "CALL_DURATION": lambda v: v.get("variable_duration") or None,
    "RTP_CUST_ALL": _rtp_summary,
    "RTP_TRUNK_ALL": _rtp_summary,
}


def translate(name: str, channel_vars: dict, local_vars: dict) -> Optional[str]:
    """Answer an Asterisk variable name for a FreeSWITCH channel (see module doc)."""
    if name in local_vars:
        return local_vars[name]
    resolver = _TABLE.get(name)
    if resolver is not None:
        return resolver(channel_vars)
    return channel_vars.get(f"variable_{name}")


class VarsConnection:
    """Read-only CallConnection over one event's headers.

    Used where there is no live call to drive, e.g. a trunk leg's
    CHANNEL_HANGUP_COMPLETE event handed to LegQosHandler.
    """

    def __init__(self, event: dict):
        self.channel_vars = dict(event)
        self.local_vars: dict[str, str] = {}
        self.route_action: Optional[str] = None

    def get_script(self) -> str:
        return self.channel_vars.get("variable_rswitch_script", "")

    def get_channel(self) -> str:
        return self.channel_vars.get("Channel-Name", "")

    def get_extension(self) -> str:
        return self.channel_vars.get("Caller-Destination-Number", "")

    def get_caller_id(self) -> str:
        return self.channel_vars.get("Caller-Caller-ID-Number", "")

    def get_caller_id_name(self) -> str:
        return self.channel_vars.get("Caller-Caller-ID-Name", "")

    def get_unique_id(self) -> str:
        return self.channel_vars.get("Unique-ID", "")

    def get_sip_username(self) -> Optional[str]:
        return sip_username(self.channel_vars)

    async def get_variable(self, name: str) -> Optional[str]:
        return translate(name, self.channel_vars, self.local_vars)

    async def set_variable(self, name: str, value: str) -> None:
        if name == "ROUTE_ACTION":
            self.route_action = str(value)
        self.local_vars[name] = str(value)

    async def exec(self, application: str, *args: str) -> str:
        return ""

    async def verbose(self, message: str, level: int = 1) -> None:
        logger.info(message)

    async def answer(self) -> None:
        pass

    async def hangup(self) -> None:
        pass


def sip_username(channel_vars: dict) -> Optional[str]:
    """Which SIP account placed the call.

    Digest-authenticated calls carry `sip_auth_username`. IP-authenticated ones
    (matched by the `sip_ips` ACL against a directory user's cidr) carry
    `sip_acl_token` = user@domain.
    """
    user = channel_vars.get("variable_sip_auth_username")
    if user:
        return user
    token = channel_vars.get("variable_sip_acl_token")
    if token:
        return token.split("@", 1)[0] or None
    return None
