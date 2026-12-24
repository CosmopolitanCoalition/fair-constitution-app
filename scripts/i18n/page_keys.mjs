#!/usr/bin/env node
/* ============================================================================
   CGA — scripts/i18n/page_keys.mjs
   Finds every translation key that a page asks for and the English catalogue
   does not hold. t() shows the inline English default for such a key in every
   language, with no error, and the translation run never sees the text.

   What it reads: every .vue file and every .js file under resources/js.
   A .vue file is compiled first, so a call in the template is read as code.

     1. a literal key:      t('ns.key'), $t('ns.key'), i18n.global.t('ns.key'),
                            and each branch of t(a ? 'ns.x' : 'ns.y')
     2. a wrapper key:      const text = (k, d) => t('ns.' + k, d); text('key')
                            (a wrapper of a wrapper too)
     3. a built key:        t('ns.group.' + id): the catalogue must hold at least
                            one key with that start (and that end). Each key is checked
                            when the code names the ids: id comes from a constant, from
                            a list that the page draws (v-for, map), or the default text
                            comes from a constant by the same id (t('ns.g.' + id, MAP[id])).
                            The constant can be in the same file or in an imported one.
     4. a written key:      any other text of the form c_<namespace>.<key>, for
                            example a key list in a registry
     5. a guide key:        the screens of the guided flows ask with a short key,
                            flow.t('key') or w('key'). The page reads it from the
                            catalogue of the flow, or from c_flow. A catalogue of the
                            guided flows (c_flow, c_flow_*) must hold it.
     6. a hidden key:       a catalogue key that is also the start of another key
                            ("node.mode" and "node.mode.real"). vue-i18n shows only
                            the first one, so the second one can never be read.

     7. a server key:       the server hands some keys to a page as data, and the page
                            calls t() with them (lesson questions, guide offers). Every
                            text of the form 'c_<namespace>.<key>' in a PHP file under app,
                            config, routes, database/seeders and resources/views must be a
                            key, or the start of a key when it ends with a dot.

   Usage:
     node scripts/i18n/page_keys.mjs        # list what is missing; exit 1 when a key is
   The pin is tests/js/i18nKeysResolve.test.mjs.
   ============================================================================ */
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { babelParse, compileScript, compileTemplate, parse } from '@vue/compiler-sfc';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
const JS = join(ROOT, 'resources', 'js');
const EN = join(JS, 'i18n', 'locales', 'en');

/** Every key of the English catalogues, as t() reads it: "<namespace>.<key>" and the root file en.json. */
export function englishKeys() {
    const keys = new Set();
    const walk = (node, prefix) => {
        for (const [k, v] of Object.entries(node)) {
            if (v && typeof v === 'object' && !Array.isArray(v)) walk(v, prefix + k + '.');
            else keys.add(prefix + k);
        }
    };
    walk(JSON.parse(readFileSync(join(JS, 'i18n', 'en.json'), 'utf8')), '');
    for (const file of readdirSync(EN).filter((f) => f.endsWith('.json'))) {
        walk(JSON.parse(readFileSync(join(EN, file), 'utf8')), file.replace(/\.json$/, '') + '.');
    }
    return keys;
}

/** Keys that vue-i18n cannot reach, because a shorter key of the same path holds a text. */
export function hiddenKeys(keys) {
    return [...keys].filter((k) => {
        const parts = k.split('.');
        return parts.some((_, i) => i > 0 && keys.has(parts.slice(0, i).join('.')));
    });
}

export function sourceFiles(dir = JS) {
    return readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
        const path = join(dir, e.name);
        if (e.isDirectory()) return path === join(JS, 'i18n') ? [] : sourceFiles(path);
        return /\.(vue|js|mjs)$/.test(e.name) ? [path] : [];
    });
}

/** The code of a file as syntax trees. A .vue file gives its script with the template compiled in. */
export function trees(path, source) {
    const js = (code) => babelParse(code, { sourceType: 'module', errorRecovery: true }).program;
    if (!path.endsWith('.vue')) return [js(source)];
    const { descriptor, errors } = parse(source, { filename: path });
    if (errors.length) throw new Error(`${path}: ${errors[0].message}`);
    if (descriptor.scriptSetup) return [js(compileScript(descriptor, { id: path, inlineTemplate: true, isProd: true }).content)];
    const out = [];
    if (descriptor.script) out.push(js(descriptor.script.content));
    if (descriptor.template) out.push(js(compileTemplate({ source: descriptor.template.content, filename: path, id: path }).code));
    return out;
}

