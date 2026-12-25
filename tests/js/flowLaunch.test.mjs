// node --experimental-vm-modules --test tests/js/flowLaunch.test.mjs
//
// Lane GF4: the launch points of the guided flows.
//   - FlowCard: Start shows only while the person may act, else one plain line on why not;
//     Practice first always; the practice state; a practice-only launch;
//   - the Learn by doing page lists every flow file, grouped by role, in the role order;
//   - every launch surface named in a flow file is placed on a page;
//   - the act screen: the act button says the act, a choice shows its label, and what each sample
//     person did reads from the move's own label.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';
import { h } from 'vue';
import { groupFlows, GROUP_ORDER } from '../../resources/js/flows/launch.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const CAT = englishCatalogue();
const FLOW_FILES = readdirSync(new URL('../../resources/flows/', import.meta.url)).filter((f) => f.endsWith('.json'));
const FLOWS = FLOW_FILES.map((f) => json('resources/flows/' + f)).filter((d) => d.listed !== false); // lane GF7: a flow with listed false has no card

/** A card as App\Services\Flows\FlowLaunch::card makes it. */
function cardOf(def, over = {}) {
    const practice = (def.modes || []).includes('practice');
    return {
        id: def.id, catalogue: def.catalogue, title: def.title, learn: def.learn ?? null, minutes: def.minutes ?? null,
        group: def.group ?? 'everyone', audience: def.audience, label: null, real: true, may_act: false, why: 'none',
        subject: '', href: '/flows/' + def.id, practice, practice_href: '/flows/' + def.id + '?mode=practice', practice_done: null,
        ...over,
    };
}
const flow = (id) => FLOWS.find((d) => d.id === id);

async function loadComponent(path, stubs = {}) {
    const loader = createLoader({ stubs, globals: { fetch: async () => ({ ok: false }) } });
    return loader.load(path);
}
const links = (m) => m.find((n) => n.tag === 'a').map((n) => ({ href: n.props.href, text: n.children.map((c) => c.text || '').join('').trim() }));

test('FlowCard: the person may act now: Start and Practice first, the minutes and what is learnt', async () => {
    const Card = await loadComponent('resources/js/Components/Flows/FlowCard.vue');
    const def = flow('ranked-ballot');
    const m = mount(Card, { card: cardOf(def, { may_act: true, why: null, label: 'rb_launch' }) });
    await settle();
    const text = m.text();
    assert.match(text, new RegExp(CAT['c_flow_civic_b.rb_title']));
    assert.match(text, new RegExp(CAT['c_flow_civic_b.rb_learn']));
    assert.match(text, /Takes about 6 minutes\./);
    assert.match(text, /Not practiced yet\./);
    const a = links(m);
    assert.deepEqual(a.map((l) => l.text), ['Start', 'Practice first']);
    assert.equal(a[0].href, '/flows/ranked-ballot');
    assert.equal(a[1].href, '/flows/ranked-ballot?mode=practice');
    assert.equal(m.errors.length, 0);
});

test('FlowCard: the person may not act now: no Start, one plain line on why, Practice first stays', async () => {
    const Card = await loadComponent('resources/js/Components/Flows/FlowCard.vue');
    const cases = [
        [cardOf(flow('chamber-vote'), { why: 'none' }), CAT['c_flow_launch.why_chamber_vote_none']],
        [cardOf(flow('chamber-vote'), { why: 'no_seat', subject: 'vote:00000000-0000-4000-8000-000000000001' }), CAT['c_flow_launch.why_no_seat']],
        [cardOf(flow('ranked-ballot'), { why: 'voted' }), CAT['c_flow_launch.why_voted']],
        [cardOf(flow('board-chair-vote'), { why: 'chair' }), CAT['c_flow_launch.why_chair']],
        [cardOf(flow('court-hearing'), { why: 'sign_in' }), CAT['c_flow_launch.why_sign_in']],
        [cardOf(flow('court-hearing'), { why: 'something_new' }), CAT['c_flow_launch.why_not_now']],
    ];
    for (const [card, line] of cases) {
        const m = mount(Card, { card });
        await settle();
        assert.ok(line, 'the catalogue holds the line');
        assert.ok(m.text().includes(line), card.id + ' ' + card.why + ': ' + m.text());
        assert.deepEqual(links(m).map((l) => l.text), ['Practice first'], card.id + ' ' + card.why);
    }
});

