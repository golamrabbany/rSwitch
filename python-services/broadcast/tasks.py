"""
Celery tasks for voice broadcast execution.
Dials through FreeSWITCH with `bgapi originate` (was Asterisk .call files); the
answered leg runs the engine's BroadcastCallHandler.
"""
import os
import time
import logging
import redis
from sqlalchemy import text
from celery_app import app as celery_app
from shared.database import get_sync_session_factory
from broadcast.formatting import build_originate_command
from call_control.dialstring import trunk as gateway_dial_string
from shared.config import get_settings
from shared.esl_api import from_settings as esl_from_settings

logger = logging.getLogger(__name__)



def get_redis():
    return redis.Redis(
        host=os.environ.get("REDIS_HOST", "127.0.0.1"),
        port=int(os.environ.get("REDIS_PORT", "6379")),
        db=0,
    )


@celery_app.task(name="broadcast.tasks.process_broadcast")
def process_broadcast(broadcast_id):
    """Main broadcast orchestrator — originates through FreeSWITCH, respects concurrency."""
    session = get_sync_session_factory()()  # plain session: these tasks commit/close it
    r = get_redis()
    esl = esl_from_settings()

    try:
        broadcast = session.execute(text("""
            SELECT b.*, vf.file_path_asterisk as voice_file_path
            FROM broadcasts b
            JOIN voice_files vf ON b.voice_file_id = vf.id
            WHERE b.id = :id
        """), {"id": broadcast_id}).first()

        if not broadcast:
            logger.error(f"Broadcast {broadcast_id} not found")
            return

        if broadcast.status not in ("queued", "running"):
            logger.info(f"Broadcast {broadcast_id} status is {broadcast.status}, skipping")
            return

        # Set running
        session.execute(text("""
            UPDATE broadcasts SET status = 'running', started_at = IFNULL(started_at, NOW())
            WHERE id = :id
        """), {"id": broadcast_id})
        session.commit()

        logger.info(f"Starting broadcast {broadcast_id}: {broadcast.name}")

        # Resolve the client's reseller (parent) once. Captured into every CDR
        # so the shared rater applies dual client+reseller billing. The rater
        # itself ignores a super_admin parent, so passing parent_id is safe.
        owner = session.execute(text(
            "SELECT parent_id FROM users WHERE id = :id"
        ), {"id": broadcast.user_id}).first()
        reseller_id = owner.parent_id if owner else None

        while True:
            # Check pause/cancel signals
            control = r.get(f"rswitch:broadcast:{broadcast_id}:control")
            if control == b"pause":
                logger.info(f"Broadcast {broadcast_id} paused by user")
                return
            if control == b"cancel":
                logger.info(f"Broadcast {broadcast_id} cancelled by user")
                return

            # Check user balance
            user = session.execute(text(
                "SELECT balance, credit_limit FROM users WHERE id = :id"
            ), {"id": broadcast.user_id}).first()

            if user:
                available = float(user.balance) + float(user.credit_limit or 0)
                if available < 0.01:
                    logger.warning(f"Broadcast {broadcast_id}: insufficient balance, pausing")
                    session.execute(text(
                        "UPDATE broadcasts SET status = 'paused' WHERE id = :id"
                    ), {"id": broadcast_id})
                    session.commit()
                    return

            # Count active (queued + dialing)
            active = session.execute(text("""
                SELECT COUNT(*) as cnt FROM broadcast_numbers
                WHERE broadcast_id = :id AND status IN ('queued', 'dialing')
            """), {"id": broadcast_id}).first()

            active_count = active.cnt if active else 0

            if active_count >= broadcast.max_concurrent:
                time.sleep(2)
                session.commit()  # end the transaction: REPEATABLE READ would keep showing the old rows
                continue

            # Get next pending number
            number = session.execute(text("""
                SELECT * FROM broadcast_numbers
                WHERE broadcast_id = :id AND status = 'pending'
                ORDER BY id ASC LIMIT 1
            """), {"id": broadcast_id}).first()

            if not number:
                # No more pending — check if all done
                still_active = session.execute(text("""
                    SELECT COUNT(*) as cnt FROM broadcast_numbers
                    WHERE broadcast_id = :id AND status IN ('queued', 'dialing')
                """), {"id": broadcast_id}).first()

                if still_active and still_active.cnt > 0:
                    time.sleep(2)
                    session.commit()  # end the transaction: REPEATABLE READ would keep showing the old rows
                    continue
                else:
                    break  # All done

            # Select trunk for this destination
            trunk = _select_trunk(session, number.phone_number)
            if not trunk:
                session.execute(text("""
                    UPDATE broadcast_numbers SET status = 'failed',
                    error_reason = 'No route found', updated_at = NOW()
                    WHERE id = :id
                """), {"id": number.id})
                session.execute(text("""
                    UPDATE broadcasts SET failed_count = failed_count + 1,
                    dialed_count = dialed_count + 1 WHERE id = :bid
                """), {"bid": broadcast_id})
                session.commit()
                continue

            if not _dial_number(session, esl, number, broadcast, trunk, reseller_id):
                continue

            time.sleep(0.3)  # pace originates, as with .call files

        # Wait for remaining active numbers (max 10 minutes)
        _wait_for_completion(session, broadcast_id, timeout=600)

        # Mark completed
        session.execute(text("""
            UPDATE broadcasts SET status = 'completed', completed_at = NOW()
            WHERE id = :id AND status = 'running'
        """), {"id": broadcast_id})
        session.commit()

        logger.info(f"Broadcast {broadcast_id} completed")

    except Exception as e:
        logger.error(f"Broadcast {broadcast_id} error: {e}", exc_info=True)
        try:
            session.execute(text(
                "UPDATE broadcasts SET status = 'failed' WHERE id = :id"
            ), {"id": broadcast_id})
            session.commit()
        except Exception:
            pass
    finally:
        session.close()


