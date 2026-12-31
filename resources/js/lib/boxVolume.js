/**
 * One volume on the screen of a box: the volume of the box itself, the one that the keys of a remote change.
 * The volume line of the player shows this level and sets it, so the two never disagree. On a phone or a
 * computer `on` stays false, and the player has its own volume.
 */
import { reactive } from 'vue';
import { csrfFetch } from './csrf.js';
import { boxScreen } from './boxScreen.js';

const URL = '/api/box-control/level';
const JSON_HEAD = { Accept: 'application/json', 'Content-Type': 'application/json' };

export const boxVolume = reactive({ on: false, volume: 0, mute: false });

/** Takes the level that the box told. An answer with no level changes nothing. */
export function takeLevel(level) {
    if (!level || typeof level.volume !== 'number') return;
    Object.assign(boxVolume, { on: true, volume: level.volume, mute: !!level.mute });
}
/** Asks the box for its level. Only its own screen asks. */
export async function loadBoxVolume() {
    if (boxScreen() === null || waiting) return;
    try {
        const r = await fetch(URL, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok && !waiting) takeLevel(await r.json());
    } catch { /* the player keeps its own volume */ }
}
let waiting = null;
/** Sets the level of the box, 0 to 100. A line that is dragged sends about seven levels in a second, and always the last one. */
export function setBoxVolume(volume, mute = boxVolume.mute) {
    boxVolume.volume = Math.max(0, Math.min(100, Math.round(volume)));
    boxVolume.mute = mute;
    waiting ??= setTimeout(async () => {
        waiting = null;
        try {
            const r = await csrfFetch(URL, { method: 'POST', headers: JSON_HEAD, body: JSON.stringify({ volume: boxVolume.volume, mute: boxVolume.mute }) });
            // This person may not set the box. The player has its own volume again.
            if (r.status === 401 || r.status === 403) boxVolume.on = false;
        } catch { /* the next change tries again */ }
    }, 140);
}
