/* ============================================================================
   CGA — lib/connection.js
   Connection state and failed sends in the frame (work row W-0928).

   Two facts, kept in one place and shown by Components/Frame/ConnectionLine.vue:
     - online: false while the device says it has no connection;
     - failed: the last send (a visit that is not a read) that did not reach
       the node. The page is not left and nothing is reset, so the values the
       person typed stay in the form. Try again sends the same send again,
       with the same values and the callbacks of the form.

   A send is known by a mark in its headers, as lib/navigationProgress.js marks
   a page visit. A read (GET) is never kept: the page progress line owns it.
   ============================================================================ */

/** The header that names one send. */
export const SEND_HEADER = 'X-CGA-Send';

/** The most sends remembered while they are on their way. */
const KEEP = 8;

/** The options of a visit that Try again sends again. */
const AGAIN = ['method', 'data', 'replace', 'only', 'except', 'reset', 'errorBag', 'forceFormData', 'queryStringArrayFormat', 'async', 'showProgress',
    'onCancelToken', 'onBefore', 'onStart', 'onProgress', 'onFinish', 'onCancel', 'onSuccess', 'onError'];

const isSend = visit => !!visit && String(visit.method || 'get').toLowerCase() !== 'get' && !visit.prefetch;
const markOf = headers => headers?.get?.(SEND_HEADER) ?? headers?.[SEND_HEADER] ?? headers?.[SEND_HEADER.toLowerCase()] ?? null;

/** True for a request that got no answer at all: no connection, or the node did not answer. */
export function isNetworkFailure(exception) {
    return !!exception && !exception.response;
}

/**
 * @param {(state: { online: boolean, failed: { url: string, method: string }|null }) => void} notify
 * @param {{ online?: boolean }} start
 */
export function createConnection(notify, { online = true } = {}) {
    const sends = new Map(); // mark -> visit
    let n = 0;
    let failedVisit = null;
    let state = { online: !!online, failed: null };
    const emit = patch => { state = { ...state, ...patch }; notify(state); };
    const clearFailed = () => { failedVisit = null; if (state.failed) emit({ failed: null }); };

    return {
        state: () => state,
        setOnline(on) { if (state.online !== !!on) emit({ online: !!on }); },
        /* A send starts. It gets a mark, and an older failed send is forgotten: the person sent again. */
        startVisit(visit) {
            if (!isSend(visit)) return;
            const mark = String(++n);
            visit.headers = { ...visit.headers, [SEND_HEADER]: mark };
            sends.set(mark, visit);
            if (sends.size > KEEP) sends.delete(sends.keys().next().value);
            clearFailed();
        },
        /* A send that the node answered is done. One that was not answered waits for failRequest. */
        finishVisit(visit) {
            const mark = markOf(visit?.headers);
            if (mark && visit.completed) sends.delete(String(mark));
        },
        /* A request failed. When it is a send that got no answer, it is kept for Try again. */
        failRequest(exception) {
            if (!isNetworkFailure(exception)) return false;
            const mark = markOf(exception.config?.headers);
            const visit = mark ? sends.get(String(mark)) : null;
            if (!visit) return false;
            sends.delete(String(mark));
            failedVisit = visit;
            emit({ failed: { url: String(visit.url?.href ?? visit.url ?? ''), method: String(visit.method).toLowerCase() } });
            return true;
        },
        /**
         * Sends the failed send again: the same address, the same values, the callbacks of the form.
         * The page keeps its state, so the form still shows what the person typed.
         */
        retry(router) {
            const visit = failedVisit;
            if (!visit || !router?.visit) return false;
            clearFailed();
            const options = { preserveState: true, preserveScroll: true };
            for (const key of AGAIN) if (visit[key] !== undefined) options[key] = visit[key];
            const headers = { ...visit.headers };
            delete headers[SEND_HEADER];
            options.headers = headers;
            router.visit(String(visit.url?.href ?? visit.url), options);
            return true;
        },
        dismiss: clearFailed,
    };
}
