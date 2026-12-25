/**
 * Work row W-1119: the one player of a stream of this box. It belongs to the app, not to the watch
 * page, so a stream plays on with its sound in a small window while the person moves around.
 *
 * There is one <video>. It moves between three seats: the small window on top, the watch page, and
 * the floating window of the app. It is moved, never made again, so the picture and the sound do
 * not stop. Safari plays HLS itself; other browsers use hls.js.
 */
import { shallowReactive } from 'vue';

export const stream = shallowReactive({
    item: null, // the broadcast: { id, title, by, hls_url, ... }
    href: null, // the watch page
    state: 'waiting', // waiting | playing | ended
    onPage: false, // the watch page shows it now
});

const seats = { top: null, page: null, dock: null };
let el = null;
let hls = null;
let timer = null;
let check = null;

/** The <video> of the player. The browser's small video window needs it. */
export const streamVideo = () => el;

function make() {
    if (el) return el;
    el = document.createElement('video');
    el.className = 'stream-video';
    el.controls = true;
    el.autoplay = true;
    el.playsInline = true;
    el.muted = true; // a browser starts a video by itself only with the sound off; the person turns it on
    el.addEventListener('playing', () => { if (stream.item && stream.state !== 'ended') { clearTimeout(timer); stream.state = 'playing'; } });
    el.addEventListener('error', () => { if (stream.item && !hls && el.getAttribute('src')) again(); });
    return el;
}

function place() {
    const to = seats.top ?? seats.page ?? seats.dock;
    if (!el || !to || el.parentNode === to) return;
    const played = !el.paused;
    to.appendChild(el);
    if (played && el.paused) el.play()?.catch?.(() => {});
}

/** A part of the app gives a place for the picture, or takes it back with null. */
export function seat(name, node) {
    seats[name] = node ?? null;
    place();
}

function again() {
    if (stream.state === 'ended') return;
    stream.state = 'waiting';
    clearTimeout(timer);
    timer = setTimeout(attach, 3000);
}

async function attach() {
    const item = stream.item;
    if (!item || stream.state === 'ended') return;
    if (el.canPlayType('application/vnd.apple.mpegurl')) {
        el.src = item.hls_url;
        el.play()?.catch?.(() => {});
        return;
    }
    const { default: Hls } = await import('hls.js');
    if (stream.item !== item || !Hls.isSupported()) return;
    hls?.destroy();
    hls = new Hls({ liveSyncDurationCount: 3 });
    hls.on(Hls.Events.MANIFEST_PARSED, () => { stream.state = 'playing'; el.play()?.catch?.(() => {}); });
    hls.on(Hls.Events.ERROR, (_, d) => { if (d.fatal) { hls?.destroy(); hls = null; again(); } });
    hls.loadSource(item.hls_url);
    hls.attachMedia(el);
}

function silence() {
    hls?.destroy();
    hls = null;
    clearTimeout(timer);
    clearInterval(check);
    if (el) { el.pause(); el.removeAttribute('src'); el.load?.(); }
}

/** The stream stops when the broadcast ends. The box says so. */
async function ask() {
    const item = stream.item;
    const r = await fetch(`/live/${item.id}/state`, { headers: { Accept: 'application/json' } }).then((x) => x.json()).catch(() => null);
    if (r?.status === 'ended' && stream.item === item) { stream.state = 'ended'; silence(); }
}

/** The watch page opens a stream in its own place. The stream that plays already goes on. */
export function openStream(item, node, href = null) {
    if (stream.item?.id !== item.id) {
        if (stream.item) closeStream();
        make().setAttribute('aria-label', item.title ?? '');
        stream.state = item.status === 'ended' ? 'ended' : 'waiting';
        stream.item = item;
        if (stream.state !== 'ended') { check = setInterval(ask, 10000); void attach(); }
    }
    stream.href = href;
    stream.onPage = true;
    seat('page', node);
}

/** The person leaves the watch page. A stream that plays goes on in the small window; any other one closes. */
export function leaveStreamPage(id) {
    if (stream.item?.id !== id) return;
    const follows = stream.state === 'playing' && !el.paused && !!(seats.top || seats.dock);
    seat('page', null);
    stream.onPage = false;
    if (!follows) closeStream();
}

/** The person closes the stream. */
export function closeStream() {
    silence();
    el?.remove();
    Object.assign(stream, { item: null, href: null, state: 'waiting', onPage: false });
}
