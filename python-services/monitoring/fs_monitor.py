"""Live call, registration and trunk state from FreeSWITCH (replaces ami_listener.py).

One inbound ESL connection, subscribed to channel and sofia events, keeps the
Active Calls table, the registered-phone map and trunk status. The public
methods and the WebSocket payloads are exactly the AMI listener's, so main.py,
the call handlers, Laravel and the browser do not change.

Rows: one per call, keyed by the caller leg's UUID (the leg FreeSWITCH reports
with Caller-Direction: inbound). Dialled legs carry that UUID as
Other-Leg-Unique-ID and only update the row. A row ends (call_end) when the last
leg of its call hangs up, always under the key call_start used, because the
browser keys its rows by it.
"""

import asyncio
import html
import ipaddress
import json
import logging
import re
import time
from typing import Callable, Optional

from call_control.esl_protocol import read_message
from monitoring.active_calls import ActiveCall
from monitoring.webrtc_listen import write_audit
from shared.background import spawn
from shared.config import get_settings

logger = logging.getLogger(__name__)

_EVENTS = ("CHANNEL_CREATE CHANNEL_ANSWER CHANNEL_BRIDGE CHANNEL_HANGUP_COMPLETE "
           "CUSTOM sofia::register sofia::unregister sofia::expire sofia::gateway_state")
_RECONNECT_SECONDS = 5
_SNAPSHOT_SECONDS = 10
_REG_RESYNC_SECONDS = 30
_SOFIA_REG_STATUS = "sofia xmlstatus profile internal reg"
_GATEWAY_IN_DIAL = re.compile(r"sofia/gateway/([A-Za-z0-9_.-]+)/")
_TRUNK_NAME_TTL = 300


async def esl_api(host: str, port: int, password: str, command: str, timeout: float = 5.0) -> str:
    """Run one API command on a short-lived inbound ESL connection; return the body."""
    reader, writer = await asyncio.wait_for(asyncio.open_connection(host, port), timeout)
    try:
        await asyncio.wait_for(read_message(reader), timeout)
        writer.write(f"auth {password}\n\n".encode())
        await writer.drain()
        reply = await asyncio.wait_for(read_message(reader), timeout)
        if not reply or not reply.get("Reply-Text", "").startswith("+OK"):
            raise ConnectionError("ESL authentication rejected")
        writer.write(f"api {command}\n\n".encode())
        await writer.drain()
        while True:
            msg = await asyncio.wait_for(read_message(reader), timeout)
            if msg is None:
                raise ConnectionError("FreeSWITCH closed the connection")
            if msg.get("Content-Type") == "api/response":
                return msg.get("_body", "")
    finally:
        writer.close()


def _user_part(channel_name: str) -> str:
    """'sofia/internal/7770001@172.18.0.9:5070' -> '7770001'."""
    tail = channel_name.split("/", 2)[-1] if channel_name.count("/") >= 2 else ""
    return tail.split("@", 1)[0]


def _profile(channel_name: str) -> str:
    parts = channel_name.split("/")
    return parts[1] if len(parts) > 2 and parts[0] == "sofia" else ""


_SIP_USER = re.compile(r"[A-Za-z0-9_.+-]{1,64}")


def _is_ip(value: str) -> bool:
    try:
        ipaddress.ip_address(value)
        return True
    except ValueError:
        return False


def _parse_sofia_registrations(xml: str) -> Optional[dict]:
    """`sofia xmlstatus profile internal reg` -> {username: contact entry}, or None
    if unreadable. Regex, not an XML parser: a handful of fields from local output."""
    if "<registrations" not in xml:
        return None
    now = time.time()
    out = {}
    for block in re.findall(r"<registration>(.*?)</registration>", xml, re.S):
        def field(tag):
            m = re.search(rf"<{tag}>(.*?)</{tag}>", block, re.S)
            return html.unescape(m.group(1).strip()) if m else ""
        user = field("user").split("@", 1)[0]
        ip = field("network-ip")
        if not _SIP_USER.fullmatch(user) or not _is_ip(ip):
            continue
        out[user] = {"ip": ip, "uri": _contact_uri(field("contact")),
                     "user_agent": field("agent"), "registered_at": now, "status": "Avail"}
    return out


