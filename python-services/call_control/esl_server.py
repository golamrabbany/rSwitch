"""ESL outbound server: FreeSWITCH connects here once per call.

Replaces agi_server.py. The dialplan sets rswitch_script (route_outbound /
route_inbound) and runs `socket <engine>:8084 async full`; this dispatches on
that script name to the matching flow in flows.py. Requests are timed with the
same agi_request_timer the AGI server used, so the Prometheus series and
dashboards carry over unchanged.
"""

import asyncio
import logging

from call_control import flows
from call_control.esl_protocol import EslConnection
from monitoring.metrics import agi_request_timer
from shared.database import get_sync_session_factory

logger = logging.getLogger(__name__)

_FLOWS = {
    "route_outbound": flows.run_outbound,
    "route_inbound": flows.run_inbound,
    "broadcast_call": flows.run_broadcast,
}


async def handle_connection(reader: asyncio.StreamReader, writer: asyncio.StreamWriter) -> None:
    conn = EslConnection(reader, writer)
    try:
        await conn.connect()
        script = conn.get_script()
        logger.info(f"ESL call: script={script} uuid={conn.get_unique_id()} "
                    f"{conn.get_caller_id()} -> {conn.get_extension()}")
        flow = _FLOWS.get(script)
        with agi_request_timer(script or "unknown") as timer:
            if flow is None:
                timer.outcome = "unknown_script"
                logger.warning(f"Unknown rswitch_script {script!r}; hanging up")
                await conn.execute("hangup")
                return
            session = get_sync_session_factory()()
            try:
                await flow(conn, session)
            finally:
                session.close()
    except Exception as e:
        logger.error(f"ESL call {conn.get_unique_id()} failed: {e}", exc_info=True)
    finally:
        conn.close()


async def start_esl_server(host: str = "127.0.0.1", port: int = 8084) -> None:
    server = await asyncio.start_server(handle_connection, host, port)
    logger.info(f"ESL call-control server listening on {host}:{port}")
    async with server:
        await server.serve_forever()
