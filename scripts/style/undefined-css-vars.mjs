// Lists every CSS variable that is read with var(--name) and is defined nowhere.
//
// A name counts as defined when any file under resources/ sets it: a
// `--name: value` declaration in a stylesheet or a style block, an inline
// style binding ('--name': value), or a setProperty('--name', ...) call.
// A read that carries its own fallback, var(--name, value), still counts as a
// read: the fallback hides a missing token, it does not define one.
//
// Run:  node scripts/style/undefined-css-vars.mjs          (prints the list)
//       node scripts/style/undefined-css-vars.mjs --json   (machine form)
// The test tests/js/styleUndefinedVars.test.mjs imports scanUndefinedVars().

import { readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const SCAN_DIRS = ['resources/css', 'resources/js', 'resources/views'];
const EXTENSIONS = ['.css', '.vue', '.js', '.mjs', '.ts', '.php'];

// Names that the browser or a library sets at run time, so no file defines them.
// --tw-*  Tailwind sets these inside its own generated utilities.
const RUNTIME_PREFIXES = ['--tw-'];

// Names that one element sets on itself to steer a rule, each read with a
// fallback. A root definition would switch the fallback off, so they stay out.
// --klass  the colour of one class card (components-v2.css .class-card).
// --d      the depth bar width of one exchange row (components-v2.css .ex-row).
export const PER_ELEMENT = ['--klass', '--d'];

// Files that are not part of the app's own style set.
// welcome.blade.php is the framework's stock page with a compiled sheet inside.
const SKIP_FILES = ['resources/views/welcome.blade.php'];

function walk(dir, out) {
    let names;
    try { names = readdirSync(dir); } catch { return out; }
    for (const name of names) {
        const full = join(dir, name);
        const info = statSync(full);
        if (info.isDirectory()) walk(full, out);
        else if (EXTENSIONS.some((ext) => name.endsWith(ext))) out.push(full);
    }
    return out;
}

export function scanUndefinedVars(root = ROOT) {
    const files = SCAN_DIRS.flatMap((dir) => walk(join(root, dir), []));
    const defined = new Set();
    const uses = new Map(); // name -> Set of files

    const useRe = /var\(\s*(--[A-Za-z0-9_-]+)/g;
    // A declaration: the name at the start of a declaration slot, then a colon.
    const declRe = /(?:^|[;{\s"'`(,])(--[A-Za-z0-9_-]+)\s*['"`]?\s*:/g;
    const setRe = /setProperty\(\s*['"`](--[A-Za-z0-9_-]+)['"`]/g;
    // Tailwind @theme and @property blocks also declare names.
    const propRe = /@property\s+(--[A-Za-z0-9_-]+)/g;

    for (const file of files) {
        const rel = relative(root, file).replace(/\\/g, '/');
        if (SKIP_FILES.includes(rel)) continue;
        const text = readFileSync(file, 'utf8');
        let m;
        while ((m = declRe.exec(text))) defined.add(m[1]);
        while ((m = setRe.exec(text))) defined.add(m[1]);
        while ((m = propRe.exec(text))) defined.add(m[1]);
        while ((m = useRe.exec(text))) {
            if (!uses.has(m[1])) uses.set(m[1], new Set());
            uses.get(m[1]).add(rel);
        }
    }

    const undefinedVars = [];
    for (const [name, where] of uses) {
        if (defined.has(name)) continue;
        if (RUNTIME_PREFIXES.some((p) => name.startsWith(p))) continue;
        if (PER_ELEMENT.includes(name)) continue;
        undefinedVars.push({ name, files: [...where].sort() });
    }
    undefinedVars.sort((a, b) => b.files.length - a.files.length || a.name.localeCompare(b.name));
    return undefinedVars;
}

const isMain = process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url);
if (isMain) {
    const list = scanUndefinedVars();
    if (process.argv.includes('--json')) {
        console.log(JSON.stringify(list, null, 2));
    } else {
        for (const row of list) {
            console.log(`${row.name}  (${row.files.length} file${row.files.length === 1 ? '' : 's'})`);
            if (process.argv.includes('--files')) for (const f of row.files) console.log(`    ${f}`);
        }
        console.log(`${list.length} undefined variable name${list.length === 1 ? '' : 's'}.`);
    }
    process.exit(list.length ? 1 : 0);
}
