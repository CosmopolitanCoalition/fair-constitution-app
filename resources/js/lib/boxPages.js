/**
 * lib/boxPages.js (lane R5b) — the small shared parts of the pages of This box.
 *
 * A state is shown as a chip: a mark and a word, never a colour alone. `stateLook` gives the mark
 * (an icon of Ui/Icon) and the tone (a frame-chip modifier) for a state word of the server.
 * `whenText` says a time in the reader's own form.
 */
import { localeFormat } from '../composables/useLocaleFormat.js';

const OK = ['done', 'good', 'ok', 'passed', 'reachable', 'active', 'connected', 'delivered', 'healthy', 'sent', 'on'];
const WARN = ['failed', 'error', 'bad', 'rolled_back', 'refused', 'not_reachable', 'certificate', 'wrong_host', 'blocked', 'unreachable', 'stale'];
const BUSY = ['running', 'starting', 'queued', 'pending', 'waiting', 'checking'];

/** [icon, tone] for a state word. Unknown states read as muted, never as good. */
export function stateLook(state) {
    const s = String(state || '').toLowerCase();
    if (OK.includes(s)) return ['check', 'ok'];
    if (WARN.includes(s)) return ['alert-triangle', 'warn'];
    if (BUSY.includes(s)) return ['clock', 'info'];
    return ['minus', 'muted'];
}

/** A date and time in the app language (`locale`, the vue-i18n locale of the page), or the fallback words when there is none. */
export function whenText(value, fallback = '', locale = undefined) {
    if (!value) return fallback;
    const d = new Date(value);
    return Number.isNaN(d.getTime()) ? fallback : localeFormat(locale).dateTime(d);
}
