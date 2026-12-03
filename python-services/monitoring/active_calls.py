"""One leg of an active call, as shown on the Active Calls page.

Shared by the FreeSWITCH monitor (fs_monitor.py) and, until Plan 3 deletes it,
the Asterisk AMI listener. to_dict() is the frozen payload contract the browser reads.
"""

import time
from typing import Optional


class ActiveCall:
    """Represents an active call tracked via AMI events."""

    __slots__ = [
        "unique_id", "linked_id", "channel", "caller", "callee", "call_flow",
        "state", "started_at", "answered_at", "trunk", "sip_account", "client",
        "cli_resolved",
    ]

    def __init__(self, unique_id: str, channel: str, linked_id: str = ""):
        self.unique_id = unique_id
        self.linked_id = linked_id or unique_id  # Linkedid groups legs of one call
        self.channel = channel
        self.caller = ""
        self.callee = ""
        self.call_flow = ""  # inbound / outbound
        self.state = "ringing"  # ringing, answered, processing
        self.started_at = time.time()
        self.answered_at: Optional[float] = None
        self.trunk = ""
        self.sip_account = ""
        self.client = ""  # User name owning the SIP account
        self.cli_resolved = False  # random-CLI override applied (per policy)

    def to_dict(self) -> dict:
        # Duration only counts billable time (post-answer). Ringing time = 0.
        duration = int(time.time() - self.answered_at) if self.answered_at else 0

        return {
            "unique_id": self.unique_id,
            "linked_id": self.linked_id,
            "channel": self.channel,
            "caller": self.caller,
            "callee": self.callee,
            "call_flow": self.call_flow,
            "state": self.state,
            "duration": duration,
            "started_at": self.started_at,
            "answered_at": self.answered_at,
            "trunk": self.trunk,
            "sip_account": self.sip_account,
            "client": self.client,
        }