def _dial_number(session, esl, number, broadcast, route, reseller_id) -> bool:
    """Originate one number and mark it queued. On a refusal, mark just this
    number failed (never the whole broadcast) and return False."""
    from call_control.dialstring import UnsafeDialTarget
    dial_number = _apply_manipulation(number.phone_number, route)
    endpoint, trunk_id = _trunk_target(route)
    try:
        dial_string = gateway_dial_string(dial_number, endpoint)
        accepted = _originate(esl, number, broadcast, dial_string, trunk_id, reseller_id)
        reason = "Switch refused the call"
    except UnsafeDialTarget as e:
        logger.warning(f"Broadcast {broadcast.id}: number {number.id} not dialable: {e}")
        accepted, reason = False, "Invalid number"
    if not accepted:
        session.execute(text("""
            UPDATE broadcast_numbers SET status = 'failed',
            error_reason = :reason, updated_at = NOW()
            WHERE id = :id
        """), {"id": number.id, "reason": reason})
        session.execute(text("""
            UPDATE broadcasts SET failed_count = failed_count + 1,
            dialed_count = dialed_count + 1 WHERE id = :bid
        """), {"bid": broadcast.id})
        session.commit()
        return False
    session.execute(text("""
        UPDATE broadcast_numbers SET status = 'queued',
        last_attempt_at = NOW(), updated_at = NOW()
        WHERE id = :id
    """), {"id": number.id})
    session.commit()
    return True


def _trunk_target(route) -> tuple[str, int]:
    """(gateway name, trunk id) for a _select_trunk row. `route.id` is the
    trunk_routes id; the trunk's own id is `tid`."""
    return f"trunk-{route.direction}-{route.tid}", route.tid


