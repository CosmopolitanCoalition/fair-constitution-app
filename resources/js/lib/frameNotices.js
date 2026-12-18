/* Lane F1 (the one frame): the notice and the notification list of the frame.
   One read of GET /frame/notices, shared by the notice slot and the bell in the header.
   The read runs when the frame mounts and again after a page change, at most once a minute.
   A failed read keeps the last answer. Nothing here is stored in the browser. */
import { ref } from 'vue';

export const NOTICES_URL = '/frame/notices';
export const NOTICES_MIN_GAP_MS = 60000;

const notice = ref(null);
const items = ref([]);
const needs = ref(0);
const closed = ref(new Set());
let lastAt = 0;
let inFlight = null;

/** Apply one answer of the endpoint. Exported for the tests. */
export function applyNotices(body) {
    notice.value = body && typeof body.notice === 'object' ? body.notice : null;
    items.value = Array.isArray(body?.items) ? body.items : [];
    needs.value = Number.isFinite(body?.needs) ? body.needs : notice.value ? 1 : 0;
}

/** Read the notices. `force` skips the one-minute gap (the bell asks when it opens). */
export async function refreshNotices({ force = false, fetchImpl = globalThis.fetch, now = Date.now() } = {}) {
    if (!fetchImpl) return;
    if (!force && now - lastAt < NOTICES_MIN_GAP_MS) return;
    if (inFlight) return inFlight;
    lastAt = now;
    inFlight = (async () => {
        try {
            const res = await fetchImpl(NOTICES_URL, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (res.ok) applyNotices(await res.json());
        } catch {
            /* The node did not answer: the last answer stays. */
        } finally {
            inFlight = null;
        }
    })();
    return inFlight;
}

/** The person closed the notice for this page view. It returns on the next read when it still holds. */
export function closeNotice() {
    if (notice.value?.id) closed.value = new Set([...closed.value, notice.value.id]);
}

export function useFrameNotices() {
    return { notice, items, needs, closed, refresh: refreshNotices, close: closeNotice };
}

/** Reset the shared state. For the tests only. */
export function resetNotices() {
    notice.value = null;
    items.value = [];
    needs.value = 0;
    closed.value = new Set();
    lastAt = 0;
    inFlight = null;
}
