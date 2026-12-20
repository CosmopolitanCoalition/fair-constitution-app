// node --experimental-vm-modules --test tests/js/helpBox.test.mjs
//
// W-0933 pin. A help box opens on a tap and on the focus, and closes with Escape.
// The state is read alone, then the component is compiled and mounted through a headless
// renderer and driven by its own events. The last test reads the files of the row: no help
// box that opens under a mouse pointer only is left in them.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';
import * as Vue from 'vue';
import { parse, compileScript } from '@vue/compiler-sfc';
import { stubFor } from './lib/enI18nStub.mjs';
import * as helpBox from '../../resources/js/lib/helpBox.js';

const { createHelpBox, helpBoxClick, helpBoxDown, helpBoxEscape, helpBoxFocus, helpBoxLeave } = helpBox;

test('W-0933 a tap opens the box and the next tap closes it', () => {
    let s = createHelpBox();
    // A tap on a browser that gives the button the focus: down, focus, click.
    s = helpBoxClick(helpBoxFocus(helpBoxDown(s)));
    assert.equal(s.open, true, 'one tap opens, the focus does not undo it');
    s = helpBoxClick(helpBoxDown(s));
    assert.equal(s.open, false, 'the next tap closes');
    // A tap on a phone that gives no focus: down, click.
    s = helpBoxClick(helpBoxDown(s));
    assert.equal(s.open, true, 'a tap with no focus opens too');
    assert.equal(helpBoxLeave(s).open, false, 'a tap outside closes');
});

test('W-0933 the focus opens the box, Enter or OK toggles it, the focus leaving closes it', () => {
    let s = helpBoxFocus(createHelpBox());
    assert.equal(s.open, true, 'Tab or an arrow of the remote onto "?" opens');
    s = helpBoxClick(s);
    assert.equal(s.open, false, 'Enter or OK closes');
    s = helpBoxClick(s);
    assert.equal(s.open, true, 'Enter or OK opens again');
    assert.equal(helpBoxLeave(s).open, false, 'the focus leaving closes');
});

test('W-0933 Escape closes an open box and is not taken when no box is open', () => {
    const open = helpBoxEscape(helpBoxFocus(createHelpBox()));
    assert.equal(open.state.open, false);
    assert.equal(open.handled, true, 'the page behind does not also act on this Escape');
    assert.equal(helpBoxEscape(createHelpBox()).handled, false, 'Escape passes on when nothing was open');
});

function makeElement() {
    return function element(tag, text = '') {
        return Vue.markRaw({
            tag, text, children: [], parent: null, props: {},
            contains(other) { return other === this || this.children.some((c) => c.contains?.(other)); },
            setAttribute(name, value) { this.props[name] = value; }, removeAttribute(name) { delete this.props[name]; },
        });
    };
}
function makeRenderer(element) {
    return Vue.createRenderer({
        createElement: element, createText: (text) => element('#text', text), createComment: (text) => element('#comment', text),
        insert(el, parent) { el.parent = parent; parent.children.push(el); },
        remove(el) { if (el.parent) el.parent.children.splice(el.parent.children.indexOf(el), 1); },
        patchProp(el, key, old, value) { el.props[key] = value; },
        setText: (el, t) => { el.text = t; }, setElementText: (el, t) => { el.text = t; el.children = []; },
        parentNode: (el) => el.parent, nextSibling: (el) => el.parent?.children[el.parent.children.indexOf(el) + 1] ?? null,
    });
}
const nodesOf = (root) => [root, ...root.children.flatMap(nodesOf)];

async function mount(t, props) {
    const source = await readFile(new URL('../../resources/js/Components/Ui/HelpBox.vue', import.meta.url), 'utf8');
    const { descriptor } = parse(source);
    const listeners = {};
    const document = {
        addEventListener(name, cb) { listeners[name] = cb; },
        removeEventListener(name) { delete listeners[name]; },
    };
    const context = vm.createContext({ document, console });
    const mod = new vm.SourceTextModule(compileScript(descriptor, { id: 'helpbox', inlineTemplate: true }).content, { context });
    await mod.link((name) => {
        const values = name === 'vue' ? Vue : name === '@/lib/helpBox' ? helpBox : stubFor(name);
        assert.ok(values, 'the test knows the module ' + name);
        return new vm.SyntheticModule(Object.keys(values), function () { for (const [k, v] of Object.entries(values)) this.setExport(k, v); }, { context });
    });
    await mod.evaluate();
    const element = makeElement();
    const root = element('root');
    const app = makeRenderer(element).createApp({ render: () => Vue.h(mod.namespace.default, props, () => 'The words of the help.') });
    app.mount(root); t.after(() => app.unmount()); await Vue.nextTick();
    const all = nodesOf(root);
    const button = all.find((el) => el.props['aria-expanded'] !== undefined);
    const box = all.find((el) => el.props.role === 'tooltip');
    return { button, box, listeners, root };
}
const isOpen = (box) => /(^| )block( |$)/.test(box.props.class) && !/(^| )hidden( |$)/.test(box.props.class);

