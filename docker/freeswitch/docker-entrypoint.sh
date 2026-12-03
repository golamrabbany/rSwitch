#!/bin/sh
# Defaults for the environment variables conf/vars.xml reads.
set -e
first_ip=$(hostname -i | awk '{print $1}')
export FREESWITCH_DOMAIN="${FREESWITCH_DOMAIN:-rswitch.local}"
export FREESWITCH_ESL_PASSWORD="${FREESWITCH_ESL_PASSWORD:-ClueCon}"
export FREESWITCH_XML_SECRET="${FREESWITCH_XML_SECRET:-change-me}"
export FREESWITCH_XML_URL="${FREESWITCH_XML_URL:-http://127.0.0.1:8000/freeswitch/xml}"
export ENGINE_ESL_ADDR="${ENGINE_ESL_ADDR:-127.0.0.1:8084}"
export FS_INTERNAL_IP="${FS_INTERNAL_IP:-$first_ip}"
export FS_INTERNAL_PORT="${FS_INTERNAL_PORT:-5060}"
export FS_EXTERNAL_IP="${FS_EXTERNAL_IP:-$first_ip}"
export FS_EXTERNAL_PORT="${FS_EXTERNAL_PORT:-5080}"
exec "$@"