test('FlowCard: practice done shows the result and opens the practice again; a practice-only launch has no Start', async () => {
    const Card = await loadComponent('resources/js/Components/Flows/FlowCard.vue');
    const done = mount(Card, { card: cardOf(flow('add-task'), { may_act: true, why: null, practice_done: { passed: true, right: 2, of: 2, finished_at: '2026-12-18' } }) });
    await settle();
    assert.match(done.text(), /Practice done\. You passed the check\./);
    const a = links(done);
    assert.deepEqual(a.map((l) => l.text), ['Start', 'Practice again']);
    assert.equal(a[1].href, '/flows/add-task?mode=practice&again=1');

    const failed = mount(Card, { card: cardOf(flow('add-task'), { may_act: true, why: null, practice_done: { passed: false, right: 0, of: 2 } }) });
    await settle();
    assert.match(failed.text(), /Practice done\./);
    assert.doesNotMatch(failed.text(), /passed the check/);

    const only = mount(Card, { card: cardOf(flow('chamber-vote'), { real: false, may_act: false, why: null, label: 'leg_launch' }) });
    await settle();
    assert.ok(only.text().includes(CAT['c_flow_launch.practice_only']));
    assert.ok(only.text().includes(CAT['c_flow_civic_a.leg_launch']));
    assert.deepEqual(links(only).map((l) => l.text), ['Practice first']);
});

test('FlowCard: the buttons are links, reached by touch, keyboard and TV remote alike', () => {
    const src = read('resources/js/Components/Flows/FlowCard.vue');
    const template = src.slice(src.indexOf('<template>'));
    assert.doesNotMatch(template, /tabindex="-1"|<div[^>]*@click/, 'no click-only control');
    assert.match(template, /<a v-if="startShown" :href="card.href"/);
    // Lane F29-W5: an open practice run shows Continue in the place of the practice button.
    assert.match(template, /<a v-if="card.practice && open\?\.mode !== 'practice'" :href="practiceHref"/);
    assert.match(template, /<a v-if="open" :href="open.href"/);
});

test('every flow file has the words of its card in its catalogue, and its group has a name', () => {
    assert.ok(FLOWS.length >= 5, FLOWS.map((d) => d.id).join(', '));
    for (const d of FLOWS) {
        for (const k of [d.title, d.learn]) assert.ok(CAT[d.catalogue + '.' + k], d.id + ': ' + k);
        assert.ok(Number.isInteger(d.minutes), d.id + ': minutes');
        assert.ok(CAT['c_flow_launch.group_' + d.group.replace(/-/g, '_')], d.id + ': group ' + d.group);
        for (const l of d.launch || []) assert.ok(CAT[d.catalogue + '.' + l.label], d.id + ': launch label ' + l.label);
    }
});

