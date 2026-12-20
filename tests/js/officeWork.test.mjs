/* Work row W-0866: the office card of the community home lists the open work of the office. A
   member with an open floor vote sees one row that names the bill and opens the chamber-vote flow
   at the step where the member chooses the vote. The rows come from App\Services\Flows\Offers\
   OfficeWork (read now, never stored); the link opens the run at that step through the `at` query
   of FlowController::page. */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));

async function home() {
    const slot = (tag) => ({ default: { props: ['title', 'icon', 'body', 'more', 'moreLabel', 'space', 'mark', 'intro'], setup(p, { slots }) {
        return () => h(tag, null, [p.title ? h('h2', null, p.title) : null, slots.default?.()]);
    } } });
    const loader = createLoader({
        stubs: {
            '@inertiajs/vue3': { Link: { props: ['href'], setup(p, { slots }) { return () => h('a', { href: p.href }, slots.default?.()); } } },
            '@/Components/Ui/Icon.vue': { default: { render: () => null } },
            '@/Components/Frame/SpaceHead.vue': slot('header'),
            '@/Components/Frame/FrameCard.vue': slot('section'),
            '@/Components/Frame/EmptyState.vue': slot('div'),
            '@/Components/Frame/SpacePages.vue': { default: { render: () => null } },
            '@/Components/Flows/FlowLaunchCards.vue': { default: { render: () => null } },
        },
        globals: { fetch: async () => ({ ok: false }) },
    });
    return loader.load('resources/js/Pages/Frame/CommunityHome.vue');
}

const VOTE = '0a1b2c3d-0000-4000-8000-000000000001';
const row = { kind: 'open-vote', vote_id: VOTE, title: 'Town bridge act', votable: 'bill', place: 'Riverton',
    href: '/flows/chamber-vote?subject=' + encodeURIComponent('vote:' + VOTE) + '&at=value' };

test('W-0866: the legislator card shows one row that names the bill and opens the flow at the vote step', async () => {
    const Page = await home();
    const m = mount(Page, { places: { current: null, chain: [] }, offices: ['R-09', 'R-22'], elections: [], work: { 'R-09': [row] } });
    await settle();
    assert.equal(m.errors.length, 0, String(m.errors[0]));
    const text = m.text();
    assert.match(text, /Vote on the bill: Town bridge act/);
    assert.match(text, /Riverton\. Cast your vote with the guide/);
    const hrefs = m.find((n) => n.tag === 'a').map((n) => n.props.href);
    const work = hrefs.filter((href) => href.startsWith('/flows/chamber-vote'));
    assert.deepEqual(work, [row.href], 'one row, on the legislator card only');
    assert.equal(text.split('Vote on the bill').length - 1, 1);
});

test('W-0866: the row opens the step where the member chooses the vote, and that step is shown in a real run', () => {
    const def = json('resources/flows/chamber-vote.json');
    const step = def.steps.find((s) => s.id === 'value');
    assert.ok(step, 'chamber-vote has the step value');
    assert.equal(step.chapter, 'vote');
    assert.deepEqual(step.when, { set: 'facts.subject.named' }, 'a real run with its vote named shows the step');
    const cast = def.steps.find((s) => s.id === 'cast');
    assert.ok(def.steps.indexOf(cast) > def.steps.indexOf(step), 'the cast act follows the choice');
    // The same link the server makes, and the page query that moves the run.
    assert.match(read('app/Services/Flows/Offers/OfficeWork.php'), /public const CAST_STEP = 'value';/);
    assert.match(read('app/Services/Flows/Offers/OfficeWork.php'), /'\/flows\/chamber-vote\?subject='\.rawurlencode\('vote:'/);
    assert.match(read('app/Http/Controllers/Flows/FlowController.php'), /\$request->query\('at'\)[\s\S]{0,300}moveTo\(\$def, \$row, \$holder, \$at\)/);
});

test('W-0866: a person with no open work sees the office pages and no work row', async () => {
    const Page = await home();
    const m = mount(Page, { places: { current: null, chain: [] }, offices: ['R-09'], elections: [], work: {} });
    await settle();
    assert.equal(m.errors.length, 0, String(m.errors[0]));
    assert.doesNotMatch(m.text(), /Vote on the bill|floor vote waits/);
});
