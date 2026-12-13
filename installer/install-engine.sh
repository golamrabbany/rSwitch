#!/bin/bash
#
# Split-server installer (App server / Engine server) -- RETIRED with the move
# from Asterisk to FreeSWITCH (2026-11).
#
# Why it cannot simply be converted: Laravel writes each trunk's gateway file
# (/etc/freeswitch/sip_profiles/external/trunk-*.xml) and every voice-broadcast
# file to LOCAL disk, and FreeSWITCH reads them from its own disk. On a split
# deployment those are two machines, so trunks would never load and broadcasts
# would play nothing. The split (webvoice, 103.129.203.66/.67) has been off DNS
# since 2026-07-21; the last Asterisk-era version of this script is in git
# history (git log -- installer/install-engine.sh).
#
# Reviving a split needs a design for delivering gateway and voice files to the
# switch first (e.g. the engine serving gateways through mod_xml_curl).
#
echo "installer/install-engine.sh: the split App/Engine install is not supported with FreeSWITCH." >&2
echo "Use installer/install.sh (single server: app + engine + FreeSWITCH)." >&2
echo "See the comment at the top of this file for why." >&2
exit 2
