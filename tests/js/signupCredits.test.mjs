/* W-1120: who gets the credit when a person signs up at an outside service. The step "I have no account yet" of a guide
   (the four choices, the sentences beside the link, the kept choice), the settings page, and the section of an organization. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { guideSteps, resumeAt, stepDone } from '../../resources/js/lib/connectGuide.js';

globalThis.document ??= { activeElement: null };
const textOf = (n) => (n.type === 'text' ? n.text : (n.children || []).map(textOf).join(''));
const paid = (key, label, code, selected = false) => ({ key, label, paid: true, selected, href: `https://restream.io/join/${code}`, says: ['Paid link.', `If you sign up here, Restream may pay ${label}.`] });
const offer = (over = {}) => ({ service: 'restream', name: 'Restream', text: 'Restream has a free plan.', href: 'https://restream.io/join/found-1', terms: 'https://support.restream.io/terms',
    receivers: [paid('default', 'The Foundation', 'found-1', true), paid('node', 'the owner of this box', 'box-2'), paid('organization:o1', 'River Choir', 'choir-3'),
        { key: 'nobody', label: 'Nobody', paid: false, selected: false, href: 'https://restream.io/signup', says: ['Plain link. Restream pays nobody when you sign up here.'] }], ...over });

async function mounted(file, props, answer = () => [true, {}]) {
    const calls = [];
    const loader = createLoader({ stubs: {
        '@/lib/csrf': { csrfFetch: async (url, o = {}) => { const c = [o.method, url, o.body ? JSON.parse(o.body) : null]; calls.push(c); const [ok, body] = answer(c); return { ok, json: async () => body }; } },
        '@/Components/Settings/SettingsShell.vue': { default: { props: ['current', 'title'], setup: (p, { slots }) => () => h('main', [h('h1', p.title), slots.intro?.(), slots.default?.()]) } },
        '@inertiajs/vue3': { Link: { props: ['href'], setup: (p, { slots }) => () => h('a', { href: p.href }, slots.default?.()) } },
    }, globals: { document: globalThis.document } });
    const m = mount(await loader.load(file), props);
    await settle();
    assert.deepEqual(m.errors, []);
    return { m, calls, buttons: (words) => m.find((n) => n.tag === 'button' && textOf(n).includes(words)), radios: () => m.find((n) => n.tag === 'input' && n.props.type === 'radio') };
}
const step = (props, answer) => mounted('resources/js/Components/Connect/SignupStep.vue', props, answer);
const link = (m) => m.find((n) => n.tag === 'a' && textOf(n).includes('Open the sign-up page of Restream'))[0];

test('the step stands before the steps at the provider, and only for a person who has not saved the values', () => {
    const g = { owner: { type: 'user', id: 'u' }, service: 'restream', need: ['x'], provider_steps: [{ text: 'x' }], fields: [{ key: 'a' }], choose: [], testable: true, signup: offer() };
    const ids = (more = {}) => guideSteps({ ...g, ...more }).map((s) => s.id);
    assert.deepEqual(ids(), ['need', 'signup', 'provider', 'values', 'test', 'done']);
    assert.ok(!ids({ saved: true }).includes('signup') && !ids({ moved: true }).includes('signup') && !ids({ signup: null }).includes('signup'));
    assert.equal(stepDone({ id: 'signup', kind: 'signup' }, g, ['signup']), true);
    assert.equal(guideSteps(g)[resumeAt(guideSteps(g), g, { asked: 'signup' })].id, 'signup', 'the spoken answer opens this step');
});

test('each of the four choices gives its own link and its own sentence, and is kept', async () => {
    const { m, calls, radios } = await step({ offer: offer() });
    assert.equal(link(m).props.href, 'https://restream.io/join/found-1');
    assert.equal(link(m).props.rel, 'noopener noreferrer sponsored');
    assert.equal(radios().filter((r) => r.props.checked).length, 1, 'a receiver is already selected');
    const says = () => m.find((n) => n.props?.id === 'cg-credit-says')[0];
    assert.ok(textOf(says()).includes('may pay The Foundation'));
    assert.equal(link(m).props['aria-describedby'], 'cg-credit-says', 'a screen reader reads who is paid with the link');
    for (const [at, href, words] of [[1, 'join/box-2', 'may pay the owner of this box'], [2, 'join/choir-3', 'may pay River Choir'], [3, 'signup', 'pays nobody'], [0, 'join/found-1', 'may pay The Foundation']]) {
        await radios()[at].props.onChange({}); await settle();
        assert.equal(link(m).props.href, 'https://restream.io/' + href);
        assert.ok(textOf(says()).includes(words), words);
        assert.equal(link(m).props.rel.includes('sponsored'), at !== 3);
    }
    assert.deepEqual(calls.map((c) => c[2].receiver), ['node', 'organization:o1', 'nobody', 'default']);
    assert.ok(calls.every((c) => c[0] === 'PUT' && c[1] === '/settings/sign-up-credits/choice'));
    assert.ok(m.text().includes('Your choice is kept for the next time.'));
});

test('a choice that is not kept still counts for this link, and the page says so', async () => {
    const { m, radios } = await step({ offer: offer() }, () => [false, {}]);
    await radios()[3].props.onChange({}); await settle();
    assert.equal(link(m).props.href, 'https://restream.io/signup');
    assert.ok(textOf(m.find((n) => n.props?.role === 'alert')[0]).includes('did not keep it'));
});

test('a service that pays nobody shows the plain link and no choice', async () => {
    const { m, radios } = await step({ offer: offer({ receivers: [], href: 'https://restream.io/signup', terms: null }) });
    assert.equal(radios().length, 0);
    assert.equal(link(m).props.href, 'https://restream.io/signup');
    assert.equal(link(m).props['aria-describedby'], undefined);
    assert.ok(!m.text().includes('Who gets the credit') && !m.text().includes('Paid link'));
});

const code = (over = {}) => ({ service: 'restream', name: 'Restream', code: '', on: false, shown_to: 'members', where: 'Open Referrals.', receiver: '10 USD', new_user: null, terms: 'https://support.restream.io/terms', ...over });
const view = (over = {}) => ({ ready: true, choice: null, default_label: 'The Foundation', receivers: [{ key: 'default', label: 'The Foundation' }, { key: 'nobody', label: 'Nobody' }],
    programmes: [{ service: 'restream', name: 'Restream', receiver: '10 USD', new_user: null, terms: 'https://support.restream.io/terms' }], owner: null, ...over });
const PAGE = 'resources/js/Pages/Personal/SignupCredits.vue';
const submit = async (f) => { await f.props.onSubmit({ preventDefault() {}, stopPropagation() {} }); await settle(); };

test('a person sees the own choice and no form of the owner of the box', async () => {
    const { m, calls } = await mounted(PAGE, { credits: view() }, () => [true, view({ choice: 'nobody' })]);
    assert.equal(m.find((n) => n.tag === 'form').length, 1);
    assert.ok(m.text().includes('The default of this box. Now: The Foundation'));
    m.find((n) => n.tag === 'input' && n.props.value === 'nobody')[0].props['onUpdate:modelValue']('nobody');
    await settle();
    await submit(m.find((n) => n.tag === 'form')[0]);
    assert.deepEqual(calls, [['PUT', '/settings/sign-up-credits/choice', { receiver: 'nobody' }]]);
    assert.ok(m.text().includes('Saved.'));
});

test('the owner of the box shows an organization, sets the default and reads a refusal', async () => {
    const owner = { codes: [code({ code: 'box-2', on: true })], default: null, defaults: [{ key: 'default', label: 'The Foundation' }, { key: 'node', label: 'the owner of this box' }], organizations: [{ id: 'o1', name: 'River Choir', everybody: false, services: ['Restream'] }] };
    const full = view({ owner });
    const { m, calls, buttons } = await mounted(PAGE, { credits: full }, ([, url]) => (url.endsWith('/code') ? [false, { message: 'Write only the code.' }] : [true, full]));
    await buttons('Show River Choir to everybody')[0].props.onClick({}); await settle();
    m.find((n) => n.tag === 'input' && n.props.name === 'suc-box' && n.props.value === 'node')[0].props['onUpdate:modelValue']('node'); await settle();
    await submit(m.find((n) => n.tag === 'form')[1]);
    await submit(m.find((n) => n.tag === 'form')[2]);
    assert.deepEqual(calls, [['PUT', '/settings/sign-up-credits/organizations/o1', { everybody: true }], ['PUT', '/settings/sign-up-credits/default', { receiver: 'node' }],
        ['PUT', '/settings/sign-up-credits/code', { service: 'restream', code: 'box-2', on: true }]]);
    assert.ok(textOf(m.find((n) => n.props?.role === 'alert')[0]).includes('Write only the code.'));
    assert.ok(!m.find((n) => n.tag === 'input').some((n) => n.props.type === 'password'));
});

test('an officer sees the codes of the organization, and another person sees nothing', async () => {
    const file = 'resources/js/Components/Organizations/OrgSignupCodes.vue';
    const none = await mounted(file, { organizationId: 'o1' }, () => [true, { codes: null }]);
    assert.equal(none.m.text().trim(), '');
    const { m, calls, buttons } = await mounted(file, { organizationId: 'o1' }, () => [true, { codes: [code({ code: 'choir-3', on: true })] }]);
    assert.ok(m.text().includes('Only the members of this organization can choose it.'));
    await buttons('Take away')[0].props.onClick({}); await settle();
    assert.deepEqual(calls, [['GET', '/organizations/o1/sign-up-credits', null], ['PUT', '/organizations/o1/sign-up-credits', { service: 'restream', code: '', on: false }]]);
});
