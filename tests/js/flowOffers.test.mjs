// node --experimental-vm-modules --test tests/js/flowOffers.test.mjs
//
// Lane GF8: the box offers the right guide at the right moment.
//   - the offer rules of every flow file are sound and their reasons are in the catalogue;
//   - the linter (flows/definition.js) refuses a bad rule;
//   - the Today strip: at most three, the reason in plain words with the place, New once, Practice,
//     Do it now only when the act may start from there, Not now and Do not show again;
//   - the badge of the Learn menu counts the new offers; a guest asks nothing;
//   - the Learn by doing page shows the person's paths ("Legislators: 1 of 3") and the card progress;
//   - the flow page: a long assistant line stays in its column and "Say it again" sits below it.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';
import { OFFER_EMPTY, OFFER_WORK, badgeText, offerFaults, pathCount, spaceOffers, todayOffers } from '../../resources/js/flows/offers.js';
import { validate } from '../../resources/js/flows/definition.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
const CAT = englishCatalogue();
const FILES = readdirSync(new URL('../../resources/flows/', import.meta.url)).filter((f) => f.endsWith('.json'));
const FLOWS = FILES.map((f) => json('resources/flows/' + f)).filter((d) => (d.runs ?? 'flow_runs') === 'flow_runs');
const flow = (id) => FLOWS.find((d) => d.id === id);

/** An offer as App\Services\Flows\Offers\FlowOffers::offer makes it. */
function offerOf(id, over = {}) {
    const d = flow(id);
    const rule = d.offer[0];
    const kind = ['role', 'work', 'empty'].find((k) => k in rule);
    return {
        flow: id, space: d.space, catalogue: d.catalogue, title: d.title, learn: d.learn, minutes: d.minutes, kind, fact: rule[kind],
        reason: rule.reason, reason_text: '', place: null, since: null, subject: '', new: true,
        start_href: null, practice_href: '/flows/' + id + '?mode=practice', ...over,
    };
}

/** A loader whose fetch answers the offers and whose csrfFetch records each call. */
async function loaderFor(offers, calls = [], more = {}) {
    const globals = {
        fetch: async (url) => {
            calls.push(['GET', url]);
            return { ok: true, json: async () => ({ offers, new: offers.filter((o) => o.new).length }) };
        },
    };
    const stubs = {
        '@/lib/csrf.js': { csrfFetch: async (url, opts) => { calls.push([opts?.method || 'GET', url, opts?.body ? JSON.parse(opts.body) : null]); return { ok: true, json: async () => ({}) }; } },
        ...more,
    };
    return createLoader({ stubs, globals });
}

test('every flow of the flow page on main has offer rules, each sound, each reason in its catalogue', () => {
    const want = ['add-task', 'advocate-first-case', 'become-resident', 'board-chair-vote', 'calendar-event', 'chamber-vote',
        'committee-meeting', 'court-hearing', 'invite-household', 'make-routine', 'pair-screen', 'ranked-ballot', 'sign-petition',
        'speaker-session', 'stand-for-office', 'jury-service', 'judge-verdict', 'file-appeal', 'executive-order', 'certify-election',
        'propose-bill'];
    for (const id of want) {
        const d = flow(id);
        assert.ok(d, id);
        assert.ok(Array.isArray(d.offer) && d.offer.length > 0, id + ' has offer rules');
        for (const r of d.offer) {
            assert.deepEqual(offerFaults(r), [], id + ': ' + JSON.stringify(r));
            assert.ok(CAT[d.catalogue + '.' + r.reason], id + ': reason ' + r.reason + ' is in ' + d.catalogue);
            assert.doesNotMatch(CAT[d.catalogue + '.' + r.reason], /[—–]/, id + ': no long dash');
        }
        assert.deepEqual(validate(d, { catalogue: Object.fromEntries(Object.entries(CAT)
            .filter(([k]) => k.startsWith(d.catalogue + '.')).map(([k, v]) => [k.slice(d.catalogue.length + 1), v])) })
            .filter((m) => m.includes('offer')), [], id);
    }
    // The rules the operator named: a new Speaker, a newly seated legislator, a resident with an open election.
    assert.ok(flow('speaker-session').offer.some((r) => r.role === 'R-10'));
    assert.ok(flow('chamber-vote').offer.some((r) => r.role === 'R-09'));
    assert.ok(flow('chamber-vote').offer.some((r) => r.work === 'open-vote'));
    assert.ok(flow('committee-meeting').offer.some((r) => r.work === 'committee-meeting'));
    assert.ok(flow('sign-petition').offer.some((r) => r.work === 'petition'));
    assert.ok(flow('ranked-ballot').offer.some((r) => r.work === 'open-election'));
    assert.ok(flow('make-routine').offer.some((r) => r.empty === 'routine'));
    assert.ok(flow('pair-screen').offer.some((r) => r.empty === 'screen'));
    // The same vocabulary as the server (OfferRules).
    const php = read('app/Services/Flows/Offers/OfferRules.php');
    for (const k of [...OFFER_WORK, ...OFFER_EMPTY]) assert.match(php, new RegExp("'" + k + "' =>"), k);
});

