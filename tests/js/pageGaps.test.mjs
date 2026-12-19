// node --experimental-vm-modules --test tests/js/pageGaps.test.mjs
//
// Lane P1: the page gaps the guided flows showed.
//   - the Learn page: each find control has a visible label bound to it, the find field has a
//     placeholder, an empty result says "No guide matches. Try other words.", each guide is drawn as
//     one card, and a list of the groups leads to each group heading;
//   - the microphone check: one shared component (Ui/MicCheck over lib/micCheck.js) on the guest join
//     page, the sound step of the voice guide and the Voice page, and no page keeps its own copy;
//   - the People page and the Backups page: the owner's acts call the shared write paths.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';
import { MIC_HEARD_LEVEL, micWord, peakLevel, startMicCheck } from '../../resources/js/lib/micCheck.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const CAT = englishCatalogue();
const FLOWS = readdirSync(new URL('../../resources/flows/', import.meta.url)).filter((f) => f.endsWith('.json'))
    .map((f) => JSON.parse(read('resources/flows/' + f))).filter((d) => d.listed !== false);

const cardOf = (def) => ({
    id: def.id, catalogue: def.catalogue, title: def.title, learn: def.learn, minutes: def.minutes, group: def.group,
    audience: def.audience, starter: def.starter === true, label: null, real: true, may_act: false, why: 'none', subject: '',
    href: '/flows/' + def.id, practice: true, practice_href: '/flows/' + def.id + '?mode=practice', practice_done: null, open: null,
});

async function learnPage(answer = () => []) {
    const stubs = {
        '@/Layouts/AppShellV2.vue': { default: {} },
        '@/Components/Frame/EmptyState.vue': { default: { props: ['title', 'icon', 'body'], setup: (p) => () => h('p', { class: 'empty' }, p.title) } },
        '@/Components/Community/CivicPage.vue': {
            default: { props: ['surface', 'title', 'area'], setup(p, { slots }) {
                return () => h('main', null, [h('h1', null, p.title), slots.intro?.(), slots.default?.()]);
            } },
        },
        '@/lib/csrf.js': { csrfFetch: async () => ({ ok: true, json: async () => ({}) }) },
    };
    const loader = createLoader({ stubs, globals: { fetch: async () => ({ ok: true, json: async () => ({ guides: answer() }) }) } });
    return loader.load('resources/js/Pages/Learn/Flows.vue');
}

/** The FlowCard sections drawn, counted by guide id. */
function cardCounts(m) {
    const n = {};
    for (const s of m.find((x) => x.tag === 'section' && x.props?.['data-flow'])) n[s.props['data-flow']] = (n[s.props['data-flow']] || 0) + 1;
    return n;
}

