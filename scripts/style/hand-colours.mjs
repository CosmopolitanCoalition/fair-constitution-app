// Lists every colour that is written by hand in the files under the given folders.
//
// A hand-written colour is a hex value (#fff, #643264), an rgb(), rgba(), hsl(),
// hsla(), hwb(), lab(), lch(), oklab() or oklch() call with numbers inside, or a
// named colour (white, black, red, ...) used as a value in a style block, an
// inline style, or a style object in a script.
//
// These are not hand-written colours, so they are not listed:
//   var(--token) and color-mix() over tokens, transparent, currentColor,
//   inherit, none, and a colour function whose channels come from a token,
//   for example rgb(from var(--x) r g b / .5).
// Comments are skipped. A hex value inside an HTML entity (&#123;) is skipped.
//
// Run:  node scripts/style/hand-colours.mjs resources/js/Pages/Civic resources/js/Components/Shell
//       node scripts/style/hand-colours.mjs --summary <folders>   (one count per folder)
//       node scripts/style/hand-colours.mjs --json <folders>      (machine form)
// With no folder it scans resources/js.
// The test tests/js/styleHandColours.test.mjs imports scanHandColours().

import { readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const EXTENSIONS = ['.vue', '.js', '.mjs', '.ts', '.css'];

// The named colours a person is likely to type. The full CSS list holds words
// such as "tan" and "linen" that are also plain words, so it is not used.
const NAMED = [
    'white', 'black', 'red', 'green', 'blue', 'yellow', 'orange', 'purple', 'pink', 'gray', 'grey',
    'silver', 'gold', 'navy', 'teal', 'maroon', 'olive', 'lime', 'aqua', 'cyan', 'magenta', 'fuchsia',
    'brown', 'crimson', 'indigo', 'violet', 'coral', 'salmon', 'tomato', 'khaki', 'orchid', 'plum',
    'turquoise', 'beige', 'ivory', 'lavender', 'darkred', 'darkgreen', 'darkblue', 'darkgray',
    'darkgrey', 'lightgray', 'lightgrey', 'lightblue', 'lightgreen', 'dimgray', 'dimgrey',
    'whitesmoke', 'gainsboro', 'slategray', 'slategrey', 'steelblue', 'royalblue', 'dodgerblue',
    'firebrick', 'goldenrod', 'seagreen', 'limegreen', 'orangered', 'hotpink', 'rebeccapurple',
];

// CSS properties whose value can hold a colour. A named colour counts only
// as the value of one of these, so the word "white" in a sentence is not listed.
const COLOUR_PROPS = [
    'color', 'background', 'background-color', 'background-image', 'border', 'border-color',
    'border-top', 'border-right', 'border-bottom', 'border-left', 'border-top-color',
    'border-right-color', 'border-bottom-color', 'border-left-color', 'border-inline',
    'border-inline-start', 'border-inline-end', 'border-block', 'border-block-start',
    'border-block-end', 'border-inline-color', 'border-block-color', 'border-inline-start-color',
    'border-inline-end-color', 'outline', 'outline-color', 'box-shadow', 'text-shadow', 'fill',
    'stroke', 'caret-color', 'accent-color', 'text-decoration', 'text-decoration-color',
    'column-rule', 'column-rule-color', 'stop-color', 'flood-color', 'filter', 'scrollbar-color',
];
// The same properties as a script writes them in a style object: backgroundColor, borderColor.
const camel = (name) => name.replace(/-([a-z])/g, (_, c) => c.toUpperCase());
const PROP_NAMES = [...new Set([...COLOUR_PROPS, ...COLOUR_PROPS.map(camel)])];

const hexRe = /(?<![&\w])#(?:[0-9a-fA-F]{8}|[0-9a-fA-F]{6}|[0-9a-fA-F]{3,4})(?![\w-])/g;
const funcRe = /\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch)\(\s*[^()]*\)/g;
const propRe = new RegExp(`(?<![\\w-])['"]?(${PROP_NAMES.join('|')})['"]?\\s*:\\s*([^;{}\\n]+)`, 'g');
const namedRe = new RegExp(`(?<![\\w-#.$])(${NAMED.join('|')})(?![\\w-(])`, 'gi');
// A hex value is 3, 4, 6 or 8 digits. An SVG id such as url(#a1b) is not a colour.
const urlRefRe = /url\(\s*['"]?#[^)]*\)/g;

// Replaces every comment with spaces, so line and column numbers stay true.
function blankComments(text) {
    const blank = (m) => m.replace(/[^\n]/g, ' ');
    return text
        .replace(/<!--[\s\S]*?-->/g, blank)
        .replace(/\/\*[\s\S]*?\*\//g, blank)
        // A line comment starts the line or follows a space. A colon before // is a web address.
        .replace(/(^|[\s;{}(,])\/\/[^\n]*/g, (m, lead) => lead + blank(m.slice(lead.length)));
}

function lineOf(text, index) {
    let line = 1;
    for (let i = 0; i < index; i += 1) if (text.charCodeAt(i) === 10) line += 1;
    return line;
}

// Returns the hand-written colours of one file's text: [{ line, value }].
export function findHandColours(source) {
    const text = blankComments(source).replace(urlRefRe, (m) => m.replace(/[^\n]/g, ' '));
    const found = [];
    const taken = new Set();
    const add = (index, value) => {
        if (taken.has(index)) return;
        taken.add(index);
        found.push({ line: lineOf(text, index), value: value.replace(/\s+/g, ' ') });
    };
    let m;
    hexRe.lastIndex = 0;
    while ((m = hexRe.exec(text))) add(m.index, m[0]);
    funcRe.lastIndex = 0;
    while ((m = funcRe.exec(text))) {
        // Channels that come from a token (var(...) or the "from" form) are not written by hand.
        if (/var\(|\bfrom\b/.test(m[0])) continue;
        if (!/\d/.test(m[0])) continue;
        add(m.index, m[0]);
    }
    propRe.lastIndex = 0;
    while ((m = propRe.exec(text))) {
        const value = m[2];
        const start = m.index + m[0].length - value.length;
        namedRe.lastIndex = 0;
        let n;
        while ((n = namedRe.exec(value))) add(start + n.index, n[1].toLowerCase());
    }
    found.sort((a, b) => a.line - b.line);
    return found;
}

function walk(dir, out) {
    let names;
    try { names = readdirSync(dir); } catch { return out; }
    for (const name of names.sort()) {
        const full = join(dir, name);
        const info = statSync(full);
        if (info.isDirectory()) walk(full, out);
        else if (EXTENSIONS.some((ext) => name.endsWith(ext))) out.push(full);
    }
    return out;
}

// Scans the folders (paths from the repo root) and returns one row per file
// that holds a hand-written colour: { file, folder, colours: [{ line, value }] }.
export function scanHandColours(folders, root = ROOT) {
    const rows = [];
    const seen = new Set();
    for (const folder of folders) {
        const base = join(root, folder);
        let files;
        try { files = statSync(base).isDirectory() ? walk(base, []) : [base]; } catch { files = []; }
        for (const file of files) {
            const rel = relative(root, file).replace(/\\/g, '/');
            if (seen.has(rel)) continue;
            seen.add(rel);
            const colours = findHandColours(readFileSync(file, 'utf8'));
            if (colours.length) rows.push({ file: rel, folder: folder.replace(/\\/g, '/').replace(/\/$/, ''), colours });
        }
    }
    return rows;
}

// One count per folder, in the order the folders were given.
export function countByFolder(rows, folders) {
    const counts = new Map(folders.map((f) => [f.replace(/\\/g, '/').replace(/\/$/, ''), 0]));
    for (const row of rows) counts.set(row.folder, (counts.get(row.folder) ?? 0) + row.colours.length);
    return counts;
}

const isMain = process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url);
if (isMain) {
    const args = process.argv.slice(2);
    const flags = args.filter((a) => a.startsWith('--'));
    const folders = args.filter((a) => !a.startsWith('--'));
    if (!folders.length) folders.push('resources/js');
    const rows = scanHandColours(folders);
    const total = rows.reduce((sum, row) => sum + row.colours.length, 0);
    if (flags.includes('--json')) {
        console.log(JSON.stringify(rows, null, 2));
    } else if (flags.includes('--summary')) {
        for (const [folder, count] of countByFolder(rows, folders)) console.log(`${String(count).padStart(5)}  ${folder}`);
        console.log(`${String(total).padStart(5)}  total`);
    } else {
        for (const row of rows) {
            console.log(`${row.file}  (${row.colours.length})`);
            for (const c of row.colours) console.log(`    ${String(c.line).padStart(5)}  ${c.value}`);
        }
        console.log(`${total} hand-written colour${total === 1 ? '' : 's'} in ${rows.length} file${rows.length === 1 ? '' : 's'}.`);
    }
    process.exit(0);
}