test('the linter refuses a bad offer rule', () => {
    assert.deepEqual(offerFaults({ role: 'R-10', reason: 'x' }), []);
    assert.match(offerFaults({ role: 'speaker', reason: 'x' }).join(' '), /role is a role id/);
    assert.match(offerFaults({ work: 'dance', reason: 'x' }).join(' '), /work is one of/);
    assert.match(offerFaults({ empty: 'garden', reason: 'x' }).join(' '), /empty is one of/);
    assert.match(offerFaults({ role: 'R-10', work: 'petition', reason: 'x' }).join(' '), /one of role, work or empty/);
    assert.match(offerFaults({ role: 'R-10' }).join(' '), /reason key/);
    assert.match(offerFaults({ role: 'R-10', reason: 'x', when: 'now' }).join(' '), /no key when/);
    const def = { ...flow('speaker-session'), offer: [{ role: 'R-10', reason: 'no_such_key' }] };
    const faults = validate(def, { catalogue: { sp_title: 'x', sp_learn: 'x', sp_launch: 'x' } });
    assert.ok(faults.some((m) => m.includes('offer 1 reason') && m.includes('no_such_key')), faults.join('\n'));
    assert.ok(validate({ ...def, offer: 'R-10' }).some((m) => m.includes('offer is a list')));
});

test('the Today strip: three at most, the reason with its place, New once, the right buttons', async () => {
    const offers = [
        offerOf('chamber-vote', { kind: 'work', fact: 'open-vote', reason: 'leg_offer_work', place: 'Riverton', subject: 'vote:1',
            start_href: '/flows/chamber-vote?subject=vote%3A1', since: '2026-12-15 10:00:00' }),
        offerOf('speaker-session', { place: 'Riverton', new: false }),
        offerOf('make-routine', { start_href: '/flows/make-routine' }),
        offerOf('pair-screen'),
    ];
    const calls = [];
    const loader = await loaderFor(offers, calls);
    const Strip = await loader.load('resources/js/Components/Flows/FlowOffers.vue');
    const m = mount(Strip, {});
    await settle();
    assert.equal(m.errors.length, 0, String(m.errors[0]));
    const items = m.find((n) => n.tag === 'li');
    assert.equal(items.length, 3, 'at most three on Today');
    assert.deepEqual(items.map((n) => n.props['data-flow']), ['chamber-vote', 'speaker-session', 'make-routine'], 'the server order: most relevant first');
    const text = m.text();
    assert.ok(text.includes(CAT['c_flow_launch.offers_title']));
    assert.ok(text.includes('A vote is open in the chamber of Riverton, and you have not voted yet.'), text);
    assert.ok(text.includes('You became Speaker of the chamber of Riverton.'), text);
    assert.ok(text.includes(CAT['c_flow_home.rt_offer_empty']));
    assert.doesNotMatch(text, /\{[a-z]+\}/, 'no unfilled name');
    assert.doesNotMatch(text, /pair/i, 'the fourth offer waits');
    // New shows on the offers that were new, once: the strip marks them seen.
    const newMarks = m.find((n) => n.props.class && String(n.props.class).includes('flow-offer-new'));
    assert.equal(newMarks.length, 2, 'two of the three were new');
    assert.deepEqual(calls.filter((c) => c[0] === 'POST').map((c) => [c[1], c[2]]), [['/api/flows/offers/seen', { flows: ['chamber-vote', 'make-routine'] }]]);
    // Do it now only where the act may start from the offer; Practice on each.
    const links = (li) => m.find((n) => n.tag === 'a' && isIn(n, li)).map((n) => n.props.href);
    assert.deepEqual(links(items[0]), ['/flows/chamber-vote?subject=vote%3A1', '/flows/chamber-vote?mode=practice']);
    assert.deepEqual(links(items[1]), ['/flows/speaker-session?mode=practice'], 'a role alone offers the practice');
    // Not now and Do not show again: the server is told, and the offer leaves the strip.
    const button = (li, cls) => m.find((n) => n.tag === 'button' && isIn(n, li) && String(n.props.class).includes(cls))[0];
    button(items[1], 'flow-offer-never').props.onClick();
    await settle();
    assert.deepEqual(calls.at(-1), ['POST', '/api/flows/offers/speaker-session/dismiss', { forever: true }]);
    button(items[0], 'flow-offer-later').props.onClick();
    await settle();
    assert.deepEqual(calls.at(-1), ['POST', '/api/flows/offers/chamber-vote/dismiss', { forever: false }]);
    assert.deepEqual(m.find((n) => n.tag === 'li').map((n) => n.props['data-flow']), ['make-routine', 'pair-screen']);
});

