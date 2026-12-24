#!/usr/bin/env node
/* ============================================================================
   CGA — scripts/i18n/unused_keys.mjs
   Finds the English texts of the pages that no code can reach. Each such text is
   translated into every language for nothing.

   A page can only ask for a text by its whole key, or by a key that the code puts
   together. The second way needs the start of the key in the code: the namespace,
   with or without a group. A text is dead only when no file holds either.
   In doubt a text is alive.

     1. page_keys.mjs, readTest: a page asks for the key, or a built key starts (and
        ends) like it.
     2. The whole key stands in a file of the repository that is not a test, a
        mockup, a planning document or a catalogue. JSON, SQL, HTML, CSS, shell and
        the content files count too (flow definitions, connector recipes, lessons).
     3. The code holds a start of the key that is more than its namespace or its
        group: 'c_x.kind_' + id.
     4. The code holds the namespace or the group ('c_x.' + key, 'c_x.group.' + key,
        "catalogue": "c_flow_x"), and the rest of the key is named somewhere: as a
        word, as a start ('step_' + n), or as a word without its end (key + 'Hint').
        A rest of one common word counts when the file also names the namespace.
     5. The code holds the namespace and a fixed part after the open part:
        'c_x.' + slug + '_title', 'c_x.' + group + '_' + id. Every key like that counts.
     6. The catalogues of WHOLE, which code walks from the first text to the last.

   A test is no reader. The few dead texts that a test still names stand in KEPT.

   Usage:
     node scripts/i18n/unused_keys.mjs               # the number per namespace; exit 1 when one is there
     node scripts/i18n/unused_keys.mjs --list        # every dead key with its text
     node scripts/i18n/unused_keys.mjs --sample 60   # so many dead keys, taken at random
     node scripts/i18n/unused_keys.mjs --delete      # take them out of the English catalogues
   After --delete: node scripts/i18n/drop_orphans.mjs and node scripts/i18n/awaiting.mjs.
   The pin is tests/js/i18nUnusedKeys.test.mjs.
   ============================================================================ */
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { takeOut } from './drop_orphans.mjs';
import { englishKeys, readTest } from './page_keys.mjs';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
const I18N = join(ROOT, 'resources', 'js', 'i18n');
const EN = join(I18N, 'locales', 'en');
const ROOT_FILE = join(I18N, 'en.json');

/* Folders that read no text of a page: tests, pictures of the design, the catalogues, built files. */
const SKIP = new Set(['node_modules', 'vendor', 'storage', 'tests', 'mockups', 'lang', '__pycache__', 'good_maps', 'baseline', 'audits', 'archive', 'architecture', 'operations', 'extracted',
    'docs/plans/ui', 'docs/i18n', 'public/build', 'public/i18n', 'resources/js/i18n', 'scripts/i18n', 'resources/fonts']);
const TEXT = /\.(vue|m?js|cjs|php|py|sh|ps1|ya?ml|md|json|jsonl|sql|html|css|env|conf|xml|txt|tsv|inc|cfg|webmanifest)$/;
/* The scripts of this folder that hand a text of the pages to something else. */
const READERS = ['installed_app.mjs', 'installer_text.mjs', 'spoken_lists.mjs', 'reference_names.mjs'];

function files(dir = '') {
    return readdirSync(join(ROOT, dir), { withFileTypes: true }).flatMap((e) => {
        const path = dir ? `${dir}/${e.name}` : e.name;
        if (e.name.startsWith('.') || SKIP.has(e.name) || SKIP.has(path)) return [];
        if (e.isDirectory()) return files(path);
        return TEXT.test(e.name) && !/^(package-lock|composer)\b/.test(e.name) ? [path] : [];
    });
}

/* The catalogues that code reads whole, or by a key that no file shows. */
export const WHOLE = new Map([
    ['c_achievements', 'the title of an award gives its key (lib/achievementTitle.js)'],
    ['c_installedapp', 'installed_app.mjs looks up every text by its English sentence'],
    ['c_installer', 'installer_text.mjs writes every text to scripts/install/setup_text.<code>.env'],
    ['c_learn', 'c_education.learn.* of a stored lesson reads it (i18n/index.js)'],
    ['c_setuphelp', 'lib/setupHelp.json gives only the number of steps (Pages/Help/Setup.vue)'],
    ['c_spoken', 'the voice lists are read by kind (CommandWords.php, spoken_lists.mjs)'],
    ['flows', 'the English sentence gives the key (LearnFlyout.vue); extract_flows.mjs writes the catalogue'],
]);

