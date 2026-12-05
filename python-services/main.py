"""
FastAPI application — Python billing and monitoring service for rSwitch.

Endpoints:
- POST /api/rate-cdr/{id}     — Rate a single CDR
- POST /api/rate-batch         — Trigger batch rating
- GET  /api/balance/{user_id}  — Get user balance info
- GET  /api/active-calls       — Get active calls from AMI
- WS   /ws/live-calls          — WebSocket for real-time call monitoring
- GET  /api/health             — Health check
- POST /api/cache/clear        — Clear rate trie cache
"""

import asyncio
import logging
import os
from contextlib import asynccontextmanager
from decimal import Decimal
from typing import Optional

from fastapi import FastAPI, HTTPException, Request, WebSocket, WebSocketDisconnect
from fastapi.middleware.cors import CORSMiddleware
from pydantic import BaseModel

# Configure root logger so logger.info() in handlers (AGI, billing, AMI) is visible.
# Override with LOG_LEVEL env (default INFO).
logging.basicConfig(
    level=os.environ.get("LOG_LEVEL", "INFO").upper(),
    format="%(asctime)s %(levelname)s %(name)s: %(message)s",
)

from shared.background import spawn
from shared.config import get_settings
from shared.redis_client import get_redis
from shared.database import get_session
from shared.models.user import User
from billing.rating import RatingService
from billing.balance import BalanceService

# Instantiate the configured Celery app (broker=redis) so that the
# `@shared_task`s below bind to it. Without this import the current Celery app
# is the library default (broker amqp://localhost:5672, RabbitMQ — not running),
# so every rate_and_charge.delay() fails with [Errno 111] Connection refused and
# silently falls back to synchronous in-process rating. Mirrors `-A celery_app`.
import celery_app  # noqa: F401,E402

from billing.tasks import rate_and_charge, rate_batch
from monitoring.fs_monitor import get_monitor
import time
import uuid as uuid_mod
from monitoring import fs_listen
from monitoring.listen_manager import ListenSessionManager
from monitoring.listen_audit import write_listen_stop
from shared.listen_auth import verify_listen_token
from monitoring.webrtc_listen import issue_credential


_listen_manager = ListenSessionManager(max_sessions=3, audit_writer=write_listen_stop)


def get_listen_manager() -> ListenSessionManager:
    return _listen_manager


logger = logging.getLogger(__name__)

# Service instances
rating_service: Optional[RatingService] = None
balance_service: Optional[BalanceService] = None


@asynccontextmanager
async def lifespan(app: FastAPI):
    """Startup/shutdown lifecycle."""
    global rating_service, balance_service

    # Initialize services
    redis_client = get_redis()
    rating_service = RatingService(redis_client)
    balance_service = BalanceService()

    # Live call / registration / trunk state from FreeSWITCH (replaces the AMI listener)
    await get_monitor().connect()

    # Start Redis subscriber for Laravel events
    spawn(_listen_laravel_events(), name="laravel-events")

    # Call control: FreeSWITCH connects to the ESL server once per call
    # (replaces FastAGI on 4573), and trunk-leg RTP stats arrive as hangup
    # events on an inbound ESL subscription.
    from call_control.esl_server import start_esl_server
    from call_control.leg_events import run_leg_event_listener
    call_settings = get_settings()
    spawn(start_esl_server(call_settings.engine_esl_host, call_settings.engine_esl_port), name="esl-server")
    spawn(run_leg_event_listener(), name="leg-event-listener")

    # Live listening: FreeSWITCH's mod_audio_stream connects to /ws/fs-audio/<id>
    # (no AudioSocket server any more).

    logger.info("Python billing + call control service started")
    yield

    # Shutdown
    await get_monitor().disconnect()
    logger.info("Python billing service stopped")


app = FastAPI(
    title="rSwitch Billing Service",
    version="1.0.0",
    lifespan=lifespan,
)

# Allow cross-origin WebSocket connections from Laravel app
app.add_middleware(
    CORSMiddleware,
    allow_origins=["*"],
    allow_credentials=True,
    allow_methods=["*"],
    allow_headers=["*"],
)


# ─────────────────────────────────────────────────────
# Request/Response models
# ─────────────────────────────────────────────────────


class RateCdrResponse(BaseModel):
    status: str
    call_record_id: Optional[int] = None
    matched_prefix: Optional[str] = None
    total_cost: Optional[str] = None
    reseller_cost: Optional[str] = None
    billable_duration: Optional[int] = None
    charged: Optional[bool] = None
    reason: Optional[str] = None


class BalanceResponse(BaseModel):
    user_id: int
    balance: str
    credit_limit: str
    available: str
    billing_type: str


