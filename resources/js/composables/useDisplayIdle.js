/* Sends a shared display back to the person picker when nobody used it for the wait the operator set.
   The server says whether this session is such a display and how long the wait is. */
import { onBeforeUnmount, onMounted } from 'vue';
import { csrfFetch } from '@/lib/csrf';
import { IDLE_EVENTS, idleWatch, mediaPlaying } from '@/lib/displayIdle';

/* The wait, read once for each full page load. */
let setting = null;

async function readSetting() {
    if (setting) return setting;
    const r = await fetch('/display/idle', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    if (!r.ok) throw new Error('idle');
    setting = await r.json();
    return setting;
}

export function useDisplayIdle(enabled = () => true) {
    let watch = null, gone = false, retry = null;
    const touch = () => watch?.touch();
    /* Lock the display on the server, then show the picker. A failed call is tried again in a minute. */
    async function lock() {
        try {
            const r = await csrfFetch('/display/idle/lock', { method: 'POST', headers: { Accept: 'application/json' } });
            const j = await r.json().catch(() => ({}));
            if (r.ok && j.locked) window.location.assign(j.redirect || '/display');
            // A refused call (an expired page token, too many calls) is tried again, like a failed one.
            else if (!r.ok && !gone) retry = setTimeout(lock, 60000);
        } catch {
            if (!gone) retry = setTimeout(lock, 60000);
        }
    }
    onMounted(async () => {
        if (!enabled()) return;
        try {
            const s = await readSetting();
            if (gone || !s.active) return;
            watch = idleWatch({ minutes: s.minutes, onIdle: lock, playing: () => mediaPlaying(document) });
            if (watch.on) IDLE_EVENTS.forEach(name => window.addEventListener(name, touch, { passive: true, capture: true }));
        } catch { /* With no answer the display stays as it is. */ }
    });
    onBeforeUnmount(() => {
        gone = true;
        watch?.stop();
        clearTimeout(retry);
        IDLE_EVENTS.forEach(name => window.removeEventListener(name, touch, { capture: true }));
    });
}
