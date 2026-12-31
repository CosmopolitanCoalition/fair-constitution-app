/*
 * The stream of a film that the node changes while it plays (App\Services\Media\Play\LivePlay), given to the video
 * element in small parts.
 *
 * The browser alone cannot do that well. The stream has no length and cannot be asked for in parts. When the browser
 * drops a part that it needs again, it loads the whole film again from its start: on a box with 1 GB of memory the
 * same film was loaded 20 times in two minutes, and it stopped (Discovery, 2026-12-31). Here the page reads the
 * stream, keeps a short time ahead, and drops what was shown. While enough is ahead nothing is read, so the node
 * stops its work too.
 *
 * This file imports nothing, so a test reads it directly.
 */

/** Seconds that are read ahead, and seconds that stay behind. */
export const AHEAD_S = 20;
export const BEHIND_S = 8;

/** Can this browser play the stream in parts? */
export const canStream = (win = globalThis) => typeof win.MediaSource === 'function' && typeof win.fetch === 'function' && typeof win.URL?.createObjectURL === 'function';

const name4 = (b, at) => String.fromCharCode(b[at], b[at + 1], b[at + 2], b[at + 3]);
const size4 = (b, at) => ((b[at] << 24) | (b[at + 1] << 16) | (b[at + 2] << 8) | b[at + 3]) >>> 0;

/** The bytes up to the end of the head of the film (the box "moov"), or 0 while it is not whole. */
export function headEnd(bytes) {
    for (let at = 0; at + 8 <= bytes.length;) {
        const size = size4(bytes, at);
        if (size < 8) return 0;
        if (name4(bytes, at + 4) === 'moov') return at + size <= bytes.length ? at + size : 0;
        at += size;
    }
    return 0;
}

/** What the browser must know of the film before the first part: the kind of picture and sound. Null: no H.264 in it. */
export function mimeOf(head) {
    let video = '', audio = '';
    for (let i = 0; i + 4 <= head.length; i++) {
        const n = name4(head, i);
        if (!video && n === 'avcC' && i + 8 <= head.length) video = 'avc1.' + [5, 6, 7].map(k => head[i + k].toString(16).padStart(2, '0')).join('');
        else if (!audio && n === 'mp4a') audio = 'mp4a.40.2';
    }
    return video ? `video/mp4; codecs="${[video, audio].filter(Boolean).join(', ')}"` : null;
}

const join = (a, b) => { const out = new Uint8Array(a.length + b.length); out.set(a); out.set(b, a.length); return out; };

/**
 * Opens the stream. Gives { src, close }: the address for the video element, and the end of the reading.
 *   time    gives the time of the video element, in seconds
 *   broke   is called one time when the stream ended with an error and everything that came was shown
 */
export function openStream(url, { time, broke = () => {}, win = globalThis, pause = 400 }) {
    const media = new win.MediaSource();
    const src = win.URL.createObjectURL(media);
    const stop = new AbortController();
    const closed = () => stop.signal.aborted;
    const wait = ms => new Promise(done => setTimeout(done, ms));
    let part = null;

    const settled = () => new Promise(done => { if (!part.updating) done(); else part.addEventListener('updateend', done, { once: true }); });
    const end = () => (part && part.buffered.length ? part.buffered.end(part.buffered.length - 1) : 0);
    async function dropShown(keep = BEHIND_S) {
        const to = time() - keep;
        if (!part.buffered.length || to - part.buffered.start(0) < keep) return;
        part.remove(0, to);
        await settled();
    }
    async function add(bytes) {
        while (!closed()) {
            try {
                part.appendBuffer(bytes);
                await settled();
                return;
            } catch (e) {
                // The browser has no room: what was shown goes, and the part is given again a moment later.
                if (e?.name !== 'QuotaExceededError') throw e;
                await dropShown(1);
                await wait(pause);
            }
        }
    }

    async function read() {
        const answer = await win.fetch(url, { signal: stop.signal, credentials: 'same-origin' });
        if (!answer.ok || !answer.body) throw new Error('no stream');
        const reader = answer.body.getReader();
        let head = new Uint8Array(0);
        for (;;) {
            const { done, value } = await reader.read();
            if (closed()) return;
            if (done) break;
            if (part) await add(value);
            else {
                head = join(head, value);
                const to = headEnd(head);
                if (!to) continue;
                const mime = mimeOf(head.subarray(0, to));
                if (!mime) throw new Error('no picture');
                part = media.addSourceBuffer(mime);
                await add(head);
            }
            await dropShown();
            while (!closed() && end() - time() > AHEAD_S) await wait(pause);
            if (closed()) return;
        }
        if (!part) throw new Error('no film');
        if (media.readyState === 'open') media.endOfStream();
    }

    media.addEventListener('sourceopen', () => {
        read().catch(async () => {
            // What came plays to its end. Then the player starts the stream again at that point.
            while (!closed() && end() - time() > 0.5) await wait(pause);
            if (!closed()) broke();
        });
    }, { once: true });

    return {
        src,
        close() {
            if (closed()) return;
            stop.abort();
            win.URL.revokeObjectURL(src);
        },
    };
}
