// node --test tests/js/sharedScreenHandoff.test.mjs
//
// Work rows W-0921 and W-0922: a shared screen hands the act to the person's own phone.
//
//   W-0921  On a TV kiosk session the server shares ownPhone ({ url, note }) (App\Support\OwnPhone).
//           The ranked ballot, the referendum question, the open ballot and every chamber vote then
//           draw the "mark this on your own phone" card with a QR code of the same page, and none of
//           their controls. Without the prop the controls are drawn as before.
//   W-0922  A frame control on a TV and a tablet (never a phone, a computer or a car) saves the drafts
//           of the page, asks the node for the page address a phone reaches and shows it as a QR code.
//           The signed-in phone opens the same page and reads the same draft there.
//
// The cards pass the device analyzer. The real phone scan is a run with a real phone and camera.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { analyze } from './lib/civicDevices.mjs';
import { mountCivic } from './lib/civicMount.mjs';
import { createLoader } from './lib/sfcMount.mjs';
import { detectDeviceMode } from '../../resources/js/lib/deviceMode.js';
import { askHandoff, handoffShown } from '../../resources/js/lib/phoneHandoff.js';
import { createDraft, DRAFT_FLUSH_EVENT } from '../../resources/js/lib/drafts.js';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const OWN = { url: 'http://192.168.1.20:8080/elections/e1/ranked-ballot', note: 'lan' };
const race = { id: 'r1', election_id: 'e1', label: 'Council', phase: 'ranked', seats: 2, finalist_count: 3, ranked_closes_at: null };
const finalists = ['Ada', 'Ben', 'Cy'].map((name, i) => ({ candidacy_id: 'c' + i, name, profile_href: '/people/' + i }));
const referendum = { id: 'q1', text: 'Build the bridge?', law_text: null };
const names = (page) => page.controls().filter((c) => !c.disabled).map((c) => c.name);

test('W-0921: the ranked ballot and its referendum question draw the own-phone card on a shared display', async () => {
    const shared = await mountCivic('resources/js/Pages/Elections/RankedBallot.vue', { surface: {}, race, finalists, referendum }, { page: { ownPhone: OWN }, globals: { TextEncoder } });
    assert.equal(shared.m.errors.length, 0);
    const card = shared.m.find((n) => 'data-own-phone-card' in n.props);
    assert.equal(card.length, 1, 'one card');
    const qr = shared.m.find((n) => n.tag === 'svg' && String(n.props['aria-label'] || '').includes(OWN.url));
    assert.equal(qr.length, 1, 'the QR code holds the same page');
    assert.match(shared.m.text(), /Mark this on your own phone/);
    assert.ok(!names(shared).some((n) => n.startsWith('Add:') || n === 'Review ballot'), 'no ballot control on a shared display');
    assert.equal(shared.m.find((n) => n.tag === 'input' && n.props.name === 'ref-choice').length, 0, 'no referendum choice');
    assert.equal(shared.m.find((n) => 'data-own-phone-note' in n.props).length, 1, 'the question points to the card');

    const own = await mountCivic('resources/js/Pages/Elections/RankedBallot.vue', { surface: {}, race, finalists, referendum });
    assert.equal(own.m.find((n) => 'data-own-phone-card' in n.props).length, 0);
    assert.ok(names(own).includes('Add: Ada'), 'on the person\'s own device the ballot is drawn');
    assert.equal(own.m.find((n) => n.tag === 'input' && n.props.name === 'ref-choice').length, 2);
});

// A chamber vote: VoteTally reads the page Inertia keeps on the app ($page).
async function tally(ownPhone) {
    const loader = createLoader({ stubs: {
        '@inertiajs/vue3': { Link: { render: () => null } },
        '@/Components/Ui/Icon.vue': { default: { render: () => null } },
        '@/composables/useLocaleFormat': { useLocaleFormat: () => ({ date: String, dateTime: String, number: String, time: String }) },
    } });
    const VoteTally = await loader.load('resources/js/Components/Legislature/VoteTally.vue');
    const app = createSSRApp({ render: () => h(VoteTally, { mode: 'unicameral', thresholdClass: 'majority', serving: 9, requiredYes: 5, tallies: { yes: 2, no: 1, abstain: 0 }, outcome: 'pending', canCast: true }) });
    app.config.globalProperties.$page = { props: ownPhone ? { ownPhone } : {} };
    app.config.warnHandler = () => {};
    return renderToString(app);
}

test('W-0921: a chamber vote draws the card instead of Yes, No and Abstain on a shared display', async () => {
    const shared = await tally({ ...OWN, url: 'http://192.168.1.20:8080/legislatures/l1/session' });
    assert.match(shared, /data-own-phone-card/);
    assert.match(shared, /legislatures\/l1\/session/);
    assert.doesNotMatch(shared, /Vote yes|Abstain/);
    const own = await tally(null);
    assert.doesNotMatch(own, /data-own-phone-card/);
    assert.match(own, /Vote yes/);
    assert.match(own, /Abstain/);
});

test('W-0921: the open ballot and the session console hold the same guard', () => {
    const open = read('resources/js/Pages/Elections/OpenBallot.vue');
    assert.match(open, /<OwnPhoneCard v-else-if="ownPhone" :card="ownPhone" \/>\s*<template v-else>/, 'the whole open ballot gives way to the card');
    const session = read('resources/js/Pages/Legislature/SessionConsole.vue');
    assert.match(session, /<OwnPhoneCard v-if="can\.vote && ownPhone"/);
    assert.match(session, /<RankList v-if="can\.vote && !ownPhone"/);
    assert.match(session, /can\.isSpeaker && !ownPhone/);
});

