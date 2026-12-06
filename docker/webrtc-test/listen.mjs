// Headless Chromium end-to-end test of WebRTC live listening.
// Run by docker/sipp/run-webrtc-listen.sh inside mcr.microsoft.com/playwright on the
// compose network, while a SIPp phone and carrier hold a call with RTP both ways.
//
//   MODE=main  the Active Calls page as the super admin: listen, audio, security
//              negatives, the 5-listener limit, a > 150 s listen, Stop and page close.
//   MODE=kill  listen, print "LIVE <wl-user>", then wait to be killed (abrupt loss).
//
// Prints "PASS|FAIL  <group>: <text>" lines, "INFO ..." lines and a final
// "RESULT passed=N failed=M". FreeSWITCH is read over ESL (freeswitch:8021).
import net from 'node:net';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright';

const env = (k, d) => process.env[k] ?? d;
const BASE = env('BASE', 'http://e2e-nginx');
const MODE = env('MODE', 'main');
const ENGINE = env('ENGINE', 'http://python-api:8000');
const ESL_HOST = env('ESL_HOST', 'freeswitch');
const ESL_PW = env('ESL_PW', 'ClueCon');
const FS_DOMAIN = env('FS_DOMAIN', 'rswitch.local');
const SURVIVE_S = Number(env('SURVIVE_S', '155'));
const LIMIT = 5;

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const t0 = Date.now();
const ts = () => ((Date.now() - t0) / 1000).toFixed(1).padStart(6);
let passed = 0, failed = 0;
function check(group, text, ok, detail = '') {
  ok ? passed++ : failed++;
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${group}: ${text}${detail ? ` [${detail}]` : ''}`);
}
const info = (msg) => console.log(`INFO  [${ts()}s] ${msg}`);

// --- FreeSWITCH over ESL -------------------------------------------------------------
async function esl(cmd) {
  return new Promise((resolve, reject) => {
    const sock = net.connect(8021, ESL_HOST);
    let buf = '';
    let stage = 0;
    const timer = setTimeout(() => { sock.destroy(); reject(new Error('esl timeout')); }, 5000);
    sock.on('data', (d) => {
      buf += d.toString();
      for (;;) {
        const end = buf.indexOf('\n\n');
        if (end < 0) return;
        const head = buf.slice(0, end);
        const len = Number((head.match(/Content-Length: (\d+)/) || [])[1] || 0);
        if (buf.length < end + 2 + len) return;
        const body = buf.slice(end + 2, end + 2 + len);
        buf = buf.slice(end + 2 + len);
        if (head.includes('auth/request')) { sock.write(`auth ${ESL_PW}\n\n`); stage = 1; }
        else if (stage === 1 && head.includes('command/reply')) { sock.write(`api ${cmd}\n\n`); stage = 2; }
        else if (stage === 2 && head.includes('api/response')) {
          clearTimeout(timer); sock.end(); resolve(body.trim());
        }
      }
    });
    sock.on('error', (e) => { clearTimeout(timer); reject(e); });
  });
}
// Hangups of webrtc listener channels, as FreeSWITCH reports them (who ended it, how).
const hangups = new Map(); // wl user -> { disposition, cause }
function watchHangups() {
  const sock = net.connect(8021, ESL_HOST);
  let buf = '';
  sock.on('data', (d) => {
    buf += d.toString();
    for (;;) {
      const end = buf.indexOf('\n\n');
      if (end < 0) return;
      const head = buf.slice(0, end);
      const len = Number((head.match(/Content-Length: (\d+)/) || [])[1] || 0);
      if (buf.length < end + 2 + len) return;
      const body = buf.slice(end + 2, end + 2 + len);
      buf = buf.slice(end + 2 + len);
      if (head.includes('auth/request')) sock.write(`auth ${ESL_PW}\n\nevent plain CHANNEL_HANGUP_COMPLETE\n\n`);
      if (!head.includes('text/event-plain')) continue;
      const ev = {};
      for (const line of body.split('\n')) {
        const i = line.indexOf(': ');
        if (i > 0) ev[line.slice(0, i)] = decodeURIComponent(line.slice(i + 2));
      }
      const m = (ev['Channel-Name'] || '').match(/^sofia\/webrtc\/(wl-[0-9a-f]{16})@/);
      if (m) hangups.set(m[1], { disposition: ev['variable_sip_hangup_disposition'] || '', cause: ev['Hangup-Cause'] || '',
        answered: (ev['Caller-Channel-Answered-Time'] || '0') !== '0' });
    }
  });
  sock.on('error', () => {});
  return sock;
}
const hangupWatch = watchHangups();
const limitUsage = async () => Number((await esl('limit_usage hash webrtc_listen global')).trim()) || 0;
async function channels() {
  const out = await esl('show channels as json');
  try { return (JSON.parse(out).rows || []); } catch { return []; }
}
async function waitFor(fn, timeoutMs, stepMs = 500) {
  const end = Date.now() + timeoutMs;
  for (;;) {
    const v = await fn();
    if (v || Date.now() > end) return v;
    await sleep(stepMs);
  }
}

// --- browser ----------------------------------------------------------------------------
const browser = await chromium.launch({
  args: [
    '--autoplay-policy=no-user-gesture-required',
    // Production is https (a secure context); this origin is plain http on the test network.
    `--unsafely-treat-insecure-origin-as-secure=${BASE}`,
  ],
});
const context = await browser.newContext({ baseURL: BASE });
await context.addCookies([{ name: env('COOKIE_NAME'), value: env('COOKIE_VALUE'), url: BASE }]);
// Every RTCPeerConnection the page creates, so the test can read its stats.
await context.addInitScript(() => {
  const Orig = window.RTCPeerConnection;
  window.__pcs = [];
  function Wrapped(...args) { const pc = new Orig(...args); window.__pcs.push(pc); return pc; }
  Wrapped.prototype = Orig.prototype;
  Object.setPrototypeOf(Wrapped, Orig);
  window.RTCPeerConnection = Wrapped;
});
const page = await context.newPage();
page.on('console', (m) => { if (m.type() === 'error') info(`console: ${m.text().slice(0, 200)}`); });

// SIP over the page's WebSockets, as Playwright sees the frames (survives page close).
const sip = [];
page.on('websocket', (ws) => {
  if (!ws.url().includes('/listen-sip')) return;
  const rec = (dir) => (f) => {
    const p = typeof f.payload === 'string' ? f.payload : f.payload.toString();
    const line = p.split('\r\n')[0];
    if (!/^([A-Z]+ sip:|SIP\/2\.0 )/.test(line)) return;
    const cseq = (p.match(/\r\nCSeq: *([^\r]+)/i) || [])[1] || '';
    const callId = (p.match(/\r\nCall-ID: *([^\r]+)/i) || [])[1] || '';
    const from = (p.match(/\r\nFrom:[^\r]*sip:(wl-[0-9a-f]{16})@/i) || [])[1] || '';
    sip.push({ t: Date.now(), dir, line, cseq, callId, from,
      auth: /\r\n(Proxy-)?Authorization:/i.test(p), sdp: p.includes('\r\n\r\nv=0') ? p.split('\r\n\r\n')[1] : '' });
  };
  ws.on('framesent', rec('out'));
  ws.on('framereceived', rec('in'));
});

// Every credential Laravel hands this page (the modal's and the test's own mints), in order.
const creds = [];
page.on('response', async (r) => {
  if (r.url().endsWith('/active-calls/webrtc-listen') && r.status() === 200) {
    try { creds.push(await r.json()); } catch {}
  }
});
let pageCred = null;

async function openListen() {
  const before = creds.length;
  await page.locator('.listen-btn').first().click();
  const start = Date.now();
  const ok = await page.waitForSelector('[data-webrtc-state="live"]', { state: 'attached', timeout: 20000 }).then(() => true, () => false);
  return { ok, ms: Date.now() - start, cred: creds[before] || null };
}
const pageState = () => page.evaluate(() => {
  const el = document.querySelector('[data-listen-mode]');
  return el ? { mode: el.dataset.listenMode, state: el.dataset.webrtcState, packets: Number(el.dataset.webrtcPackets) } : null;
});
async function pcStats(index) {
  return page.evaluate(async (i) => {
    const pc = i === -1 ? window.__pcs[window.__pcs.length - 1] : window.__pcs[i];
    if (!pc) return null;
    const out = { ice: pc.iceConnectionState, conn: pc.connectionState, iceServers: (pc.getConfiguration().iceServers || []).length,
      local: [], remote: [] };
    const rep = await pc.getStats();
    const byId = {};
    rep.forEach((s) => { byId[s.id] = s; });
    rep.forEach((s) => {
      if (s.type === 'inbound-rtp' && s.kind === 'audio') {
        out.packets = s.packetsReceived; out.lost = s.packetsLost; out.audioLevel = s.audioLevel;
        out.energy = s.totalAudioEnergy; out.jitter = s.jitter;
        const c = byId[s.codecId]; out.codec = c ? c.mimeType : null;
      }
      if (s.type === 'local-candidate') out.local.push(`${s.candidateType}:${s.address || s.ip}:${s.protocol}`);
      if (s.type === 'remote-candidate') out.remote.push(`${s.candidateType}:${s.address || s.ip}:${s.port}`);
      if (s.type === 'transport' && s.selectedCandidatePairId) {
        const p = byId[s.selectedCandidatePairId];
        if (p) {
          out.pair = p.state;
          out.pairLocal = byId[p.localCandidateId] && `${byId[p.localCandidateId].candidateType}:${byId[p.localCandidateId].address}`;
          out.pairRemote = byId[p.remoteCandidateId] && `${byId[p.remoteCandidateId].address}:${byId[p.remoteCandidateId].port}`;
        }
        out.dtls = s.dtlsState;
      }
    });
    return out;
  }, index);
}

// A credential from Laravel, exactly as the page gets one.
async function mint(linkedId) {
  return page.evaluate(async (lid) => {
    const r = await fetch(window.WEBRTC_LISTEN_URL, { method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': window.CSRF_TOKEN },
      body: JSON.stringify({ linked_id: lid, caller: 'e2e', callee: 'e2e' }) });
    return { status: r.status, ...(await r.json().catch(() => ({}))) };
  }, linkedId);
}

// A listener of our own (JsSIP from the page), outside the modal. Resolves on
// confirmed/failed. The session stays up until hangupDirect(id).
async function directListen(id, cred, target, opts = {}) {
  const { fixup = true, bundlePolicy = 'balanced', rawHost = false } = opts;
  return page.evaluate(async ({ id, cred, target, fixup, bundlePolicy, rawHost }) => {
    window.__direct = window.__direct || {};
    return new Promise((resolve) => {
      let done = false;
      const finish = (r) => { if (!done) { done = true; resolve(r); } };
      const sock = new JsSIP.WebSocketInterface(cred.ws_url); sock.via_transport = 'WS';
      const ua = new JsSIP.UA({ sockets: [sock],
        uri: `sip:${cred.user}@${cred.domain}`, authorization_user: cred.user, password: cred.password, register: false });
      ua.on('connected', () => {
        const s = ua.call(target || `sip:listen@${cred.domain}`, {
          mediaConstraints: { audio: false, video: false },
          rtcOfferConstraints: { offerToReceiveAudio: true, offerToReceiveVideo: false },
          pcConfig: { iceServers: [], bundlePolicy, rtcpMuxPolicy: 'require' },
          sessionTimersExpires: 120,
          eventHandlers: {
            // The page's own offer fix-up (mDNS candidates -> placeholder FreeSWITCH accepts).
            sdp: (e) => {
              if (e.originator !== 'local') return;
              // rawHost: act like a browser that exposes raw host addresses (no mDNS):
              // an RFC1918 and an IPv6 host candidate in place of each .local one.
              if (rawHost) {
                e.sdp = e.sdp.replace(/^(a=candidate:\S+ \d+ \S+ \d+ )\S+\.local( \d+ typ host.*)$/gm,
                  (m, head, tail) => `${head}192.168.77.7${tail}\r\n${head.replace(/^a=candidate:(\S+)/, 'a=candidate:$1v6')}fd00::77${tail}`);
              }
              if (fixup) e.sdp = window.listenSdpForFreeswitch(e.sdp);
            },
            confirmed: () => { window.__direct[id] = { ua, s }; finish({ result: 'confirmed' }); },
            failed: (e) => {
              try { ua.stop(); } catch (x) {}
              finish({ result: 'failed', cause: e.cause, status: e.message && e.message.status_code, originator: e.originator });
            },
          },
        });
      });
      ua.on('disconnected', () => finish({ result: 'ws-disconnected' }));
      ua.start();
      setTimeout(() => { try { ua.stop(); } catch (x) {} finish({ result: 'timeout' }); }, 20000);
    });
  }, { id, cred, target, fixup, bundlePolicy, rawHost });
}
async function directPackets(id) {
  return page.evaluate(async (id) => {
    const d = window.__direct && window.__direct[id];
    if (!d) return -1;
    let n = 0;
    (await d.s.connection.getStats()).forEach((s) => { if (s.type === 'inbound-rtp') n = s.packetsReceived; });
    return n;
  }, id);
}
async function hangupDirect(id) {
  await page.evaluate((id) => {
    const d = window.__direct && window.__direct[id];
    if (!d) return;
    try { d.s.terminate(); } catch (e) {}
    setTimeout(() => { try { d.ua.stop(); } catch (e) {} }, 500);
    delete window.__direct[id];
  }, id);
}
const refused = (r) => r.result === 'failed' && [401, 403, 404, 407].includes(r.status);

// --- run ------------------------------------------------------------------------------
await page.goto('/admin/operational-reports/active');
const jssipVersion = await page.waitForFunction(() => window.JsSIP && window.JsSIP.version, null, { timeout: 15000 })
  .then((h) => h.jsonValue(), () => null);
const pinned = JSON.parse(readFileSync(new URL('./node_modules/jssip/package.json', import.meta.url))).version;
check(2, 'page loaded JsSIP from the CDN (SRI ok) at the pinned version', jssipVersion === pinned, `page=${jssipVersion} pinned=${pinned}`);
const hasRow = await page.waitForSelector('.listen-btn', { timeout: 20000 }).then(() => true, () => false);
check(2, 'Active Calls shows the live call with a Listen button', hasRow);
if (!hasRow || !jssipVersion) { console.log(`RESULT passed=${passed} failed=${failed + 1}`); await browser.close(); process.exit(1); }
const linkedId = await page.locator('.listen-btn').first().getAttribute('data-linked');

const first = await openListen();
pageCred = first.cred;
check(2, 'listener reaches "live" (answered, packets arriving)', first.ok, `connect=${first.ms}ms`);
info(`connect time (click -> live): ${first.ms} ms`);
if (!first.ok) {
  info(`page state: ${JSON.stringify(await pageState())}; status: ${await page.evaluate(() => { const el = document.querySelector('[data-listen-mode]'); return el && window.Alpine ? Alpine.$data(el).statusText : ''; }).catch(() => '')}`);
  info(`sip: ${JSON.stringify(sip.map((m) => `${m.dir} ${m.line}`))}`);
  for (const m of sip.filter((x) => x.sdp)) info(`${m.dir} ${m.line} SDP:\n${m.sdp}`);
  console.log(`RESULT passed=${passed} failed=${failed}`); await browser.close(); process.exit(1);
}
const liveAt = Date.now();

if (MODE === 'kill') {
  console.log(`LIVE ${pageCred && pageCred.user}`);
  await new Promise(() => {}); // wait to be killed
}

// (a) audio ---------------------------------------------------------------------------
await sleep(5000);
const st = await pcStats(0);
info(`stats after 5 s: ${JSON.stringify(st)}`);
check(2, 'inbound-rtp packetsReceived > 100 after 5 s', st && st.packets > 100, `packets=${st && st.packets}`);
// Real audio, not comfort noise: the level is well above the noise floor on every
// sample and the received energy keeps growing over ~3 s.
const samples = [st];
for (let i = 0; i < 3; i++) { await sleep(1000); samples.push(await pcStats(0)); }
const levels = samples.map((x) => (x && x.audioLevel) || 0);
const energyGrowth = ((samples[3] && samples[3].energy) || 0) - ((st && st.energy) || 0);
check(2, 'audio is not silent (audioLevel > 0.01 on 4 samples over 3 s)', levels.every((l) => l > 0.01), `audioLevel=${levels.join(',')}`);
check(2, 'received audio energy keeps growing (> 0.01 over 3 s)', energyGrowth > 0.01, `energy ${st && st.energy} -> ${samples[3] && samples[3].energy}`);
check(2, 'codec PCMU', st && st.codec === 'audio/PCMU', `codec=${st && st.codec}`);
check(2, 'ICE connected, DTLS connected, no STUN/TURN servers configured',
  st && ['connected', 'completed'].includes(st.ice) && st.dtls === 'connected' && st.iceServers === 0,
  `ice=${st && st.ice} dtls=${st && st.dtls} pair=${st && st.pairLocal}->${st && st.pairRemote}`);
// Chrome hides mDNS-obfuscated host addresses in getStats (empty address).
const inviteSdp = (sip.find((m) => m.dir === 'out' && m.line.startsWith('INVITE ') && m.sdp) || {}).sdp || '';
info(`local candidates: ${st && st.local.join(', ')}; every host address hidden (mDNS): ${!!st && st.local.length > 0 && st.local.every((c) => /^host::/.test(c))}; INVITE candidates after the page's fix-up: ${inviteSdp.split('\r\n').filter((l) => l.startsWith('a=candidate')).map((l) => l.split(' ').slice(4, 8).join(' ')).join(' | ')}`);

// signalling of the page's listen ------------------------------------------------------
const outReq = (m) => sip.filter((x) => x.dir === 'out' && x.line.startsWith(m + ' '));
check(1, 'no REGISTER sent', outReq('REGISTER').length === 0, `register=${outReq('REGISTER').length}`);
const invites = outReq('INVITE');
check(1, 'exactly one authenticated INVITE (after the digest challenge)', invites.filter((m) => m.auth).length === 1,
  `invites=${invites.map((m) => (m.auth ? 'auth' : 'noauth')).join(',')}`);
const answer = sip.find((m) => m.dir === 'in' && m.line.startsWith('SIP/2.0 200') && m.cseq.includes('INVITE') && m.sdp);
check(2, 'FreeSWITCH answers PCMU over DTLS-SRTP with ICE candidates',
  !!answer && /m=audio \d+ UDP\/TLS\/RTP\/SAVPF 0[ \r]/.test(answer.sdp) && answer.sdp.includes('a=fingerprint') && answer.sdp.includes('a=candidate'),
  answer ? answer.sdp.split('\r\n').filter((l) => /^(m=|a=candidate|c=)/.test(l)).join(' | ') : 'no answer');

// (b) Active Calls / engine stats -----------------------------------------------------------
const ac = await (await fetch(`${ENGINE}/api/active-calls`)).json();
check(5, 'engine Active Calls: exactly 1 call while listening', ac.calls.length === 1, `calls=${ac.calls.length}`);
check(5, 'engine stats: total 1, listener not counted', ac.stats && ac.stats.total === 1, JSON.stringify(ac.stats));
check(5, 'no webrtc channel in any Active Calls row', !JSON.stringify(ac.calls).includes('sofia/webrtc'));
const chans = await channels();
check(4, 'FreeSWITCH: one listener channel on the webrtc profile', chans.filter((c) => (c.name || '').startsWith('sofia/webrtc/')).length === 1,
  chans.map((c) => c.name).join(', '));
check(4, 'limit count is 1 with one listener', (await limitUsage()) === 1);

// (d) the page's credential replayed --------------------------------------------------------
const reuse = await directListen('reuse', pageCred, null);
check(3, '(d) used credential replayed -> refused', refused(reuse), JSON.stringify(reuse));

// (e) a credential minted now, used after 61 s (checked later) ----------------------------------
const late = await mint(linkedId);
const lateAt = Date.now();
check(3, 'Laravel mints a wl- credential in the listen domain', late.status === 200 && /^wl-[0-9a-f]{16}$/.test(late.user || '') && late.domain === `listen.${FS_DOMAIN}`,
  `status=${late.status} user=${late.user} domain=${late.domain} ws_url=${late.ws_url}`);

// a real phone account with its real password on the webrtc WebSocket ------------------------
const phone = { ws_url: pageCred.ws_url, user: env('SIP_USER'), password: env('SIP_PW') };
const phoneHome = await directListen('phone1', { ...phone, domain: FS_DOMAIN }, `sip:99912345@${FS_DOMAIN}`);
check(3, 'phone account + real password on webrtc WS (phone domain) -> refused', refused(phoneHome), JSON.stringify(phoneHome));
const phoneListen = await directListen('phone2', { ...phone, domain: `listen.${FS_DOMAIN}` }, null);
check(3, 'phone account + real password on webrtc WS (listen domain) -> refused', refused(phoneListen), JSON.stringify(phoneListen));

// (g) a valid credential dialling a carrier number: still only the eavesdrop ---------------------
const chansBefore = (await channels()).filter((c) => !(c.name || '').startsWith('sofia/webrtc/')).length;
const g = await mint(linkedId);
const dial = await directListen('dial', g, `sip:99912345@${g.domain}`);
await sleep(2000);
const dialPk = await directPackets('dial');
const chansDuring = (await channels()).filter((c) => !(c.name || '').startsWith('sofia/webrtc/')).length;
check(3, '(g) wl- credential dialling 99912345 gets only the eavesdrop (no new non-listener channel)',
  chansDuring === chansBefore, `result=${dial.result} non-listener channels before=${chansBefore} during=${chansDuring} packets=${dialPk}`);
await hangupDirect('dial');
await waitFor(async () => (await limitUsage()) === 1, 5000);

// Why the page shapes its offer as it does (reproductions with the page's code turned off) ----
// Without the fix-up the offer has only mDNS .local host candidates (no STUN, no microphone):
// FreeSWITCH 1.10 drops them ("not an IP address") and refuses the offer.
const noFix = await directListen('nofix', await mint(linkedId), null, { fixup: false });
check(2, 'control: offer without the page\'s mDNS fix-up -> FreeSWITCH refuses it (488)', noFix.result === 'failed' && noFix.status === 488, JSON.stringify(noFix));
// FreeSWITCH 1.10 answers without a=mid / a=group:BUNDLE, which Chrome rejects under max-bundle.
const maxBundle = await directListen('maxbundle', await mint(linkedId), null, { bundlePolicy: 'max-bundle' });
check(2, 'control: bundlePolicy max-bundle -> Chrome rejects FreeSWITCH\'s answer', maxBundle.result === 'failed' && maxBundle.cause === 'Bad Media Description', JSON.stringify(maxBundle));
await hangupDirect('maxbundle');
await waitFor(async () => (await limitUsage()) === 1, 5000);

// A browser exposing raw host addresses (RFC1918 + IPv6, no mDNS): the page's fix-up turns
// every host candidate into the placeholder, and the media still flows.
const raw = await directListen('raw', await mint(linkedId), null, { rawHost: true });
await sleep(2000);
const rawPk = await directPackets('raw');
const rawInvite = [...sip].reverse().find((m) => m.dir === 'out' && m.line.startsWith('INVITE ') && m.sdp && m.auth);
const rawHosts = rawInvite ? rawInvite.sdp.split('\r\n').filter((l) => / typ host\b/.test(l)).map((l) => l.split(' ')[4]) : [];
check(2, 'raw-IP host candidates (RFC1918 + IPv6) -> all sent as the placeholder, listen connects with audio',
  raw.result === 'confirmed' && rawPk > 0 && rawHosts.length >= 2 && rawHosts.every((a) => a === '127.0.0.1'),
  `result=${raw.result} packets=${rawPk} host addresses=${rawHosts.join(',')}`);
await hangupDirect('raw');
await waitFor(async () => (await limitUsage()) === 1, 5000);

// A credential whose target call no longer exists (seeded by run-webrtc-listen.sh):
// refused by the dialplan before answer, no limit slot taken.
if (env('ENDED_USER')) {
  const endedUser = env('ENDED_USER');
  const ended = await directListen('ended', { ws_url: pageCred.ws_url, user: endedUser, password: env('ENDED_PW'), domain: `listen.${FS_DOMAIN}` }, null);
  const endedHangup = await waitFor(async () => hangups.get(endedUser), 3000, 100);
  const endedCalls = new Set(sip.filter((m) => m.from === endedUser).map((m) => m.callId));
  const endedOk = sip.filter((m) => m.dir === 'in' && endedCalls.has(m.callId) && /^SIP\/2\.0 (200|183)/.test(m.line) && m.cseq.includes('INVITE'));
  check(3, 'listen of an ended call -> refused (CALL_REJECTED), never answered',
    ended.result === 'failed' && !!endedHangup && endedHangup.cause === 'CALL_REJECTED' && !endedHangup.answered && endedOk.length === 0,
    `${JSON.stringify(ended)} hangup=${JSON.stringify(endedHangup)} 200/183=${endedOk.length}`);
  check(4, 'the refused listen took no limit slot', (await limitUsage()) === 1);
} else {
  check(3, 'listen of an ended call: ENDED_USER credential seeded by the harness', false);
}

// (h) the limit: page listener + 4 more = 5; the 6th is refused ------------------------------------
const more = [];
for (let i = 1; i <= LIMIT - 1; i++) {
  const c = await mint(linkedId);
  more.push(await directListen(`l${i}`, c, null));
}
check(4, `${LIMIT} concurrent listeners connect`, more.every((r) => r.result === 'confirmed'), more.map((r) => r.result).join(','));
check(4, `limit count is ${LIMIT}`, (await limitUsage()) === LIMIT);
const sixth = await directListen('l6', await mint(linkedId), null);
check(4, `(h) listener ${LIMIT + 1} refused with 486 Busy`, sixth.result === 'failed' && sixth.status === 486, JSON.stringify(sixth));
for (let i = 1; i <= LIMIT - 1; i++) await hangupDirect(`l${i}`);
const back = await waitFor(async () => (await limitUsage()) === 1, 8000);
check(4, 'after hanging up 4, limit count back to 1', !!back);

// (e) the late credential --------------------------------------------------------------
const wait = 61000 - (Date.now() - lateAt);
if (wait > 0) { info(`waiting ${Math.round(wait / 1000)} s for the credential to expire`); await sleep(wait); }
const expired = await directListen('late', late, null);
check(3, `(e) credential used ${Math.round((Date.now() - lateAt) / 1000)} s after minting -> refused`, refused(expired), JSON.stringify(expired));

// the page's listen survives > 150 s (session-timer refresh with a consumed credential) ----------------
const remaining = SURVIVE_S * 1000 - (Date.now() - liveAt);
if (remaining > 0) { info(`holding the page's listen for ${Math.round(remaining / 1000)} s more`); await sleep(remaining); }
const p1 = (await pcStats(0)).packets;
await sleep(3000);
const late2 = await pcStats(0);
const ps = await pageState();
check(4, `page listen still live after ${Math.round((Date.now() - liveAt) / 1000)} s, packets still growing`,
  ps.state === 'live' && late2.packets > p1 && ['connected', 'completed'].includes(late2.ice), `state=${ps.state} packets ${p1}->${late2.packets}`);
const pageCall = invites[0] && invites[0].callId;
const refreshes = sip.filter((m) => m.callId === pageCall && /^(INVITE|UPDATE) /.test(m.line) && m.t > invites[invites.length - 1].t + 1000);
info(`session refreshes on the page's dialog: ${refreshes.map((m) => `${m.dir} ${m.line.split(' ')[0]}${m.auth ? '+auth' : ''}`).join(', ') || 'none'}`);
const refreshReplies = sip.filter((m) => m.callId === pageCall && m.dir !== 'x' && /^SIP\/2\.0 /.test(m.line) && m.t > invites[invites.length - 1].t + 1000);
info(`replies after setup on the page's dialog: ${refreshReplies.map((m) => `${m.dir} ${m.line.slice(8)} (${m.cseq})`).join(', ') || 'none'}`);
check(4, 'at least one session-timer refresh happened and was not challenged', refreshes.length > 0
  && !refreshReplies.some((m) => /^SIP\/2\.0 (401|407|403)/.test(m.line)), `refreshes=${refreshes.length}`);
check(1, 'still exactly one authenticated INVITE over the whole listen', outReq('INVITE').filter((m) => m.auth && m.callId === pageCall).length === 1);
info(`audit wl_user of the page listen: ${pageCred.user}`);
console.log(`PAGE_WL_USER ${pageCred.user}`);

// Stop: BYE and the slot is freed --------------------------------------------------------
// (d) replayed this user's credential: FreeSWITCH refused that INVITE as a CS_NEW channel
// of the same wl- user (CALL_REJECTED). Forget it, so only the Stop hangup is read.
hangups.delete(pageCred.user);
await page.locator('button[x-show="playing"]').click();
const stopFreed = await waitFor(async () => (await limitUsage()) === 0, 5000, 250);
const stopHangup = await waitFor(async () => hangups.get(pageCred.user), 3000, 100);
check(4, 'Stop: FreeSWITCH received the browser\'s BYE', !!stopHangup && stopHangup.disposition === 'recv_bye', JSON.stringify(stopHangup));
check(4, 'Stop frees the slot (limit 0)', !!stopFreed);

// Listen again (fresh credential), then close the page: BYE and the slot is freed ------------------
const beforeAgain = creds.length;
await page.locator('button[x-show="!playing"]').first().click();
// A second Play while that listen is still connecting must not restart it.
const stateAtSecondClick = (await pageState()).state;
await page.locator('button[x-show="!playing"]').first().click();
const again = await page.waitForSelector('[data-webrtc-state="live"]', { state: 'attached', timeout: 20000 }).then(() => true, () => false);
const againCred = creds[beforeAgain];
check(4, 'listening again after Stop works (fresh credential)', again && !!againCred && againCred.user !== pageCred.user, againCred && againCred.user);
await sleep(1000);
check(4, 'Play pressed again while connecting: no second credential, the attempt is not restarted',
  ['connecting', 'calling', 'ringing'].includes(stateAtSecondClick) && creds.length - beforeAgain === 1 && (await pageState()).state === 'live',
  `state at 2nd click=${stateAtSecondClick} credentials minted=${creds.length - beforeAgain}`);
const closeAt = Date.now();
await page.close({ runBeforeUnload: true });
const closeFreed = await waitFor(async () => (await limitUsage()) === 0, 10000, 250);
const closeMs = Date.now() - closeAt;
const closeHangup = againCred && await waitFor(async () => hangups.get(againCred.user), 3000, 100);
check(4, 'closing the page: FreeSWITCH received the browser\'s BYE', !!closeHangup && closeHangup.disposition === 'recv_bye', JSON.stringify(closeHangup));
check(4, 'closing the page frees the slot', !!closeFreed, `${closeMs} ms`);
if (againCred) console.log(`AGAIN_WL_USER ${againCred.user}`);

hangupWatch.destroy();
await browser.close();
console.log(`RESULT passed=${passed} failed=${failed}`);
process.exit(failed ? 1 : 0);
