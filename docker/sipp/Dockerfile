# SIPp for end-to-end call tests (phone and fake-carrier roles).
FROM debian:bookworm
RUN apt-get update && apt-get install -y --no-install-recommends sip-tester sox iproute2 \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /scenarios
# 60 s of 440 Hz mu-law audio for rtp_stream (payload 0 = PCMU, the phones' only codec).
RUN sox -n -r 8000 -c 1 -e mu-law /scenarios/tone_ulaw.wav synth 60 sine 440
COPY *.xml /scenarios/
ENTRYPOINT ["sipp"]
