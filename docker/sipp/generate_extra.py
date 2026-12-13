"""Generate the derived SIPp scenarios from the hand-written ones.

Run: python3 docker/sipp/generate_extra.py   (rewrites the files below)

uac_call_fail.xml       phone call that ends in any final failure response
uac_cancel.xml          phone call cancelled by the caller while ringing
uas_503.xml             carrier that rejects every INVITE with 503
uas_480.xml             carrier that answers 480 (no answer; RG's carrier sends cause 19 this way)
uac_call_trunk.xml      a carrier placing a call inbound: like uac_call, no digest challenge
uas_answer_dtmf1.xml    callee answers, then presses 1 (RFC 2833) after 3 s: broadcast surveys
"""

from pathlib import Path

HERE = Path(__file__).parent
uac = (HERE / "uac_call.xml").read_text()
busy = (HERE / "uas_busy.xml").read_text()
answer = (HERE / "uas_answer.xml").read_text()

# Everything up to and including the authenticated INVITE.
auth_invite = uac[: uac.index('  <recv response="100" optional="true"/>\n  <recv response="180" optional="true"/>')]

ACK_FAIL = """  <label id="ack"/>
  <!-- ACK for a non-2xx final response reuses the INVITE's branch (RFC 3261 17.1.1.3). -->
  <send>
    <![CDATA[
      ACK sip:[service]@[remote_ip]:[remote_port] SIP/2.0
      [last_Via:]
      From: <sip:[caller]@[remote_ip]>;tag=[call_number]
      To: <sip:[service]@[remote_ip]:[remote_port]>[peer_tag_param]
      Call-ID: [call_id]
      CSeq: 2 ACK
      Content-Length: 0
    ]]>
  </send>
</scenario>
"""

FAIL_CODES = ("403", "404", "408", "480", "486", "487", "488", "500", "502", "503", "603")
fail_recvs = "".join(f'  <recv response="{c}" optional="true" next="ack"/>\n' for c in FAIL_CODES)
call_fail = (
    auth_invite.replace('name="uac_call"', 'name="uac_call_fail"')
    + '  <recv response="100" optional="true"/>\n'
    + '  <recv response="180" optional="true"/>\n'
    + '  <recv response="183" optional="true"/>\n'
    + fail_recvs
    # A mandatory element must close the block; 504 stands in for "anything else".
    + '  <recv response="504" next="ack"/>\n'
    + ACK_FAIL
)
(HERE / "uac_call_fail.xml").write_text(call_fail)

cancel = (
    auth_invite.replace('name="uac_call"', 'name="uac_cancel"')
    + '  <recv response="100" optional="true"/>\n'
    + '  <recv response="183" optional="true"/>\n'
    + '  <recv response="180"/>\n'
    + '  <pause milliseconds="2000"/>\n'
    + """  <!-- CANCEL matches the INVITE's branch and CSeq number (RFC 3261 9.1). -->
  <send>
    <![CDATA[
      CANCEL sip:[service]@[remote_ip]:[remote_port] SIP/2.0
      [last_Via:]
      From: <sip:[caller]@[remote_ip]>;tag=[call_number]
      To: <sip:[service]@[remote_ip]:[remote_port]>
      Call-ID: [call_id]
      CSeq: 2 CANCEL
      Max-Forwards: 70
      Content-Length: 0
    ]]>
  </send>
  <recv response="200"/>
  <recv response="487"/>
"""
    + ACK_FAIL
)
(HERE / "uac_cancel.xml").write_text(cancel)


(HERE / "uas_503.xml").write_text(
    busy.replace('name="uas_busy"', 'name="uas_503"')
    .replace("486 Busy Here", "503 Service Unavailable")
    .replace("answers every INVITE with 486 Busy Here", "answers every INVITE with 503")
)
(HERE / "uas_480.xml").write_text(
    busy.replace('name="uas_busy"', 'name="uas_480"')
    .replace("486 Busy Here", "480 Temporarily Unavailable")
    .replace("answers every INVITE with 486 Busy Here", "answers every INVITE with 480 (callee did not answer)")
)

# Carriers are let in by the trunks ACL, not challenged: drop the 401/407 round.
first_invite_end = uac.index('  <recv response="100" optional="true"/>\n  <recv response="407"')
answered_tail = uac[uac.index('  <recv response="100" optional="true"/>\n  <recv response="180" optional="true"/>'):]
trunk_call = (uac[:first_invite_end] + answered_tail).replace('name="uac_call"', 'name="uac_call_trunk"')
trunk_call = trunk_call.replace("CSeq: 2 ACK", "CSeq: 1 ACK").replace("CSeq: 3 BYE", "CSeq: 2 BYE")
(HERE / "uac_call_trunk.xml").write_text(trunk_call)
# Survey callee: no tone stream, just the RFC 2833 digit from SIPp's bundled pcap.
stream = '  <nop><action><exec rtp_stream="/scenarios/tone_ulaw.wav,-1,0"/></action></nop>\n'
assert stream in answer
dtmf = answer.replace(stream, '  <pause milliseconds="3000"/>\n'
                      '  <nop><action><exec play_pcap_audio="/usr/share/sip-tester/dtmf_2833_1.pcap"/></action></nop>\n')
(HERE / "uas_answer_dtmf1.xml").write_text(dtmf.replace('name="uas_answer"', 'name="uas_answer_dtmf1"'))
print("generated 6 scenarios")
