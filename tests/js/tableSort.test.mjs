// node --experimental-vm-modules --test tests/js/tableSort.test.mjs
//
// Work row W-1018 (ruling petition-signer-order, 2026-12-19): "tables sort by any column, here and
// everywhere". This file pins:
//   1. the one sort (resources/js/lib/tableSort.js): three steps on a press, Shift adds a column,
//      the order of values, the text form;
//   2. Ui/DataTable: a head is a button, the rows follow the sort, the state is told to a screen
//      reader, and a table the server pages asks the server and does not sort its page;
//   3. Ui/SortedRows with Ui/SortTh: the same sort for a table a page writes by hand;
//   4. every table of the app: it is Ui/DataTable, or it sits in Ui/SortedRows with Ui/SortTh heads,
//      or it is on the list below with its reason. A new table outside the shared parts fails here.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import test from 'node:test';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import * as Vue from 'vue';
import { parse, compileScript } from '@vue/compiler-sfc';
import { stubFor } from './lib/enI18nStub.mjs';
import { MAX_COLUMNS, ariaSort, compareValues, decodeSort, encodeSort, nextSort, setLevel, sortRows, valueAt } from '../../resources/js/lib/tableSort.js';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const JS = path.join(ROOT, 'resources', 'js');

/* A table with no sort, and why. Key: the file under resources/js, '#', the place of the table in the file from 0. */
const TABLES_APART = {
    'Components/ShellV2/DevClockControls.vue#1': 'No head row. Each line is a column of the database, its count and a note. There is no column name to press.',
    'Pages/Node/Health.vue#3': 'No head row. Two lists (containers, then services) of a name and a state share one body.',
};
/* A Ui/DataTable with its sort turned off, and why. Key: the file, value: [the number of such tables, the reason]. */
const DATATABLES_APART = {
    'Pages/Economy/Treasury.vue': [2, 'Each table is one slice of a hash-chained ledger, read by a cursor in the order of the chain. Another order needs another cursor on the server.'],
};

test('a press sorts ascending, a second press descending, a third press ends the sort', () => {
    let s = nextSort([], 'name');
    assert.deepEqual(s, [{ key: 'name', dir: 'asc' }]);
    s = nextSort(s, 'name');
    assert.deepEqual(s, [{ key: 'name', dir: 'desc' }]);
    assert.deepEqual(nextSort(s, 'name'), []);
    // A press on another column starts that column and drops the first.
    assert.deepEqual(nextSort(s, 'date'), [{ key: 'date', dir: 'asc' }]);
});

test('a press with Shift adds a column after the ones that sort, with the same three steps', () => {
    let s = nextSort([{ key: 'name', dir: 'asc' }], 'date', true);
    assert.deepEqual(s, [{ key: 'name', dir: 'asc' }, { key: 'date', dir: 'asc' }]);
    s = nextSort(s, 'date', true);
    assert.deepEqual(s, [{ key: 'name', dir: 'asc' }, { key: 'date', dir: 'desc' }]);
    assert.deepEqual(nextSort(s, 'date', true), [{ key: 'name', dir: 'asc' }]);
    // The first column turns in its place.
    assert.deepEqual(nextSort(s, 'name', true), [{ key: 'name', dir: 'desc' }, { key: 'date', dir: 'desc' }]);
    // No more than MAX_COLUMNS columns sort.
    const full = [{ key: 'a', dir: 'asc' }, { key: 'b', dir: 'asc' }, { key: 'c', dir: 'asc' }];
    assert.equal(MAX_COLUMNS, 3);
    assert.deepEqual(nextSort(full, 'd', true), full);
    assert.equal(ariaSort(s, 'date'), 'descending');
    assert.equal(ariaSort(s, 'other'), 'none');
});

