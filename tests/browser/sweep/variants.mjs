// @ts-check
// What one run of the sweep opens. Each variant is one load of the page. The looks (theme, contrast,
// text size) and the second width change in the open page, so they cost no load.
export const PHONE = { width: 320, height: 640 };
export const DESKTOP = { width: 1440, height: 900 };
export const TV = { width: 1920, height: 1080 };
export const CAR = { width: 1024, height: 600 };

/** lang = the locale the page takes; pseudo = the test language of the word list; real = the word list as it stands; device = the kind of screen that a person chose on it (lib/deviceMode.js). */
export const VARIANTS = {
    desktop: { at: DESKTOP, theme: 'dark', lang: 'en', dir: 'ltr' },
    phone: { at: PHONE, theme: 'light', lang: 'en', dir: 'ltr' },
    tv: { at: TV, theme: 'dark', lang: 'en', dir: 'ltr', device: 'tv' },
    car: { at: CAR, theme: 'dark', lang: 'en', dir: 'ltr', device: 'car' },
    'en-XA': { at: PHONE, theme: 'light', lang: 'en', dir: 'ltr', pseudo: 'en-XA' },
    rtl: { at: PHONE, theme: 'light', lang: 'ar', dir: 'rtl', pseudo: 'rtl' },
    long: { at: PHONE, theme: 'light', lang: 'de', dir: 'ltr', pseudo: 'long' },
    wide: { at: PHONE, theme: 'light', lang: 'zh-Hans', dir: 'ltr', pseudo: 'wide' },
    ar: { at: PHONE, theme: 'light', lang: 'ar', dir: 'rtl', real: true },
    de: { at: PHONE, theme: 'light', lang: 'de', dir: 'ltr', real: true },
    'zh-Hans': { at: PHONE, theme: 'light', lang: 'zh-Hans', dir: 'ltr', real: true },
};
export const ALL = Object.keys(VARIANTS);
/** A page that a guest reads gets every variant as a guest. Signed in it gets these: the frame and the actions differ. */
export const SIGNED_AGAIN = ['desktop', 'phone', 'en-XA'];

/**
 * The pages that the real languages run on, unless all are asked for: the first page of each part of
 * the app (the folder of its component) and then every fifth one. The test languages rtl, long and wide
 * hold the same three questions for every page; the real word lists are old and get new texts in batch 1.
 */
export function realSample(list) {
    const seen = new Map();
    const out = new Set();
    for (const r of list.routes) {
        const part = (r.components[0] || r.uri.split('/')[1] || '').split('/')[0];
        for (const p of r.pages) {
            const at = seen.get(part) || 0;
            if (at % 5 === 0) out.add(p.url);
            seen.set(part, at + 1);
        }
    }
    return out;
}

/** The units of work of one page list: address, session, variant. Sorted, so a slice is the same on each run. */
export function units(list, { sessions = ['guest', 'signed'], variants: asked = ALL, real = 'sample' } = {}) {
    const out = [];
    const sample = realSample(list);
    for (const r of list.routes) {
        for (const p of r.pages) {
            const variants = asked.filter((v) => !VARIANTS[v].real || real === 'all' || sample.has(p.url));
            // A page that explains a closed door or a stopped program answers 403 or 503 on purpose. Its route has no parameter.
            const says = p.answer >= 400 && !r.uri.includes('{') && (r.components || []).some((c) => c.includes('.')) ? { says: p.answer } : {};
            const base = { url: p.url, uri: r.uri, components: r.components, ...says };
            if (r.access === 'guest') {
                if (sessions.includes('guest')) for (const v of variants) out.push({ ...base, session: 'guest', variant: v });
                if (sessions.includes('signed')) for (const v of variants) if (SIGNED_AGAIN.includes(v)) out.push({ ...base, session: 'signed', variant: v });
            } else {
                if (sessions.includes('guest')) out.push({ ...base, session: 'guest', variant: 'sign-in' });
                if (sessions.includes('signed')) for (const v of variants) out.push({ ...base, session: 'signed', variant: v });
            }
        }
    }
    return out;
}

/** Slice i of n, by page: all units of one address go to the same slice. */
export function slice(list, i, n) {
    const pages = [...new Set(list.map((u) => u.url))];
    const mine = new Set(pages.filter((_, at) => at % n === i - 1));
    return list.filter((u) => mine.has(u.url));
}

export const fileOf = (u) => `${u.url.replace(/^\//, '').replace(/[^A-Za-z0-9.-]+/g, '_') || 'home'}__${u.session}__${u.variant}.json`;