function isIn(node, ancestor) {
    for (let n = node; n; n = n.parent) if (n === ancestor) return true;
    return false;
}

test('W-0868: the Community home shows the guide of a gained office first, and only the guides of its space', async () => {
    const offers = [
        offerOf('chamber-vote', { kind: 'work', fact: 'open-vote', reason: 'leg_offer_work', place: 'Riverton', start_href: '/flows/chamber-vote' }),
        offerOf('make-routine'),
        offerOf('sitting-clerk', { place: 'Riverton' }),
    ];
    assert.deepEqual(spaceOffers(offers, 'community').map((o) => o.flow), ['sitting-clerk', 'chamber-vote']);
    assert.deepEqual(spaceOffers(offers, 'community', 1).map((o) => o.flow), ['sitting-clerk'], 'open work never pushes the office out');
    const slot = (tag) => ({ default: { props: ['title'], setup(p, { slots }) { return () => h(tag, null, [p.title, slots.default?.()]); } } });
    const none = { default: { render: () => null } };
    const Page = await (await loaderFor(offers, [], {
        '@inertiajs/vue3': { Link: { props: ['href'], setup(p, { slots }) { return () => h('a', { href: p.href }, slots.default?.()); } } },
        '@/Components/Ui/Icon.vue': none, '@/Components/Frame/SpacePages.vue': none, '@/Components/Flows/FlowLaunchCards.vue': none,
        '@/Components/Frame/SpaceHead.vue': slot('header'), '@/Components/Frame/FrameCard.vue': slot('section'), '@/Components/Frame/EmptyState.vue': slot('div'),
    })).load('resources/js/Pages/Frame/CommunityHome.vue');
    const m = mount(Page, { places: { current: null, chain: [] }, offices: ['R-29'], elections: [], work: {} });
    await settle();
    assert.equal(m.errors.length, 0, String(m.errors[0]));
    assert.deepEqual(m.find((n) => n.tag === 'li' && n.props['data-flow']).map((n) => n.props['data-flow']), ['sitting-clerk', 'chamber-vote']);
    assert.ok(m.text().includes('You are on the staff of the chamber of Riverton. This guide takes you through the minutes of a sitting.'), m.text());
    assert.ok(m.find((n) => n.tag === 'a').some((n) => n.props.href === '/flows/sitting-clerk?mode=practice'));
});

test('W-0868: a committee member and the staff of a chamber each have a guide with an offer rule', () => {
    assert.ok(flow('committee-meeting').offer.some((r) => r.role === 'R-11'));
    assert.ok(flow('sitting-clerk').offer.some((r) => r.role === 'R-29'));
});

test('the Today strip draws nothing when nothing is offered', async () => {
    const loader = await loaderFor([]);
    const Strip = await loader.load('resources/js/Components/Flows/FlowOffers.vue');
    const m = mount(Strip, {});
    await settle();
    assert.equal(m.text(), '');
    assert.equal(m.errors.length, 0);
});

test('the badge of the Learn menu counts the new offers; a guest asks nothing', async () => {
    assert.equal(badgeText(0), '');
    assert.equal(badgeText(3), '3');
    assert.equal(badgeText(12), '9+');
    const calls = [];
    const offers = [offerOf('chamber-vote'), offerOf('make-routine'), offerOf('pair-screen', { new: false })];
    const Badge = await (await loaderFor(offers, calls)).load('resources/js/Components/Flows/FlowOfferBadge.vue');
    const m = mount(Badge, { enabled: true });
    await settle();
    assert.equal(m.text(), '2');
    assert.equal(m.find((n) => n.tag === 'span')[0].props['aria-label'], '2 new guides for you');

    const guestCalls = [];
    const Guest = await (await loaderFor(offers, guestCalls)).load('resources/js/Components/Flows/FlowOfferBadge.vue');
    const g = mount(Guest, { enabled: false });
    await settle();
    assert.equal(g.text(), '');
    assert.deepEqual(guestCalls, [], 'a guest sends no request');

    // The frame places the badge on the Learn button, and Today places the strip.
    assert.match(read('resources/js/Components/ShellV2/CmdBar.vue'), /<FlowOfferBadge :enabled="roles\.includes\('R-01'\)" \/>/);
    assert.match(read('resources/js/Pages/Personal/Home.vue'), /<FlowOffers \/>/);
});

