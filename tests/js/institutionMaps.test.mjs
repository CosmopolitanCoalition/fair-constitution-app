// node --experimental-vm-modules --test tests/js/institutionMaps.test.mjs
//
// Work row W-0711: the maps page of a court, a legislature, a place or an organization.
//   - a map shows its purpose, its status and its areas with their places;
//   - a reader gets no form; a person who may file sends the areas as names and place ids;
//   - the court for one subject is an act of the legislature with its own fields;
//   - the page has its rule in the space map.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { h, reactive } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { spaceOfUrl } from '../../resources/js/lib/spaces.js';

const slot = (tag) => ({ default: { props: ['title', 'body'], setup(p, { slots }) { return () => h(tag, null, [p.title, p.body, slots.default?.()]); } } });
const MAP = { id: 'm1', name: 'Water districts', purpose: 'Water cases', description: null, status: 'active', adopted_at: null,
    areas: [{ id: 'a1', name: 'Upper river', places: [{ id: 'p1', name: 'North', href: '/jurisdictions/north' }] }] };

async function pageOf(props) {
    const posts = [];
    const useForm = (first) => {
        let change = (d) => d;
        const form = reactive({ ...first, errors: {}, processing: false, reset() {},
            transform(fn) { change = fn; return form; },
            post(url) { posts.push([url, JSON.parse(JSON.stringify(change({ name: form.name, purpose: form.purpose, description: form.description, areas: form.areas })))]); } });
        posts.form = form;
        return form;
    };
    const loader = createLoader({ stubs: {
        '@inertiajs/vue3': { useForm, usePage: () => ({ props: { flash: {}, errors: {} } }),
            Link: { props: ['href'], setup(p, { slots }) { return () => h('a', { href: p.href }, slots.default?.()); } } },
        '@/Layouts/AppShellV2.vue': slot('div'), '@/Components/Community/CivicPage.vue': slot('main'), '@/Components/Community/CivicChip.vue': slot('span'),
        '@/Components/Frame/FrameCard.vue': slot('section'), '@/Components/Frame/EmptyState.vue': slot('div'), '@/Components/Ui/Banner.vue': slot('div'),
        '@/Components/Ui/Btn.vue': { default: { setup(_, { slots }) { return () => h('button', null, slots.default?.()); } } },
        '@/Components/Ui/Field.vue': { default: { props: ['label'], setup(p, { slots }) { return () => h('div', null, [h('label', null, p.label), slots.control?.({ id: 'f', describedBy: null })]); } } },
    } });
    const Page = await loader.load('resources/js/Pages/Maps/InstitutionMaps.vue');
    const m = mount(Page, { surface: {}, postUrl: '/institution-maps/judiciary/c1', maps: [],
        holder: { type: 'judiciary', id: 'c1', name: 'Water Court', href: '/judiciaries/c1', subject: 'Water' }, ...props });
    await settle();
    assert.equal(m.errors.length, 0, String(m.errors[0]));
    return { m, posts, tags: (tag) => m.find((n) => n.tag === tag) };
}

test('a reader sees the purpose, the status and the places of each area, and no form', async () => {
    const { m, tags } = await pageOf({ maps: [MAP] });
    for (const words of ['Maps of Water Court', 'Water districts', 'Water cases', 'Upper river', 'North']) assert.ok(m.text().includes(words), words + ' in ' + m.text());
    assert.ok(tags('a').some((n) => n.props.href === '/jurisdictions/north'));
    assert.equal(tags('form').length, 0);
    assert.doesNotMatch(m.text(), /c_institutions\.|[\u2014\u2013]/);
});

test('a person who may file sends each area as a name and its place ids, once the map is complete', async () => {
    const { posts, tags } = await pageOf({ canFile: true });
    const send = () => tags('form')[0].props.onSubmit({ preventDefault() {} });
    assert.equal(posts.form.purpose, 'Water', 'the purpose starts with the subject of the court');
    send();
    assert.equal(posts.length, 0, 'an incomplete map is not sent');
    Object.assign(posts.form, { name: 'Water districts', areas: [{ name: 'Upper river', places: [{ id: 'p1', name: 'North' }] }] });
    await settle();
    send();
    assert.deepEqual(posts[0], ['/institution-maps/judiciary/c1', { name: 'Water districts', purpose: 'Water', description: '', areas: [{ name: 'Upper river', places: ['p1'] }] }]);
});

test('the maps page has its place in the space map, and the legislature page offers the court for one subject', () => {
    assert.equal(spaceOfUrl('/institution-maps/judiciary/c1'), 'community');
    assert.equal(spaceOfUrl('/institution-maps/organization/o1'), 'organizations');
    const acts = readFileSync(new URL('../../resources/js/Pages/Legislature/InstitutionActs.vue', import.meta.url), 'utf8');
    assert.match(acts, /'create-subject-court': \[input\('subject'/);
});