test('the Learn by doing page: every flow file, grouped by role in the role order', async () => {
    const stubs = {
        '@/Layouts/AppShellV2.vue': { default: {} },
        '@/Components/Frame/EmptyState.vue': { default: { props: ['title', 'icon', 'body'], setup: (p) => () => h('p', null, p.title) } },
        '@/Components/Community/CivicPage.vue': {
            default: { props: ['surface', 'title', 'area'], setup(p, { slots }) {
                return () => h('main', null, [h('h1', null, p.title), slots.intro?.(), slots.default?.()]);
            } },
        },
    };
    const loader = createLoader({ stubs, globals: { fetch: async () => ({ ok: false }) } });
    const Page = await loader.load('resources/js/Pages/Learn/Flows.vue');
    const cards = FLOWS.map((d) => cardOf(d));
    const m = mount(Page, { flows: cards, signed_in: true });
    await settle();
    assert.equal(m.errors.length, 0, String(m.errors[0]));
    const text = m.text();
    assert.ok(text.startsWith(CAT['c_flow_launch.title']), text.slice(0, 80));
    for (const d of FLOWS) assert.ok(text.includes(CAT[d.catalogue + '.' + d.title]), 'listed: ' + d.id);
    const heads = m.find((n) => n.tag === 'h2').map((n) => n.children.map((c) => c.text).join('').trim());
    const want = groupFlows(cards).map((g) => CAT['c_flow_launch.group_' + g.group]);
    assert.deepEqual(heads, want);
    assert.deepEqual(want.slice(0, 5), GROUP_ORDER.map((g) => CAT['c_flow_launch.group_' + g]), 'voter, legislator, judge, board member, everyone');
    assert.doesNotMatch(text, /\{[a-z]+\}/, 'no unfilled name');
});

test('groupFlows: the role order, an unknown group last, the server order kept inside a group', () => {
    const c = (id, group) => ({ id, group });
    const got = groupFlows([c('a', 'everyone'), c('b', 'zeta'), c('c', 'judge'), c('d', 'voter'), c('e', 'judge'), c('f', undefined)]);
    assert.deepEqual(got.map((g) => g.group), ['voter', 'judge', 'everyone', 'zeta']);
    assert.deepEqual(got.find((g) => g.group === 'judge').flows.map((f) => f.id), ['c', 'e']);
    assert.deepEqual(got.find((g) => g.group === 'everyone').flows.map((f) => f.id), ['a', 'f']);
});

