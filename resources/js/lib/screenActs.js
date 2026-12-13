/* ============================================================================
   CGA — lib/screenActs.js
   Send to screen (W-0591). The assistant tool "show a page on a screen" files
   one next act for a screen. This file is the screen side: it reads one act
   and runs it once.

   An act is { n, kind: 'navigate', href, page }. `n` names the act. The screen
   remembers the last `n` it ran, so an act that arrives twice runs once. The
   node also gives each act once.

   Two readers use this file:
     - a room display reads `screen_act` on the poll of its overlay
       (Components/Jarvis/JarvisOverlay.vue);
     - every other screen asks once after the assistant answered with the
       "show a page" tool (startScreenActs, started in app.js).
   ============================================================================ */

/** The id of the assistant tool whose reply means: this screen may have an act. */
export const SCREEN_TOOL = 'show_page';

/** Where a screen takes its next act. */
export const TAKE_URL = '/display/acts/take';

/** The browser storage key that holds the name of the last act this screen ran. */
export const RAN_KEY = 'sts_ran';

/** True for an address on this node. A full web address, or one that starts with two slashes, is refused. */
export function safeAddress(href) {
    return typeof href === 'string' && href.length <= 200 && /^\/(?!\/)[A-Za-z0-9/_\-.?=&%]*$/.test(href);
}

/** The path of an address, without the part after the question mark. */
const pathOf = href => String(href || '').split('?')[0];

/**
 * Runs one act, once. Returns true when the act was taken as run.
 *
 * @param {{ n?: string, kind?: string, href?: string }|null} act
 * @param {{ visit: (href: string) => void, here?: () => string, store?: { getItem: Function, setItem: Function } }} how
 */
export function runScreenAct(act, { visit, here = () => '', store = globalThis.sessionStorage } = {}) {
    if (!act || act.kind !== 'navigate' || typeof act.n !== 'string' || !act.n || !safeAddress(act.href)) return false;
    try {
        if (store?.getItem(RAN_KEY) === act.n) return false;
        store?.setItem(RAN_KEY, act.n);
    } catch { /* storage blocked: the node still gives each act once */ }
    // A screen that already shows the page stays where it is.
    const now = here();
    if (now !== act.href && pathOf(now) !== act.href) visit(act.href);
    return true;
}

/**
 * Asks the node for this screen's next act and runs it. Never throws: a failed call changes nothing.
 *
 * @param {{ post: (url: string) => Promise<{ data?: { act?: object|null } }>, visit: Function, here?: Function, store?: object }} how
 */
export async function takeScreenAct({ post, visit, here, store }) {
    try {
        const res = await post(TAKE_URL);
        return runScreenAct(res?.data?.act ?? null, { visit, here, store });
    } catch {
        return false;
    }
}

/** True when an answer of the assistant means this screen should ask for its act. */
export function replyHasAct(url, data) {
    return typeof url === 'string' && pathOf(url).endsWith('/node/assistant/chat')
        && !!data && data.tool === SCREEN_TOOL && !data.denied;
}

/**
 * The act an answer of the assistant carries in itself, or null (W-0597). A guest on a shared
 * display has no account to file an act for, so the answer holds the act and the display runs it.
 */
export function replyAct(data) {
    const act = data && !data.denied && data.tool === SCREEN_TOOL ? data.screen_act : null;
    return act && typeof act === 'object' ? act : null;
}

/**
 * Starts the screen side for the assistant drawer. After the assistant answers with the
 * "show a page" tool, this screen asks for its act once and opens the page.
 * There is no timer here: a screen asks only after its own request.
 *
 * @param {{ axios: object, router: { visit: Function }, here?: Function, store?: object }} how
 */
export function startScreenActs({ axios, router, here = () => globalThis.location?.pathname + (globalThis.location?.search || ''), store } = {}) {
    if (!axios?.interceptors?.response || !router) return () => {};
    const id = axios.interceptors.response.use(response => {
        if (replyHasAct(response?.config?.url, response?.data)) {
            takeScreenAct({ post: url => axios.post(url), visit: href => router.visit(href), here, store });
        }
        return response;
    });
    return () => axios.interceptors.response.eject(id);
}
