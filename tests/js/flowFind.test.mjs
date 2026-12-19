// node --experimental-vm-modules --test tests/js/flowFind.test.mjs
//
// Lane GF13: find the right guide from anywhere.
//   - flows/find.js: the keys that move between results, the page's guides, the starter set, the filters;
//   - the finder (Flows/FlowFinder): typed words ask GET /api/flows/find with the page's places; each
//     result has Do it now and Practice; Down, Up and Escape move between the field and the results;
//   - Guides for this page (Flows/PageGuides): the guides the page places, absent on a page with none;
//   - the Learn menu holds both; FlowLaunchCards puts its cards in the page's guides;
//   - the Learn page: the find field, the group and "For my roles" filters, a lesson beside its guide,
//     and the starter guides first for a person with nothing to do;
//   - the flow files: the starter set is the data key `starter`, and keywords are short and literal.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';
import {
    dropPlace, filterCards, findGuides, isIdle, nextIndex, pageGuides, pagePlaces, placeKey, registerPlace, starters,
} from '../../resources/js/flows/find.js';
import { validate } from '../../resources/js/flows/definition.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const CAT = englishCatalogue();
const FLOWS = readdirSync(new URL('../../resources/flows/', import.meta.url)).filter((f) => f.endsWith('.json'))
    .map((f) => JSON.parse(read('resources/flows/' + f)));
const LISTED = FLOWS.filter((d) => d.listed !== false);

/** A result of GET /api/flows/find (Find\FlowFind::result). */
function resultOf(def, over = {}) {
    return {
        id: def.id, catalogue: def.catalogue, title: def.title, learn: def.learn, minutes: def.minutes, group: def.group,
        mine: false, starter: def.starter === true, score: 10, real: true, practice: true,
        href: '/flows/' + def.id, practice_href: '/flows/' + def.id + '?mode=practice', ...over,
    };
}
/** A card of GET /api/flows (FlowLaunch::card). */
function cardOf(def, over = {}) {
    return {
        id: def.id, catalogue: def.catalogue, title: def.title, learn: def.learn, minutes: def.minutes, group: def.group,
        audience: def.audience, starter: def.starter === true, label: null, real: true, may_act: false, why: 'none', subject: '',
        href: '/flows/' + def.id, practice: true, practice_href: '/flows/' + def.id + '?mode=practice', practice_done: null, open: null, ...over,
    };
}
const flow = (id) => FLOWS.find((d) => d.id === id);
const noop = () => {};
const key = (k) => ({ key: k, preventDefault: noop, stopPropagation: noop });

test('find.js: arrows, Home and End move between results; Up from the first goes back to the field', () => {
    assert.equal(nextIndex(0, 3, 'ArrowDown'), 1);
    assert.equal(nextIndex(2, 3, 'ArrowDown'), 2, 'the last result stays');
    assert.equal(nextIndex(1, 3, 'ArrowUp'), 0);
    assert.equal(nextIndex(0, 3, 'ArrowUp'), -1, 'back to the field');
    assert.equal(nextIndex(2, 3, 'Home'), 0);
    assert.equal(nextIndex(0, 3, 'End'), 2);
    assert.equal(nextIndex(0, 3, 'a'), null);
    assert.equal(nextIndex(0, 0, 'ArrowDown'), null);
});

test('find.js: the page guides are the cards the page places, each guide once, gone when the place goes', () => {
    const a = placeKey();
    const b = placeKey();
    registerPlace(a, 'civic.petition.sign', [cardOf(flow('sign-petition'))]);
    registerPlace(b, 'community.home', [cardOf(flow('ranked-ballot')), cardOf(flow('sign-petition'))]);
    assert.deepEqual(pageGuides().map((c) => c.id), ['sign-petition', 'ranked-ballot']);
    assert.deepEqual(pagePlaces(), ['civic.petition.sign', 'community.home']);
    dropPlace(a);
    dropPlace(b);
    assert.deepEqual(pageGuides(), []);
    assert.deepEqual(pagePlaces(), []);
    // A place that draws no card is no place of the page.
    const c = placeKey();
    registerPlace(c, 'me.tasks.empty', []);
    assert.deepEqual(pagePlaces(), []);
    dropPlace(c);
});