def _originate(esl, number, broadcast, dial_string, outgoing_trunk_id, reseller_id) -> bool:
    """Ask FreeSWITCH to dial one number (non-blocking: `bgapi`). True if accepted."""
    command = build_originate_command(
        number, broadcast, dial_string,
        outgoing_trunk_id=outgoing_trunk_id, reseller_id=reseller_id,
        engine_esl_addr=get_settings().engine_esl_addr,
    )
    try:
        reply = esl.api(f"bgapi {command}")
    except Exception as e:
        logger.error(f"Broadcast {broadcast.id}: originate for number {number.id} failed: {e}")
        return False
    if not reply.startswith("+OK"):
        logger.warning(f"Broadcast {broadcast.id}: FreeSWITCH refused number {number.id}: {reply.strip()}")
        return False
    return True


def _select_trunk(session, destination):
    """Select best trunk for destination using longest prefix match."""
    return session.execute(text("""
        SELECT tr.*, t.id AS tid, t.name as trunk_name, t.host, t.direction,
               tr.remove_prefix, tr.add_prefix
        FROM trunk_routes tr
        JOIN trunks t ON tr.trunk_id = t.id
        WHERE tr.status = 'active' AND t.status = 'active'
        AND t.direction IN ('outgoing', 'both')
        AND :dest LIKE CONCAT(tr.prefix, '%')
        ORDER BY LENGTH(tr.prefix) DESC, tr.priority ASC, tr.weight DESC
        LIMIT 1
    """), {"dest": destination}).first()


def _apply_manipulation(number, trunk):
    """Apply remove_prefix and add_prefix from trunk route."""
    result = number
    if trunk.remove_prefix and result.startswith(trunk.remove_prefix):
        result = result[len(trunk.remove_prefix):]
    if trunk.add_prefix:
        result = trunk.add_prefix + result
    return result


def _wait_for_completion(session, broadcast_id, timeout=600):
    """Wait for all queued/dialing numbers to finish."""
    start = time.time()
    while time.time() - start < timeout:
        active = session.execute(text("""
            SELECT COUNT(*) as cnt FROM broadcast_numbers
            WHERE broadcast_id = :id AND status IN ('queued', 'dialing')
        """), {"id": broadcast_id}).first()

        if not active or active.cnt == 0:
            return
        time.sleep(3)
        session.commit()  # end the transaction: REPEATABLE READ would keep showing the old rows


@celery_app.task(name="broadcast.tasks.check_scheduled_broadcasts")
def check_scheduled_broadcasts():
    """Beat task: every 60s, start broadcasts where scheduled_at <= now."""
    session = get_sync_session_factory()()  # plain session: these tasks commit/close it
    try:
        due = session.execute(text("""
            SELECT id FROM broadcasts
            WHERE status = 'scheduled' AND scheduled_at <= NOW()
        """)).fetchall()

        for row in due:
            session.execute(text(
                "UPDATE broadcasts SET status = 'queued' WHERE id = :id"
            ), {"id": row.id})
            session.commit()
            process_broadcast.delay(row.id)
            logger.info(f"Scheduled broadcast {row.id} queued for processing")
    finally:
        session.close()


@celery_app.task(name="broadcast.tasks.cleanup_stuck_broadcast_numbers")
def cleanup_stuck_broadcast_numbers():
    """Beat task: every 2 min, mark old queued/dialing numbers as failed."""
    session = get_sync_session_factory()()  # plain session: these tasks commit/close it
    try:
        result = session.execute(text("""
            UPDATE broadcast_numbers
            SET status = 'failed', error_reason = 'No answer after retries',
                updated_at = NOW()
            WHERE status IN ('queued', 'dialing')
            AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)
        """))

        if result.rowcount > 0:
            logger.info(f"Cleaned up {result.rowcount} stuck broadcast numbers")

            # Update broadcast counters
            session.execute(text("""
                UPDATE broadcasts b SET
                    failed_count = (SELECT COUNT(*) FROM broadcast_numbers
                        WHERE broadcast_id = b.id AND status = 'failed'),
                    dialed_count = (SELECT COUNT(*) FROM broadcast_numbers
                        WHERE broadcast_id = b.id AND status != 'pending')
                WHERE b.status = 'running'
            """))

        session.commit()
    finally:
        session.close()
