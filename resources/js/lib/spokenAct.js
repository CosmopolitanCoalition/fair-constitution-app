/* A spoken command for the page in front. A command that also changes the page waits here
   until the new page asks for it. */
import { onBeforeUnmount, onMounted } from 'vue';

const KEY = 'jv_pending';

export const sayToPage = (act, arg, more = {}) => window.dispatchEvent(new CustomEvent('jarvis:act', { detail: { act, arg, ...more } }));
export const holdForPage = (act, arg) => sessionStorage.setItem(KEY, JSON.stringify({ act, arg, at: Date.now() }));

export function useSpoken(act, handler) {
    const listen = e => { if (e.detail.act === act) handler(e.detail.arg); };
    onMounted(() => {
        window.addEventListener('jarvis:act', listen);
        let p = null;
        try { p = JSON.parse(sessionStorage.getItem(KEY) || 'null'); } catch { /* nothing waiting */ }
        if (p && p.act === act && Date.now() - p.at < 10000) {
            sessionStorage.removeItem(KEY);
            handler(p.arg);
        }
    });
    onBeforeUnmount(() => window.removeEventListener('jarvis:act', listen));
}