test('find.js: the finder asks GET /api/flows/find with the words and the places; no answer is no guide', async () => {
    let asked = '';
    const got = await findGuides('sign a petition', ['civic.petition.sign'], async (url) => {
        asked = url;
        return { ok: true, json: async () => ({ guides: [resultOf(flow('sign-petition'))] }) };
    });
    assert.equal(asked, '/api/flows/find?q=sign%20a%20petition&places[]=civic.petition.sign');
    assert.deepEqual(got.map((g) => g.id), ['sign-petition']);
    assert.deepEqual(await findGuides('  ', [], async () => { throw new Error('no words, no request'); }), []);
    assert.deepEqual(await findGuides('vote', [], async () => ({ ok: false })), []);
    assert.deepEqual(await findGuides('vote', [], async () => { throw new Error('down'); }), []);
});

test('find.js: a person with no role work and no open guide is idle; the starters come from the flow files', () => {
    const cards = LISTED.map((d) => cardOf(d));
    assert.ok(isIdle({ offers: [], cards }));
    assert.ok(isIdle({ offers: [{ flow: 'add-task', kind: 'empty' }], cards }), 'a tool not used yet is no work');
    assert.ok(!isIdle({ offers: [{ flow: 'chamber-vote', kind: 'role' }], cards }), 'a role');
    assert.ok(!isIdle({ offers: [{ flow: 'sign-petition', kind: 'work' }], cards }), 'open work');
    assert.ok(!isIdle({ offers: [], cards: [cardOf(flow('add-task'), { open: { mode: 'practice' } })] }), 'a guide left open');
    assert.ok(!isIdle({ offers: [], cards, roles: ['R-09'] }), 'a seat in a chamber is a role');
    assert.ok(isIdle({ offers: [], cards, roles: ['R-01', 'R-03', 'R-04'] }), 'a resident and voter: the roles the starters are for');
    assert.deepEqual(starters(cards).map((c) => c.id).sort(), ['become-resident', 'ranked-ballot', 'sign-petition']);
});

test('find.js: the filters keep a group, and the guides for the person\'s roles', () => {
    const cards = LISTED.map((d) => cardOf(d));
    assert.ok(filterCards(cards, { group: 'judge' }).every((c) => c.group === 'judge'));
    assert.ok(filterCards(cards, { group: 'judge' }).length > 0);
    const mine = filterCards(cards, { mine: true, roles: ['R-09'] }).map((c) => c.id);
    assert.ok(mine.includes('chamber-vote') && mine.includes('propose-bill'));
    assert.ok(!mine.includes('court-hearing'));
    assert.deepEqual(filterCards(cards, { mine: true, roles: [] }), []);
});

test('the flow files: the starter key and the keywords pass the linter; a bad one is refused', () => {
    for (const d of FLOWS) {
        const faults = validate(d).filter((f) => /keywords|starter/.test(f));
        assert.deepEqual(faults, [], d.id);
        if (d.keywords) assert.ok(d.keywords.length <= 8, d.id);
    }
    const base = flow('sign-petition');
    assert.ok(validate({ ...base, keywords: ['Sign Here'] }).some((f) => /keywords/.test(f)));
    assert.ok(validate({ ...base, keywords: Array(9).fill('sign') }).some((f) => /keywords/.test(f)));
    assert.ok(validate({ ...base, starter: 'yes' }).some((f) => /starter is true or false/.test(f)));
    assert.ok(validate({ ...base, modes: ['real'], practice: null }).some((f) => /starter guide/.test(f)));
});

async function loaderWith(fetchImpl) {
    const loader = createLoader({ globals: { fetch: fetchImpl } });
    return loader;
}

