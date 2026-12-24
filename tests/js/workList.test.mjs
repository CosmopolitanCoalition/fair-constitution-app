/* W-1109: a task list that holds a list of work. The helpers send only what changed; the pages show the
   rows of the server, open a task with its history, and never write a file before its check. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8');
const words = JSON.parse(read('resources/js/i18n/locales/en/c_worklist.json'));
const PAGES = ['Pages/Personal/TaskLists.vue', 'Pages/Personal/WorkList.vue', 'Pages/Personal/WorkListImport.vue', 'Components/WorkList/TaskDetail.vue', 'Components/WorkList/ListSettings.vue', 'lib/workList.js'];

const LIST = {
    id: 'l1', name: 'Garden plan', number_prefix: 'G-', can_change: true, household_id: null, organization_id: null,
    statuses: [{ key: 'open', is: 'open', name: null }, { key: 'doing', is: 'open', name: null }, { key: 'done', is: 'done', name: 'Planted' }],
    sections: [{ id: 'S1', name: 'Spring' }], people: [{ id: 'u1', name: 'Ann' }],
    counts: { total: 60, blocked: 1, section: { S1: 60 }, state: { open: 59, done: 1 }, kind: { build: 60 }, blocker: { none: 59, device: 1 }, assignees: [{ kind: 'agent', name: 'Builder' }] },
};
const TASK = (over = {}) => ({
    id: 't1', number: 'G-1', title: 'Dig', state: 'open', status: 'open', section: 'S1', kind: 'build', blocker: 'device', blocked: true, due_at: null, notes: 'The bed by the wall.',
    done_when: 'The bed is deep.', waits_on: [{ id: 't9', number: 'G-9', title: 'Buy a spade', open: true }], needed_by: [], sources: [{ list: 'old', ref: 'x1', text: 'A note' }], evidence: ['photo'],
    assignee: { kind: 'agent', id: null, name: 'Builder' }, more: { size: 'small' }, can_change: true, ...over,
});
const HISTORY = { data: [
    { id: 'h2', date: '2026-12-24', imported: false, by: { kind: 'agent', name: 'Builder', for: 'Ann' }, changes: [{ f: 'state', from: 'open', to: 'done' }], note: null },
    { id: 'h1', date: '2026-12-01', imported: true, by: null, changes: [], note: 'From the plan.' },
], meta: { total: 2, page: 1, per_page: 20 } };

async function mounted(file, props, answers = {}, url = '/workspace/tasks/lists/l1') {
    const { h } = await import('vue');
    const { createLoader, mount, settle } = await import('./lib/sfcMount.mjs');
    const calls = [], visits = [];
    const api = (path, method = 'GET', body = null) => {
        calls.push([method, path, body]);
        const hit = Object.entries(answers).find(([k]) => new RegExp(k).test(`${method} ${path}`));
        if (hit) return hit[1];
        if (path === '/projects') return { data: [LIST] };
        if (path.startsWith('/projects/')) return { data: LIST };
        if (path.includes('/history')) return HISTORY;
        if (path.startsWith('/tasks?')) return { data: [TASK()], meta: { total: 60, page: 1, pages: 2, per_page: 50 } };
        return { data: TASK({ id: path.includes('G-9') || path.includes('t9') ? 't9' : 't1' }) };
    };
    const wapi = async (path, method, body) => api(path, method, body);
    const { ref } = await import('vue');
    const slot = (name) => ({ default: { inheritAttrs: false, setup: (p, { slots, attrs }) => () => h('section', { 'data-stub': name, ...attrs }, [attrs.title ? h('h1', attrs.title) : null, slots.intro?.(), slots.actions?.(), slots.tabs?.(), slots.default?.()]) } });
    const loader = createLoader({
        stubs: {
            '@/lib/workspaceApi': { wapi, parseTs: (v) => new Date(v), isoDate: (d) => d.toISOString().slice(0, 10) },
            './csrf.js': { csrfFetch: async (u, o) => { calls.push([o.method, u, Object.fromEntries([...o.body.entries()].map(([k, v]) => [k, typeof v === 'string' ? v : v.name]))]); return { ok: true, status: 200, json: async () => ({ data: answers.import(Object.fromEntries(o.body.entries())) }) }; } },
            '@/composables/useChangeFeed.js': { useChangeFeed: () => {} },
            '@/composables/useAssistant.js': { assistantItem: () => null },
            '@/lib/spokenAct': { useSpoken: () => {} },
            '@/Components/Me/MePage.vue': slot('page'),
            '@/Components/Ui/CarSayIt.vue': slot('car'),
            '@/Components/Labels/LabelFilter.vue': slot('labels'),
            '@/Components/Labels/ItemLabels.vue': slot('item-labels'),
            '@/Components/Flows/FlowLaunchCards.vue': slot('guide'),
            '@inertiajs/vue3': { Link: { inheritAttrs: false, setup: (p, { slots, attrs }) => () => h('a', attrs, slots.default?.()) }, router: { visit: (u) => visits.push(u) }, usePage: () => ({ url, props: {} }) },
        },
        globals: {
            FormData, File, URL, URLSearchParams,
            window: { confirm: () => true, location: { href: `http://box.test${url}` }, history: { state: null, replaceState: (s, t, u) => visits.push(String(u)) } },
            document: { querySelector: () => null, getElementById: () => null },
        },
    });
    const m = mount(await loader.load(`resources/js/${file}`), props);
    await settle(12);
    return { m, calls, visits, settle, ref };
}
const button = (m, label) => m.find((n) => n.tag === 'button' && ((n.props['aria-label'] || '') === label || textOf(n) === label))[0];
const textOf = (n) => (n.children || []).map((c) => (c.type === 'text' ? c.text : c.type === 'el' ? textOf(c) : '')).join('').trim();

test('every text key of the task lists is in the English file, and every text is used', () => {
    const src = PAGES.map((f) => read(`resources/js/${f}`)).join('\n') + read('resources/js/Pages/Personal/Tasks.vue') + read('resources/js/registry/surfaces.js') + read('resources/js/registry/pageLearn.js');
    const used = new Set([...src.matchAll(/c_worklist\.([a-z_]+[a-z])\b/g)].map((x) => x[1]));
    const made = { view_: ['open', 'blocked', 'mine', 'closed', 'all'], sort_: ['order', 'number', 'title', 'due', 'changed', 'section', 'state'], imp_c_: ['new', 'changed', 'same', 'kept', 'conflict', 'removed'],
        means_: ['open', 'done', 'cancelled'], st_: ['open', 'doing', 'blocked', 'awaiting_go', 'deferred', 'done', 'moot'], h_: ['added', 'removed'],
        f_: ['title', 'section', 'kind', 'blocker', 'priority', 'sort_order', 'state', 'due_at', 'assignee', 'depends_on', 'list', 'notes', 'done_when', 'sources'] };
    for (const [p, list] of Object.entries(made)) for (const k of list) used.add(p + k);
    for (const k of ['mine', 'household', 'organization']) used.add(k);
    assert.deepEqual([...used].filter((k) => !(k in words) && !Object.keys(made).some((p) => p.startsWith(k) || k + '_' === p)), []);
    assert.deepEqual(Object.keys(words).filter((k) => !used.has(k)), []);
    assert.ok(!JSON.stringify(words).includes('—'));
});

test('a change sends only what the person changed, and a chosen status wins over the view', async () => {
    const { draftOf, patchOf: patch, searchOf, noFilters, keyFor } = await (await import('./lib/sfcMount.mjs'))
        .createLoader({ stubs: { './csrf.js': { csrfFetch: null }, './say.js': { say: null }, './workspaceApi.js': { parseTs: null, isoDate: null } }, globals: { URLSearchParams } }).load('resources/js/lib/workList.js', { module: true });
    // The page code runs in its own realm, so its objects are copied before they are compared.
    const patchOf = (task, d) => JSON.parse(JSON.stringify(patch(task, d)));
    const t = TASK(), d = draftOf(t);
    assert.deepEqual(patchOf(t, d), {});
    assert.deepEqual(patchOf(t, { ...d, state: 'done', who: 'u1', waits: 'G-9; G-4', blocker: '', note: ' Dug it. ' }),
        { state: 'done', blocker: null, depends_on: ['G-9', 'G-4'], assignee: { kind: 'person', id: 'u1' }, note: 'Dug it.' });
    assert.deepEqual(patchOf(t, { ...d, who: 'agent', agent: 'Other' }), { assignee: { kind: 'agent', name: 'Other' } });
    assert.match(searchOf('l1', noFilters()), /status=open/);
    assert.doesNotMatch(searchOf('l1', { ...noFilters(), state: 'done' }), /status=/);
    assert.match(searchOf('l1', { ...noFilters(), view: 'blocked' }), /blocked=1/);
    assert.deepEqual([keyFor('Été prochain', []), keyFor('Idea', ['idea']), keyFor('計画', [])], ['ete_prochain', 'idea_2', 'part']);
});

test('the list shows its rows and counts, and a task opens with its facts and a history that names who', async () => {
    const { m, calls, settle } = await mounted('Pages/Personal/WorkList.vue', { listId: 'l1' });
    assert.deepEqual(m.errors, []);
    assert.match(m.text(), /Garden plan.*60 tasks.*1 blocked.*G-1.*Dig.*S1: Spring · Given to Builder.*Blocked by: device.*Page 1 of 2/s);
    const row = button(m, 'Open G-1, Dig');
    assert.equal(row.props['aria-expanded'], 'false');
    await row.props.onClick();
    await settle(12);
    assert.deepEqual(m.errors, []);
    assert.match(m.text(), /The bed by the wall\..*The bed is deep\..*G-9, not finished.*Buy a spade.*old, x1, A note.*photo.*small/s);
    assert.match(m.text(), /Builder, an agent for Ann.*Status: Open to Planted\..*From the file.*From the plan\./s);
    assert.equal(button(m, 'Close G-1, Dig').props['aria-expanded'], 'true');
    await button(m, 'Next page').props.onClick();
    await settle();
    assert.match(calls.filter((c) => c[1].startsWith('/tasks?')).at(-1)[1], /page=2/);
});

test('a link opens a task that is not on this page of the list', async () => {
    const { m, calls } = await mounted('Pages/Personal/WorkList.vue', { listId: 'l1' }, {}, '/workspace/tasks/lists/l1?task=G-9');
    assert.deepEqual(m.errors, []);
    assert.ok(calls.some((c) => c[1] === '/tasks/G-9?project_id=l1'));
    assert.equal(m.find((n) => n.props?.['data-wl-open'] === '' && n.props?.['aria-labelledby'] === 'wl-front').length, 1);
});

test('a list a person may only read has no form', async () => {
    const { m } = await mounted('Pages/Personal/WorkList.vue', { listId: 'l1' }, { '^GET /projects/l1': { data: { ...LIST, can_change: false } } });
    assert.deepEqual(m.errors, []);
    assert.doesNotMatch(m.text(), /Add a task|Settings of the list|Bring in a file/);
});

test('the lists page groups the lists by owner and makes a numbered list', async () => {
    const owners = [{ type: 'household', id: 'h1', name: 'Our home' }];
    const { m, calls, visits, settle } = await mounted('Pages/Personal/TaskLists.vue', { owners }, { '^POST /projects$': { data: { id: 'l3' } }, '^GET /projects$': { data: [LIST, { ...LIST, id: 'l2', name: 'Chores', household_id: 'h1', can_change: false, number_prefix: null }] } }, '/workspace/tasks/lists');
    assert.deepEqual(m.errors, []);
    assert.match(m.text(), /My lists.*Garden plan.*Numbered.*Lists of my household.*Chores.*Our home.*You can read this list/s);
    const fields = m.find((n) => n.tag === 'input' || n.tag === 'select').filter((n) => n.props['onUpdate:modelValue']);
    globalThis.document = { activeElement: null }; // v-model of Vue reads the field in focus
    fields[0].props['onUpdate:modelValue']('Roof');
    fields[1].props['onUpdate:modelValue']('household:h1');
    fields[2].props['onUpdate:modelValue']('R-');
    await m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault() {}, stopPropagation() {} });
    await settle();
    delete globalThis.document;
    assert.deepEqual(JSON.parse(JSON.stringify(calls)), [['GET', '/projects', null], ['POST', '/projects', { name: 'Roof', number_prefix: 'R-', household_id: 'h1' }]]);
    assert.deepEqual([m.errors, visits], [[], ['/workspace/tasks/lists/l3']]);
});

test('a file is checked first, and the write carries the proof of that check', async () => {
    const seen = 'a'.repeat(64);
    const answer = (sent) => ({ rows: 3, sections: 1, history: 7, waits: 2, counts: { new: 2, changed: 0, same: 1, kept: 0, conflict: 0, removed: 0 }, named: [{ number: 'G-1', title: 'Dig', what: 'new' }],
        not_in_file: 0, problems: ['G-3 waits on G-8. The file has no G-8.'], problem_count: 1, seen, written: sent.write === '1', project_id: sent.write === '1' ? 'l1' : null });
    const { m, calls, settle } = await mounted('Pages/Personal/WorkListImport.vue', { owners: [] }, { import: answer }, '/workspace/tasks/import?list=l1');
    assert.deepEqual(m.errors, []);
    m.find((n) => n.tag === 'input' && n.props.type === 'file')[0].props.onChange({ target: { files: [new File(['{}'], 'work.json')] } });
    await settle();
    const form = m.find((n) => n.tag === 'form')[0];
    await form.props.onSubmit({ preventDefault() {}, stopPropagation() {} });
    await settle(12);
    assert.deepEqual(m.errors, []);
    assert.deepEqual(calls.at(-1), ['POST', '/workspace/api/projects/l1/import', { file: 'work.json', conflicts: 'keep' }]);
    assert.match(m.text(), /What will happen.*Nothing is written yet\. Tasks: 3\. Sections: 1\. Lines of history: 7\. Links between tasks: 2\..*G-3 waits on G-8/s);
    await button(m, 'Bring it in').props.onClick();
    await settle(12);
    assert.deepEqual(calls.at(-1)[2], { file: 'work.json', conflicts: 'keep', write: '1', seen });
    assert.match(m.text(), /The list is brought in\./);
    assert.ok(m.find((n) => n.tag === 'a' && n.props.href === '/workspace/tasks/lists/l1').length);
});
