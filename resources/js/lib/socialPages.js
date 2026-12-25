/**
 * W-1114: what the pages of the social media manager share: one ask of the box, the send of an export
 * file in pieces, and the small words of sizes, places and countries.
 */
import { csrfFetch } from './csrf.js';

/** The answer of the box, or an Error with `message`, `status`, `problems` and `data`. */
export async function ask(url, method = 'GET', body = null) {
    const form = typeof FormData !== 'undefined' && body instanceof FormData;
    const r = await csrfFetch(url, {
        method,
        headers: body !== null && !form ? { Accept: 'application/json', 'Content-Type': 'application/json' } : { Accept: 'application/json' },
        ...(body !== null ? { body: form ? body : JSON.stringify(body) } : {}),
    });
    const data = await r.json().catch(() => ({}));
    if (!r.ok) {
        throw Object.assign(new Error(data.message || ''), { status: r.status, problems: data.problems || [], data });
    }
    return data;
}

/** The address with the values that are set. */
export function withQuery(url, values = {}) {
    const q = Object.entries(values).filter(([, v]) => v !== null && v !== undefined && v !== '').map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join('&');
    return q ? `${url}?${q}` : url;
}

/**
 * Sends an export file from the byte the box waits for. A lost connection is tried again a few times;
 * after that the same file goes on from the same byte when the person sends it again.
 *
 * `row` is the upload the box opened. `stopped()` ends the send between two pieces.
 */
export async function sendFile(file, row, { onRow = () => {}, stopped = () => false, tries = 4, wait = (n) => new Promise((ok) => setTimeout(ok, 1000 * 2 ** n)) } = {}) {
    let now = row;
    let failed = 0;
    while (now.state === 'open' && !stopped()) {
        const from = now.received_bytes;
        const form = new FormData();
        form.append('offset', String(from));
        form.append('piece', file.slice(from, from + now.piece_bytes), 'piece');
        try {
            now = await ask(`/posts/archive/uploads/${now.id}/pieces`, 'POST', form);
            failed = 0;
        } catch (e) {
            // The box names the byte it waits for: the send goes on from there.
            if (e.status === 409 && Number.isInteger(e.data?.expected) && e.data.expected !== from) {
                now = { ...now, received_bytes: e.data.expected };
            } else if ((e.status === undefined || e.status >= 500 || e.status === 429) && failed < tries) {
                await wait(failed++);
            } else {
                throw e;
            }
        }
        onRow(now);
    }
    return now;
}

export const percent = (row) => (row.total_bytes > 0 ? Math.min(100, Math.floor((row.received_bytes / row.total_bytes) * 100)) : 0);

/** A size in the units of the reader's language. */
export function sizeText(bytes, locale) {
    const units = ['byte', 'kilobyte', 'megabyte', 'gigabyte', 'terabyte'];
    let n = Number(bytes) || 0, i = 0;
    while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
    return new Intl.NumberFormat(locale === 'en-XA' ? 'en' : locale, { style: 'unit', unit: units[i], maximumFractionDigits: n < 10 && i > 0 ? 1 : 0 }).format(n);
}

/** Every country, [{ code, name }], by its name in the language of the reader. */
export function countries(locale) {
    const lang = locale === 'en-XA' ? 'en' : locale;
    const names = new Intl.DisplayNames([lang], { type: 'region', fallback: 'none' });
    const none = ['EU', 'EZ', 'UN', 'QO', 'XA', 'XB', 'ZZ'];
    const out = [];
    for (let a = 65; a < 91; a++) {
        for (let b = 65; b < 91; b++) {
            const code = String.fromCharCode(a, b);
            // An old code (DD) stands for the code of today (DE), so it is left out.
            const name = none.includes(code) || new Intl.Locale(`und-${code}`).region !== code || Intl.getCanonicalLocales(`und-${code}`)[0] !== `und-${code}` ? null : names.of(code);
            if (name) out.push({ code, name });
        }
    }
    return out.sort((x, y) => x.name.localeCompare(y.name, lang));
}

/** The names of codes in the language of the reader. */
export function countryNames(codes, locale) {
    const names = new Intl.DisplayNames([locale === 'en-XA' ? 'en' : locale], { type: 'region' });
    return (codes || []).map((c) => names.of(c) || c);
}

/** A time of the box for an <input type="datetime-local">, in the time of the reader, and back. */
export function localInput(iso) {
    const d = iso ? new Date(iso) : null;
    if (!d || Number.isNaN(d.getTime())) return '';
    return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
}
export const isoFromLocal = (v) => (v ? new Date(v).toISOString() : null);

/**
 * Where each service gives the export file of a person: the page of the service, and the form the box
 * reads. The steps in words are c_outsocial.get_<platform>_1 to _3.
 */
export const EXPORT_PAGES = Object.freeze({
    facebook: 'https://accountscenter.facebook.com/info_and_permissions/dyi',
    instagram: 'https://accountscenter.instagram.com/info_and_permissions/dyi',
    tiktok: 'https://www.tiktok.com/setting/download-your-data',
    youtube: 'https://takeout.google.com/',
    linkedin: 'https://www.linkedin.com/mypreferences/d/download-my-data',
    x: 'https://x.com/settings/download_your_data',
    discord: 'https://discord.com/app',
});

export const PLATFORM_NAMES = Object.freeze({ facebook: 'Facebook', instagram: 'Instagram', tiktok: 'TikTok', youtube: 'YouTube', linkedin: 'LinkedIn', x: 'X', discord: 'Discord', mastodon: 'Mastodon', bluesky: 'Bluesky', pinterest: 'Pinterest', reddit: 'Reddit', threads: 'Threads', telegram: 'Telegram', twitch: 'Twitch' });
export const platformName = (key) => PLATFORM_NAMES[key] || String(key || '').replace(/^./, (c) => c.toUpperCase());