test('values: numbers by size, text with digits as numbers, empty values last in both directions, equal rows keep their order', () => {
    const rows = [{ n: 'row 10', v: 2, id: 1 }, { n: 'row 9', v: 10, id: 2 }, { n: null, v: null, id: 3 }, { n: 'Row 9', v: '3', id: 4 }, { n: '', v: undefined, id: 5 }];
    const ids = (state, acc) => sortRows(rows, state, acc).map((r) => r.id);
    assert.deepEqual(ids([{ key: 'n', dir: 'asc' }]), [2, 4, 1, 3, 5]);
    assert.deepEqual(ids([{ key: 'n', dir: 'desc' }]), [1, 2, 4, 3, 5]);
    assert.deepEqual(ids([{ key: 'v', dir: 'asc' }]), [1, 4, 2, 3, 5]);
    assert.deepEqual(ids([{ key: 'v', dir: 'desc' }]), [2, 4, 1, 3, 5]);
    assert.deepEqual(ids([]), [1, 2, 3, 4, 5]);
    // A second column orders the rows the first leaves equal.
    assert.deepEqual(ids([{ key: 'n', dir: 'asc' }, { key: 'id', dir: 'desc' }]), [4, 2, 1, 5, 3]);
    // A column can sort by another value than the one in the row.
    assert.deepEqual(ids([{ key: 'len', dir: 'desc' }], { len: (r) => String(r.n ?? '').length }), [1, 2, 4, 3, 5]);
    assert.equal(rows[0].id, 1, 'the rows given are not changed');
    assert.equal(compareValues(true, false), 1);
    assert.equal(valueAt({ report: { added: 4 } }, 'report.added'), 4);
    // An object whose values are the rows.
    assert.deepEqual(sortRows({ x: { k: 2 }, y: { k: 1 } }, [{ key: 'k', dir: 'asc' }]).map((r) => r.k), [1, 2]);
});

test('the text form: a minus is descending, and a part that is not a plain column name is left out', () => {
    assert.equal(encodeSort([{ key: 'name', dir: 'asc' }, { key: 'signed_on', dir: 'desc' }]), 'name,-signed_on');
    assert.deepEqual(decodeSort('name,-signed_on'), [{ key: 'name', dir: 'asc' }, { key: 'signed_on', dir: 'desc' }]);
    assert.deepEqual(decodeSort('name;drop table users,--x, ,a b,ok,ok'), [{ key: 'ok', dir: 'asc' }]);
    assert.deepEqual(decodeSort('a,b,c,d').length, 3);
    assert.deepEqual(decodeSort(null), []);
});

/* ---- a headless mount of the real parts ---- */
function element(tag, text = '') {
    return Vue.markRaw({ tag, text, children: [], parent: null, props: {}, scrollWidth: 0, clientWidth: 0,
        addEventListener() {}, removeEventListener() {}, setAttribute(n, v) { this.props[n] = v; }, removeAttribute(n) { delete this.props[n]; } });
}
const renderer = Vue.createRenderer({
    createElement: element, createText: (t) => element('#text', t), createComment: (t) => element('#comment', t),
    insert(el, parent, anchor = null) { if (el.parent) el.parent.children.splice(el.parent.children.indexOf(el), 1); el.parent = parent; const i = parent.children.indexOf(anchor); if (i < 0) parent.children.push(el); else parent.children.splice(i, 0, el); },
    remove(el) { if (el.parent) el.parent.children.splice(el.parent.children.indexOf(el), 1); },
    patchProp(el, key, old, value) { el.props[key] = value; },
    setText: (el, t) => { el.text = t; }, setElementText: (el, t) => { el.text = t; el.children = []; },
    parentNode: (el) => el.parent, nextSibling: (el) => el.parent?.children[el.parent.children.indexOf(el) + 1] ?? null,
});
const nodesOf = (el) => [el, ...el.children.flatMap(nodesOf)];
const textOf = (el) => (el.tag === '#comment' ? '' : el.text + el.children.map(textOf).join(''));
const context = vm.createContext({ console });
const loaded = new Map();
async function load(rel) {
    if (loaded.has(rel)) return loaded.get(rel);
    const { descriptor } = parse(await readFile(path.join(JS, rel), 'utf8'));
    const mod = new vm.SourceTextModule(compileScript(descriptor, { id: rel, inlineTemplate: true }).content, { context });
    loaded.set(rel, mod);
    await mod.link((name) => {
        const values = name === 'vue' ? Vue : stubFor(name);
        assert.ok(values, `${rel} imports ${name}, which this test does not know`);
        return new vm.SyntheticModule(Object.keys(values), function () { for (const [k, v] of Object.entries(values)) this.setExport(k, v); }, { context });
    });
    await mod.evaluate();
    return mod;
}
const part = async (rel) => (await load(rel)).namespace.default;
function mount(t, component) {
    const root = element('root');
    const app = renderer.createApp(component);
    app.mount(root);
    t.after(() => app.unmount());
    return root;
}
const heads = (root) => nodesOf(root).filter((el) => el.tag === 'th');
const sortButton = (th) => nodesOf(th).find((el) => el.tag === 'button' && el.props.class === 'table-sort');
const bodyRows = (root) => nodesOf(root).filter((el) => el.tag === 'tr' && el.parent?.tag === 'tbody').map((tr) => tr.children.filter((c) => c.tag === 'td' || c.tag === 'th').map((c) => textOf(c).trim()));
const status = (root) => textOf(nodesOf(root).find((el) => el.props.role === 'status')).trim();

