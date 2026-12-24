/* The installed app in the language of the person: the app list of the phone (manifest), the offline
   page and the fallback words of a notification.

   The words are the catalogue c_installedapp.json. The English files a browser reads with no language
   file (public/manifest.webmanifest, public/app-offline.html, public/sw.js) are the templates: each
   English text in them is a text of the catalogue (tests/js/installedAppText.test.mjs), and it is
   replaced by the text of the language. bundle_locales.mjs calls this at every build and writes:

     public/i18n/app/manifest.<code>.json   resources/views/app.blade.php links it
     public/i18n/app/<code>.json            the worker keeps the one of the person on the device:
                                            { lang, dir, offline (the page), push (the words) }

   A text with no translation stays English. A language with no catalogue file gets the English words
   under its name, so the worker never keeps the words of a language the person left; the app list of
   the phone is then the English one. */
import { existsSync, mkdirSync, readdirSync, readFileSync, unlinkSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { LOCALES } from '../../resources/js/i18n/locales.generated.js';

export const APP_NAMESPACE = 'c_installedapp';
const MANIFEST_KEYS = ['name', 'short_name', 'description'];
/** The text without the vue-i18n quoting of special characters. */
const plain = (text) => String(text).replace(/\{'([^']*)'\}/g, '$1');
const html = (text) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/** english text => text of the language, for every text the language has. */
function wordMap(english, own) {
    const map = new Map();
    for (const [key, text] of Object.entries(english)) {
        const got = typeof own[key] === 'string' && own[key].trim() !== '' ? own[key] : text;
        map.set(plain(text), plain(got));
    }
    return map;
}

export function manifestFor(template, code, dir, words) {
    const say = (text) => words.get(text) ?? text;
    const out = { ...template, lang: code, dir };
    for (const key of MANIFEST_KEYS) out[key] = say(template[key]);
    out.shortcuts = template.shortcuts.map((s) => ({ ...s, name: say(s.name), ...(s.short_name ? { short_name: say(s.short_name) } : {}) }));
    return out;
}

/** The offline page. A text is what stands between two tags, or a quoted text of its script. */
export function offlineFor(template, code, dir, words) {
    let page = template.replace(/<html lang="en"[^>]*>/, () => `<html lang="${code}" dir="${dir}">`);
    page = page.replace(/<title>([^<]*)<\/title>/, (_, title) => `<title>${title.split(' · ').map((part) => html(words.get(part) ?? part)).join(' · ')}</title>`);
    page = page.replace(/>([^<>{}]*[A-Za-z][^<>{}]*)</g, (all, text) => (words.has(text) ? `>${html(words.get(text))}<` : all));
    // In the script the text is a JSON string, with no "<" that could end the script.
    return page.replace(/textContent = '([^']*)'/g, (all, text) => (words.has(text) ? `textContent = ${JSON.stringify(words.get(text)).replace(/</g, '\\u003c')}` : all));
}

export function appFilesFor(code, { localesDir, publicDir }) {
    const read = (c) => {
        const path = join(localesDir, c, `${APP_NAMESPACE}.json`);
        return existsSync(path) ? JSON.parse(readFileSync(path, 'utf8')) : null;
    };
    const own = read(code);
    const english = read('en');
    if (!english) return null;
    if (!own) return { [`${code}.json`]: appFilesFor('en', { localesDir, publicDir })['en.json'] };
    const dir = LOCALES.find((l) => l.code === code)?.dir || 'ltr';
    const words = wordMap(english, own);
    const template = (name) => readFileSync(join(publicDir, name), 'utf8');
    return {
        [`manifest.${code}.json`]: `${JSON.stringify(manifestFor(JSON.parse(template('manifest.webmanifest')), code, dir, words))}\n`,
        [`${code}.json`]: `${JSON.stringify({
            lang: code,
            dir,
            offline: offlineFor(template('app-offline.html'), code, dir, words),
            push: Object.fromEntries(['push_update', 'push_open_call', 'push_not_now'].map((key) => [key.slice(5), words.get(plain(english[key]))]).concat([['app', words.get(plain(english.app_name))]])),
        })}\n`,
    };
}

export function writeAppFiles(codes, { localesDir, publicDir, outDir }) {
    const target = join(outDir, 'app');
    mkdirSync(target, { recursive: true });
    const keep = new Set();
    for (const code of codes) {
        for (const [name, text] of Object.entries(appFilesFor(code, { localesDir, publicDir }) || {})) {
            keep.add(name);
            const path = join(target, name);
            if (!existsSync(path) || readFileSync(path, 'utf8') !== text) writeFileSync(path, text, 'utf8');
        }
    }
    for (const name of readdirSync(target)) if (name.endsWith('.json') && !keep.has(name)) unlinkSync(join(target, name));
    return keep.size;
}
