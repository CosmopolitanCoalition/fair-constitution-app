/* ============================================================================
   CGA — composables/useDraft.js
   Drafts that follow the person (W-0592). A compose field gives its draft key,
   for example `message:<conversation>`, `post:new` or `mail:new`.

     const d = useDraft(() => 'post:new', {
         get: () => ({ text: body.value, fields: {} }),
         set: draft => { body.value = draft.text; },
     });

   When the key is known the draft is read and put in the empty field. While
   the person types it is saved at most once in five seconds. Call `d.leave()`
   when the person leaves the field, `d.sent()` after a send and `d.discard()`
   to throw the draft away. `d.restored` is true while the field shows a draft
   from before. The rules and the timing are in lib/drafts.js.
   ============================================================================ */
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { csrfFetch } from '@/lib/csrf';
import { DRAFT_FLUSH_EVENT, REQUEST_TIMEOUT_MS, createDraft } from '@/lib/drafts.js';

/** Sends one draft request. It stops after a short time, so a slow server never holds the page. */
async function request(method, payload, options = {}) {
    const stop = new AbortController();
    const timer = setTimeout(() => stop.abort(), REQUEST_TIMEOUT_MS);
    try {
        const init = { method, headers: { Accept: 'application/json' }, signal: stop.signal, keepalive: !!options.keepalive };
        let url = '/drafts';
        if (method === 'PUT') {
            init.headers['Content-Type'] = 'application/json';
            init.body = JSON.stringify(payload);
        } else {
            url += `?key=${encodeURIComponent(payload.key)}`;
        }
        const response = await csrfFetch(url, init);
        return { ok: response.ok, status: response.status, json: await response.json().catch(() => null) };
    } finally {
        clearTimeout(timer);
    }
}

/**
 * @param {() => (string|null)} keySource  the draft key, or null while no compose field is open
 * @param {{ get: () => { text: string, fields?: object }, set: (draft: { text: string, fields: object }) => void }} model
 */
export function useDraft(keySource, model) {
    const restored = ref(false);
    let handle = null;
    const read = () => { const v = model.get() || {}; return { text: v.text || '', fields: v.fields || {} }; };

    async function open(key) {
        restored.value = false;
        handle = key ? createDraft(key, { request }) : null;
        const mine = handle;
        if (!mine || !mine.allowed) return;
        const draft = await mine.load();
        // The draft goes in only when the person did not type yet and the same field is still open.
        if (draft && handle === mine && read().text.trim() === '') {
            model.set(draft);
            restored.value = true;
        }
    }

    watch(keySource, (key, before) => {
        if (handle) {
            // The text on the page belongs to the field that is closing. It is saved under that key.
            const v = read();
            handle.change(v.text, v.fields);
            handle.flush();
            if (before && key !== before) model.set({ text: '', fields: {} });
        }
        open(key || null);
    }, { immediate: true });

    watch(read, v => { if (handle) handle.change(v.text, v.fields); }, { deep: true });

    const leave = options => (handle ? handle.flush(options) : Promise.resolve());
    const onHide = () => leave({ keepalive: true });
    // Work row W-0922: the QR hand-off saves the draft now, so the phone that opens the same page finds it.
    onMounted(() => { window.addEventListener('pagehide', onHide); window.addEventListener(DRAFT_FLUSH_EVENT, onHide); });
    onBeforeUnmount(() => { window.removeEventListener('pagehide', onHide); window.removeEventListener(DRAFT_FLUSH_EVENT, onHide); leave({ keepalive: true }); });

    return {
        restored,
        /** The person left the field. */
        leave,
        /** The text was sent. The draft is removed. */
        sent() { restored.value = false; return handle ? handle.clear() : Promise.resolve(); },
        /** The person throws the draft away. The field is emptied. */
        discard() {
            restored.value = false;
            const done = handle ? handle.clear() : Promise.resolve();
            model.set({ text: '', fields: {} });
            return done;
        },
    };
}