test('W-0922: the hand-off control shows on a TV and a tablet only, for a signed-in person', () => {
    const tv = detectDeviceMode({ width: 1920, tv: true });
    const tablet = detectDeviceMode({ width: 800, coarse: true, fine: false });
    const phone = detectDeviceMode({ width: 390, coarse: true });
    const desktop = detectDeviceMode({ width: 1440, fine: true });
    const car = detectDeviceMode({ width: 1024, car: true });
    assert.deepEqual([tv, tablet, phone, desktop, car], ['tv', 'tablet', 'phone', 'desktop', 'car']);
    assert.ok(handoffShown(tv, true) && handoffShown(tablet, true));
    assert.ok(!handoffShown(phone, true) && !handoffShown(desktop, true) && !handoffShown(car, true));
    assert.ok(!handoffShown(tv, false), 'nobody signed in: no control');
    const shell = read('resources/js/Layouts/AppShellV2.vue');
    assert.match(shell, /<template v-if="user">\s*<!--[^>]*-->\s*<PhoneHandoff \/>/, 'the control is in the frame of every page');
});

test('W-0922: opening the control saves the draft, then the phone opens the same page with that draft', async () => {
    // The node keeps one person's drafts (W-0592). Both screens talk to it.
    const store = new Map();
    const request = async (method, payload) => {
        if (method === 'PUT') { store.set(payload.key, { text: payload.text, fields: payload.fields || {} }); return { ok: true, status: 200, json: { saved: true } }; }
        if (method === 'GET') return store.has(payload.key) ? { ok: true, status: 200, json: { draft: store.get(payload.key) } } : { ok: true, status: 200, json: { draft: null } };
        store.delete(payload.key); return { ok: true, status: 200, json: {} };
    };
    const timers = [];
    const tablet = createDraft('note:n7', { request, setTimer: (fn) => { timers.push(fn); return timers.length; }, clearTimer: () => {} });
    tablet.change('The long text typed on the tablet', {});

    // The frame control: the draft flush event, then the address of the page.
    const events = [];
    const win = { dispatchEvent: (e) => { events.push(e.type); tablet.flush(); return true; } };
    const asked = [];
    const link = await askHandoff('/workspace/notes?note=n7', { win, fetch: async (url) => { asked.push(url); return { ok: true, json: async () => ({ url: 'http://192.168.1.20:8080/workspace/notes?note=n7', note: 'lan' }) }; } });
    assert.deepEqual(events, [DRAFT_FLUSH_EVENT], 'the drafts are saved first');
    assert.deepEqual(asked, ['/handoff/link?to=%2Fworkspace%2Fnotes%3Fnote%3Dn7']);
    assert.deepEqual(link, { url: 'http://192.168.1.20:8080/workspace/notes?note=n7', note: 'lan' });
    await new Promise((r) => setTimeout(r, 0));

    // The phone opens the same page and its field reads the same draft.
    const phone = createDraft('note:n7', { request });
    const draft = await phone.load();
    assert.equal(draft?.text, 'The long text typed on the tablet');

    // Not a path of this node: nothing is asked.
    assert.equal(await askHandoff('//evil.example.test/x', { win, fetch: async () => { throw new Error('asked'); } }), null);
    // useDraft saves on the flush event.
    assert.match(read('resources/js/composables/useDraft.js'), /window\.addEventListener\(DRAFT_FLUSH_EVENT, onHide\)/);
});

test('W-0922: the frame control draws the QR code of the page in front', async () => {
    const fetches = [];
    const page = await mountCivic('resources/js/Components/Frame/PhoneHandoff.vue', {}, {
        page: { auth: { user: { id: 'u1' } } }, url: '/bills/b1?tab=text',
        stubs: { '@/lib/deviceMode.js': { useDeviceMode: () => ({ mode: { value: 'tv' } }), showsHandoff: (m) => ['tv', 'tablet'].includes(m) } },
        globals: {
            window: { dispatchEvent: () => true }, CustomEvent: class { constructor(type) { this.type = type; } }, TextEncoder,
            fetch: async (url) => { fetches.push(url); return { ok: true, json: async () => ({ url: 'http://192.168.1.20:8080/bills/b1?tab=text', note: null }) }; },
        },
    });
    const details = page.m.find((n) => 'data-phone-handoff' in n.props)[0];
    assert.ok(details, 'the control is drawn on a TV');
    assert.ok(names(page).includes('Continue on my phone'), 'the control is named');
    await details.props.onToggle({ target: { open: true } });
    await page.settle();
    assert.deepEqual(fetches, ['/handoff/link?to=%2Fbills%2Fb1%3Ftab%3Dtext']);
    assert.equal(page.m.find((n) => n.tag === 'svg' && String(n.props['aria-label'] || '').includes('/bills/b1?tab=text')).length, 1);
});

test('the own-phone card and the hand-off control pass the device analyzer', () => {
    const files = ['resources/js/Components/Frame/OwnPhoneCard.vue', 'resources/js/Components/Frame/PhoneHandoff.vue'];
    const result = analyze(new Map(files.map((rel) => [rel, read(rel)])));
    assert.deepEqual(result.faults.map((f) => `${f.cls}/${f.kind}:${f.file}:${f.line}`), [], 'no fault of any class at any width');
});