test('Ui/DataTable: a press on a column head sorts the rows and tells the state', async (t) => {
    const DataTable = await part('Components/Ui/DataTable.vue');
    const sent = [];
    const root = mount(t, { setup: () => () => Vue.h(DataTable, {
        columns: [{ key: 'name', label: 'Name' }, { key: 'n', label: 'Count' }, { key: 'act', label: 'Actions', sortable: false }, { key: 'none', label: '' }],
        rows: [{ name: 'Cora', n: 2 }, { name: 'abel', n: 2 }, { name: 'Bo', n: 1 }],
        onSort: (text) => sent.push(text),
    }) });
    await Vue.nextTick();
    const [name, count, act, none] = heads(root);
    assert.ok(sortButton(name) && sortButton(count), 'a column with a name has a sort button');
    assert.equal(sortButton(name).props.type, 'button', 'a real button: Enter, Space, a finger and the OK key of a remote press it');
    assert.ok(!sortButton(act) && !sortButton(none), 'a column that is marked, or has no name, has no button');
    assert.equal(name.props['aria-sort'], 'none');
    assert.equal(act.props['aria-sort'], undefined);
    assert.deepEqual(bodyRows(root).map((r) => r[0]), ['Cora', 'abel', 'Bo'], 'the first order is the order of the rows');

    sortButton(name).props.onClick({ shiftKey: false }); await Vue.nextTick();
    assert.deepEqual(bodyRows(root).map((r) => r[0]), ['abel', 'Bo', 'Cora']);
    assert.equal(heads(root)[0].props['aria-sort'], 'ascending');
    assert.equal(sortButton(heads(root)[0]).props['data-dir'], 'asc');
    assert.equal(status(root), 'Sorted by Name, ascending.');

    sortButton(heads(root)[0]).props.onClick({ shiftKey: false }); await Vue.nextTick();
    assert.deepEqual(bodyRows(root).map((r) => r[0]), ['Cora', 'Bo', 'abel']);
    assert.equal(heads(root)[0].props['aria-sort'], 'descending');

    sortButton(heads(root)[0]).props.onClick({ shiftKey: false }); await Vue.nextTick();
    assert.deepEqual(bodyRows(root).map((r) => r[0]), ['Cora', 'abel', 'Bo'], 'a third press gives the first order back');
    assert.equal(status(root), 'The table is in its original order.');

    // Count, then Name with Shift: two columns.
    sortButton(heads(root)[1]).props.onClick({ shiftKey: false }); await Vue.nextTick();
    sortButton(heads(root)[0]).props.onClick({ shiftKey: true }); await Vue.nextTick();
    assert.deepEqual(bodyRows(root).map((r) => r[0]), ['Bo', 'abel', 'Cora']);
    assert.equal(heads(root)[1].props['aria-sort'], 'ascending', 'aria-sort is on the first column of the sort');
    assert.equal(heads(root)[0].props['aria-sort'], 'none');
    assert.match(textOf(heads(root)[0]), /Sort level 2, ascending/, 'the second column says its place in words');
    assert.equal(status(root), 'Sorted by Count, ascending. Then: Sorted by Name, ascending.');
    assert.deepEqual(sent, ['name', '-name', '', 'n', 'n,name']);

    // The "Sort" list of the stacked form does the same work without the head row.
    const pick = nodesOf(root).find((el) => el.tag === 'select');
    assert.ok(pick, 'the list is drawn');
    assert.deepEqual(nodesOf(pick).filter((el) => el.tag === 'option').map((o) => o.props.value), ['', 'name', '-name', 'n', '-n']);
    pick.props.onChange({ target: { value: '-n' } }); await Vue.nextTick();
    assert.deepEqual(bodyRows(root).map((r) => r[1]), ['2', '2', '1']);
});

