// Lane translate-button (W-0694). The browser side of the translate control on messages.
//
// One status read for each conversation or room, shared by every message on the page. The
// server decides what may be translated and by what engine; this file only asks and shows.
// A conversation that is end-to-end encrypted is never sent to the server: it is translated in
// the browser when the browser has its own translation engine, and not offered otherwise.
import { reactive } from 'vue';
import { csrfFetch } from '@/lib/csrf';

const statuses = new Map(); // "kind|source" -> reactive status
const results = new Map(); // "kind|source|message|target" -> translated text

/** The status of one conversation or room. Loaded once; every message on the page shares it. */
export function translateStatus(kind, source) {
    const key = `${kind}|${source}`;
    if (!source) return reactive({ loaded: true, available: false, failed: true, always: [], all: false });
    if (statuses.has(key)) return statuses.get(key);
    const s = reactive({ loaded: false, failed: false, available: false, private: true, e2ee: false, browser_only: false, reason: null, target: null, always: [], all: false });
    statuses.set(key, s);
    fetch(`/message-translation/status?kind=${encodeURIComponent(kind)}&source=${encodeURIComponent(source)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(r => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
        .then(j => Object.assign(s, j, { loaded: true }))
        .catch(() => Object.assign(s, { loaded: true, failed: true }));
    return s;
}

/** Asks the server for the translation of one message. Returns { text, engine } or throws with the server's sentence. */
export async function translateOnServer(kind, source, message, target) {
    const key = `${kind}|${source}|${message}|${target}`;
    if (results.has(key)) return results.get(key);
    const r = await csrfFetch('/message-translation', {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: JSON.stringify({ kind, source, message, target }),
    });
    const j = await r.json().catch(() => ({}));
    if (!r.ok || typeof j.translated !== 'string') throw new Error(typeof j.message === 'string' ? j.message : '');
    const out = { text: j.translated, engine: String(j.engine || '') };
    results.set(key, out);
    return out;
}

/** Turns "always translate" a language on or off here. Updates the shared status. */
export async function setAlways(kind, source, language, on) {
    const r = await csrfFetch('/message-translation/always', {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: JSON.stringify({ kind, source, language, on }),
    });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(typeof j.message === 'string' ? j.message : '');
    const s = statuses.get(`${kind}|${source}`);
    if (s && Array.isArray(j.always)) s.always = j.always;
    return j.always || [];
}

/** True when this browser has a translation engine of its own for this pair of languages. */
export async function browserCanTranslate(from, to) {
    const api = globalThis.Translator;
    if (!api || typeof api.availability !== 'function') return false;
    try {
        return (await api.availability({ sourceLanguage: from, targetLanguage: to })) === 'available';
    } catch {
        return false;
    }
}

/** Translates in this browser only. The text never leaves the device. */
export async function translateInBrowser(text, from, to) {
    const translator = await globalThis.Translator.create({ sourceLanguage: from, targetLanguage: to });
    return String(await translator.translate(text));
}