test('every launch surface of a flow file is placed on a page', () => {
    const pages = [];
    const walk = (dir) => {
        for (const e of readdirSync(new URL('../../' + dir + '/', import.meta.url), { withFileTypes: true })) {
            if (e.isDirectory()) walk(dir + '/' + e.name);
            else if (e.name.endsWith('.vue')) pages.push(read(dir + '/' + e.name));
        }
    };
    walk('resources/js/Pages');
    // W-0579: the links part of the sharing page (Personal/Consent) is a component of its own.
    assert.match(read('resources/js/Pages/Personal/Consent.vue'), /<BoxLinks v-if="part === 'links'"/);
    pages.push(read('resources/js/Components/Sharing/BoxLinks.vue'));
    // W-1107 and W-1106: the search card of the site editor, and the Discord part of "My organizations".
    assert.match(read('resources/js/Pages/Personal/SiteEditor.vue'), /<SearchServicesCard v-if/);
    assert.match(read('resources/js/Pages/Organizations/Mine.vue'), /<DiscordRoles v-if/);
    // W-1037: the move card of the site editor.
    assert.match(read('resources/js/Pages/Personal/SiteEditor.vue'), /<SiteMoveOut v-if/);
    pages.push(read('resources/js/Components/Sites/SiteMoveOut.vue'));
    pages.push(read('resources/js/Components/Sites/SearchServicesCard.vue'), read('resources/js/Components/Organizations/DiscordRoles.vue'));
    // W-1050: the print card of the page Toolkits.
    assert.match(read('resources/js/Pages/Personal/Toolkits.vue'), /<ToolkitPrintCard v-if/);
    pages.push(read('resources/js/Components/Sites/ToolkitPrintCard.vue'));
    // W-1118: the bridges to outside chats of the page Tools to add.
    assert.match(read('resources/js/Pages/Node/Bundles.vue'), /<ChatBridges :bridges/);
    pages.push(read('resources/js/Components/Node/ChatBridges.vue'));
    // W-0622: the phone numbers part of the page People outside the mesh.
    assert.match(read('resources/js/Pages/Personal/Outside.vue'), /<PhoneNumbers :phone/);
    pages.push(read('resources/js/Components/Outside/PhoneNumbers.vue'));
    // W-0501: the mail line of a box, on the page "Mail on this box".
    assert.match(read('resources/js/Pages/Personal/NodeMail.vue'), /<MailLine v-if/);
    pages.push(read('resources/js/Components/Mail/MailLine.vue'));
    const src = pages.join('\n');
    // The lesson page places learn.<track> for every track (Pages/Learn/Lesson.vue).
    assert.match(src, /<FlowLaunchCards :surface="'learn\.' \+ String\(track\.key\)/);
    for (const d of FLOWS) {
        for (const l of d.launch || []) {
            if (l.surface.startsWith('learn.')) continue;
            assert.ok(src.includes('surface="' + l.surface + '"'), d.id + ': no page places ' + l.surface);
        }
    }
    // The Learn menu and the Community home link the list page.
    assert.match(read('resources/js/Components/ShellV2/LearnFlyout.vue'), /href="\/learn\/flows"/);
    assert.match(read('resources/js/Pages/Frame/CommunityHome.vue'), /more="\/learn\/flows"/);
});

test('the act screen: the act button says the act, a choice shows its label, the others say what they did', async () => {
    const Act = await loadComponent('resources/js/Pages/Flows/screens/Act.vue', {
        '@/flows/CitePanel.vue': { default: { render: () => null } },
    });
    const def = flow('chamber-vote');
    const t = (key, args) => {
        const k = CAT['c_flow_civic_a.' + key] !== undefined ? 'c_flow_civic_a.' + key : 'c_flow.' + key;
        return String(CAT[k] ?? key).replace(/\{(\w+)\}/g, (m, n) => (args && n in args ? String(args[n]) : m));
    };
    const step = def.steps.find((s) => s.id === 'cast');
    const view = (lastAct) => ({
        step, mode: 'practice', answers: { value: { value: 'yes' }, why: { explanation: 'Sample reason' } },
        t, chapterText: '', busy: false, busyText: '', lastAct, actRecord: null, acts: {},
        stepOf: (id) => def.steps.find((s) => s.id === id) || null,
        cite: () => null, act: async () => null, say: () => {},
    });
    const before = mount(Act, { flow: view(null) });
    await settle();
    assert.ok(before.text().includes(CAT['c_flow_civic_a.leg_cast_button']), before.text());
    assert.ok(before.text().includes(CAT['c_flow_civic_a.leg_value_opt_yes']), 'the label of the choice: ' + before.text());
    assert.doesNotMatch(before.text(), /\byes\b/, 'never the raw value');
    assert.doesNotMatch(before.text(), new RegExp(CAT['c_flow.act_file']), 'never the generic button');

    const after = mount(Act, { flow: view({ status: 'accepted', form: 'F-LEG-004', name: 'Floor vote', practice: true,
        others: [{ by: 'Sample member A', status: 'accepted', label: 'leg_other_yes' }, { by: 'Sample member C', status: 'accepted', label: 'leg_other_no' },
            { by: 'Sample member D', status: 'refused', label: 'leg_other_yes' }] }) });
    await settle();
    assert.match(after.text(), /Sample member A voted yes\./);
    assert.match(after.text(), /Sample member C voted no\./);
    assert.doesNotMatch(after.text(), /Sample member D voted/, 'a refused move does not say it voted');
    assert.doesNotMatch(after.text(), /: done/);
});

test('every act step of every flow names its button words, and every move label is in the catalogue', () => {
    for (const d of FLOWS) {
        for (const s of d.steps.filter((x) => x.kind === 'act')) {
            assert.ok(s.act.label && CAT[d.catalogue + '.' + s.act.label], d.id + ' ' + s.id + ': act.label');
            assert.notEqual(CAT[d.catalogue + '.' + s.act.label], CAT['c_flow.act_file'], d.id + ' ' + s.id);
        }
        if (!d.practice) continue;
        const sc = json('resources/flows/scenarios/' + d.practice + '.json');
        for (const mv of sc.moves || []) if (mv.label) assert.ok(CAT[d.catalogue + '.' + mv.label], d.practice + ': ' + mv.label);
    }
});