const isNode = (v) => v && typeof v === 'object' && typeof v.type === 'string';
function walk(node, visit) {
    if (visit(node) === false) return;
    for (const [k, v] of Object.entries(node)) {
        if (k === 'loc' || k.endsWith('Comments')) continue;
        if (Array.isArray(v)) { for (const x of v) if (isNode(x)) walk(x, visit); } else if (isNode(v)) walk(v, visit);
    }
}
const FUNCTIONS = new Set(['ArrowFunctionExpression', 'FunctionExpression', 'FunctionDeclaration']);

/** The plain name that a call uses: t(), $t(), _unref(t)(), _ctx.$t(), i18n.global.t(), text.value(). */
function calleeName(node) {
    if (node.type === 'Identifier') return node.name;
    if (node.type === 'CallExpression' && /^_?unref$/.test(calleeName(node.callee) ?? '') && node.arguments[0]) return calleeName(node.arguments[0]);
    if (node.type === 'MemberExpression' || node.type === 'OptionalMemberExpression') {
        const name = node.property.type === 'Identifier' && !node.computed ? node.property.name : null;
        return name === 'value' ? calleeName(node.object) : name;
    }
    return null;
}

/* A key is a list of parts: a text, or { hole: the variable that the code does not name the texts of }. */
const HOLE = (name = null) => ({ hole: name });
const join2 = (a, b) => a.flatMap((x) => b.map((y) => [...x, ...y]));

/** Every form that a key expression can take. Each form is a list of parts. */
function forms(node, known) {
    if (!node) return [];
    switch (node.type) {
        case 'StringLiteral': return [[node.value]];
        case 'NumericLiteral': return [[String(node.value)]];
        case 'TemplateLiteral': {
            let out = [[]];
            node.quasis.forEach((q, i) => {
                out = join2(out, [[q.value.cooked]]);
                if (node.expressions[i]) out = join2(out, forms(node.expressions[i], known));
            });
            return out;
        }
        case 'BinaryExpression':
            return node.operator === '+' ? join2(forms(node.left, known), forms(node.right, known)) : [[HOLE()]];
        case 'ConditionalExpression': return [...forms(node.consequent, known), ...forms(node.alternate, known)];
        case 'LogicalExpression': // an empty text on the left of || gives the right side
            return [...forms(node.left, known).filter((f) => node.operator !== '||' || f.join('') !== ''), ...forms(node.right, known)];
        case 'ParenthesizedExpression': return forms(node.expression, known);
        case 'Identifier':
        case 'MemberExpression':
        case 'OptionalMemberExpression': {
            const texts = textsOf(node, known);
            return texts ? texts.map((v) => [v]) : [[HOLE(source(node))]];
        }
        case 'CallExpression':
            if (/^_?unref$/.test(calleeName(node.callee) ?? '')) return forms(node.arguments[0], known);
            return [[HOLE()]];
        default: return [[HOLE()]];
    }
}

/** The value of a literal in the code. A part that is not a literal is undefined. */
function literal(node) {
    if (!node) return undefined;
    switch (node.type) {
        case 'StringLiteral': case 'NumericLiteral': case 'BooleanLiteral': return node.value;
        case 'NullLiteral': return null;
        case 'TemplateLiteral': return node.expressions.length ? undefined : node.quasis[0].value.cooked;
        case 'ArrayExpression': return node.elements.some((e) => e?.type === 'SpreadElement') ? undefined : node.elements.map(literal);
        case 'ObjectExpression': {
            const out = {};
            for (const p of node.properties) {
                if (p.type === 'SpreadElement' || p.computed) return undefined;
                out[p.key.name ?? p.key.value] = p.type === 'ObjectProperty' ? literal(p.value) : undefined;
            }
            return out;
        }
        case 'CallExpression': // Object.freeze([...])
            return node.callee.type === 'MemberExpression' && node.callee.property.name === 'freeze' ? literal(node.arguments[0]) : undefined;
        default: return undefined;
    }
}

