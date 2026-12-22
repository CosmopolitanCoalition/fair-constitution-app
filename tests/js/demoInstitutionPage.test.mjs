// node --experimental-vm-modules --test tests/js/demoInstitutionPage.test.mjs
//
// W-0828: the legislature, executive and court detail pages of the display-only demo
// (Pages/Demo/Institution.vue, /demo/<kind>).
//   - each page shows its own band only: the chamber with its members and districts, the
//     executive with its head and departments, the court with its judges; each marked made-up;
//   - every c_demo key the page names exists in English;
//   - on the light theme every colour token of the bands and the page has a light value, and the
//     text the bands draw meets its contrast limit on the light card surface.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';
import { LIMITS, measure, readThemes } from '../../scripts/style/theme-contrast.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const CAT = englishCatalogue();
const en = JSON.parse(read('resources/js/i18n/locales/en/c_demo.json'));
const PAGE = read('resources/js/Pages/Demo/Institution.vue');
const BANDS = read('resources/js/Components/Demo/DemoDisplayBands.vue');

const DEMO = {
    place: { id: 'p1', name: 'Lisbon', href: '/jurisdictions/lisbon' },
    load_href: '/setup/flow',
    demo: {
        place: { id: 'p1', name: 'Lisbon', population: 545000 },
        people: { residents: 545000 },
        legislature: { seats: 82, district_count: 2, districts: [{ n: 1, seats: 41 }, { n: 2, seats: 41 }], members: [{ name: 'Ana Silva', district: 1 }, { name: 'Rui Costa', district: 2 }], more: 80 },
        executive: { head: { name: 'Marta Lopes', role_key: 'demo_role_head' }, ministers: [{ name: 'João Reis', role_key: 'demo_role_minister_finance', department_key: 'demo_dept_finance' }] },
        court: { judges: [{ name: 'Inês Faria' }, { name: 'Luís Matos' }, { name: 'Sara Pinto' }, { name: 'Tiago Rocha' }, { name: 'Vera Nunes' }] },
        organizations: [{ name_key: 'demo_org_name_cooperative', name_params: { place: 'Lisbon' }, type_key: 'demo_org_type_cooperative' }],
        activity: [{ kind_key: 'demo_activity_vote_held', params: { yes: 50, no: 3 }, days_ago: 2 }],
        notes: ['demo_note_made_up'],
    },
};

async function page(kind) {
    const loader = createLoader({
        stubs: {
            '@/Layouts/AppShellV2.vue': { default: { render: () => null } },
            '@inertiajs/vue3': {
                Head: { render: () => null },
                Link: { props: ['href'], setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()) },
            },
            '@/Components/Ui/Card.vue': {
                default: { props: ['as'], setup: (props, { slots }) => () => h('section', { class: 'card' }, [slots.title?.(), slots.default?.()]) },
            },
        },
        globals: { window: { location: { pathname: '/demo/' + kind } }, document: { documentElement: { lang: 'en' } } },
    });
    const Page = await loader.load('resources/js/Pages/Demo/Institution.vue');
    const m = mount(Page, { kind, demo: structuredClone(DEMO) });
    await settle(4);
    return m;
}

const bands = (m) => m.find((n) => n.props && n.props['data-demo-band'] !== undefined).map((n) => n.props['data-demo-band']);

test('the legislature page shows the chamber only, with its members and districts, marked made-up', async () => {
    const m = await page('legislature');
    assert.deepEqual(m.errors, []);
    assert.deepEqual(bands(m), ['legislature']);
    const text = m.text();
    assert.ok(text.includes(CAT['c_demo.demo_detail_title_legislature'].replace('{place}', 'Lisbon')), text);
    assert.ok(text.includes('Ana Silva') && text.includes('Rui Costa'));
    assert.ok(text.includes(en.demo_label_band_made_up));
    assert.ok(!text.includes('Marta Lopes') && !text.includes('Inês Faria'), 'no other band');
});

test('the executive page shows the head and the departments only', async () => {
    const m = await page('executive');
    assert.deepEqual(bands(m), ['executive']);
    const text = m.text();
    assert.ok(text.includes('Marta Lopes') && text.includes('João Reis'));
    assert.ok(text.includes(en.demo_title_departments));
    assert.ok(text.includes(en.demo_dept_finance));
    assert.ok(!text.includes('c_demo.'), 'no raw key on the page');
    assert.ok(!text.includes('Ana Silva'));
});

test('the court page shows the judges only', async () => {
    const m = await page('court');
    assert.deepEqual(bands(m), ['court']);
    const text = m.text();
    for (const j of DEMO.demo.court.judges) assert.ok(text.includes(j.name), j.name);
    assert.ok(!text.includes('Marta Lopes'));
});

test('every c_demo key the page names exists in English', () => {
    const named = [...PAGE.matchAll(/c_demo\.(demo_[a-z0-9_]+)/g)].map((x) => x[1]).filter((k) => !k.endsWith('_'));
    for (const kind of ['legislature', 'executive', 'court']) named.push('demo_detail_title_' + kind);
    assert.ok(named.length >= 8);
    for (const k of named) assert.equal(typeof en[k], 'string', k);
});

test('on the light theme every colour of the bands and the page has a value and reads clearly', () => {
    const { light } = readThemes();
    const style = (src) => src.slice(src.indexOf('<style'));
    const used = new Set([...`${style(BANDS)}\n${style(PAGE)}`.matchAll(/var\((--gov-[a-z0-9-]+)\)/g)].map((x) => x[1]));
    assert.ok(used.size >= 4, [...used].join(', '));
    for (const name of used) assert.ok(light.has(name), `${name} has a light value`);
    // The bands sit on the card surface: body text, the muted flag and the link, and the dashed edge.
    assert.ok(measure('var(--gov-fg)', 'var(--gov-surface)', light) >= LIMITS.body);
    assert.ok(measure('var(--gov-fg-muted)', 'var(--gov-surface)', light) >= LIMITS.secondary);
    assert.ok(measure('var(--gov-link)', 'var(--gov-surface)', light) >= LIMITS.secondary);
    assert.ok(measure('var(--gov-border-strong)', 'var(--gov-surface)', light) >= LIMITS.edgeStrongLight);
});