test('the finder: typed words list guides with Do it now and Practice; the keyboard moves between them', async () => {
    const urls = [];
    const fetchImpl = async (url) => {
        urls.push(url);
        return { ok: true, json: async () => ({ guides: [resultOf(flow('sign-petition')), resultOf(flow('start-petition')), resultOf(flow('vote-referendum'), { real: false })] }) };
    };
    const loader = await loaderWith(fetchImpl);
    const find = await loader.load('resources/js/flows/find.js', { module: true });
    const k = find.placeKey();
    find.registerPlace(k, 'civic.petition.sign', [cardOf(flow('sign-petition'))]);
    const Finder = await loader.load('resources/js/Components/Flows/FlowFinder.vue');
    const m = mount(Finder, { delay: 0, fieldId: 'f' });
    await settle();
    const input = m.find((n) => n.tag === 'input')[0];
    assert.equal(input.props.type, 'search');
    assert.ok(m.text().includes(CAT['c_flow_launch.find_label']));
    input.props.onInput({ target: { value: 'how do I sign a petition' } });
    await settle();
    assert.deepEqual(urls, ['/api/flows/find?q=how%20do%20I%20sign%20a%20petition&places[]=civic.petition.sign'], 'the page\'s places go with the words');
    const rows = m.find((n) => n.tag === 'li');
    assert.deepEqual(rows.map((r) => r.props['data-flow']), ['sign-petition', 'start-petition', 'vote-referendum']);
    const text = m.text();
    assert.ok(text.includes(CAT['c_flow_leg.pt_title']));
    assert.ok(text.includes('3 guides fit.'));
    const links = m.find((n) => n.tag === 'a').map((a) => [a.props.href, a.children.map((c) => c.text).join('').trim()]);
    assert.deepEqual(links.slice(0, 2), [['/flows/sign-petition', 'Do it now'], ['/flows/sign-petition?mode=practice', 'Practice']]);
    assert.ok(!links.some(([href]) => href === '/flows/vote-referendum'), 'a guide with no real mode has Practice only');

    // The keyboard: every link and the field record a focus.
    let focused = null;
    for (const n of [input, ...m.find((x) => x.tag === 'a')]) n.focus = () => { focused = n; };
    input.props.onKeydown(key('ArrowDown'));
    assert.equal(focused?.props.href, '/flows/sign-petition', 'Down from the field: the first result');
    rows[0].props.onKeydown(key('ArrowDown'));
    assert.equal(focused?.props.href, '/flows/start-petition', 'Down: the next result');
    rows[1].props.onKeydown(key('End'));
    assert.equal(focused?.props.href, '/flows/vote-referendum?mode=practice', 'End: the last result');
    rows[0].props.onKeydown(key('ArrowUp'));
    assert.equal(focused, input, 'Up from the first: the field');
    rows[2].props.onKeydown(key('Escape'));
    assert.equal(focused, input, 'Escape: the field');
    assert.equal(m.errors.length, 0, String(m.errors[0]));
    find.dropPlace(k);

    // No guide fits: one plain line.
    const none = await loaderWith(async () => ({ ok: true, json: async () => ({ guides: [] }) }));
    const F2 = await none.load('resources/js/Components/Flows/FlowFinder.vue');
    const m2 = mount(F2, { delay: 0 });
    m2.find((n) => n.tag === 'input')[0].props.onKeydown({ ...key('Enter') });
    await settle();
    assert.equal(m2.find((n) => n.tag === 'li').length, 0, 'no words: no request, no list');
    m2.find((n) => n.tag === 'input')[0].props.onInput({ target: { value: 'piano' } });
    await settle();
    assert.ok(m2.text().includes(CAT['c_flow_launch.find_none']));
});

test('Guides for this page: the guides the page places, with Do it now while the act is open; absent with none', async () => {
    const loader = await loaderWith(async () => ({ ok: false }));
    const find = await loader.load('resources/js/flows/find.js', { module: true });
    const Guides = await loader.load('resources/js/Components/Flows/PageGuides.vue');
    const empty = mount(Guides, {});
    await settle();
    assert.equal(empty.text(), '', 'a page with no guide: no entry');
    const k = find.placeKey();
    find.registerPlace(k, 'civic.petition.sign', [cardOf(flow('sign-petition'), { may_act: true, href: '/flows/sign-petition?subject=petition%3A1' }),
        cardOf(flow('ranked-ballot'), { may_act: false })]);
    await settle();
    const text = empty.text();
    assert.ok(text.startsWith(CAT['c_flow_launch.page_guides']), text);
    const links = empty.find((n) => n.tag === 'a').map((a) => a.props.href);
    assert.deepEqual(links, ['/flows/sign-petition?subject=petition%3A1', '/flows/sign-petition?mode=practice', '/flows/ranked-ballot?mode=practice'],
        'the act not open now: Practice only');
    find.dropPlace(k);
    await settle();
    assert.equal(empty.text(), '', 'the place left the page: the entry goes');
});