class BatchResponse(BaseModel):
    status: str
    task_id: Optional[str] = None


class CacheClearRequest(BaseModel):
    rate_group_id: Optional[int] = None


class HealthResponse(BaseModel):
    status: str
    services: dict


# ─────────────────────────────────────────────────────
# Billing endpoints
# ─────────────────────────────────────────────────────


@app.post("/api/rate-cdr/{call_record_id}", response_model=RateCdrResponse)
async def rate_cdr(call_record_id: int, sync: bool = False):
    """
    Rate a single CDR.

    - sync=False (default): Queue via Celery for async processing
    - sync=True: Process immediately and return result
    """
    if sync:
        # Synchronous rating (for testing or urgent needs)
        try:
            result = rating_service.rate_call(call_record_id)
        except Exception as e:
            logger.error(f"rate_cdr sync error: {e}", exc_info=True)
            raise HTTPException(status_code=500, detail=str(e))
        if result["status"] == "rated":
            total_cost = Decimal(result["total_cost"])
            if total_cost > Decimal("0"):
                try:
                    balance_service.charge_call(call_record_id)
                    result["charged"] = True
                except Exception as e:
                    result["charged"] = False
                    result["reason"] = str(e)
            else:
                result["charged"] = True
        return RateCdrResponse(**result)

    # Async via Celery (default — production flow)
    try:
        task = rate_and_charge.delay(call_record_id)
        return RateCdrResponse(
            status="queued",
            call_record_id=call_record_id,
            reason=f"task_id={task.id}",
        )
    except Exception as e:
        logger.error(f"Celery dispatch failed, falling back to sync: {e}")
        # Fallback to sync if Celery is unavailable
        try:
            result = rating_service.rate_call(call_record_id)
            return RateCdrResponse(**result)
        except Exception as e2:
            raise HTTPException(status_code=500, detail=str(e2))


@app.post("/api/rate-batch", response_model=BatchResponse)
async def trigger_rate_batch():
    """Trigger batch rating of unrated CDRs (safety net)."""
    task = rate_batch.delay()
    return BatchResponse(status="queued", task_id=task.id)


@app.get("/api/balance/{user_id}", response_model=BalanceResponse)
async def get_balance(user_id: int):
    """Get user balance information."""
    with get_session() as session:
        user = session.query(User).get(user_id)
        if not user:
            raise HTTPException(status_code=404, detail="User not found")

        available = BalanceService.get_available_balance(user)
        return BalanceResponse(
            user_id=user.id,
            balance=str(user.balance),
            credit_limit=str(user.credit_limit),
            available=str(available),
            billing_type=user.billing_type,
        )


@app.post("/api/cache/clear")
async def clear_cache(request: CacheClearRequest):
    """Clear rate trie cache. Call after rate imports/updates."""
    rating_service.clear_trie_cache(request.rate_group_id)
    return {"status": "cleared", "rate_group_id": request.rate_group_id}


@app.post("/tasks/restore-cdr-archive")
async def trigger_restore_archive(request: dict):
    """Trigger CDR archive restore via Celery task."""
    from billing.tasks import restore_cdr_archive
    year = request.get("year")
    month = request.get("month")
    if not year or not month:
        return {"error": "year and month required"}, 400
    task = restore_cdr_archive.delay(int(year), int(month))
    return {"status": "queued", "task_id": task.id, "year": year, "month": month}


# ─────────────────────────────────────────────────────
# Monitoring endpoints
# ─────────────────────────────────────────────────────


@app.get("/api/active-calls")
async def get_active_calls():
    """Active calls from the FreeSWITCH event listener (REST fallback for the WebSocket)."""
    ami = get_monitor()
    return {
        "calls": ami.get_active_calls_list(),
        "stats": ami.get_stats(),
        "ami_connected": ami.is_connected,
    }


@app.get("/api/contacts")
async def get_contacts():
    """All registered SIP contacts, as FreeSWITCH reports them (real-time)."""
    ami = get_monitor()
    return ami.get_registered_contacts()


@app.post("/api/contacts/status")
async def get_contacts_status(request: dict):
    """
    Check registration status for specific SIP usernames.

    Request: {"usernames": ["100090", "100001", ...]}
    Response: {"100090": {"ip": "37.111.242.90", "status": "Avail"}, ...}
    """
    usernames = request.get("usernames", [])
    if not usernames:
        return {}

    ami = get_monitor()
    all_contacts = ami.get_registered_contacts()

    result = {}
    for username in usernames:
        if username in all_contacts:
            result[username] = {
                "ip": all_contacts[username]["ip"],
                "status": all_contacts[username].get("status", "Avail"),
            }

    return result


