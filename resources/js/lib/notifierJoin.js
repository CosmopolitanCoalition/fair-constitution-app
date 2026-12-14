/**
 * Lane notifier-join - small helpers that join the display to the one notifier.
 *
 * soundsToPlay: the node marks a P1 or P2 alert with the notice sound (display_alerts.sound). A display
 * plays it once, when the alert is new. An alert older than the window is not played: a screen that
 * wakes up later does not play a row of old sounds.
 *
 * busyBody: the body of the POST /settings/notifier/busy that tells the notifier a live call or a
 * dictation started or ended on this display. A P2 waits while the person is busy.
 */
export const SOUND_WINDOW_MS = 120000;

const STORE = 'cga.notifier.played';

/**
 * The alerts whose sound plays now. `played` is a Set of alert ids that already played; it is
 * changed in place.
 * @param {Array<{id: string, sound?: string|null, at?: string}>} alerts
 * @param {Set<string>} played
 * @param {number} nowMs
 * @returns {string[]} the names of the sounds to play, in order
 */
export function soundsToPlay(alerts, played, nowMs, windowMs = SOUND_WINDOW_MS) {
    const out = [];
    for (const a of alerts || []) {
        if (!a || !a.id || !a.sound || played.has(a.id)) continue;
        played.add(a.id);
        const at = Date.parse(a.at || '');
        if (Number.isNaN(at) || nowMs - at > windowMs) continue;
        out.push(a.sound);
    }
    return out;
}

/** The ids already played on this browser tab, so a new page does not play an alert again. */
export function loadPlayed(storage = globalThis.sessionStorage) {
    try {
        const list = JSON.parse(storage?.getItem(STORE) || '[]');
        return new Set(Array.isArray(list) ? list.slice(-50) : []);
    } catch {
        return new Set();
    }
}

export function savePlayed(played, storage = globalThis.sessionStorage) {
    try { storage?.setItem(STORE, JSON.stringify([...played].slice(-50))); } catch { /* storage blocked */ }
}

/** @returns {{kind: string, on: boolean}|null} null for an unknown kind */
export function busyBody(kind, on) {
    return ['call', 'dictation'].includes(kind) ? { kind, on: !!on } : null;
}