test('Ui/DataTable: a table the server pages asks the server and keeps the order of its page', async (t) => {
    const DataTable = await part('Components/Ui/DataTable.vue');
    const sent = [];
    const sort = Vue.ref('-signed_on');
    const root = mount(t, { setup: () => () => Vue.h(DataTable, {
        columns: [{ key: 'name', label: 'Name' }, { key: 'signed_on', label: 'Signed on' }],
        rows: [{ name: 'Zed', signed_on: '2026-12-01' }, { name: 'Ann', signed_on: '2026-12-09' }],
        remote: true, sort: sort.value, onSort: (text) => sent.push(text),
    }) });
    await Vue.nextTick();
    assert.equal(heads(root)[1].props['aria-sort'], 'descending', 'the head shows the sort the server applied');
    sortButton(heads(root)[0]).props.onClick({ shiftKey: false }); await Vue.nextTick();
    assert.deepEqual(sent, ['name']);
    assert.deepEqual(bodyRows(root).map((r) => r[0]), ['Zed', 'Ann'], 'the page is not sorted in the browser');
    sort.value = 'name'; await Vue.nextTick();
    assert.equal(heads(root)[0].props['aria-sort'], 'ascending');
});

test('Ui/DataTable with its sort off has plain heads', async (t) => {
    const DataTable = await part('Components/Ui/DataTable.vue');
    const root = mount(t, { setup: () => () => Vue.h(DataTable, { sortable: false, columns: [{ key: 'a', label: 'A' }], rows: [{ a: 1 }, { a: 2 }] }) });
    await Vue.nextTick();
    assert.ok(!nodesOf(root).some((el) => el.tag === 'button' || el.tag === 'select'));
    assert.equal(heads(root)[0].props['aria-sort'], undefined);
});

test('Ui/SortedRows with Ui/SortTh: the same sort for a table a page writes by hand', async (t) => {
    const SortedRows = await part('Components/Ui/SortedRows.vue');
    const SortTh = await part('Components/Ui/SortTh.vue');
    const sent = [];
    const copies = [{ id: 1, made: '2026-12-03', bytes: 900 }, { id: 2, made: '2026-12-01', bytes: 12000 }, { id: 3, made: '2026-12-02', bytes: 50 }];
    const root = mount(t, { setup: () => () => Vue.h(SortedRows, { rows: copies, onSort: (text) => sent.push(text) }, {
        default: ({ rows, sort }) => Vue.h('table', [
            Vue.h('thead', [Vue.h('tr', [
                Vue.h(SortTh, { sort, col: 'made', class: 'mine' }, () => 'Date'),
                Vue.h(SortTh, { sort, col: 'size', value: (c) => c.bytes, label: 'Size' }, () => 'Size (hint)'),
                Vue.h('th', 'Actions'),
            ])]),
            Vue.h('tbody', rows.map((c) => Vue.h('tr', { key: c.id }, [Vue.h('td', c.made), Vue.h('td', String(c.bytes)), Vue.h('td', 'x')]))),
        ]),
    }) });
    await Vue.nextTick();
    assert.equal(heads(root)[0].props.class, 'mine', 'the classes of the page go to the head cell');
    assert.equal(heads(root)[0].props.scope, 'col');
    assert.deepEqual(bodyRows(root).map((r) => r[0]), ['2026-12-03', '2026-12-01', '2026-12-02']);
    sortButton(heads(root)[0]).props.onClick({ shiftKey: false }); await Vue.nextTick();
    assert.deepEqual(bodyRows(root).map((r) => r[0]), ['2026-12-01', '2026-12-02', '2026-12-03']);
    assert.equal(heads(root)[0].props['aria-sort'], 'ascending');
    sortButton(heads(root)[1]).props.onClick({ shiftKey: false }); await Vue.nextTick();
    sortButton(heads(root)[1]).props.onClick({ shiftKey: false }); await Vue.nextTick();
    assert.deepEqual(bodyRows(root).map((r) => r[1]), ['12000', '900', '50'], 'the column sorts by its value function');
    assert.equal(status(root), 'Sorted by Size, descending.');
    assert.deepEqual(sent, ['made', 'size', '-size']);
    assert.equal(copies[0].id, 1, 'the list of the page is not changed');
});

/* ---- work row W-1079: a second sort column with no keyboard ---- */
test('setLevel: the "Then by" list sets and removes the second column', () => {
    const first = [{ key: 'n', dir: 'asc' }];
    assert.deepEqual(setLevel(first, 1, '-name'), [{ key: 'n', dir: 'asc' }, { key: 'name', dir: 'desc' }]);
    assert.deepEqual(setLevel(setLevel(first, 1, 'name'), 1, ''), first, 'none at the second level keeps the first column');
    assert.deepEqual(setLevel(first, 1, 'n'), first, 'the first column is not taken again');
    assert.deepEqual(setLevel(first, 0, ''), [], 'none at the first level ends the sort');
    assert.deepEqual(setLevel([], 1, 'name'), [{ key: 'name', dir: 'asc' }], 'with no first column the pick is the first column');
    assert.deepEqual(setLevel([{ key: 'n', dir: 'asc' }, { key: 'name', dir: 'asc' }], 0, '-x'), [{ key: 'x', dir: 'desc' }, { key: 'name', dir: 'asc' }], 'a new first column keeps the second');
});