@app.websocket("/ws/live-calls")
async def websocket_live_calls(websocket: WebSocket):
    """
    WebSocket endpoint for real-time call monitoring.

    On connect: sends current snapshot of all active calls.
    Then pushes events as they happen:
    - call_start: new call initiated
    - call_answered: call connected
    - call_end: call hung up
    - snapshot: periodic full state refresh (every 30s)

    Each message includes updated stats (total, answered, ringing, inbound, outbound).
    """
    await websocket.accept()

    ami = get_monitor()
    ami.register_client(websocket)

    try:
        # Send initial snapshot
        await websocket.send_json({
            "type": "snapshot",
            "calls": ami.get_active_calls_list(),
            "stats": ami.get_stats(),
            "ami_connected": ami.is_connected,
        })

        # Keep connection alive and send periodic snapshots
        while True:
            try:
                # Wait for client messages (ping/pong or filters)
                data = await asyncio.wait_for(
                    websocket.receive_text(),
                    timeout=30.0,
                )
                # Client can send "ping" to keep alive
                if data == "ping":
                    await websocket.send_json({"type": "pong"})
            except asyncio.TimeoutError:
                # Send periodic snapshot every 30 seconds
                await websocket.send_json({
                    "type": "snapshot",
                    "calls": ami.get_active_calls_list(),
                    "stats": ami.get_stats(),
                    "ami_connected": ami.is_connected,
                })

    except WebSocketDisconnect:
        pass
    except Exception as e:
        logger.debug(f"WebSocket error: {e}")
    finally:
        ami.unregister_client(websocket)


@app.websocket("/ws/fs-audio/{stream_id}")
async def websocket_fs_audio(websocket: WebSocket, stream_id: str):
    """FreeSWITCH's mod_audio_stream sends a listened-to call's audio here."""
    await fs_listen.handle_audio_ws(
        websocket, stream_id, get_listen_manager(), secret=get_settings().listen_stream_secret,
    )


async def _fs_api(command: str) -> str:
    from monitoring.fs_monitor import esl_api
    s = get_settings()
    return await esl_api(s.fs_esl_host, s.fs_esl_port, s.fs_esl_password, command)


class WebrtcCredentialRequest(BaseModel):
    token: str


@app.post("/api/webrtc-listen/credential")
async def webrtc_listen_credential(body: WebrtcCredentialRequest):
    """Mint a one-time FreeSWITCH WebRTC login for a signed listen token (reachable
    from the internet via nginx, so it refuses anything without a valid token)."""
    from fastapi.responses import JSONResponse
    settings = get_settings()
    status, payload = issue_credential(
        body.token, secret=settings.listen_token_secret, now=int(time.time()),
        monitor=get_monitor(), r=get_redis(), domain=settings.fs_domain,
    )
    return JSONResponse(payload, status_code=status)


@app.websocket("/ws/listen")
async def websocket_listen(websocket: WebSocket):
    await websocket.accept()
    settings = get_settings()

    token = websocket.query_params.get("token", "")
    claims = verify_listen_token(token, settings.listen_token_secret, int(time.time()))
    if not claims:
        await websocket.close(code=4401)
        return

    linked_id = str(claims["lid"])
    uid = int(claims["uid"])

    ami = get_monitor()
    legs = ami.get_call_legs(linked_id)
    if not legs or legs[0] is None:
        await websocket.send_json({"type": "error", "reason": "call_ended"})
        await websocket.close()
        return
    caller_leg, callee_leg = legs

    mgr = get_listen_manager()
    if not mgr.can_start():
        await websocket.send_json({"type": "error", "reason": "capacity"})
        await websocket.close()
        return

    session_id = str(uuid_mod.uuid4())
    # One stereo audio fork on the caller leg: caller left, callee right.
    left_uuid = str(uuid_mod.uuid4())
    right_uuid = fs_listen.right_id(left_uuid) if callee_leg else None
    mgr.create(session_id, websocket, left_uuid, right_uuid, uid=uid, linked_id=linked_id)

    try:
        await fs_listen.start_stream(
            _fs_api, mgr, caller_uuid=caller_leg.unique_id, stream_id=left_uuid,
            ws_base=settings.engine_ws_base, secret=settings.listen_stream_secret,
        )
        await websocket.send_json({"type": "listening", "stereo": callee_leg is not None})

        while True:
            try:
                data = await asyncio.wait_for(websocket.receive_text(), timeout=35.0)
                if data == "ping":
                    await websocket.send_json({"type": "pong"})
            except asyncio.TimeoutError:
                continue
    except WebSocketDisconnect:
        pass
    except Exception as e:
        logger.debug(f"listen WS error: {e}")
    finally:
        await mgr.teardown(session_id)


