// Live-listen player (public/js/listen-worklet.js) against the delivery measured on RG
// (4 Dec 2026): FreeSWITCH sends ~49 of every 50 frames (the rest never arrive) and the
// engine sometimes holds frames for 80-600 ms, then sends them in a burst.
// Run: node --test tests/js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SR = 48000;      // AudioContext rate
const QUANTUM = 128;   // samples per process() call
const FRAME = 160;     // 20 ms of 8 kHz audio per message, as the engine sends it

function loadPlayer() {
    let Processor;
    const ctx = {
        sampleRate: SR,
        AudioWorkletProcessor: class { constructor() { this.port = { postMessage() {}, onmessage: null }; } },
        registerProcessor: (_name, cls) => { Processor = cls; },
    };
    vm.runInNewContext(readFileSync(new URL('../../public/js/listen-worklet.js', import.meta.url), 'utf8'), ctx);
    return new Processor();
}

// Frame n carries a constant level that identifies it, so the output says which frame
// is playing and therefore how late it is.
const level = (n) => ((n % 200) + 1) / 256;

function send(player, side, n) {
    const pcm = new Int16Array(FRAME).fill(Math.round(level(n) * 32768));
    player.port.onmessage({ data: { side, pcm: pcm.buffer.slice(0), samples: Float32Array.from(pcm, (s) => s / 32768) } });
}

// Plays `seconds` of audio; arrivals[n] = when frame n reaches the browser (s).
function play(arrivals, seconds) {
    const player = loadPlayer();
    const out = [[new Float32Array(QUANTUM), new Float32Array(QUANTUM)]];
    let next = 0, started = false, breaks = 0, silent = false;
    const delays = [];
    for (let q = 0; q * QUANTUM / SR < seconds; q++) {
        const now = q * QUANTUM / SR;
        while (next < arrivals.length && arrivals[next] <= now) { send(player, 0, next); send(player, 1, next); next++; }
        player.process([], out);
        const [L, R] = out[0];
        const quiet = L.every((v) => v === 0);
        if (!quiet) started = true;
        if (started && quiet && !silent) breaks++;
        silent = started && quiet;
        if (!quiet) {
            assert.equal(L[64], R[64], 'caller and callee stay in step');
            const v = Math.round(L[64] * 256) - 1;
            let n = -1;      // newest frame carrying that level that has arrived
            for (let k = Math.min(next, arrivals.length) - 1; k >= 0; k--) if ((k % 200) === v) { n = k; break; }
            if (n >= 0) delays.push({ at: now, ms: (now - n * 0.02) * 1000 });
        }
    }
    return { breaks, delays };
}

// 49 frames a second: every 50th frame never arrives, the rest on time.
function fewerFramesThanRealTime(seconds) {
    const t = [];
    for (let slot = 0; slot < seconds * 50; slot++) if (slot % 50 !== 49) t.push(slot * 0.02);
    return t;
}

test('keeps playing when the call delivers 49 frames a second, not 50', () => {
    const { breaks } = play(fewerFramesThanRealTime(30), 30);
    assert.ok(breaks <= 1, `${breaks} breaks in 30 s`);
});

test('a 100 ms hold in the engine followed by a burst is not heard', () => {
    const t = Array.from({ length: 1000 }, (_, n) => n * 0.02);
    for (let n = 0; n < 1000; n++) if (n % 250 > 0 && n % 250 <= 5) t[n] = (n - (n % 250) + 6) * 0.02; // frames 1-5 held, released with 6
    const { breaks } = play(t, 20);
    assert.equal(breaks, 0);
});

test('delay does not build up: after a 600 ms hold it is back near the target within 5 s', () => {
    const t = Array.from({ length: 1500 }, (_, n) => n * 0.02);
    for (let n = 250; n < 280; n++) t[n] = 280 * 0.02;                // 0.6 s held at 5 s
    const { delays } = play(t, 30);
    const late = delays.filter((d) => d.at > 11);
    assert.ok(late.length > 0);
    const worst = Math.max(...late.map((d) => d.ms));
    assert.ok(worst < 300, `delay still ${worst.toFixed(0)} ms 5 s after the hold`);
});

test('delay stays low on a steady stream', () => {
    const t = Array.from({ length: 500 }, (_, n) => n * 0.02);
    const { delays } = play(t, 10);
    const avg = delays.reduce((a, d) => a + d.ms, 0) / delays.length;
    assert.ok(avg < 200, `average delay ${avg.toFixed(0)} ms`);
});