test('Ui/DataTable: the "Then by" list adds a second column with no Shift key and removes it', async (t) => {
    const DataTable = await part('Components/Ui/DataTable.vue');
    const sent = [];
    const root = mount(t, { setup: () => () => Vue.h(DataTable, {
        columns: [{ key: 'name', label: 'Name' }, { key: 'n', label: 'Count' }],
        rows: [{ name: 'Cora', n: 2 }, { name: 'abel', n: 2 }, { name: 'Bo', n: 1 }],
        stack: false, onSort: (text) => sent.push(text),
    }) });
    await Vue.nextTick();
    const then = () => nodesOf(root).find((el) => el.tag === 'label' && 'data-sort-then' in el.props);
    assert.ok(!then(), 'no second column before a first one');

    // A finger or the OK key of a remote presses the head: no Shift key.
    sortButton(heads(root)[1]).props.onClick({}); await Vue.nextTick();
    assert.ok(then(), 'the list is drawn at every width, also when the table does not stack');
    const select = nodesOf(then()).find((el) => el.tag === 'select');
    assert.deepEqual(nodesOf(select).filter((el) => el.tag === 'option').map((o) => o.props.value), ['', 'name', '-name'], 'the first column is not offered again');
    select.props.onChange({ target: { value: 'name' } }); await Vue.nextTick();
    assert.deepEqual(bodyRows(root).map((r) => r[0]), ['Bo', 'abel', 'Cora'], 'Count, then Name');
    assert.equal(status(root), 'Sorted by Count, ascending. Then: Sorted by Name, ascending.');
    assert.match(textOf(heads(root)[0]), /Sort level 2, ascending/);

    // The same list takes the second column away.
    nodesOf(then()).find((el) => el.tag === 'select').props.onChange({ target: { value: '' } }); await Vue.nextTick();
    assert.deepEqual(bodyRows(root).map((r) => r[0]), ['Bo', 'Cora', 'abel'], 'Count only: equal rows keep their order');
    assert.deepEqual(sent, ['n', 'n,name', 'n']);
});

test('Ui/SortedRows: the "Then by" list adds a second column with no Shift key', async (t) => {
    const SortedRows = await part('Components/Ui/SortedRows.vue');
    const SortTh = await part('Components/Ui/SortTh.vue');
    const sent = [];
    const copies = [{ id: 1, kind: 'b', bytes: 900 }, { id: 2, kind: 'a', bytes: 12000 }, { id: 3, kind: 'a', bytes: 50 }];
    const root = mount(t, { setup: () => () => Vue.h(SortedRows, { rows: copies, onSort: (text) => sent.push(text) }, {
        default: ({ rows, sort }) => Vue.h('table', [
            Vue.h('thead', [Vue.h('tr', [
                Vue.h(SortTh, { sort, col: 'kind', label: 'Kind' }, () => 'Kind'),
                Vue.h(SortTh, { sort, col: 'bytes', label: 'Size' }, () => 'Size'),
            ])]),
            Vue.h('tbody', rows.map((c) => Vue.h('tr', { key: c.id }, [Vue.h('td', c.kind), Vue.h('td', String(c.bytes))]))),
        ]),
    }) });
    await Vue.nextTick();
    sortButton(heads(root)[0]).props.onClick({}); await Vue.nextTick();
    const select = nodesOf(nodesOf(root).find((el) => el.tag === 'label' && 'data-sort-then' in el.props)).find((el) => el.tag === 'select');
    select.props.onChange({ target: { value: '-bytes' } }); await Vue.nextTick();
    assert.deepEqual(bodyRows(root).map((r) => r[1]), ['12000', '50', '900'], 'Kind, then Size descending');
    assert.deepEqual(sent, ['kind', 'kind,-bytes']);
});