# ─────────────────────────────────────────────────────
# Health check
# ─────────────────────────────────────────────────────


@app.get("/api/health", response_model=HealthResponse)
async def health_check():
    """Health check for all services."""
    services = {}

    # Check Redis
    try:
        redis = get_redis()
        redis.ping()
        services["redis"] = "ok"
    except Exception:
        services["redis"] = "error"

    # Check MySQL
    try:
        with get_session() as session:
            session.execute(
                __import__("sqlalchemy").text("SELECT 1")
            )
        services["mysql"] = "ok"
    except Exception:
        services["mysql"] = "error"

    # Check AMI
    ami = get_monitor()
    services["freeswitch_esl"] = "ok" if ami.is_connected else "disconnected"

    overall = "ok" if all(v == "ok" for v in services.values()) else "degraded"
    return HealthResponse(status=overall, services=services)


# ─────────────────────────────────────────────────────
# Prometheus metrics
# ─────────────────────────────────────────────────────


@app.post("/freeswitch/xml")
async def freeswitch_xml(request: Request):
    """mod_xml_curl: SIP directory and ACLs, read live from sip_accounts/trunks.

    FreeSWITCH authenticates with HTTP Basic (freeswitch:FS_XML_SECRET). The
    body is application/x-www-form-urlencoded; parsed here with the standard
    library so no multipart dependency is needed.
    """
    from urllib.parse import parse_qsl

    from fastapi.responses import Response
    from call_control.fs_xml import handle_xml_request
    from shared.database import get_sync_session_factory

    form = dict(parse_qsl((await request.body()).decode("utf-8", "replace")))
    settings = get_settings()
    session = get_sync_session_factory()()
    try:
        status, body = handle_xml_request(
            form, request.headers.get("authorization", ""), session,
            settings.fs_xml_secret, settings.fs_domain,
            redis_client=get_redis(),
        )
    finally:
        session.close()
    return Response(content=body, status_code=status, media_type="text/xml")


@app.get("/metrics")
async def metrics():
    """Prometheus scrape endpoint.

    Refreshes AMI-driven gauges (active calls, registered contacts, WS clients,
    AMI connectivity, trunk reachability) on each scrape; AGI-handler counters
    and latency histograms are updated in-place by the request handler.

    Behind the firewall — :8001 is restricted to APP_SERVER_IP only.
    """
    from fastapi.responses import Response
    from monitoring.metrics import render_metrics
    body, content_type = render_metrics()
    return Response(content=body, media_type=content_type)


# ─────────────────────────────────────────────────────
# Redis subscriber — listen for Laravel events
# ─────────────────────────────────────────────────────


async def _listen_laravel_events():
    """
    Subscribe to Redis pub/sub channels for events from Laravel.

    Laravel publishes events when:
    - Rate groups are updated → clear trie cache
    - SIP accounts change → refresh routing
    """
    try:
        redis = get_redis()
        pubsub = redis.pubsub()
        pubsub.subscribe(
            "rswitch:rate.updated",
            "rswitch:sip.updated",
            "rswitch:broadcast.start",
        )

        logger.info("Listening for Laravel events on Redis pub/sub")

        while True:
            message = pubsub.get_message(ignore_subscribe_messages=True)
            if message and message["type"] == "message":
                channel = message["channel"]
                data = message.get("data", "")

                if channel == "rswitch:rate.updated":
                    # Clear trie cache when rates change
                    import json
                    try:
                        payload = json.loads(data)
                        group_id = payload.get("rate_group_id")
                        rating_service.clear_trie_cache(group_id)
                        logger.info(
                            f"Rate cache cleared for group {group_id} "
                            f"(triggered by Laravel)"
                        )
                    except Exception as e:
                        logger.error(f"Error processing rate event: {e}")

                elif channel == "rswitch:broadcast.start":
                    # Start broadcast processing via Celery
                    import json
                    try:
                        payload = json.loads(data)
                        broadcast_id = payload.get("broadcast_id")
                        if broadcast_id:
                            from broadcast.tasks import process_broadcast
                            process_broadcast.delay(broadcast_id)
                            logger.info(
                                f"Broadcast {broadcast_id} queued for processing "
                                f"(triggered by Laravel)"
                            )
                    except Exception as e:
                        logger.error(f"Error processing broadcast event: {e}")

            await asyncio.sleep(0.1)

    except Exception as e:
        logger.error(f"Redis subscriber error: {e}", exc_info=True)
