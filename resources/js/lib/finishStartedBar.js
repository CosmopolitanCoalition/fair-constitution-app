/* Setup flow S1.5 (W-0776, design S9.3): the rules of the 'Finish getting started' bar.
 *
 * A person who registers from an invite lands where the link pointed, not on step S1.5. The bar
 * on every signed-in page leads to S1.5 until that step is done or skipped. It reads the step
 * state from GET /api/setup/steps (App\Http\Controllers\Setup\SetupStepsController::index).
 *
 * This file has no imports, so node --test loads it. */

/** The step the bar leads to. */
export const BAR_STEP = 'S1.5';

/** The page of the step. */
export const BAR_HREF = '/setup/walk/' + BAR_STEP;

/** The address that reads the step states. */
export const STEPS_URL = '/api/setup/steps';

/** The address that marks the step skipped. */
export const MARK_URL = '/api/setup/steps/' + BAR_STEP + '/state';

/** The states that close the bar. */
export const CLOSED = ['done', 'skipped'];

/** Addresses where the bar never shows: the setup pages and the step page itself. */
const QUIET_PREFIXES = ['/setup', '/node/assistant/start', '/login', '/register'];

/** The state of the step in the answer of the steps address, or null when the step is not listed. */
export function stepState(data) {
    for (const stage of data?.stages ?? []) {
        for (const step of stage?.steps ?? []) {
            if (step?.id === BAR_STEP) return String(step.state ?? 'not_started');
        }
    }
    return null;
}

/** True on an address where the bar never shows. The step may change there, so the bar reads again after it. */
export function quietPage(url = '') {
    const path = String(url || '').split('?')[0];
    return QUIET_PREFIXES.some((p) => path === p || path.startsWith(p + '/'));
}

/** True when the bar shows on this address with this answer. */
export function barShows(data, url = '') {
    if (quietPage(url)) return false;
    const state = stepState(data);
    return state !== null && !CLOSED.includes(state);
}

/* Lane F2 (the one frame, design public/design/frame): the bar is a notice of the frame's notice
 * slot. It is small, one at a time, and shows on the Me home only (/workspace), so no other page is
 * pushed down by it. 'Not now' keeps it away for that person: the step is marked
 * skipped on the node, and the choice is also kept on this device, per person, so the notice stays
 * away even when the node cannot save the mark. */

/** The space where the notice shows. */
export const NOTICE_SPACE = 'me';

/** The one page where the notice shows: the Me home. Every other page of the Me space is quiet. */
export const NOTICE_HOME = '/workspace';

/** True on the Me home (the query and a closing slash do not count). */
export function onNoticeHome(url = '') {
    const path = String(url || '').split(/[?#]/)[0].replace(/\/+$/, '') || '/';
    return path === NOTICE_HOME;
}

/** The device key that keeps 'Not now' for one person. */
export const DISMISS_PREFIX = 'cga.notice.aboutYou.';

function store() {
    try { return globalThis.localStorage ?? null; } catch { return null; }
}

/** True when this person said 'Not now' on this device. */
export function dismissed(person, storage = store()) {
    if (!person || !storage) return false;
    try { return storage.getItem(DISMISS_PREFIX + person) === '1'; } catch { return false; }
}

/** Keep 'Not now' for this person on this device. */
export function rememberDismissed(person, storage = store()) {
    if (!person || !storage) return;
    try { storage.setItem(DISMISS_PREFIX + person, '1'); } catch { /* storage is closed: the node mark still holds */ }
}

/** True when the notice shows: the Me home, not dismissed, and the bar rules hold. */
export function noticeShows(data, url = '', space = NOTICE_SPACE, isDismissed = false) {
    return space === NOTICE_SPACE && onNoticeHome(url) && !isDismissed && barShows(data, url);
}
