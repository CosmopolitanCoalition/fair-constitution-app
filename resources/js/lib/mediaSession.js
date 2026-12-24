/*
 * Lane player-gaps (W-0730). The browser Media Session of the Statecraft player.
 *
 * A headset button, a keyboard media key or the media controls of the system reach the browser.
 * The browser passes them to the actions set here: play, pause, stop, previous, next and seek.
 * The title and the art of what plays show in the system controls.
 *
 * Every function takes the navigator as a value, so a test passes a plain object.
 */

/** The actions the player registers. */
export const SESSION_ACTIONS = ['play', 'pause', 'stop', 'previoustrack', 'nexttrack', 'seekbackward', 'seekforward', 'seekto'];

/** Seconds a seek button moves when the browser gives no offset. */
export const SEEK_STEP = 10;

/* Lane display (W-0730): the players of one page share one media session. The player that started last holds it. */
const HOLDERS = new WeakMap();

/** Gives the buttons to the last holder in the list, or to nobody. */
function apply(ms) {
    const map = (HOLDERS.get(ms) || []).at(-1) || {};
    for (const action of SESSION_ACTIONS) {
        try { ms.setActionHandler(action, map[action] || null); } catch { /* this browser does not know the action */ }
    }
}

/**
 * Sets one handler for each action. Returns a function that clears them again; a player that held the
 * buttons before gets them back. The returned function has take(), for the moment this player starts
 * to play, and holds(), which is true while the buttons act on this player.
 * handlers: { play, pause, stop, previous, next, seekBy(seconds), seekTo(seconds) }.
 */
export function wireMediaSession(nav, handlers) {
    const ms = nav?.mediaSession;
    if (!ms || typeof ms.setActionHandler !== 'function') return Object.assign(() => {}, { take() {}, holds: () => true });
    const map = {
        play: () => handlers.play?.(),
        pause: () => handlers.pause?.(),
        stop: () => handlers.stop?.(),
        previoustrack: () => handlers.previous?.(),
        nexttrack: () => handlers.next?.(),
        seekbackward: d => handlers.seekBy?.(-(Number(d?.seekOffset) || SEEK_STEP)),
        seekforward: d => handlers.seekBy?.(Number(d?.seekOffset) || SEEK_STEP),
        seekto: d => { if (Number.isFinite(Number(d?.seekTime))) handlers.seekTo?.(Number(d.seekTime)); },
    };
    const others = () => (HOLDERS.get(ms) || []).filter(h => h !== map);
    const holds = () => (HOLDERS.get(ms) || []).at(-1) === map;
    const take = () => {
        const before = (HOLDERS.get(ms) || []).at(-1);
        // What the player before showed is kept, for the moment it gets the buttons back.
        if (before && before !== map) before.shown = { metadata: ms.metadata, playbackState: ms.playbackState };
        HOLDERS.set(ms, [...others(), map]); apply(ms);
    };
    take();
    return Object.assign(() => {
        const held = holds();
        HOLDERS.set(ms, others()); apply(ms);
        if (!held) return;
        // The title of a player that has left does not stay in the system controls.
        const shown = (HOLDERS.get(ms) || []).at(-1)?.shown;
        ms.metadata = shown?.metadata || null;
        ms.playbackState = shown?.playbackState || 'none';
    }, { take, holds });
}

/** The title of an item: its name without the file ending. */
export const sessionTitle = item => String(item?.name || item?.path?.split('/').pop() || '').replace(/\.[^.]+$/, '');

/** The folder of an item, shown as the album. */
export const sessionFolder = item => {
    const parts = String(item?.path || '').split('/');
    return parts.length > 1 ? parts[parts.length - 2] : '';
};

/**
 * Shows what plays in the system controls. With no item the session is cleared.
 * Meta is the browser's MediaMetadata class. artSrc makes the address of the art from its path.
 */
export function showOnSession(nav, Meta, item, artSrc) {
    const ms = nav?.mediaSession;
    if (!ms) return;
    if (!item) {
        ms.metadata = null;
        ms.playbackState = 'none';
        return;
    }
    if (typeof Meta !== 'function') return;
    const artwork = item.art && typeof artSrc === 'function' ? [{ src: artSrc(item.art) }] : [];
    try { ms.metadata = new Meta({ title: item.title || sessionTitle(item), artist: item.artist || '', album: item.album || sessionFolder(item), artwork }); } catch { /* the controls show no title */ }
}

/** Tells the system controls whether the player plays or stands still. */
export function setSessionState(nav, playing) {
    if (nav?.mediaSession) nav.mediaSession.playbackState = playing ? 'playing' : 'paused';
}

/** Tells the system controls where the player is in the item. Nothing is sent before the length is known. */
export function setSessionPosition(nav, position, length, rate = 1) {
    const ms = nav?.mediaSession;
    const len = Number(length);
    if (!ms || typeof ms.setPositionState !== 'function' || !Number.isFinite(len) || len <= 0) return;
    const at = Math.min(Math.max(0, Number(position) || 0), len);
    try { ms.setPositionState({ duration: len, position: at, playbackRate: Number(rate) || 1 }); } catch { /* the controls show no position */ }
}