test('the Learn page: the find field, the group select and "For my roles" each have a visible label bound to the control', async () => {
    const Page = await learnPage();
    const m = mount(Page, { flows: FLOWS.map(cardOf), signed_in: true, offers: [], roles: [], findDelay: 0 });
    await settle();
    assert.equal(m.errors.length, 0, String(m.errors[0]));
    const labels = m.find((n) => n.tag === 'label');
    const labelFor = (id) => labels.find((l) => l.props.for === id);
    const textOf = (n) => { const out = []; const walk = (x) => { if (x.text) out.push(x.text); (x.children || []).forEach(walk); }; walk(n); return out.join('').trim(); };

    const field = m.find((n) => n.tag === 'input' && n.props.type === 'search')[0];
    assert.ok(field.props.id, 'the find field has an id');
    assert.equal(textOf(labelFor(field.props.id)), CAT['c_flow_launch.find_label']);
    assert.equal(field.props.placeholder, CAT['c_flow_launch.find_placeholder']);
    assert.ok(String(field.props.class).includes('field-input'), 'the field has the fill and edge of every field');

    const select = m.find((n) => n.tag === 'select')[0];
    assert.equal(select.props.id, 'learn-page-group');
    assert.equal(textOf(labelFor('learn-page-group')), CAT['c_flow_launch.filter_group']);

    const box = m.find((n) => n.tag === 'input' && n.props.type === 'checkbox')[0];
    assert.equal(box.props.id, 'learn-page-mine');
    assert.equal(textOf(labelFor('learn-page-mine')), CAT['c_flow_launch.filter_mine']);

    // The field is visible at rest in both themes: its own fill and a strong edge, from theme tokens.
    const finder = read('resources/js/Components/Flows/FlowFinder.vue');
    assert.match(finder, /\.flow-find-field \{[^}]*background: var\(--gov-surface-2[^}]*border: 2px solid var\(--gov-border-strong/);
});

test('the Learn page: no guide fits the words: "No guide matches. Try other words."', async () => {
    assert.equal(CAT['c_flow_launch.find_none'], 'No guide matches. Try other words.');
    const Page = await learnPage(() => []);
    const m = mount(Page, { flows: FLOWS.map(cardOf), signed_in: true, offers: [], roles: ['R-09'], findDelay: 0 });
    await settle();
    m.find((n) => n.tag === 'input' && n.props.type === 'search')[0].props.onInput({ target: { value: 'piano lessons' } });
    await settle();
    assert.ok(m.text().includes('No guide matches. Try other words.'), m.text().slice(0, 400));
    assert.deepEqual(cardCounts(m), {}, 'no card while no guide fits');
});

test('the Learn page: each guide is one card, with the starters first and a guide listed twice drawn once', async () => {
    const Page = await learnPage();
    const cards = FLOWS.map(cardOf);
    // Nothing to do: the starters lead; they are not drawn again in their group.
    const idle = mount(Page, { flows: [...cards, cardOf(FLOWS[0])], signed_in: true, offers: [], roles: [], findDelay: 0 });
    await settle();
    assert.equal(idle.errors.length, 0, String(idle.errors[0]));
    const n = cardCounts(idle);
    assert.deepEqual(Object.keys(n).sort(), FLOWS.map((d) => d.id).sort(), 'every guide is drawn');
    for (const [id, count] of Object.entries(n)) assert.equal(count, 1, `${id} is drawn ${count} times`);
    // A role held: no starters, still one card each.
    const busy = mount(Page, { flows: cards, signed_in: true, offers: [], roles: ['R-09'], findDelay: 0 });
    await settle();
    for (const [id, count] of Object.entries(cardCounts(busy))) assert.equal(count, 1, `${id} is drawn ${count} times`);
    assert.equal(Object.keys(cardCounts(busy)).length, FLOWS.length);
});

test('the Learn page: a list of the groups leads to each group heading, which takes the focus', async () => {
    const Page = await learnPage();
    const m = mount(Page, { flows: FLOWS.map(cardOf), signed_in: true, offers: [], roles: ['R-09'], findDelay: 0 });
    await settle();
    const heads = m.find((n) => n.tag === 'h2' && String(n.props.id || '').startsWith('flow-group-'));
    assert.ok(heads.length > 5);
    for (const hd of heads) assert.equal(String(hd.props.tabindex), '-1', `${hd.props.id} takes the focus`);
    const nav = m.find((n) => n.tag === 'nav')[0];
    assert.equal(nav.props['aria-label'], CAT['c_flow_launch.groups_nav']);
    const links = m.find((n) => n.tag === 'a' && String(n.props.class || '').includes('flow-group-jump')).map((a) => a.props.href);
    assert.deepEqual(links, heads.map((hd) => '#' + hd.props.id), 'one link per group, in the order of the page');
});

/* ------------------------------------------------------------ the microphone check */

function fakeMic({ peak = 60, deny = false } = {}) {
    const stopped = [];
    const media = {
        async getUserMedia(c) {
            assert.equal(c?.audio, true, 'the check asks for sound only');
            assert.equal(c?.video, undefined);
            if (deny) throw new Error('NotAllowedError');
            return { getTracks: () => [{ stop: () => stopped.push('audio') }] };
        },
    };
    class Ctx {
        createAnalyser() { return { fftSize: 32, getByteTimeDomainData: (buf) => { buf.fill(128); buf[3] = 128 + peak; } }; }
        createMediaStreamSource() { return { connect() {} }; }
        close() { this.closed = true; }
    }
    return { media, Ctx, stopped };
}

test('lib/micCheck: the level of a frame, heard and quiet, and every track stops', async () => {
    assert.equal(peakLevel(new Uint8Array([128, 128, 128])), 0);
    assert.equal(peakLevel(new Uint8Array([128, 256 - 1, 0])), 100);
    assert.equal(micWord(MIC_HEARD_LEVEL + 1), 'heard');
    assert.equal(micWord(MIC_HEARD_LEVEL), 'quiet');
    let t = 0;
    const now = () => (t += 10);
    const frame = (fn) => fn();
    const loud = fakeMic({ peak: 60 });
    const levels = [];
    assert.equal(await startMicCheck({ media: loud.media, Ctx: loud.Ctx, ms: 30, frame, now, onLevel: (v) => levels.push(v) }).done, 'heard');
    assert.deepEqual(loud.stopped, ['audio'], 'the microphone is let go');
    assert.ok(levels.some((v) => v > 0) && levels.at(-1) === 0, 'the bar moves, then rests');
    const still = fakeMic({ peak: 1 });
    assert.equal(await startMicCheck({ media: still.media, Ctx: still.Ctx, ms: 30, frame, now }).done, 'quiet');
    assert.deepEqual(still.stopped, ['audio']);
    const denied = fakeMic({ deny: true });
    assert.equal(await startMicCheck({ media: denied.media, Ctx: denied.Ctx, frame, now }).done, 'none');
    assert.equal(await startMicCheck({ media: undefined, frame, now }).done, 'none', 'no microphone in this browser');
});

test('Ui/MicCheck: the button checks, the words of the page show, the result is sent', async () => {
    const loader = createLoader({ globals: { requestAnimationFrame: (fn) => setTimeout(fn, 0) } });
    const MicCheck = await loader.load('resources/js/Components/Ui/MicCheck.vue');
    const words = { label: 'Check the microphone', listening: 'Say a few words now.', heard: 'It works.', quiet: 'Heard nothing.', none: 'No microphone.' };
    for (const [opts, want, text] of [[{ peak: 60 }, 'heard', 'It works.'], [{ peak: 0 }, 'quiet', 'Heard nothing.'], [{ deny: true }, 'none', 'No microphone.']]) {
        const fake = fakeMic(opts);
        const got = [];
        const m = mount(MicCheck, { ...words, ms: 5, media: fake.media, audioContext: fake.Ctx, onResult: (w) => got.push(w) });
        await settle();
        const btn = m.find((n) => n.tag === 'button')[0];
        assert.equal(btn.props.type, 'button');
        assert.ok(String(btn.props.class).includes('btn'), 'the button has the touch size of every button');
        btn.props.onClick();
        await new Promise((r) => setTimeout(r, 40));
        await settle();
        assert.deepEqual(got, [want]);
        assert.ok(m.text().includes(text), m.text());
        assert.equal(m.errors.length, 0, String(m.errors[0]));
    }
});

test('the microphone check is one component: the guest join page, the voice guide and the Voice page use it; none keeps its own', () => {
    for (const page of ['resources/js/Pages/Invite/GuestJoin.vue', 'resources/js/Pages/Flows/screens/BoxSoundCheck.vue', 'resources/js/Pages/Personal/Voice.vue']) {
        const src = read(page);
        assert.match(src, /import MicCheck from '@\/Components\/Ui\/MicCheck\.vue'/, page);
        assert.match(src, /<MicCheck\b/, page);
        assert.doesNotMatch(src, /createAnalyser|getByteTimeDomainData|audio: true/, `${page} keeps no microphone code of its own`);
    }
    // The level is read in one place.
    assert.match(read('resources/js/Components/Ui/MicCheck.vue'), /startMicCheck/);
});

/* ------------------------------------------------------------ the People and Backups pages */

test('the People page adds a person through the call of the guide; the Backups page backs up now through BackupRequests', () => {
    const people = read('resources/js/Pages/Node/People.vue');
    assert.match(people, /csrfFetch\(path/);
    assert.match(people, /'\/node\/people\/invite'/);
    assert.match(people, /\/node\/people\/invites\/\$\{l\.id\}/);
    const ctl = read('app/Http/Controllers/Node/PeopleController.php');
    assert.match(ctl, /\$this->book->invite\(/, 'the page calls RelationshipBook::invite');
    assert.match(read('app/Services/Flows/Box/PeopleGuide.php'), /app\(RelationshipBook::class\)->invite\(/, 'the guide calls the same service');
    assert.equal(JSON.parse(read('resources/flows/add-person.json')).steps.find((s) => s.id === 'handover').read.service, 'people.page');
    assert.match(read('app/Services/Flows/Box/PeopleGuide.php'), /OWNER_PAGE = '\/node\/people'/, 'the hand-over points the owner to the People page');

    const backups = read('resources/js/Pages/Node/Backups.vue');
    assert.match(backups, /call\('POST', '\/make'/);
    assert.match(backups, /call\('POST', '\/check'/);
    assert.match(backups, /v-if="state\.can_manage" class="frame-card-foot"/, 'the buttons are for the owner only');
    assert.match(read('app/Http/Controllers/Node/BackupsController.php'), /app\(BackupRequests::class\)->make\(/);
    assert.match(read('app/Services/Flows/Box/BackupGuide.php'), /\$this->requests->make\(/);
});