test('the frame: the Learn menu holds the finder and the page guides; FlowLaunchCards feeds them; no page is edited', () => {
    const fly = read('resources/js/Components/ShellV2/LearnFlyout.vue');
    assert.match(fly, /<FlowFinder field-id="learn-flow-find" \/>/);
    assert.match(fly, /<PageGuides \/>/);
    const cards = read('resources/js/Components/Flows/FlowLaunchCards.vue');
    assert.match(cards, /registerPlace\(key, props\.surface, cards\)/);
    assert.match(cards, /onBeforeUnmount\(\(\) => dropPlace\(key\)\)/);
});

test('the Learn page: the find field, the filters, a lesson beside its guide, and the starters for a person with nothing to do', async () => {
    let answer = [];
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
    const loader = createLoader({ stubs, globals: { fetch: async () => ({ ok: true, json: async () => ({ guides: answer }) }) } });
    const Page = await loader.load('resources/js/Pages/Learn/Flows.vue');
    const cards = LISTED.map((d) => cardOf(d));
    const lessons = { 'sign-petition': [{ track: 'civic', module: 'petitions', title: 'c_flow_launch.title', href: '/learn/civic/petitions' }] };
    const cardIds = (m, cls) => {
        const sec = m.find((n) => n.tag === 'section' && String(n.props.class || '').includes(cls))[0];
        if (!sec) return null;
        const out = [];
        const walk = (n) => { if (n.props?.['data-flow']) out.push(n.props['data-flow']); (n.children || []).forEach(walk); };
        walk(sec);
        return out;
    };

    // Nothing to do: the starters lead, in the server's order, before the groups.
    const idle = mount(Page, { flows: cards, signed_in: true, offers: [], progress: null, lessons, roles: [], findDelay: 0 });
    await settle();
    assert.equal(idle.errors.length, 0, String(idle.errors[0]));
    assert.deepEqual(cardIds(idle, 'flow-starters'), ['become-resident', 'ranked-ballot', 'sign-petition']);
    assert.ok(idle.text().indexOf(CAT['c_flow_launch.starters_title']) < idle.text().lastIndexOf(CAT['c_flow_launch.group_voter']));
    // A lesson that names the guide as its practice shows on the guide's card.
    assert.ok(idle.find((n) => n.tag === 'a' && n.props.href === '/learn/civic/petitions').length > 0);
    assert.ok(idle.text().includes('Lesson: ' + CAT['c_flow_launch.title']));

    // A role held: no starters.
    const busy = mount(Page, { flows: cards, signed_in: true, offers: [], progress: null, roles: ['R-09'], findDelay: 0,
        lessons: [] });
    await settle();
    assert.equal(cardIds(busy, 'flow-starters'), null, 'the starters need nothing to do');
    // An offer for a role hides the starters too.
    const offered = mount(Page, { flows: cards, signed_in: false, offers: [{ flow: 'chamber-vote', kind: 'role', catalogue: 'c_flow_civic_a', title: 'leg_title' }], progress: null, findDelay: 0 });
    await settle();
    assert.equal(cardIds(offered, 'flow-starters'), null);

    // The group filter.
    const select = busy.find((n) => n.tag === 'select')[0];
    select.props.onChange({ target: { value: 'judge' } });
    await settle();
    const groups = busy.find((n) => n.tag === 'section' && n.props['aria-labelledby']?.startsWith?.('flow-group-')).map((n) => n.props['aria-labelledby']);
    assert.deepEqual(groups, ['flow-group-judge']);
    select.props.onChange({ target: { value: '' } });
    // For my roles: R-09 keeps the legislator guides only.
    const box = busy.find((n) => n.tag === 'input' && n.props.type === 'checkbox')[0];
    box.props.onChange({ target: { checked: true } });
    await settle();
    const mine = busy.find((n) => n.props?.['data-flow']).map((n) => n.props['data-flow']);
    assert.ok(mine.includes('chamber-vote') && !mine.includes('court-hearing'), mine.join(','));

    // The find field: the guides that fit, in the server's order, inside the filters.
    box.props.onChange({ target: { checked: false } });
    answer = [resultOf(flow('sign-petition')), resultOf(flow('start-petition'))];
    busy.find((n) => n.tag === 'input' && n.props.type === 'search')[0].props.onInput({ target: { value: 'petition' } });
    await settle();
    assert.deepEqual(cardIds(busy, 'flow-found'), ['sign-petition', 'start-petition']);
    assert.ok(!busy.find((n) => n.tag === 'section' && n.props['aria-labelledby'] === 'flow-group-voter').length, 'the groups wait while words are typed');
    assert.equal(busy.errors.length, 0, String(busy.errors[0]));
});
