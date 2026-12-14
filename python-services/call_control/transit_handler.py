"""
Transit Call Handler — Trunk-to-Trunk routing.

Handles calls that arrive on an incoming trunk but don't match any DID.
Routes to an outgoing trunk based on trunk routing rules.

Flow:
1. Called from InboundCallHandler when no DID found
2. Look up trunk routes for the destination (same as outbound routing)
3. Apply dial manipulation (prefix add/remove)
4. Create CDR with call_flow='trunk_to_trunk'
5. Set channel variables for dialplan
"""

import logging
import uuid as uuid_lib

from sqlalchemy import text
from sqlalchemy.orm import Session

from call_control import channel_limit
from call_control.connection import CallConnection
from call_control.dialstring import trunk

logger = logging.getLogger(__name__)


class TransitCallHandler:
    """Handles trunk-to-trunk transit call routing."""

    async def handle(
        self,
        agi: CallConnection,
        session: Session,
        incoming_trunk_id: int,
        caller_id: str,
        extension: str,
    ) -> bool:
        """
        Try to route as transit call. Returns True if routed, False if no route found.
        Called by InboundCallHandler when no DID matches.
        """
        try:
            return await self._process(agi, session, incoming_trunk_id, caller_id, extension)
        except Exception as e:
            logger.error(f"Transit handler error: {e}", exc_info=True)
            return False

    async def _process(
        self,
        agi: CallConnection,
        session: Session,
        incoming_trunk_id: int,
        caller_id: str,
        extension: str,
    ) -> bool:
        await agi.verbose(f"rSwitch: Transit check {caller_id} -> {extension} (incoming trunk {incoming_trunk_id})")

        # 1. Find outgoing trunk route for the destination
        routes = session.execute(
            text("""
                SELECT tr.id, tr.prefix, tr.priority, tr.weight, tr.trunk_id,
                       tr.remove_prefix, tr.add_prefix, t.tech_prefix,
                       t.name as trunk_name, t.id as tid,
                       t.cli_mode, t.cli_override_number, t.max_channels as trunk_max_channels
                FROM trunk_routes tr
                JOIN trunks t ON tr.trunk_id = t.id
                WHERE tr.status = 'active'
                AND t.status = 'active'
                AND t.direction IN ('outgoing', 'both')
                AND t.health_status != 'down'
                AND t.id != :incoming_trunk_id
                AND :dest LIKE CONCAT(tr.prefix, '%')
                ORDER BY LENGTH(tr.prefix) DESC, tr.priority ASC, tr.weight DESC
            """),
            {"dest": extension, "incoming_trunk_id": incoming_trunk_id},
        ).fetchall()

        if not routes:
            await agi.verbose(f"rSwitch: No transit route for {extension}")
            return False

        # Concurrent call limit of the trunk (trunks.max_channels): the first
        # route whose trunk has room; every trunk full = no transit route.
        mode = channel_limit.get_mode(session, key=channel_limit.TRUNK_SETTING)
        primary = await channel_limit.pick_trunk(agi, routes, mode)
        if primary is None:
            await agi.verbose(f"rSwitch: every transit trunk for {extension} is full")
            return False
        if mode in ("log", "enforce"):
            await agi.set_variable("rswitch_trunk_slot", str(int(primary.tid)))
        routes = [primary] + [r for r in routes if r.tid != primary.tid]

        # 2. Apply dial manipulation
        dial_number = extension

        if primary.remove_prefix and dial_number.startswith(primary.remove_prefix):
            dial_number = dial_number[len(primary.remove_prefix):]

        if primary.add_prefix:
            dial_number = primary.add_prefix + dial_number

        if primary.tech_prefix:
            dial_number = primary.tech_prefix + dial_number

        # 3. Build dial string
        trunk_endpoint = f"trunk-outgoing-{primary.tid}"
        dial_string = trunk(dial_number, trunk_endpoint)

        # Failover trunk
        failover_string = ""
        if len(routes) > 1:
            failover = routes[1]
            fo_number = extension
            if failover.remove_prefix and fo_number.startswith(failover.remove_prefix):
                fo_number = fo_number[len(failover.remove_prefix):]
            if failover.add_prefix:
                fo_number = failover.add_prefix + fo_number
            if failover.tech_prefix:
                fo_number = failover.tech_prefix + fo_number
            fo_endpoint = f"trunk-outgoing-{failover.tid}"
            failover_string = trunk(fo_number, fo_endpoint)

        # 4. Determine CLI
        cli_num = caller_id
        if primary.cli_mode == "override" and primary.cli_override_number:
            cli_num = primary.cli_override_number
        elif primary.cli_mode == "hide":
            cli_num = extension

        # 5. Create CDR
        cdr_uuid = str(uuid_lib.uuid4())
        session.execute(
            text("""
                INSERT INTO call_records
                (uuid, user_id, call_flow, caller, callee, destination,
                 incoming_trunk_id, outgoing_trunk_id,
                 call_start, disposition, status, created_at)
                VALUES
                (:uuid, 0, 'trunk_to_trunk', :caller, :callee, :destination,
                 :incoming_trunk_id, :outgoing_trunk_id,
                 NOW(), 'ANSWERED', 'in_progress', NOW())
            """),
            {
                "uuid": cdr_uuid,
                "caller": caller_id,
                "callee": extension,
                "destination": dial_number,
                "incoming_trunk_id": incoming_trunk_id,
                "outgoing_trunk_id": primary.tid,
            },
        )
        session.commit()

        # 6. Set channel variables
        await agi.set_variable("ROUTE_ACTION", "DIAL")
        await agi.set_variable("ROUTE_DIAL_STRING", dial_string)
        await agi.set_variable("ROUTE_FAILOVER", failover_string)
        await agi.set_variable("ROUTE_DIAL_TIMEOUT", "90")
        await agi.set_variable("ROUTE_CLI_NUM", cli_num)
        await agi.set_variable("CDR_UUID", cdr_uuid)

        # No balance-based limit: transit calls get the global ceiling
        # (settings.max_call_seconds), applied by flows._apply_call_cap.

        await agi.verbose(
            f"rSwitch: Transit {extension} via {primary.trunk_name} "
            f"({dial_string}), incoming trunk={incoming_trunk_id}"
        )

        return True