/* Dead texts that stay, because a test asks for them by name. Remove the row when the test goes. */
export const KEPT = new Map([
    ['c_civic_frame.ra_pd_ballot_body', 'tests/Feature/ReferendumVotesCastTest.php'],
    ['c_gap_shell_operator.app_shell.settings', 'tests/js/i18nWiring2_fix_guest_locale.test.mjs'],
    ['c_system.translations.pkg_request_locale', 'tests/js/i18nWiring2_w0446_language_packages.test.mjs'],
]);

/* Files that list the namespaces to describe them, and read no text. */
const LISTS = new Set(['app/Services/I18n/LanguagePackageCatalog.php']);

/** Every word of the repository that can be a key, a part of a key, or its start. */
function corpus(spaces) {
    const words = new Set(); // 'c_x.group.key', 'group.key', 'key'
    const starts = new Set(); // 'c_x.kind_', 'lrn_', 'status-': the code adds the rest
    const ends = new Set(); // 'Hint', '_say': the code adds it
    const helpers = new Set(); // 'c_x.', 'c_x.group.': the code adds the key
    const shapes = []; // [start, fixed part after the open part]
    const machines = new Set(); // machine="case"
    const inFile = []; // the words of each file, for the common words
    for (const path of [...files(), ...READERS.map((f) => `scripts/i18n/${f}`)]) {
        const source = readFileSync(join(ROOT, path), 'utf8');
        const own = new Set();
        for (const [w] of source.matchAll(/[A-Za-z0-9_][\w·-]*(?:\.[\w·-]+)*[.]?/g)) {
            const word = w.replace(/\.$/, '');
            own.add(word);
            words.add(word);
            if (/[_.-]$/.test(w) && w.length > 2) starts.add(w);
        }
        for (const m of source.matchAll(/['"`]([._-]?[A-Za-z0-9_.-]{1,30})['"`]|\}([._-]?[A-Za-z0-9_.-]{1,30})[`"]/g)) if (/^[._A-Z-]/.test(m[1] ?? m[2])) ends.add(m[1] ?? m[2]);
        for (const m of source.matchAll(/machine="(\w+)"/g)) machines.add(m[1]);
        inFile.push(own);
        if (LISTS.has(path)) continue;
        // 'c_x.' + key, `c_x.group.${key}`, "c_x.{$key}", "catalogue": "c_x"
        for (const m of source.matchAll(/['"`]([a-z][\w]*)((?:\.[\w-]+)*)(\.?)(?=(['"`]|\$\{|\{\$|%s))/g)) {
            if (!spaces.has(m[1])) continue;
            const [, ns, group, dot, next] = m;
            if (!dot && !/['"`]/.test(next)) continue; // `c_x.kind${id}` is a start, not a helper
            // 'system' alone is a common word, and "legislature.{$id}.mass_halt" in PHP is no text. The server names c_ keys only.
            if (!ns.startsWith('c_') && ((!dot && !group) || !path.startsWith('resources/js/'))) continue;
            helpers.add(ns + group + '.');
        }
        for (const m of source.matchAll(/['"`]((?:[a-z]\w*)\.[\w.-]*)(?:['"]\s*[+.]\s*[^'"`;]{1,80}?[+.]\s*['"]|\$?\{[^}'"`]{1,60}\})([\w.-]{1,40})/g)) {
            if (spaces.has(m[1].split('.')[0])) shapes.push([m[1], m[2]]);
        }
    }
    return { words, starts, ends, inFile, helpers, shapes, machines };
}

/** Tells for a key "<namespace>.<key>" what can read it: a word for the way, or null for a dead text. */
export function aliveTest(keys = englishKeys()) {
    const read = readTest(keys);
    const { words, starts, ends, inFile, helpers, shapes, machines } = corpus(new Set([...keys].map((k) => k.split('.')[0])));
    const spaces = new Map(); // namespace -> every word of the files that name it
    const near = (ns) => {
        if (!spaces.has(ns)) {
            const all = new Set();
            for (const own of inFile) if ([...own].some((w) => w === ns || w.startsWith(ns + '.'))) for (const w of own) all.add(w);
            spaces.set(ns, all);
        }
        return spaces.get(ns);
    };
    const common = (w) => !/[._-]|[a-z][A-Z]/.test(w);
    const named = (text) => {
        if (words.has(text)) return true;
        for (let i = text.length - 1; i > 0; i--) if (ends.has(text.slice(i)) && words.has(text.slice(0, i))) return true;
        return false;
    };
    const begun = (text) => [...text].some((c, i) => i > 1 && /[_.-]/.test(c) && starts.has(text.slice(0, i + 1)));
    return (key) => {
        const ns = key.slice(0, key.indexOf('.'));
        if (WHOLE.has(ns)) return 'whole catalogue';
        // The machine of a state strip is written in the page: <StateStrip machine="case">.
        if (ns === 'c_states') return machines.has(key.split('.')[1]) || words.has(key) ? 'state' : null;
        if (read(key)) return 'page_keys';
        if (named(key)) return 'whole key';
        for (let i = ns.length + 2; i < key.length; i++) {
            const start = key.slice(0, i);
            if (/[_-]$/.test(start) && starts.has(start)) return 'start';
        }
        if (shapes.some(([a, b]) => key.startsWith(a) && key.slice(a.length + 1).includes(b))) return 'shape';
        for (let i = ns.length; i < key.length; i++) {
            if (key[i] !== '.' || !helpers.has(key.slice(0, i + 1))) continue;
            const rest = key.slice(i + 1);
            if (common(rest) ? near(ns).has(rest) : named(rest)) return 'short key';
            if (begun(rest)) return 'short start';
        }
        return null;
    };
}

/** The dead keys: "<namespace>.<key>", or the path of a key of en.json. */
export function unusedKeys(keys = englishKeys()) {
    const why = aliveTest(keys);
    return [...keys].filter((k) => !KEPT.has(k) && why(k) === null);
}

const texts = new Map();
const load = (path) => texts.get(path) ?? texts.set(path, JSON.parse(readFileSync(path, 'utf8'))).get(path);
/** Where the text of a key stands: { file, ns, short }. */
export function placeOf(key) {
    const at = key.indexOf('.');
    const ns = key.slice(0, at);
    const file = join(EN, `${ns}.json`);
    if (at > 0 && existsSync(file) && key.slice(at + 1) in load(file)) return { file, ns, short: key.slice(at + 1) };
    return { file: ROOT_FILE, ns: '_root', short: key };
}

export function englishText(key) {
    const { file, ns, short } = placeOf(key);
    return ns === '_root' ? short.split('.').reduce((o, k) => o?.[k], load(file)) : load(file)[short];
}

/** Takes keys out of the English catalogues, with their records. */
export function deleteEnglish(dead) {
    const rows = new Map();
    for (const { file, ns, short } of dead.map(placeOf)) (rows.get(file) ?? rows.set(file, { ns, keys: [] }).get(file)).keys.push(short);
    for (const [file, { ns, keys }] of rows) {
        takeOut({ file, meta: join(I18N, 'meta', 'en', `${ns}.json`), marks: join(I18N, 'source', 'en', `${ns}.txt`) }, keys);
    }
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
    const dead = unusedKeys();
    const arg = (n) => process.argv.includes(n);
    if (arg('--list')) for (const k of dead) console.log(`${k}\t${englishText(k)}`);
    if (arg('--sample')) {
        const pick = [...dead].sort(() => Math.random() - 0.5).slice(0, Number(process.argv[process.argv.indexOf('--sample') + 1]) || 60);
        for (const k of pick) console.log(`${k}\t${englishText(k)}`);
    }
    const rows = new Map();
    for (const k of dead) {
        const { ns } = placeOf(k);
        const row = rows.get(ns) ?? rows.set(ns, { texts: 0, chars: 0 }).get(ns);
        row.texts++;
        row.chars += String(englishText(k)).length;
    }
    const sum = [...rows.values()].reduce((a, r) => ({ texts: a.texts + r.texts, chars: a.chars + r.chars }), { texts: 0, chars: 0 });
    for (const [ns, r] of [...rows].sort((a, b) => b[1].texts - a[1].texts)) console.log(`${ns}: ${r.texts} texts, ${r.chars} characters`);
    if (arg('--delete')) deleteEnglish(dead);
    console.log(`${sum.texts} texts, ${sum.chars} characters that no code reads${arg('--delete') ? ', deleted. Now run drop_orphans.mjs and awaiting.mjs' : ''}.`);
    process.exit(dead.length && !arg('--delete') && !arg('--sample') ? 1 : 0);
}