def _contact_uri(contact: str) -> str:
    """'"" <sip:7770001@172.18.0.9:5070>' -> 'sip:7770001@172.18.0.9:5070'."""
    if "<" in contact and ">" in contact:
        return contact[contact.index("<") + 1:contact.index(">")]
    return contact.strip()


def _sip_username(event: dict) -> str:
    user = event.get("variable_sip_auth_username", "")
    if user:
        return user
    token = event.get("variable_sip_acl_token", "")
    if token:
        return token.split("@", 1)[0]
    return _user_part(event.get("Channel-Name", ""))


class FsMonitor:
    def __init__(self, *, trunk_lookup: Optional[Callable[[str], Optional[str]]] = None,
                 client_lookup: Optional[Callable[[str], str]] = None,
                 cli_lookup: Optional[Callable[[str, str], Optional[str]]] = None,
                 registration_writer: Optional[Callable[[str, str], None]] = None,
                 trunk_name_lookup: Optional[Callable[[str], Optional[str]]] = None):
        self.settings = get_settings()
        self._trunk_lookup = trunk_lookup or self._db_trunk_for_ip
        self._client_lookup = client_lookup or self._db_client_for_sip
        self._cli_lookup = cli_lookup or self._redis_cli_owner
        self._registration_writer = registration_writer or self._db_write_registration
        self._trunk_name_lookup = trunk_name_lookup or self._db_trunk_name
        self._listeners: dict[str, dict] = {}    # WebRTC listener channels (hidden from calls)
        self._legs: dict[str, ActiveCall] = {}   # every leg, by FreeSWITCH Unique-ID
        self._rows: dict[str, ActiveCall] = {}   # one per call, by caller-leg UUID (= linked_id)
        self._registered_contacts: dict[str, dict] = {}
        self._trunk_status: dict[str, str] = {}
        self._ws_clients: set = set()
        self._connected = False
        self._started = False

    # --- connection -------------------------------------------------------------

    async def connect(self) -> None:
        if self._started:
            return
        self._started = True
        spawn(self._run(), name="fs-monitor")
        spawn(self._periodic_snapshot(), name="fs-monitor-snapshot")
        spawn(self._periodic_registration_resync(), name="fs-monitor-registrations")

    async def disconnect(self) -> None:
        self._started = False
        self._connected = False

    @property
    def is_connected(self) -> bool:
        return self._connected

    async def _run(self) -> None:
        s = self.settings
        while self._started:
            try:
                reader, writer = await asyncio.open_connection(s.fs_esl_host, s.fs_esl_port)
                try:
                    await read_message(reader)
                    writer.write(f"auth {s.fs_esl_password}\n\n".encode())
                    await writer.drain()
                    reply = await read_message(reader)
                    if not reply or not reply.get("Reply-Text", "").startswith("+OK"):
                        raise ConnectionError("ESL authentication rejected")
                    writer.write(f"event plain {_EVENTS}\n\n".encode())
                    await writer.drain()
                    await read_message(reader)
                    await self._bootstrap()
                    self._connected = True
                    logger.info(f"FreeSWITCH monitor connected to {s.fs_esl_host}:{s.fs_esl_port}")
                    while True:
                        msg = await read_message(reader)
                        if msg is None:
                            raise ConnectionError("FreeSWITCH closed the event socket")
                        if msg.get("_event"):
                            try:
                                await self.handle_event(msg["_event"])
                            except Exception as e:
                                logger.warning(f"monitor event {msg['_event'].get('Event-Name')}: {e}")
                finally:
                    writer.close()
            except Exception as e:
                logger.warning(f"FreeSWITCH monitor: {e}; reconnecting in {_RECONNECT_SECONDS}s")
            self._connected = False
            await asyncio.sleep(_RECONNECT_SECONDS)

    async def _api(self, command: str) -> str:
        s = self.settings
        return await esl_api(s.fs_esl_host, s.fs_esl_port, s.fs_esl_password, command)

    async def _bootstrap(self) -> None:
        """State after a (re)connect: replaces whatever we held (calls that ended
        while we were away disappear)."""
        await self.load_snapshot(await self._api("show channels as json"))
        self.load_registrations(await self._api(_SOFIA_REG_STATUS))
        self.load_gateways(await self._api("sofia xmlstatus gateway"))

    async def _periodic_snapshot(self) -> None:
        # Any UI desync (missed event, dropped WS frame) self-corrects within 10 s.
        while self._started:
            await asyncio.sleep(_SNAPSHOT_SECONDS)
            if self._ws_clients:
                try:
                    await self._broadcast_snapshot()
                except Exception as e:  # one failure must not end the self-correction
                    logger.warning(f"periodic snapshot failed: {e}")

    # --- events -------------------------------------------------------------------

    async def handle_event(self, event: dict) -> None:
        name = event.get("Event-Name", "")
        if _profile(event.get("Channel-Name", "")) == "webrtc":
            await self._on_listener_event(name, event)
            return
        if name == "CHANNEL_CREATE":
            await self._on_create(event)
        elif name == "CHANNEL_ANSWER":
            await self._on_answer(event)
        elif name == "CHANNEL_BRIDGE" and event.get("Answer-State") == "answered":
            # FreeSWITCH bridges on the carrier's 183 (early media): that bridge is
            # still ringing, so it must not start the call's talk time.
            await self._on_answer(event)
        elif name == "CHANNEL_HANGUP_COMPLETE":
            await self._on_hangup(event)
        elif name == "CUSTOM":
            sub = event.get("Event-Subclass", "")
            if sub == "sofia::register":
                await self._on_register(event)
            elif sub in ("sofia::unregister", "sofia::expire"):
                await self._on_unregister(event)
            elif sub == "sofia::gateway_state":
                self._on_gateway_state(event)

    async def _on_listener_event(self, name: str, e: dict) -> None:
        """WebRTC listener channels never become calls; they are only audited."""
        uid = e.get("Unique-ID", "")
        if name == "CHANNEL_ANSWER":
            if not uid or uid in self._listeners:
                return
            try:
                admin_id = int(e.get("variable_listen_admin_id", ""))
            except (TypeError, ValueError):
                logger.warning("monitor: listener %s answered without a valid admin id", uid)
                return
            info = {
                "admin_id": admin_id,
                "answered_at": time.time(),
                "data": {
                    "wl_user": e.get("variable_listen_user", ""),
                    "target_uuid": e.get("variable_listen_target_uuid", ""),
                    "linked_id": e.get("variable_listen_linked_id", ""),
                },
            }
            self._listeners[uid] = info
            await asyncio.to_thread(write_audit, "call.listen.start", admin_id, dict(info["data"]))
        elif name == "CHANNEL_HANGUP_COMPLETE":
            info = self._listeners.pop(uid, None)
            if info is None:
                return
            data = {**info["data"], "duration_seconds": int(time.time() - info["answered_at"])}
            await asyncio.to_thread(write_audit, "call.listen.stop", info["admin_id"], data)

    async def _on_create(self, e: dict) -> None:
        uid = e.get("Unique-ID", "")
        if not uid or uid in self._legs:
            return
        leg = ActiveCall(uid, e.get("Channel-Name", ""))
        leg.caller = e.get("Caller-Caller-ID-Number", "")
        leg.callee = e.get("Caller-Destination-Number", "")

        if e.get("Caller-Direction") == "inbound":
            leg.linked_id = uid
            self._classify_caller_leg(leg, e)
            self._legs[uid] = leg
            self._rows[uid] = leg
            self._enrich_cli(leg)
            await self._broadcast({"type": "call_start", "call": leg.to_dict(), "stats": self.get_stats()})
            return

        # A dialled leg: belongs to the caller leg named in Other-Leg-Unique-ID.
        linked = e.get("Other-Leg-Unique-ID", "")
        if not linked or linked not in self._rows:
            return
        leg.linked_id = linked
        leg.trunk = e.get("variable_sip_gateway_name", "")
        self._legs[uid] = leg
        row = self._rows[linked]
        if leg.trunk and not row.trunk:
            row.trunk = self._trunk_label(leg.trunk)
        if not leg.trunk and row.call_flow == "inbound" and not row.sip_account:
            # Inbound call ringing a phone: show which SIP account.
            row.sip_account = _user_part(leg.channel)
            row.client = self._client_lookup(row.sip_account)

    def _classify_caller_leg(self, leg: ActiveCall, e: dict) -> None:
        profile = _profile(leg.channel)
        if profile == "internal":
            leg.call_flow = "outbound"
            leg.sip_account = _sip_username(e)
            leg.client = self._client_lookup(leg.sip_account)
        elif profile == "external":
            leg.call_flow = "inbound"
            leg.trunk = self._trunk_label(self._trunk_lookup(e.get("variable_sip_network_ip", "")) or "")

    async def _on_answer(self, e: dict) -> None:
        leg = self._legs.get(e.get("Unique-ID", ""))
        if leg is None:
            return
        row = self._rows.get(leg.linked_id)
        if row is None or row.state == "answered":
            return
        row.state = "answered"
        row.answered_at = time.time()
        self._enrich_cli(row)
        await self._broadcast({"type": "call_answered", "call": row.to_dict(), "stats": self.get_stats()})

    async def _on_hangup(self, e: dict) -> None:
        leg = self._legs.pop(e.get("Unique-ID", ""), None)
        if leg is None:
            return
        if any(other.linked_id == leg.linked_id for other in self._legs.values()):
            return
        row = self._rows.pop(leg.linked_id, None)
        if row is None:
            return
        await self._broadcast({
            "type": "call_end",
            "unique_id": row.unique_id,
            "linked_id": row.linked_id,
            "caller": row.caller,
            "callee": row.callee,
            "duration": int(time.time() - row.started_at),
            "stats": self.get_stats(),
        })

    async def mark_call_rejected(self, unique_id: str, reason: str = "rejected") -> None:
        """The handler rejected the call; the flow will still answer it to play a
        prompt. Drop the row now so the page never shows it as answered."""
        leg = self._legs.get(unique_id)
        if leg is None:
            return
        linked = leg.linked_id
        for uid in [u for u, l in self._legs.items() if l.linked_id == linked]:
            self._legs.pop(uid, None)
        row = self._rows.pop(linked, None) or leg
        await self._broadcast({
            "type": "call_end",
            "unique_id": row.unique_id,
            "linked_id": linked,
            "caller": row.caller,
            "callee": row.callee,
            "duration": 0,
            "reason": reason,
            "stats": self.get_stats(),
        })

    # --- registrations ----------------------------------------------------------------

    async def _on_register(self, e: dict) -> None:
        """Every re-REGISTER fires this. Only a transition (new phone, or a new IP)
        is written to sip_accounts and broadcast, as Asterisk's ContactStatus was."""
        user = e.get("username") or e.get("from-user", "")
        ip = e.get("network-ip", "")
        if not user:
            return
        known = self._registered_contacts.get(user)
        entry = {
            "ip": ip,
            "uri": _contact_uri(e.get("contact", "")),
            "user_agent": e.get("user-agent", ""),
            "registered_at": time.time(),
            "status": "Avail",
        }
        self._registered_contacts[user] = entry
        if known is not None and known.get("ip") == ip:
            return
        try:
            self._registration_writer(user, ip)
        except Exception as ex:
            logger.warning(f"last_registered_at update for {user} failed: {ex}")
        await self._broadcast({"type": "sip_registered", "username": user, "ip": ip,
                               "user_agent": entry["user_agent"]})

    async def _on_unregister(self, e: dict) -> None:
        user = e.get("username") or e.get("from-user", "")
        if self._registered_contacts.pop(user, None) is not None:
            await self._broadcast({"type": "sip_unregistered", "username": user})

    def load_registrations(self, sofia_xml: str) -> None:
        """Replace the registered-phone map from `sofia xmlstatus profile internal reg`.
        Not a transition: no DB writes, no broadcasts. Unreadable input keeps the map.
        Sofia's table, not `show registrations`: the core table keeps a phone after
        flush_inbound_reg (seen live), so it would report deprovisioned phones."""
        parsed = _parse_sofia_registrations(sofia_xml)
        if parsed is None:
            logger.warning("monitor: unreadable registration list; keeping previous state")
            return
        self._registered_contacts = parsed

    async def resync_registrations(self, sofia_xml: str) -> None:
        """Periodic re-sync: catch what no event reports (a flush_inbound_reg on
        deprovision sends no unregister event) or what was missed while disconnected."""
        parsed = _parse_sofia_registrations(sofia_xml)
        if parsed is None:
            return
        for user in set(self._registered_contacts) - set(parsed):
            self._registered_contacts.pop(user, None)
            await self._broadcast({"type": "sip_unregistered", "username": user})
        for user, entry in parsed.items():
            known = self._registered_contacts.get(user)
            if known is not None and known.get("ip") == entry["ip"]:
                continue
            self._registered_contacts[user] = entry
            try:
                self._registration_writer(user, entry["ip"])
            except Exception as ex:
                logger.warning(f"last_registered_at update for {user} failed: {ex}")
            await self._broadcast({"type": "sip_registered", "username": user, "ip": entry["ip"],
                                   "user_agent": entry["user_agent"]})

    async def _periodic_registration_resync(self) -> None:
        while self._started:
            await asyncio.sleep(_REG_RESYNC_SECONDS)
            if not self._connected:
                continue
            try:
                await self.resync_registrations(await self._api(_SOFIA_REG_STATUS))
            except Exception as e:
                logger.debug(f"registration re-sync failed: {e}")

    @staticmethod
    def _db_write_registration(username: str, ip: str) -> None:
        # Needs GRANT UPDATE (last_registered_at, last_registered_ip) ON sip_accounts
        # for the engine's DB user (memory: missing GRANTs failed silently before).
        from sqlalchemy import text
        from shared.database import get_sync_engine
        with get_sync_engine().begin() as conn:
            conn.execute(text("UPDATE sip_accounts SET last_registered_at = NOW(), "
                              "last_registered_ip = :ip WHERE username = :username"),
                         {"ip": ip, "username": username})

    # --- trunks -----------------------------------------------------------------------

    def _on_gateway_state(self, e: dict) -> None:
        # State is the REGISTER state (NOREG, FAIL_WAIT...); reachability is Ping-Status.
        name = e.get("Gateway", "")
        ping = e.get("Ping-Status", "").upper()
        if not name or not ping:
            return
        new = "Unreachable" if ping == "DOWN" else "Avail"
        if self._trunk_status.get(name) != new:
            logger.info(f"Trunk {name}: {self._trunk_status.get(name, 'unknown')} -> {new}")
        self._trunk_status[name] = new

    def load_gateways(self, xmlstatus: str) -> None:
        """Replace trunk status from `sofia xmlstatus gateway`. Parsed with a regex:
        only <name> and <status> are needed. Unreadable input keeps the map."""
        if "<gateways" not in xmlstatus:
            logger.warning("monitor: unreadable gateway status; keeping previous state")
            return
        status = {}
        for block in re.findall(r"<gateway>(.*?)</gateway>", xmlstatus, re.S):
            name = re.search(r"<name>([^<]+)</name>", block)
            st = re.search(r"<status>([^<]+)</status>", block)
            if name:
                status[name.group(1)] = ("Unreachable" if st and st.group(1).upper() == "DOWN"
                                         else "Avail")
        self._trunk_status = status

    # --- snapshot -------------------------------------------------------------------

    async def load_snapshot(self, channels_json: str) -> None:
        """Replace all call state with FreeSWITCH's `show channels as json`."""
        try:
            rows = json.loads(channels_json).get("rows", []) if channels_json.strip() else []
        except (ValueError, AttributeError):
            logger.warning("monitor: unreadable channel snapshot; keeping previous state")
            return
        legs: dict[str, ActiveCall] = {}
        calls: dict[str, ActiveCall] = {}
        for r in rows:
            uid = r.get("uuid", "")
            if not uid or _profile(r.get("name", "")) == "webrtc":
                continue
            leg = ActiveCall(uid, r.get("name", ""))
            leg.caller = r.get("cid_num", "")
            leg.callee = r.get("dest", "")
            try:
                leg.started_at = float(r.get("created_epoch") or time.time())
            except ValueError:
                pass
            if r.get("callstate") in ("ACTIVE", "HELD"):
                leg.state = "answered"
                leg.answered_at = leg.started_at
            if r.get("direction") == "inbound":
                leg.linked_id = uid
                profile = _profile(leg.channel)
                if profile == "internal":
                    leg.call_flow = "outbound"
                    leg.sip_account = _user_part(leg.channel)
                    leg.client = self._client_lookup(leg.sip_account)
                elif profile == "external":
                    leg.call_flow = "inbound"
                    leg.trunk = self._trunk_label(self._trunk_lookup(r.get("ip_addr", "")) or "")
                gw = _GATEWAY_IN_DIAL.search(r.get("application_data", "") or "")
                if gw and not leg.trunk:
                    leg.trunk = self._trunk_label(gw.group(1))
                calls[uid] = leg
            else:
                leg.linked_id = r.get("call_uuid") or uid
            legs[uid] = leg
        self._legs = {u: l for u, l in legs.items() if l.linked_id in calls}
        self._rows = calls
        await self._broadcast_snapshot()

    async def _broadcast_snapshot(self) -> None:
        await self._broadcast({"type": "snapshot", "calls": self.get_active_calls_list(),
                               "stats": self.get_stats()})

    # --- queries (AMIListener's public surface) -------------------------------------

    def get_active_calls_list(self) -> list[dict]:
        out = []
        for row in self._rows.values():
            self._enrich_cli(row)
            out.append(row.to_dict())
        return out

    def get_stats(self) -> dict:
        rows = list(self._rows.values())
        return {
            "total": len(rows),
            "answered": sum(1 for c in rows if c.state == "answered"),
            "ringing": sum(1 for c in rows if c.state == "ringing"),
            "inbound": sum(1 for c in rows if c.call_flow == "inbound"),
            "outbound": sum(1 for c in rows if c.call_flow == "outbound"),
        }

    @property
    def active_count(self) -> int:
        return len(self._rows)

    def get_call_legs(self, linked_id: str):
        """(caller_leg, callee_leg) for a call, or None. The caller leg maps to the
        LEFT audio channel when listening."""
        legs = [l for l in self._legs.values() if l.linked_id == linked_id]
        if not legs:
            return None
        caller = next((l for l in legs if l.unique_id == linked_id), legs[0])
        callee = next((l for l in legs if l is not caller), None)
        return caller, callee

    def get_registered_contacts(self) -> dict:
        return dict(self._registered_contacts)

    def is_trunk_available(self, endpoint: str) -> bool:
        return self._trunk_status.get(endpoint) != "Unreachable"

    def get_trunk_status_map(self) -> dict[str, str]:
        return dict(self._trunk_status)

    # --- WebSocket clients ----------------------------------------------------------

    def register_client(self, websocket) -> None:
        self._ws_clients.add(websocket)

    def unregister_client(self, websocket) -> None:
        self._ws_clients.discard(websocket)

    async def _broadcast(self, message: dict) -> None:
        dead = set()
        for ws in list(self._ws_clients):
            try:
                await ws.send_json(message)
            except Exception:
                dead.add(ws)
        self._ws_clients -= dead

    # --- lookups (real implementations; tests inject their own) ---------------------

    def _trunk_label(self, endpoint: str) -> str:
        """What the Active Calls page shows: the trunk's name (e.g. MMCL-001), not
        FreeSWITCH's gateway name (trunk-both-4). The gateway name if unknown."""
        if not endpoint:
            return ""
        try:
            name = self._trunk_name_lookup(endpoint)
        except Exception:
            name = None
        return name or endpoint

    def _db_trunk_name(self, endpoint: str) -> Optional[str]:
        from call_control.dialstring import trunk_id
        tid = trunk_id(f"sofia/gateway/{endpoint}/0")
        if tid is None:
            return None
        cache = self.__dict__.setdefault("_trunk_name_cache", {})
        hit = cache.get(tid)
        if hit and time.time() - hit[1] < _TRUNK_NAME_TTL:
            return hit[0]
        try:
            from sqlalchemy import text
            from shared.database import get_sync_engine
            with get_sync_engine().connect() as conn:
                row = conn.execute(text("SELECT name FROM trunks WHERE id = :id"), {"id": tid}).first()
        except Exception:
            return hit[0] if hit else None
        name = (row.name if row else None) or None
        cache[tid] = (name, time.time())
        return name

    def _enrich_cli(self, call: ActiveCall) -> None:
        """Random CLI policy: show the presented CLI's owner, as the AMI listener did."""
        if call.call_flow != "outbound" or call.cli_resolved:
            return
        try:
            owner = self._cli_lookup(call.unique_id, call.linked_id)
        except Exception:
            owner = None
        if owner:
            call.sip_account = owner
            call.caller = owner
            call.client = self._client_lookup(owner)
            call.cli_resolved = True

    @staticmethod
    def _redis_cli_owner(uid: str, linked: str) -> Optional[str]:
        from shared.redis_client import get_redis
        r = get_redis()
        b = r.get(f"rswitch:cli_map:{uid}") or r.get(f"rswitch:cli_map:{linked}")
        if not b:
            return None
        return b.decode() if isinstance(b, (bytes, bytearray)) else str(b)

    def _db_client_for_sip(self, sip_username: str) -> str:
        if not sip_username:
            return ""
        cache = self.__dict__.setdefault("_client_cache", {})
        if sip_username in cache:
            return cache[sip_username]
        try:
            from sqlalchemy import text
            from shared.database import get_sync_engine
            with get_sync_engine().connect() as conn:
                row = conn.execute(text(
                    "SELECT u.name FROM sip_accounts s JOIN users u ON s.user_id = u.id "
                    "WHERE s.username = :u LIMIT 1"), {"u": sip_username}).first()
            cache[sip_username] = (row.name if row else "") or ""
        except Exception:
            return ""
        return cache[sip_username]

    @staticmethod
    def _db_trunk_for_ip(ip: str) -> Optional[str]:
        if not ip:
            return None
        from call_control.fs_identity import trunk_endpoint_for_ip
        from shared.database import get_sync_session_factory
        session = get_sync_session_factory()()
        try:
            return trunk_endpoint_for_ip(session, ip)
        finally:
            session.close()


_monitor: Optional[FsMonitor] = None


def get_monitor() -> FsMonitor:
    global _monitor
    if _monitor is None:
        _monitor = FsMonitor()
    return _monitor
