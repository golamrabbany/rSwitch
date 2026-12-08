"""Synchronous ESL client used by Celery tasks to hang up calls (was AMI Hangup)."""

import socketserver
import threading

import pytest

from shared.esl_api import EslApi


class FakeFreeSwitch:
    """A TCP server that speaks just enough inbound ESL: auth, then api uuid_kill."""

    def __init__(self, password="ClueCon", alive=("u1", "u2")):
        self.password, self.alive = password, set(alive)
        self.connections, self.commands = 0, []
        outer = self

        class Handler(socketserver.StreamRequestHandler):
            def handle(self):
                outer.connections += 1
                self.wfile.write(b"Content-Type: auth/request\n\n")
                while True:
                    block = b""
                    while not block.endswith(b"\n\n"):
                        ch = self.rfile.read(1)
                        if not ch:
                            return
                        block += ch
                    line = block.decode().strip()
                    if line.startswith("auth "):
                        ok = line[5:] == outer.password
                        self.wfile.write(b"Content-Type: command/reply\nReply-Text: "
                                         + (b"+OK accepted" if ok else b"-ERR invalid") + b"\n\n")
                        if not ok:
                            return
                    elif line.startswith("api "):
                        outer.commands.append(line[4:])
                        uuid = line.split()[2] if line.startswith("api uuid_kill") else ""
                        body = b"+OK\n" if uuid in outer.alive else b"-ERR No such channel!\n"
                        self.wfile.write(b"Content-Type: api/response\nContent-Length: "
                                         + str(len(body)).encode() + b"\n\n" + body)

        self.server = socketserver.ThreadingTCPServer(("127.0.0.1", 0), Handler)
        self.server.daemon_threads = True
        self.port = self.server.server_address[1]
        threading.Thread(target=self.server.serve_forever, daemon=True).start()

    def close(self):
        self.server.shutdown()
        self.server.server_close()


@pytest.fixture
def fs():
    f = FakeFreeSwitch()
    yield f
    f.close()


def test_kill_uses_one_connection(fs):
    EslApi("127.0.0.1", fs.port, "ClueCon").kill(["u1", "u2"])
    assert fs.connections == 1
    assert fs.commands == ["uuid_kill u1 ALLOTTED_TIMEOUT", "uuid_kill u2 ALLOTTED_TIMEOUT"]


def test_kill_counts_only_ok(fs):
    assert EslApi("127.0.0.1", fs.port, "ClueCon").kill(["u1", "gone", "u2"]) == 2


def test_api_returns_body(fs):
    assert EslApi("127.0.0.1", fs.port, "ClueCon").api("uuid_kill u1 NORMAL_CLEARING") == "+OK\n"


def test_multiline_command_rejected(fs):
    with pytest.raises(ValueError):
        EslApi("127.0.0.1", fs.port, "ClueCon").api("status\n\napi shutdown")


def test_auth_failure_raises(fs):
    with pytest.raises(ConnectionError):
        EslApi("127.0.0.1", fs.port, "wrong").kill(["u1"])


def test_unsafe_uuid_is_not_sent(fs):
    assert EslApi("127.0.0.1", fs.port, "ClueCon").kill(["u1 NORMAL_CLEARING", ""]) == 0
    assert fs.commands == []


# --- batch: many API commands over one connection (media watchdog) ---------------

def test_batch_runs_commands_in_order_over_one_connection(fs):
    replies = EslApi("127.0.0.1", fs.port, "ClueCon").batch(["uuid_kill u1 X", "uuid_kill nope X", "uuid_kill u2 X"])
    assert replies == ["+OK\n", "-ERR No such channel!\n", "+OK\n"]
    assert fs.commands == ["uuid_kill u1 X", "uuid_kill nope X", "uuid_kill u2 X"]
    assert fs.connections == 1


def test_batch_of_nothing_opens_no_connection(fs):
    assert EslApi("127.0.0.1", fs.port, "ClueCon").batch([]) == []
    assert fs.connections == 0


def test_batch_refuses_multiline_commands_before_connecting(fs):
    with pytest.raises(ValueError):
        EslApi("127.0.0.1", fs.port, "ClueCon").batch(["status", "uuid_kill u1\n\napi shutdown"])
    assert fs.connections == 0
