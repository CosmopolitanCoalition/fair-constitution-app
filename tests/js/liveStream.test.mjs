// node --experimental-vm-modules --test tests/js/liveStream.test.mjs
//
// The stream of a film that the node changes while it plays: read one time, in parts, with a short time ahead.
import assert from 'node:assert/strict';
import test from 'node:test';
import { AHEAD_S, canStream, headEnd, mimeOf, openStream } from '../../resources/js/lib/liveStream.js';

const text = s => [...s].map(c => c.charCodeAt(0));
const box = (name, body = []) => { const n = body.length + 8; return [n >>> 24, (n >> 16) & 255, (n >> 8) & 255, n & 255, ...text(name), ...body]; };
const head = (sound = true) => new Uint8Array([...box('ftyp', text('iso5')), ...box('moov', [...box('avcC', [1, 0x64, 0, 0x1f]), ...(sound ? box('mp4a', [0, 0]) : [])])]);
const tick = (ms = 5) => new Promise(r => setTimeout(r, ms));

test('the head of the film names its picture and its sound', () => {
    const h = head();
    assert.equal(headEnd(h), h.length);
    assert.equal(headEnd(h.subarray(0, h.length - 1)), 0, 'the head is not whole');
    assert.equal(mimeOf(h), 'video/mp4; codecs="avc1.64001f, mp4a.40.2"');
    assert.equal(mimeOf(head(false)), 'video/mp4; codecs="avc1.64001f"');
    assert.equal(mimeOf(new Uint8Array(box('moov'))), null);
    assert.equal(canStream({}), false);
});

/* A browser with a clock the test moves. Each part of the stream is ten seconds of film. */
function browser(parts, { fail = false, full = 0 } = {}) {
    const seen = { reads: 0, fetches: 0, appended: 0, removed: [], ended: false, mime: '', revoked: false, clock: 0 };
    let from = 0, to = 0, refuse = full;
    class Part extends EventTarget {
        updating = false;
        get buffered() { return { length: to > from ? 1 : 0, start: () => from, end: () => to }; }
        done() { this.updating = true; setTimeout(() => { this.updating = false; this.dispatchEvent(new Event('updateend')); }, 0); }
        appendBuffer() {
            if (refuse > 0) { refuse--; throw Object.assign(new Error('full'), { name: 'QuotaExceededError' }); }
            seen.appended++; to += 10; this.done();
        }
        remove(a, b) { seen.removed.push([a, b]); from = b; this.done(); }
    }
    class MediaSource extends EventTarget {
        readyState = 'open';
        constructor() { super(); setTimeout(() => this.dispatchEvent(new Event('sourceopen')), 0); }
        addSourceBuffer(mime) { seen.mime = mime; return new Part(); }
        endOfStream() { seen.ended = true; this.readyState = 'ended'; }
    }
    const win = {
        MediaSource, URL: { createObjectURL: () => 'blob:x', revokeObjectURL: () => { seen.revoked = true; } },
        fetch: async () => {
            seen.fetches++;
            return { ok: true, body: { getReader: () => ({ read: async () => {
                if (seen.reads >= parts.length) { if (fail) throw new Error('gone'); return { done: true }; }
                return { done: false, value: parts[seen.reads++] };
            } }) } };
        },
    };
    return { win, seen };
}

test('the film is loaded one time, a short time ahead, and what was shown goes', async () => {
    const { win, seen } = browser([head(), ...Array(8).fill(new Uint8Array(4))]);
    const s = openStream('/x', { time: () => seen.clock, win, pause: 1 });
    assert.equal(s.src, 'blob:x');
    await tick(40);
    assert.equal(seen.mime, 'video/mp4; codecs="avc1.64001f, mp4a.40.2"');
    assert.equal(seen.appended, AHEAD_S / 10 + 1, 'no more is read while enough is ahead');
    for (seen.clock = 10; seen.clock < 90; seen.clock += 10) await tick(20);
    assert.equal(seen.appended, 9);
    assert.equal(seen.fetches, 1);
    assert.equal(seen.ended, true);
    assert.ok(seen.removed.length > 0);
    assert.ok(seen.removed.every(([, b]) => b < seen.clock));
    s.close();
    assert.equal(seen.revoked, true);
});

test('a browser with no room gets the part again', async () => {
    const { win, seen } = browser([head(), new Uint8Array(4)], { full: 3 });
    openStream('/x', { time: () => 5, win, pause: 1 });
    await tick(400);
    assert.equal(seen.appended, 2);
    assert.equal(seen.ended, true);
});

test('a stream that breaks is said when everything that came was shown', async () => {
    const { win, seen } = browser([head(), new Uint8Array(4)], { fail: true });
    let broke = 0;
    openStream('/x', { time: () => seen.clock, broke: () => broke++, win, pause: 1 });
    await tick(40);
    assert.equal(broke, 0);
    seen.clock = 19.8;
    await tick(30);
    assert.equal(broke, 1);
    // A player that was closed hears nothing.
    const other = browser([head()], { fail: true });
    const s = openStream('/x', { time: () => 0, broke: () => broke++, win: other.win, pause: 1 });
    await tick(20); s.close(); other.seen.clock = 99; await tick(20);
    assert.equal(broke, 1);
});
