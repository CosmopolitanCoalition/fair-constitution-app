/* Lane post-kinds (W-0751). The views of the posts page and the keys and swipes of the short video
   view. Plain functions, so a test reads them without a browser. */

/* The views of the posts page, in the order of the switch. "all" and "live" are not kinds of post. */
export const POST_VIEWS = ['all', 'short', 'pictures', 'text', 'long', 'live'];

const NEXT_KEYS = ['ArrowDown', 'PageDown', 'MediaTrackNext', 'ChannelDown'];
const PREV_KEYS = ['ArrowUp', 'PageUp', 'MediaTrackPrevious', 'ChannelUp'];
const CLOSE_KEYS = ['Escape', 'BrowserBack', 'GoBack'];
/* Back on a webOS remote and on a Tizen remote. They send a number and no key name. */
const CLOSE_CODES = [461, 10009];
const TYPING = ['INPUT', 'TEXTAREA', 'SELECT'];

/**
 * What one key means in the short video view: next, prev, close, sound or null.
 * A key a page already handled, a key held with Ctrl, Alt or the system key, and a key typed in a field mean nothing.
 */
export function shortKeyIntent(e) {
    if (!e || e.defaultPrevented || e.ctrlKey || e.altKey || e.metaKey || e.isComposing) return null;
    const tag = e.target && e.target.tagName ? String(e.target.tagName).toUpperCase() : '';
    if (TYPING.includes(tag) || (e.target && e.target.isContentEditable)) return null;
    if (NEXT_KEYS.includes(e.key)) return 'next';
    if (PREV_KEYS.includes(e.key)) return 'prev';
    if (CLOSE_KEYS.includes(e.key) || CLOSE_CODES.includes(e.keyCode)) return 'close';
    if (e.key === 'm' || e.key === 'M' || e.key === 'AudioVolumeMute') return 'sound';
    return null;
}

/**
 * What one swipe means: a move up shows the next video, a move down the one before.
 * A move shorter than `min` pixels, or one that is more sideways than up or down, means nothing.
 */
export function swipeIntent(start, end, min = 50) {
    if (!start || !end) return null;
    const dy = end.y - start.y;
    const dx = end.x - start.x;
    if (Math.abs(dy) < min || Math.abs(dy) <= Math.abs(dx)) return null;
    return dy < 0 ? 'next' : 'prev';
}

/** The place after a move, kept inside the list. */
export function stepIndex(index, intent, length) {
    if (!length) return 0;
    if (intent === 'next') return Math.min(length - 1, index + 1);
    if (intent === 'prev') return Math.max(0, index - 1);
    return Math.min(Math.max(0, index), length - 1);
}

/** The first file of a kind in a post, or null. */
export function fileOf(post, kind) {
    return (post?.files || []).find(f => f.kind === kind) || null;
}

/** The pictures of a post. */
export function picturesOf(post) {
    return (post?.files || []).filter(f => f.kind === 'picture');
}

/**
 * The length and shape of a video file, read by the browser before the upload.
 * Answers { seconds, width, height } or null when the browser cannot read them in time.
 */
export function videoFacts(file, { doc = typeof document !== 'undefined' ? document : null, wait = 5000 } = {}) {
    if (!doc || !file || !String(file.type || '').startsWith('video/') || typeof URL === 'undefined' || !URL.createObjectURL) {
        return Promise.resolve(null);
    }
    return new Promise(resolve => {
        const url = URL.createObjectURL(file);
        const v = doc.createElement('video');
        let done = false;
        const finish = facts => {
            if (done) return;
            done = true;
            URL.revokeObjectURL(url);
            v.removeAttribute('src');
            resolve(facts);
        };
        v.preload = 'metadata';
        v.muted = true;
        v.onloadedmetadata = () => {
            const seconds = Number(v.duration), width = Number(v.videoWidth), height = Number(v.videoHeight);
            finish(Number.isFinite(seconds) && seconds > 0 && width > 0 && height > 0 ? { seconds: Math.round(seconds * 10) / 10, width, height } : null);
        };
        v.onerror = () => finish(null);
        setTimeout(() => finish(null), wait);
        v.src = url;
    });
}