test('W-0933 the mounted help box opens on tap and on focus and closes with Escape', async (t) => {
    const { button, box, listeners } = await mount(t, { boxClass: 'absolute start-0 top-full w-56' });
    assert.equal(button.tag, 'button', 'the "?" is a real button: a finger, the keys and a remote reach it');
    assert.equal(button.props['aria-label'], 'More about this');
    assert.equal(button.props['aria-describedby'], box.props.id, 'a screen reader reads the box as the description');
    assert.equal(isOpen(box), false, 'closed at first');
    assert.match(box.props.class, /group-hover:block/, 'the mouse pointer still opens it');
    assert.match(box.props.class, /absolute start-0 top-full w-56/, 'the box keeps its place');

    // Focus (Tab, the arrows of a remote).
    button.props.onFocus(); await Vue.nextTick();
    assert.equal(isOpen(box), true, 'open on focus');
    assert.equal(button.props['aria-expanded'], 'true');

    // Escape.
    let stopped = 0;
    button.props.onKeydown({ key: 'Escape', stopPropagation() { stopped++; } }); await Vue.nextTick();
    assert.equal(isOpen(box), false, 'closed by Escape');
    assert.equal(stopped, 1, 'Escape stays with the help box');

    // Tap: down, focus, click.
    button.props.onPointerdown(); button.props.onFocus(); button.props.onClick({ stopPropagation() {} }); await Vue.nextTick();
    assert.equal(isOpen(box), true, 'open on tap');
    // A tap outside.
    assert.equal(typeof listeners.pointerdown, 'function', 'an open box listens for a tap outside');
    listeners.pointerdown({ target: box }); await Vue.nextTick();
    assert.equal(isOpen(box), false, 'closed by a tap outside');
    assert.equal(listeners.pointerdown, undefined, 'a closed box listens for nothing');

    // The focus leaving.
    button.props.onFocus(); await Vue.nextTick();
    button.props.onBlur(); await Vue.nextTick();
    assert.equal(isOpen(box), false, 'closed when the focus leaves');
});

test('W-0933 inside a sortable column head the "?" is not a second button, and it does not sort', async (t) => {
    const { button, box } = await mount(t, { inside: true });
    assert.equal(button.tag, 'span');
    assert.equal(button.props.role, 'button');
    assert.equal(button.props.tabindex, 0, 'the keys and a remote reach it');
    let stopped = 0, prevented = 0;
    const key = { key: 'Enter', stopPropagation() { stopped++; }, preventDefault() { prevented++; } };
    for (const handler of [].concat(button.props.onKeydown)) handler(key);
    await Vue.nextTick();
    assert.equal(isOpen(box), true, 'Enter opens');
    assert.ok(stopped >= 1 && prevented >= 1, 'Enter does not reach the column head');
    let clickStopped = 0;
    button.props.onClick({ stopPropagation() { clickStopped++; } }); await Vue.nextTick();
    assert.equal(clickStopped, 1, 'a tap on "?" does not sort the column');
});

// The files the row names, and the scan bars the setup steps show.
const FILES = [
    ['resources/js/Pages/Legislature/Districts.vue', 5],
    ['resources/js/Pages/Legislature/TypeBDistricts.vue', 5],
    ['resources/js/Components/Geodata/GeodataPullPanel.vue', 2],
    ['resources/js/Components/Geodata/GeodataFlagQueue.vue', 2],
    ['resources/js/Components/Geodata/ScanDetectorBars.vue', 1],
    ['resources/js/Pages/Setup/Step2_MapData.vue', 1],
    ['resources/js/Pages/Setup/Step3_Districts.vue', 1],
];

test('W-0933 no help box that opens under a mouse pointer only is left in the files', async () => {
    for (const [rel, count] of FILES) {
        const source = await readFile(new URL('../../' + rel, import.meta.url), 'utf8');
        assert.doesNotMatch(source, /group-hover:block/, rel + ' holds no hover-only help');
        assert.doesNotMatch(source, /cursor-help[^"]*">\?<\/span>/, rel + ' holds no "?" that is not a button');
        assert.equal((source.match(/<HelpBox[\s>]/g) || []).length, count, rel + ' shows each help through HelpBox');
        assert.match(source, /import HelpBox from '@\/Components\/Ui\/HelpBox\.vue'/, rel + ' imports HelpBox');
        // The page still compiles with the new component.
        const { descriptor, errors } = parse(source);
        assert.deepEqual(errors, [], rel + ' parses');
        compileScript(descriptor, { id: 'w0933', inlineTemplate: true });
    }
    const pull = await readFile(new URL('../../resources/js/Components/Geodata/GeodataPullPanel.vue', import.meta.url), 'utf8');
    assert.match(pull, /<SortTh [^\n]*\n\s*<span[^>]*>\s*\{\{[^\n]*\n\s*<HelpBox inside /, 'the help inside the sortable head is not a second button');
});
