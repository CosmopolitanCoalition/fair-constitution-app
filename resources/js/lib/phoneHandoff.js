// Work row W-0922: the QR hand-off of any page. On a TV or a tablet (HANDOFF_MODES of deviceMode.js) the
// frame shows a "Continue on my phone" control. Opened, it saves the drafts of the page (DRAFT_FLUSH_EVENT,
// the drafts follow the person, W-0592), then asks the node for the address of the page in front at the
// address a phone reaches (GET /handoff/link), and shows it as a QR code. The signed-in phone that scans
// it opens the same page, and the page reads its draft there.
import { showsHandoff } from './deviceMode.js';
import { DRAFT_FLUSH_EVENT } from './drafts.js';

/** True when the frame shows the control: a TV or a tablet, with a person signed in, and not a car. */
export function handoffShown(mode, signedIn) {
    return !!signedIn && showsHandoff(mode);
}

/**
 * Saves the drafts of the page, then asks for the address of the page. Answers { url, note } or null.
 * `io.fetch` and `io.win` are for tests.
 */
export async function askHandoff(pageUrl, io = {}) {
    const win = io.win || (typeof window !== 'undefined' ? window : null);
    const get = io.fetch || (typeof fetch !== 'undefined' ? fetch : null);
    if (typeof pageUrl !== 'string' || !pageUrl.startsWith('/') || pageUrl.startsWith('//') || !get) return null;
    try { win?.dispatchEvent(new CustomEvent(DRAFT_FLUSH_EVENT)); } catch { /* no window: nothing to save */ }
    try {
        const r = await get(`/handoff/link?to=${encodeURIComponent(pageUrl)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const body = r && r.ok ? await r.json() : null;
        return body && typeof body.url === 'string' && body.url !== '' ? { url: body.url, note: body.note ?? null } : null;
    } catch {
        return null;
    }
}
