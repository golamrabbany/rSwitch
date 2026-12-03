// Stereo live-listen player. Receives {side, pcm: ArrayBuffer} via port: side 0 = caller
// (left), 1 = callee (right); pcm = 8 kHz signed 16-bit little-endian, 20 ms per message.
//
// Live audio does not arrive at exactly real time. Measured on RG (Dec 2026): FreeSWITCH
// delivers ~49 of every 50 frames, and the engine sometimes holds frames for 80-600 ms
// and then sends them in a burst. A player that consumes at a fixed rate drains its
// cushion every few seconds (a break) and never gives back the delay a burst adds.
//
// So the playback rate follows the buffer: a little slower (down to 0.95x) when it runs
// low, a little faster (up to 1.05x) when it is above target. A few per cent is not
// heard in speech. The target delay starts at 120 ms (the engine holds frames up to ~100 ms), grows 20 ms after each break
// (bursty network) and shrinks 10 ms after every 5 s without one, within 120-300 ms.
// Both sides share one clock, so caller and callee always stay in step.

const IN_RATE = 8000;
const TARGET_START = 0.12, TARGET_MIN = 0.12, TARGET_MAX = 0.30;   // seconds of buffered audio
const TARGET_UP = 0.02, TARGET_DOWN = 0.01, CALM_SECONDS = 5;
const RATE_MIN = 0.95, RATE_MAX = 1.05, RATE_GAIN = 0.5;
const RESUME_FRACTION = 0.5;   // after running dry, restart once half the target is back
const DROP_EXCESS = 0.35;      // more than this beyond the target (a long hold): skip ahead
const FADE_SECONDS = 0.004;    // ramp in/out at starts, breaks and skips: no clicks

class Channel {
    constructor() {
        this.buf = new Float32Array(IN_RATE * 2);
        this.start = 0;            // index of the oldest unread sample
        this.len = 0;              // samples stored after `start`
        this.heard = false;        // has this side ever sent audio
    }

    push(pcm) {
        const view = new DataView(pcm);
        const n = pcm.byteLength >> 1;
        if (this.start + this.len + n > this.buf.length) {
            const cap = Math.max(this.buf.length, (this.len + n) * 2);
            const nb = new Float32Array(cap);
            nb.set(this.buf.subarray(this.start, this.start + this.len), 0);
            this.buf = nb;
            this.start = 0;
        }
        const at = this.start + this.len;
        for (let i = 0; i < n; i++) this.buf[at + i] = view.getInt16(i * 2, true) / 32768;
        this.len += n;
        this.heard = true;
    }

    // Sample at fractional offset `pos` (0 = oldest), linearly interpolated.
    at(pos) {
        const i = Math.floor(pos);
        const f = pos - i;
        const a = this.buf[this.start + i];
        const b = i + 1 < this.len ? this.buf[this.start + i + 1] : a;
        return a + (b - a) * f;
    }

    consume(n) {
        n = Math.min(n, this.len);
        this.start += n;
        this.len -= n;
        if (this.len === 0) this.start = 0;
    }
}

class ListenProcessor extends AudioWorkletProcessor {
    constructor() {
        super();
        this.L = new Channel();
        this.R = new Channel();
        this.pos = 0;                      // fractional read offset into both channels
        this.target = TARGET_START;
        this.playing = false;
        this.everPlayed = false;
        this.calm = 0;                     // seconds played since the last break
        this.gain = 0;                     // fade envelope, 0..1
        this.lastL = 0;
        this.lastR = 0;
        this.frame = 0;
        this.fadeStep = 1 / (FADE_SECONDS * sampleRate);
        this.port.onmessage = (e) => {
            const { side, pcm } = e.data;
            if (pcm) (side === 0 ? this.L : this.R).push(pcm);
        };
    }

    // Buffered seconds, counted on the side(s) that send audio.
    level() {
        const sides = [this.L, this.R].filter((c) => c.heard);
        if (!sides.length) return 0;
        return (Math.min(...sides.map((c) => c.len)) - this.pos) / IN_RATE;
    }

    skip(seconds) {
        const n = Math.floor(seconds * IN_RATE);
        this.L.consume(n);
        this.R.consume(n);
    }

    process(inputs, outputs) {
        const outL = outputs[0][0];
        const outR = outputs[0].length > 1 ? outputs[0][1] : outL;
        const quantum = outL.length;
        let level = this.level();

        if (!this.playing) {
            const need = this.everPlayed ? this.target * RESUME_FRACTION : this.target;
            if (level >= need) { this.playing = true; this.everPlayed = true; }
        }
        if (this.playing && level > this.target + DROP_EXCESS) {
            this.skip(level - this.target);      // after a long hold: jump back to live
            this.gain = 0;
            level = this.level();
        }

        const rate = Math.max(RATE_MIN, Math.min(RATE_MAX, 1 + RATE_GAIN * (level - this.target) / this.target));
        const step = (IN_RATE / sampleRate) * rate;
        const avail = Math.min(...[this.L, this.R].map((c) => (c.heard ? c.len : Infinity)));
        let sumL = 0, sumR = 0;

        for (let i = 0; i < quantum; i++) {
            let l = 0, r = 0;
            if (this.playing && this.pos + 1 < avail) {
                l = this.L.heard ? this.L.at(this.pos) : 0;
                r = this.R.heard ? this.R.at(this.pos) : 0;
                this.pos += step;
                this.gain = Math.min(1, this.gain + this.fadeStep);
                this.lastL = l;
                this.lastR = r;
            } else {
                if (this.playing) {                  // ran dry: a break
                    this.playing = false;
                    this.target = Math.min(TARGET_MAX, this.target + TARGET_UP);
                    this.calm = 0;
                }
                l = this.lastL;                      // fade the last sample out, no click
                r = this.lastR;
                this.gain = Math.max(0, this.gain - this.fadeStep);
                if (this.gain === 0) { this.lastL = 0; this.lastR = 0; }
            }
            outL[i] = l * this.gain;
            outR[i] = r * this.gain;
            sumL += outL[i] * outL[i];
            sumR += outR[i] * outR[i];
        }

        const used = Math.floor(this.pos);
        if (used > 0) { this.L.consume(used); this.R.consume(used); this.pos -= used; }

        if (this.playing) {
            this.calm += quantum / sampleRate;
            if (this.calm >= CALM_SECONDS) {
                this.target = Math.max(TARGET_MIN, this.target - TARGET_DOWN);
                this.calm = 0;
            }
        }
        if ((++this.frame % 10) === 0) {
            this.port.postMessage({
                rmsL: Math.sqrt(sumL / quantum),
                rmsR: Math.sqrt(sumR / quantum),
            });
        }
        return true;
    }
}

registerProcessor('listen-processor', ListenProcessor);
