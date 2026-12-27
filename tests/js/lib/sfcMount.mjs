/* Loads Vue single-file components in a bare vm (no browser, no bundler) and mounts them on a
   small node tree, so a test runs a page's setup, its onMounted reads and its template, and then
   reads the text it draws.

   const loader = createLoader({ stubs, globals })
     stubs    { specifier: exports } checked before enI18nStub's stubs (a specifier as written)
     globals  values the loaded code sees as globals (window, document, localStorage, ...)
   await loader.load(path)      path from the repository root; the component (or module namespace
                                with { module: true })
   mount(component, props)      { root, text(), find(pred), errors, unmount() }

   Imports: 'vue' is the real Vue; vue-i18n, csrf and useLocaleFormat come from enI18nStub; '@/'
   is resources/js; a .vue import is compiled the same way; a .js import loads as itself.
   `import.meta.glob(...)` calls the global __glob(pattern, options) the test provides. */
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import * as Vue from 'vue';
import { parse, compileScript } from '@vue/compiler-sfc';
import { stubFor } from './enI18nStub.mjs';

// The title of the browser page draws nothing in the tree. A test that reads it gives its own Head in `stubs`.
const PAGE_HEAD = { Head: { props: ['title'], setup: () => () => null }, usePage: () => ({ props: {} }) };

const ROOT = new URL('../../../', import.meta.url);

const compiled = new Map();
function sourceOf(url) {
    if (!compiled.has(url.href)) compiled.set(url.href, compile(url));
    return compiled.get(url.href);
}
function compile(url) {
    let src = readFileSync(url, 'utf8');
    if (url.pathname.endsWith('.vue')) {
        const { descriptor, errors } = parse(src, { filename: url.pathname });
        if (errors.length) throw new Error(url.pathname + ': ' + errors.map(String).join('; '));
        const id = 'x' + url.pathname.split('/').pop().replace(/\W/g, '');
        src = compileScript(descriptor, { id, inlineTemplate: true, templateOptions: { compilerOptions: { hoistStatic: false } } }).content;
    }
    return src.replace(/import\.meta\.glob\(/g, '__glob(');
}

export function createLoader({ stubs = {}, globals = {} } = {}) {
    const context = vm.createContext({ console, setTimeout, clearTimeout, Promise, URL, ...globals });
    const modules = new Map();
    const synthetic = (values, id) => new vm.SyntheticModule(Object.keys(values), function () {
        for (const [k, v] of Object.entries(values)) this.setExport(k, v);
    }, { context, identifier: id });

    async function moduleFor(spec, from) {
        if (spec === 'vue') return synthetic(Vue, 'vue');
        const stub = stubs[spec] || stubFor(spec) || (spec === '@inertiajs/vue3' ? PAGE_HEAD : spec.endsWith('.css') ? {} : null); // a style file has no words to test
        if (stub) return synthetic(stub, spec);
        const url = spec.startsWith('@/') ? new URL('resources/js/' + spec.slice(2), ROOT) : new URL(spec, from);
        if (modules.has(url.href)) return modules.get(url.href);
        // A part that a component loads when it needs it (await import(...)) comes from the same stubs.
        const importModuleDynamically = async (later) => {
            const m = await moduleFor(later, url);
            if (m.status === 'unlinked') await m.link((s, ref) => moduleFor(s, new URL(ref.identifier)));
            if (m.status === 'linked') await m.evaluate();
            return m;
        };
        const mod = new vm.SourceTextModule(sourceOf(url), { context, identifier: url.href, importModuleDynamically });
        modules.set(url.href, mod);
        return mod;
    }

    return {
        context,
        async load(path, { module = false } = {}) {
            const mod = await moduleFor('./' + path, ROOT);
            if (mod.status === 'unlinked') await mod.link((spec, ref) => moduleFor(spec, new URL(ref.identifier)));
            if (mod.status === 'linked') await mod.evaluate();
            return module ? mod.namespace : mod.namespace.default;
        },
    };
}

/* The node tree. */
const make = (type, extra) => ({ type, children: [], parent: null, props: {}, text: '', ...extra });
function detach(n) {
    const p = n.parent;
    if (p) p.children.splice(p.children.indexOf(n), 1);
    n.parent = null;
}
let teleportTo = null; // a Teleport draws into the tree that was mounted last
const renderer = Vue.createRenderer({
    querySelector: () => teleportTo,
    // v-model listens on the element itself.
    createElement: (tag) => {
        const el = make('el', { tag, value: '', addEventListener() {}, removeEventListener() {}, focus() {}, scrollIntoView() {} });
        // v-model on a select reads its options (lane F29-W3: the selects of Calendar and Tasks).
        if (tag === 'select') Object.defineProperty(el, 'options', { get: () => all(el).filter((n) => n.type === 'el' && n.tag === 'option') });
        return el;
    },
    createText: (text) => make('text', { text }),
    createComment: (text) => make('comment', { text }),
    setText: (n, text) => { n.text = text; },
    setElementText: (el, text) => {
        el.children.forEach((c) => { c.parent = null; });
        el.children = text ? [make('text', { text, parent: el })] : [];
    },
    insert(child, parent, anchor) {
        if (child.parent) detach(child);
        const i = anchor ? parent.children.indexOf(anchor) : -1;
        if (i < 0) parent.children.push(child);
        else parent.children.splice(i, 0, child);
        child.parent = parent;
    },
    remove: detach,
    parentNode: (n) => n.parent,
    nextSibling: (n) => (n.parent ? n.parent.children[n.parent.children.indexOf(n) + 1] || null : null),
    patchProp(el, key, prev, next) { el.props[key] = next; },
    setScopeId() {},
});

function textOf(n) {
    if (n.type === 'text') return n.text;
    if (n.type === 'comment') return '';
    return n.children.map(textOf).filter((s) => s.trim() !== '').join(' ');
}
function all(n, out = []) {
    out.push(n);
    n.children.forEach((c) => all(c, out));
    return out;
}

/** Mounts a component. `props` is an object or a function (read in the render, so it is reactive). */
export function mount(component, props = {}) {
    const root = make('el', { tag: 'root' });
    teleportTo = root;
    const errors = [];
    const app = renderer.createApp({ render: () => Vue.h(component, typeof props === 'function' ? props() : props) });
    app.config.errorHandler = (e) => { errors.push(e); };
    app.config.warnHandler = () => {};
    app.mount(root);
    return {
        root,
        errors,
        text: () => textOf(root).replace(/\s+/g, ' ').trim(),
        find: (pred) => all(root).filter((n) => n.type === 'el' && pred(n)),
        unmount: () => app.unmount(),
    };
}

/**
 * One turn of the timers: resolves when a 0 ms timer set now has run, so every timer that was due
 * before it has run too. The event loop is kept turning until then (W-0995). A bare setTimeout(r, 0)
 * sleeps until the next tick of the system timer, about 16 ms on Windows and more on a busy machine.
 * A page walk makes thousands of these turns, so one file took a minute, nearly all of it asleep.
 */
export function timerTurn() {
    return new Promise((resolve) => {
        let done = false;
        setTimeout(() => { done = true; resolve(); }, 0);
        const turn = () => { if (!done) setImmediate(turn); };
        setImmediate(turn);
    });
}

/** Lets every pending promise and Vue update run. */
export async function settle(rounds = 8) {
    for (let i = 0; i < rounds; i++) {
        await timerTurn();
        await Vue.nextTick();
    }
}