/** const NAME = <literal> of a file, with the literals it imports from another file of the tree. */
function constants(tree, path, deep = true) {
    const known = new Map();
    const count = new Map();
    const seen = (name) => count.set(name, (count.get(name) ?? 0) + 1);
    walk(tree, (n) => {
        if (n.type === 'VariableDeclaration') {
            for (const d of n.declarations) {
                if (d.id.type !== 'Identifier') continue;
                seen(d.id.name);
                const value = n.kind === 'const' ? literal(d.init) : undefined;
                if (value !== undefined && value !== null) known.set(d.id.name, value);
            }
        } else if (FUNCTIONS.has(n.type)) for (const p of n.params) if (p.type === 'Identifier') seen(p.name);
    });
    // A name that the file uses twice is not known.
    for (const name of [...known.keys()]) if (count.get(name) > 1) known.delete(name);
    if (deep) {
        for (const n of tree.body ?? []) {
            if (n.type !== 'ImportDeclaration') continue;
            const from = n.source.value.startsWith('@/') ? join(JS, n.source.value.slice(2)) : n.source.value.startsWith('.') ? join(dirname(path), n.source.value) : null;
            const file = from && [from, from + '.js'].find((f) => f.endsWith('.js') && existsSync(f));
            if (!file) continue;
            const theirs = exported(file);
            for (const x of n.specifiers) {
                if (x.type === 'ImportSpecifier' && theirs.has(x.imported.name) && !count.has(x.local.name)) known.set(x.local.name, theirs.get(x.imported.name));
            }
        }
    }
    return known;
}
const files = new Map();
function exported(file) {
    if (!files.has(file)) files.set(file, constants(trees(file, readFileSync(file, 'utf8'))[0], file, false));
    return files.get(file);
}

const unwrap = (n) => (n?.type === 'CallExpression' && /^_?unref$/.test(calleeName(n.callee) ?? '') ? unwrap(n.arguments[0]) : n?.type === 'ParenthesizedExpression' ? unwrap(n.expression) : n);
/** The entries of a list that the code walks: LIST, Object.keys(MAP), Object.values(MAP), Object.entries(MAP). */
function listOf(node, known, drawn) {
    const n = unwrap(node);
    if (n?.type === 'Identifier') { const v = known.get(n.name); return Array.isArray(v) ? v : drawn && v && typeof v === 'object' ? Object.values(v) : null; }
    if (n?.type === 'CallExpression' && n.callee.type === 'MemberExpression' && n.callee.object.name === 'Object') {
        const map = known.get(unwrap(n.arguments[0])?.name);
        const how = n.callee.property.name;
        if (map && typeof map === 'object' && ['keys', 'values', 'entries'].includes(how)) return Object[how](map);
    }
    return null;
}
/** Marks each use of a list entry with the texts it can be: v-for="c in cards" gives c.id every id of cards. */
function markEntries(tree, known) {
    const mark = (fn, param, entries) => {
        if (param?.type === 'AssignmentPattern') param = param.left;
        if (param?.type === 'ArrayPattern') { param.elements.forEach((e, i) => e && mark(fn, e, entries.map((x) => x?.[i]))); return; }
        if (param?.type === 'ObjectPattern') {
            for (const p of param.properties) if (p.type === 'ObjectProperty' && !p.computed) mark(fn, p.value, entries.map((x) => x?.[p.key.name ?? p.key.value]));
            return;
        }
        if (param?.type !== 'Identifier') return;
        walk(fn.body, (n) => {
            if (FUNCTIONS.has(n.type) && n.params.some((p) => p.type === 'Identifier' && p.name === param.name)) return false;
            if (n.type === 'Identifier' && n.name === param.name) n.entries = entries;
            return true;
        });
    };
    walk(tree, (n) => {
        if (n.type !== 'CallExpression') return;
        const name = calleeName(n.callee);
        const fn = n.arguments.find((a) => FUNCTIONS.has(a.type));
        if (!fn) return;
        const entries = /^_?renderList$/.test(name ?? '') ? listOf(n.arguments[0], known, true)
            : ['map', 'forEach', 'flatMap'].includes(name) && n.callee.object ? listOf(n.callee.object, known) : null;
        if (entries) mark(fn, fn.params[0], entries);
    });
}
/** The texts that an expression can give, or null when the code does not name them. */
function textsOf(node, known) {
    const all = (list) => (list && list.length && list.every((v) => typeof v === 'string' || typeof v === 'number') ? [...new Set(list.map(String))] : null);
    const n = unwrap(node);
    const values = (x) => { // every value that x can have
        const y = unwrap(x);
        if (y?.type === 'Identifier') return y.entries ?? (known.has(y.name) ? [known.get(y.name)] : null);
        if (y?.type !== 'MemberExpression' && y?.type !== 'OptionalMemberExpression') return null;
        const base = values(y.object);
        if (!base) return null;
        const at = !y.computed ? y.property.name : y.property.type === 'StringLiteral' || y.property.type === 'NumericLiteral' ? y.property.value : null;
        return at === null ? base.flatMap((b) => (b && typeof b === 'object' ? Object.values(b) : [undefined])) : base.map((b) => b?.[at]);
    };
    return all(values(n));
}
/** The ids of the map that gives the default text: MAP[id], MAP[id] ?? 'text', MAP[id][0], MAP[id]?.title. */
function defaultIds(fallback, known) {
    let n = unwrap(fallback);
    while (n?.type === 'LogicalExpression') n = unwrap(n.left);
    while (n && /MemberExpression$/.test(n.type)) {
        const map = unwrap(n.object)?.type === 'Identifier' ? known.get(unwrap(n.object).name) : null;
        if (n.computed && map && typeof map === 'object' && !Array.isArray(map)) return { by: source(n.property), ids: Object.keys(map) };
        n = unwrap(n.object);
    }
    return null;
}
/** A short written form of a variable (c.id), to compare two uses of it. */
function source(node) {
    const n = unwrap(node);
    if (n?.type === 'Identifier') return n.name;
    if (/MemberExpression$/.test(n?.type ?? '') && !n.computed) return source(n.object) + '.' + n.property.name;
    return '?';
}