/* ---- every table of the app ---- */
function vueFiles(dir) {
    return readdirSync(dir, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? vueFiles(path.join(dir, e.name)) : e.name.endsWith('.vue') ? [path.join(dir, e.name)] : []));
}
/** The tables of a file, in the order of the file: { start, end } of each <table>…</table>, nested ones too. */
function tablesOf(source) {
    const out = [], open = [];
    for (const m of source.matchAll(/<table\b|<\/table>/g)) {
        if (m[0] === '</table>') out.push({ start: open.pop(), end: m.index + m[0].length });
        else open.push(m.index);
    }
    return out.sort((a, b) => a.start - b.start);
}
/** True when the place `at` of the source is inside an open <SortedRows> element. */
function inSortedRows(source, at) {
    const before = source.slice(0, at);
    return (before.match(/<SortedRows\b/g) || []).length > (before.match(/<\/SortedRows>/g) || []).length;
}

test('every table is the shared table, or has the shared sort, or is listed with its reason', () => {
    const seen = new Set(), off = {};
    const faults = [];
    for (const file of vueFiles(JS)) {
        const rel = path.relative(JS, file).split(path.sep).join('/');
        const source = readFileSync(file, 'utf8').replace(/<!--[\s\S]*?-->/g, (c) => ' '.repeat(c.length));
        const template = source.slice(source.indexOf('<template'));
        const offCount = (template.match(/<DataTable\b[^>]*:sortable="false"/g) || []).length;
        if (offCount) off[rel] = offCount;
        if (rel === 'Components/Ui/DataTable.vue') continue;
        tablesOf(template).forEach((table, n) => {
            const key = `${rel}#${n}`;
            const block = template.slice(table.start, table.end);
            // The heads of this table: the ones of a table inside it are not its own.
            const inner = tablesOf(block).filter((x) => x.start > 0);
            const own = inner.reduce((text, x) => text.replace(block.slice(x.start, x.end), ''), block);
            const sorts = inSortedRows(template, table.start) && /<SortTh\b/.test(own) && /in sortedRows"/.test(own);
            if (key in TABLES_APART) {
                seen.add(key);
                if (sorts) faults.push(`${key} is on the list of tables with no sort, and it sorts. Take it off the list.`);
            } else if (!sorts) {
                faults.push(`${key} draws a table outside Ui/DataTable with no sort. Use Ui/DataTable, or put the table in Ui/SortedRows with Ui/SortTh heads, or list it in TABLES_APART with its reason.`);
            }
        });
    }
    for (const key of Object.keys(TABLES_APART)) {
        if (!seen.has(key)) faults.push(`${key} is on the list of tables with no sort, and no such table exists.`);
        assert.ok(TABLES_APART[key].length > 30, `${key} has a reason`);
    }
    assert.deepEqual(Object.fromEntries(Object.entries(off)), Object.fromEntries(Object.entries(DATATABLES_APART).map(([k, v]) => [k, v[0]])),
        'A Ui/DataTable with :sortable="false" is listed in DATATABLES_APART with its reason.');
    assert.deepEqual(faults, []);
});

test('the server sort reads its columns from a list of the table and never from the request', () => {
    const php = readFileSync(path.join(ROOT, 'app', 'Support', 'TableSort.php'), 'utf8');
    assert.match(php, /array_key_exists\(\$key, \$allowed\)/, 'a key of the request is held to the list');
    assert.doesNotMatch(php, /orderBy\(\$key|orderByRaw\(\$key|orderBy\(\$part|orderBy\(\$text/, 'the text of the request is never an order');
    const signers = readFileSync(path.join(ROOT, 'app', 'Http', 'Presenters', 'PetitionSigners.php'), 'utf8');
    assert.match(signers, /TableSort::apply\(\$query, \$sort, self::sorts\(\), 'petition_signatures\.user_id'\)/);
    const page = readFileSync(path.join(JS, 'Pages', 'Civic', 'PetitionDetail.vue'), 'utf8');
    assert.match(page, /<DataTable[\s\S]*?remote[\s\S]*?@sort="signersSort"/, 'the list of signers is a table the server sorts');
    // W-1083: the geodata review table asks the server, which holds each kind to its list.
    const review = readFileSync(path.join(ROOT, 'app', 'Services', 'DataReviewService.php'), 'utf8');
    assert.match(review, /TableSort::read\(\$sort, \$allowed\)/, 'the review queries read the sort through the list of their kind');
    const reviewPage = readFileSync(path.join(JS, 'Components', 'Setup', 'ReviewIssuesSection.vue'), 'utf8');
    assert.match(reviewPage, /<SortedRows[\s\S]*?remote[\s\S]*?@sort="\(text\) => changeSort\(cat, text\)"/, 'the review table is a table the server sorts');
    assert.match(reviewPage, /qs\.set\('sort', sortText\.value\[cat\.key\]\)/, 'the review table sends its sort to the server');
});