test('the Learn by doing page: the paths of the person, own roles first, and the progress of each card', async () => {
    assert.deepEqual(pathCount({ done: 1, of: 3 }), { done: 1, of: 3 });
    assert.equal(pathCount({ done: 0, of: 0 }), null);
    const stubs = {
        '@/Layouts/AppShellV2.vue': { default: {} },
        '@/Components/Frame/EmptyState.vue': { default: { props: ['title', 'icon', 'body'], setup: (p) => () => h('p', null, p.title) } },
        '@/Components/Community/CivicPage.vue': {
            default: { props: ['surface', 'title', 'area'], setup(p, { slots }) {
                return () => h('main', null, [h('h1', null, p.title), slots.intro?.(), slots.default?.()]);
            } },
        },
        '@/lib/csrf.js': { csrfFetch: async () => ({ ok: true, json: async () => ({}) }) },
    };
    const loader = createLoader({ stubs, globals: { fetch: async () => ({ ok: false }) } });
    const Page = await loader.load('resources/js/Pages/Learn/Flows.vue');
    const cards = FLOWS.map((d) => ({ id: d.id, catalogue: d.catalogue, title: d.title, learn: d.learn, minutes: d.minutes, group: d.group,
        audience: d.audience, label: null, real: true, may_act: false, why: 'none', subject: '', href: '/flows/' + d.id, practice: true,
        practice_href: '/flows/' + d.id + '?mode=practice', practice_done: null }));
    const progress = {
        flows: { 'chamber-vote': { practised: true, passed: true, real_done: true, first_right: 3, first_of: 4 } },
        paths: [
            { group: 'voter', flows: ['ranked-ballot', 'sign-petition'], done: 0, of: 2, next: 'ranked-ballot', mine: false },
            { group: 'legislator', flows: ['chamber-vote', 'committee-meeting', 'speaker-session'], done: 1, of: 3, next: 'committee-meeting', mine: true },
        ],
    };
    const m = mount(Page, { flows: cards, signed_in: true, offers: [offerOf('speaker-session', { place: 'Riverton' })], progress });
    await settle();
    assert.equal(m.errors.length, 0, String(m.errors[0]));
    const text = m.text();
    assert.ok(text.includes('You became Speaker of the chamber of Riverton.'), 'the offers lead the page');
    const paths = m.find((n) => n.tag === 'li' && n.props['data-group']);
    assert.deepEqual(paths.map((n) => n.props['data-group']), ['legislator', 'voter'], 'the person\'s own role first');
    assert.ok(text.includes('Legislators: 1 of 3'), text.slice(0, 600));
    assert.ok(text.includes('Next: ' + CAT['c_flow_leg.cm_title']));
    assert.ok(m.find((n) => n.tag === 'a' && n.props.href === '/flows/committee-meeting?mode=practice').length > 0);
    assert.ok(text.includes(CAT['c_flow_launch.progress_real']));
    assert.ok(text.includes('Right the first time: 3 of 4.'));
    assert.doesNotMatch(text, /\{[a-z]+\}/);

    // A guest sees no progress and no offer.
    const guest = mount(Page, { flows: cards, signed_in: false, offers: [], progress });
    await settle();
    assert.doesNotMatch(guest.text(), /Legislators: 1 of 3/);
});

test('the flow page: a long assistant line stays in its column, and Say it again sits below it', () => {
    const src = read('resources/js/Pages/Flows/Run.vue');
    const style = src.slice(src.indexOf('<style scoped>'));
    const rule = (sel) => {
        const i = style.indexOf(sel + ' {');
        assert.ok(i >= 0, 'rule ' + sel);
        return style.slice(i, style.indexOf('}', i));
    };
    // The column scrolls when its text is taller than the column, and keeps it from the top when it is.
    assert.match(rule('.fs-flow .fs-asst'), /overflow-y: auto/);
    assert.match(rule('.fs-flow .fs-asst'), /justify-content: safe center/);
    // No part of the column shrinks under its text: the button cannot ride up over the line.
    assert.match(rule('.fs-flow .fs-asst > *'), /flex-shrink: 0/);
    // The line wraps inside the column, a long word too.
    assert.match(rule('.fs-flow .fs-cap'), /max-width: min\(100%, 22ch\)/);
    assert.match(rule('.fs-flow .fs-cap'), /overflow-wrap: anywhere/);
    // The order in the column: the line, then the button.
    const aside = src.slice(src.indexOf('<aside class="fs-asst"'), src.indexOf('</aside>'));
    assert.ok(aside.indexOf('class="fs-cap"') < aside.indexOf("t('btn_repeat')"), 'the button follows the text');
    // The shared base still lets the caption shrink (min-height in first-start.css): the flow page sets the rule.
    assert.match(read('resources/css/cga/first-start.css'), /\.fs-cap \{[^}]*min-height: 2\.6em/);
});

test('todayOffers keeps the server order and drops a malformed entry', () => {
    assert.deepEqual(todayOffers([{ flow: 'a' }, null, { flow: 'b' }, { flow: 'c' }, { flow: 'd' }]).map((o) => o.flow), ['a', 'b', 'c']);
    assert.deepEqual(todayOffers(null), []);
});