/** The functions of a file that hand their own argument to t(): name -> [{ at, before, after }]. */
function wrappers(tree, known, guide) {
    const named = [];
    walk(tree, (n) => {
        if (n.type === 'VariableDeclarator' && n.id.type === 'Identifier' && n.init) {
            const f = FUNCTIONS.has(n.init.type) ? n.init : n.init.type === 'CallExpression' && FUNCTIONS.has(n.init.arguments[0]?.type) ? n.init.arguments[0] : null;
            if (f) named.push([n.id.name, f]);
        } else if (n.type === 'FunctionDeclaration' && n.id) named.push([n.id.name, n]);
    });
    const found = new Map([['t', null], ['$t', null]]);
    for (let round = 0; round < 4; round++) {
        for (const [name, fn] of named) {
            if (name === 't' && round === 0) found.delete('t');
            const params = fn.params.map((p) => (p.type === 'AssignmentPattern' ? p.left : p)).map((p) => (p.type === 'Identifier' ? p.name : null));
            const uses = [];
            walk(fn.body, (n) => {
                if (n.type !== 'CallExpression') return;
                for (const parts of callForms(n, found, known)) {
                    const holes = parts.map((p, i) => [p, i]).filter(([p]) => p.hole !== undefined);
                    if (holes.length === 1 && params.includes(holes[0][0].hole)) {
                        const i = holes[0][1];
                        uses.push({ at: params.indexOf(holes[0][0].hole), before: parts.slice(0, i), after: parts.slice(i + 1) });
                    }
                }
            });
            if (uses.length) found.set(name, uses);
        }
    }
    if (!found.has('t')) found.set('t', null);
    if (guide && !found.has('w')) found.set('w', null); // handed to the screen by the page
    return found;
}

/** The key forms of one call of t() or of a wrapper. */
function callForms(call, found, known) {
    const name = calleeName(call.callee);
    if (name === null || !found.has(name) || !call.arguments.length) return [];
    const uses = found.get(name);
    const out = uses === null ? forms(call.arguments[0], known).map(merge)
        : uses.flatMap((u) => forms(call.arguments[u.at], known).map((f) => merge([...u.before, ...f, ...u.after])));
    const by = defaultIds(call.arguments[1], known);
    if (!by || by.by === '?') return out;
    return out.flatMap((parts) => {
        const holes = parts.filter((p) => typeof p !== 'string');
        return holes.length === 1 && holes[0].hole === by.by ? by.ids.map((id) => merge(parts.map((p) => (typeof p === 'string' ? p : id)))) : [parts];
    });
}
const merge = (parts) => parts.reduce((out, p) => {
    if (typeof p === 'string' && typeof out.at(-1) === 'string') out[out.length - 1] += p; else out.push(p);
    return out;
}, []);

const KEY = /^[A-Za-z][\w-]*\.[\w.·-]+$/;
const GUIDE = /\/(Pages\/Flows|js\/flows)\//;
const WRITTEN = /^(c_[a-z0-9_]+)\.(?:[\w-]+(?:\.[\w-]+)*\.?)?$/;

/** Built keys with no text to translate: the id is a number and the page shows the number itself. */
export const NUMBERS = new Set([
    'c_rooms.seat.*', // CivicFloor.vue: the number of a seat (RoomParticipantRoster, InstitutionRoomController: seat_no)
]);

