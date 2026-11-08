# FreeSWITCH for rSwitch, built from source.
#
# Built from source rather than from the SignalWire package repo, which needs a
# personal access token. Every dependency is pinned to an exact ref so a rebuild
# produces the same switch.

FROM debian:bookworm AS build

ARG FREESWITCH_REF=v1.10.12
ARG SOFIA_SIP_REF=v1.13.17
# freeswitch/spandsp has no release tags; HEAD as of 2026-11-08.
ARG SPANDSP_REF=8f1e1646bdec99eac5fd2cd92c35563f736b9b89
# xadhoom/mod_bcg729 HEAD as of 2026-11-08 (no tags).
ARG MOD_BCG729_REF=4203247dee4719545005ec7ab9ea536fc83df1d8
# amigniter/mod_audio_stream v1.1.0 (live call listening; libwsc submodule, TLS off).
ARG MOD_AUDIO_STREAM_REF=fe3af21d3058753e024a43ef7ca54af2077634a0

RUN apt-get update && apt-get install -y --no-install-recommends \
        git ca-certificates build-essential cmake automake autoconf libtool libtool-bin \
        pkg-config libssl-dev zlib1g-dev libsqlite3-dev libcurl4-openssl-dev libpcre3-dev \
        libspeex-dev libspeexdsp-dev libedit-dev libldns-dev libsndfile1-dev libtiff-dev \
        libjpeg-dev uuid-dev yasm nasm libevent-dev \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /usr/src

# Clones a repo at a tag or a commit: tags by shallow branch clone, commits by fetch.
RUN printf '%s\n' '#!/bin/sh' 'set -e' \
      'mkdir -p "$2" && cd "$2" && git init -q && git remote add origin "$1"' \
      'git fetch -q --depth 1 origin "$3" && git checkout -q FETCH_HEAD' > /usr/local/bin/clone-ref \
    && chmod +x /usr/local/bin/clone-ref

RUN clone-ref https://github.com/freeswitch/spandsp spandsp "$SPANDSP_REF" \
    && cd spandsp && ./bootstrap.sh && ./configure && make -j"$(nproc)" && make install

RUN clone-ref https://github.com/freeswitch/sofia-sip sofia-sip "$SOFIA_SIP_REF" \
    && cd sofia-sip && ./bootstrap.sh && ./configure && make -j"$(nproc)" && make install

RUN ldconfig && clone-ref https://github.com/signalwire/freeswitch freeswitch "$FREESWITCH_REF"

# Only the modules rSwitch uses. A short list keeps the build fast and the attack surface small.
COPY build-modules.conf /usr/src/freeswitch/modules.conf

RUN cd freeswitch && ./bootstrap.sh -j \
    && ./configure --prefix=/usr/local/freeswitch --disable-debug --enable-core-pgsql-support=no \
    && make -j"$(nproc)" && make install

# mod_bcg729's Makefile clones bcg729 itself and checks out tag 1.1.1.
RUN clone-ref https://github.com/xadhoom/mod_bcg729 mod_bcg729 "$MOD_BCG729_REF" \
    && cd mod_bcg729 \
    && make FS_INCLUDES=/usr/local/freeswitch/include/freeswitch \
    && install -m 0755 mod_bcg729.so /usr/local/freeswitch/lib/freeswitch/mod/mod_bcg729.so

# Live listening: forks a call's audio (stereo L16) to the engine over a WebSocket.
RUN clone-ref https://github.com/amigniter/mod_audio_stream mod_audio_stream "$MOD_AUDIO_STREAM_REF" \
    && cd mod_audio_stream && git submodule update --init --depth 1 \
    && mkdir build && cd build \
    && PKG_CONFIG_PATH=/usr/local/freeswitch/lib/pkgconfig cmake -DCMAKE_BUILD_TYPE=Release -DUSE_TLS=OFF .. \
    && make -j"$(nproc)" \
    && install -m 0755 mod_audio_stream.so /usr/local/freeswitch/lib/freeswitch/mod/mod_audio_stream.so


FROM debian:bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates libssl3 zlib1g libsqlite3-0 libcurl4 libpcre3 libspeex1 libspeexdsp1 \
        libedit2 libldns3 libsndfile1 libtiff6 libjpeg62-turbo libuuid1 \
        libevent-2.1-7 libevent-pthreads-2.1-7 libevent-openssl-2.1-7 \
    && rm -rf /var/lib/apt/lists/*

COPY --from=build /usr/local/lib/ /usr/local/lib/
COPY --from=build /usr/local/freeswitch/ /usr/local/freeswitch/
RUN ldconfig \
    && ln -s /usr/local/freeswitch/bin/freeswitch /usr/local/bin/freeswitch \
    && ln -s /usr/local/freeswitch/bin/fs_cli /usr/local/bin/fs_cli \
    && rm -rf /usr/local/freeswitch/etc/freeswitch \
    && mkdir -p /etc/freeswitch /var/log/freeswitch /var/lib/freeswitch/db /var/spool/rswitch/recording /usr/share/freeswitch/sounds/rswitch \
    && ln -s /etc/freeswitch /usr/local/freeswitch/etc/freeswitch

COPY sounds/ /usr/share/freeswitch/sounds/rswitch/
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]

EXPOSE 5060/udp 5060/tcp 5080/udp 5080/tcp 8021/tcp

CMD ["freeswitch", "-nonat", "-nf", "-nc", "-conf", "/etc/freeswitch", "-log", "/var/log/freeswitch", "-db", "/var/lib/freeswitch/db", "-sounds", "/usr/share/freeswitch/sounds"]