/** The keys that one file asks for and the catalogue does not hold. */
export function missingIn(path, source, keys) {
    const list = keys instanceof Set ? [...keys] : keys;
    const has = keys instanceof Set ? keys : new Set(keys);
    const guide = GUIDE.test(path.replaceAll('\\', '/'));
    const misses = new Map();
    const seen = { literal: 0, built: 0, written: 0, guide: 0 };
    const asks = []; // every key form the file asks for, as its fixed parts
    const ask = (parts) => asks.push([typeof parts[0] === 'string' ? parts[0] : '', parts.length > 1 ? (typeof parts.at(-1) === 'string' ? parts.at(-1) : '') : null]);
    const miss = (kind, key, node) => misses.set(kind + key, { kind, key, line: node.loc?.start.line ?? 0 });
    const spaces = guide ? [...new Set(list.filter((k) => /^c_flow(_|\.)/.test(k)).map((k) => k.split('.')[0] + '.'))] : [];
    const like = (parts) => list.some((k) => {
        const [first, last] = [parts[0], parts.at(-1)];
        const a = typeof first === 'string' ? first : ''; const b = typeof last === 'string' && parts.length > 1 ? last : '';
        return k.length >= a.length + b.length && k.startsWith(a) && k.endsWith(b);
    });
    for (const tree of trees(path, source)) {
        const known = constants(tree, path);
        markEntries(tree, known);
        const found = wrappers(tree, known, guide);
        const inKey = new Set();
        walk(tree, (n) => {
            if (n.type !== 'CallExpression') return;
            const calls = callForms(n, found, known);
            if (calls.length) walk(n.arguments[0], (x) => { inKey.add(x); });
            for (const parts of calls) {
                if (guide && typeof parts[0] === 'string' && parts[0] !== '' && !parts[0].includes('.')) {
                    seen.guide++;
                    for (const ns of spaces) ask([ns + parts[0], ...parts.slice(1)]);
                    const shape = parts.map((p) => (typeof p === 'string' ? p : '*')).join('');
                    if (!spaces.some((ns) => (parts.length === 1 ? has.has(ns + parts[0]) : like([ns + parts[0], ...parts.slice(1)])))) miss('guide', shape, n);
                    continue;
                }
                if (parts.length === 1 && typeof parts[0] === 'string') {
                    if (!KEY.test(parts[0])) continue; // the same name used for something else
                    seen.literal++;
                    ask(parts);
                    if (!has.has(parts[0])) miss('literal', parts[0], n);
                    continue;
                }
                if (typeof parts[0] !== 'string' || !parts[0].includes('.')) continue; // no namespace: the caller gives the whole key
                seen.built++;
                ask(parts);
                const shape = parts.map((p) => (typeof p === 'string' ? p : '*')).join('');
                if (!NUMBERS.has(shape) && !like(parts)) miss('built', shape, n);
            }
        });
        walk(tree, (n) => {
            const text = n.type === 'StringLiteral' ? n.value : n.type === 'TemplateElement' ? n.value.cooked : null;
            if (text === null || inKey.has(n) || !WRITTEN.test(text)) return;
            seen.written++;
            asks.push([text, has.has(text) ? null : '']);
            if (!has.has(text) && !list.some((k) => k.startsWith(text))) miss('written', text, n);
        });
    }
    return { misses: [...misses.values()], seen, asks };
}

/* The namespaces that code reads by the short key. */
const SHORT = /^c_(flow|installer|installedapp|spoken)/;

/**
 * Tells for a key "<namespace>.<key>" whether any code can read it: a call of a page, a text of the
 * form "<namespace>.<key>" anywhere in the code (PHP, Python, shell and the scripts too), or a built
 * key with that start and end. The guided flows, the installer and the voice lists are read by their
 * short key, so there the short key counts too, also as a common word: in doubt the answer is yes.
 */
export function readTest(keys = englishKeys()) {
    const asks = sourceFiles().flatMap((path) => missingIn(path, readFileSync(path, 'utf8'), keys).asks);
    const exact = new Set(asks.filter(([, end]) => end === null).map(([start]) => start));
    const built = [...new Map(asks.filter(([, end]) => end !== null).map((a) => [a.join('\0'), a])).values()];
    const words = new Set();
    const begun = new Set();
    const files = (dir) => readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
        if (/^(node_modules|vendor|locales|meta|source|glossary|__pycache__|\..*)$/.test(e.name)) return [];
        const path = join(dir, e.name);
        return e.isDirectory() ? files(path) : /\.(vue|m?js|php|py|sh|ps1|ya?ml|md)$/.test(e.name) ? [path] : [];
    });
    for (const dir of ['app', 'bootstrap', 'config', 'database', 'device-control', 'docker', 'host-admin', 'kiosk', 'media-tools', 'resources', 'routes', 'scripts', 'services', 'voice-assistant']) {
        if (!existsSync(join(ROOT, dir))) continue;
        for (const path of files(join(ROOT, dir))) {
            for (const m of readFileSync(path, 'utf8').matchAll(/[A-Za-z_][\w·-]*(?:\.[\w·-]+)*[.]?/g)) {
                words.add(m[0].replace(/\.$/, ''));
                // The scripts write texts, so a name they build is not a page that reads it.
                if (dir !== 'scripts' && /[_.-]$/.test(m[0])) begun.add(m[0]);
            }
        }
    }
    // 'c_node.owner.' . $id for the whole key, 'leg_t_' . $id for the short one.
    const starts = new Set([...begun].filter((w) => /^c_[a-z0-9_]+\../.test(w)));
    const shorts = new Set([...begun].filter((w) => /^[a-z][\w-]{2,}[_.-]$/i.test(w)));
    const startOf = (text, set) => [...text].some((c, i) => /[_.-]/.test(c) && set.has(text.slice(0, i + 1)));
    return (key) => {
        const tail = SHORT.test(key) ? key.slice(key.indexOf('.') + 1) : null;
        return exact.has(key) || words.has(key) || startOf(key, starts) || (tail !== null && (words.has(tail) || startOf(tail, shorts)))
            || built.some(([a, b]) => {
                if (key.length < a.length + b.length || !key.startsWith(a) || !key.endsWith(b)) return false;
                // A helper such as text = (key) => t('c_host.' + key) asks for nothing by itself: a text must name the rest.
                const rest = key.slice(a.length, key.length - b.length);
                return !/^\w+\.(\w+\.)*$/.test(a) || words.has(rest) || startOf(rest, shorts);
            });
    };
}

export function scan(keys = englishKeys()) {
    const misses = [];
    const seen = { files: 0, literal: 0, built: 0, written: 0, guide: 0 };
    for (const path of sourceFiles()) {
        const r = missingIn(path, readFileSync(path, 'utf8'), keys);
        seen.files++;
        for (const k of ['literal', 'built', 'written', 'guide']) seen[k] += r.seen[k];
        misses.push(...r.misses.map((m) => ({ file: relative(ROOT, path).replaceAll('\\', '/'), ...m })));
    }
    return { misses, seen, hidden: hiddenKeys(keys) };
}

/** The keys that the server names in PHP and the catalogue does not hold. */
export function serverScan(keys = englishKeys(), folders = ['app', 'config', 'routes', 'database/seeders', 'resources/views']) {
    const list = [...keys];
    const spaces = new Set(list.map((k) => k.split('.')[0]));
    const php = (dir) => (existsSync(dir) ? readdirSync(dir, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? php(join(dir, e.name)) : e.name.endsWith('.php') ? [join(dir, e.name)] : [])) : []);
    const misses = [];
    let seen = 0;
    for (const path of folders.flatMap((f) => php(join(ROOT, f)))) {
        const source = readFileSync(path, 'utf8');
        for (const m of source.matchAll(/(['"])(c_[a-z0-9_]+)\.([\w.·-]*)\1/g)) {
            if (!spaces.has(m[2])) continue;
            seen++;
            const key = `${m[2]}.${m[3]}`;
            if (keys.has(key) || (/[._]$/.test(key) && list.some((k) => k.startsWith(key)))) continue;
            misses.push({ file: relative(ROOT, path).replaceAll('\\', '/'), kind: 'server', key, line: source.slice(0, m.index).split('\n').length });
        }
    }
    return { misses, seen };
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
    const { misses, seen, hidden } = scan();
    const server = serverScan();
    for (const m of server.misses) console.log(`${m.file}:${m.line}: server ${m.key}`);
    for (const m of misses) console.log(`${m.file}: ${m.kind} ${m.key}`);
    for (const k of hidden) console.log(`hidden key: ${k}`);
    console.log(`${seen.files} files, ${seen.literal} literal keys, ${seen.built} built keys, ${seen.written} written keys, ${seen.guide} guide keys, ${server.seen} server keys: ${misses.length + server.misses.length} without an English entry, ${hidden.length} hidden.`);
    process.exit(misses.length || server.misses.length || hidden.length ? 1 : 0);
}
