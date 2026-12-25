// node --experimental-vm-modules --test tests/js/signaturePages.test.mjs
//
// Row W-1115 - signatures by phone on the pages: the section of an agreement, a contract or a document
// (Components/Signing/SignatureSection.vue), one request (SignatureCard.vue) and the page "Documents to sign"
// (Pages/Personal/Signatures.vue). Mounted with the answers their endpoints give. Every press is read off the line.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

// Vue reads the focused element when a field changes.
globalThis.document ??= { activeElement: null };

const CAT = englishCatalogue();
const en = (k, args = {}) => Object.entries(args).reduce((s, [a, v]) => s.replaceAll('{' + a + '}', v), CAT['c_personal.' + k]);
const SECTION = 'resources/js/Components/Signing/SignatureSection.vue', CARD = 'resources/js/Components/Signing/SignatureCard.vue', PAGE = 'resources/js/Pages/Personal/Signatures.vue';
const src = (f) => readFileSync(new URL('../../' + f, import.meta.url), 'utf8');
const textIn = n => (n.type === 'text' ? n.text : (n.children || []).map(textIn).join(' '));
const Btn = { inheritAttrs: false, props: ['variant', 'disabled', 'type', 'size'], setup: (p, { slots, attrs }) => () => h('button', { ...attrs, type: p.type || 'button', disabled: p.disabled }, slots.default?.()) };
const Field = { props: ['label', 'hint'], setup: (p, { slots }) => () => h('label', {}, [p.label, slots.control?.({ id: 'f', describedBy: 'g' }), p.hint]) };
const Plain = { setup: (_, { slots }) => () => h('div', {}, [slots.intro?.(), slots.default?.()]) };

/** `answers` maps "METHOD /address" to [ok, body] or to a list of them, one for each call. */
async function open(file, props, answers = {}) {
    const calls = [], heard = {};
    const loader = createLoader({
        stubs: {
            '@/Components/Ui/Btn.vue': { default: Btn }, '@/Components/Ui/Field.vue': { default: Field }, '@/Components/Ui/Icon.vue': { default: { render: () => null } },
            '@/Components/Me/MePage.vue': { default: Plain }, '@/Components/Frame/EmptyState.vue': { default: { props: ['title', 'body'], setup: (p, { slots }) => () => h('div', {}, [p.title, p.body, slots.default?.()]) } },
            '@/Components/Flows/FlowStart.vue': { default: { props: ['flow'], setup: p => () => h('a', { 'data-flow': p.flow }) } },
            '@/Components/Wizard/CopyValue.vue': { default: { props: ['label', 'value'], setup: p => () => h('div', { 'data-copy': p.value }, [p.label]) } },
            '@/Components/Sharing/QrCode.vue': { default: { props: ['value', 'label', 'showText'], setup: p => () => h('div', { 'data-qr': p.value }) } },
            '@/lib/csrf': { csrfFetch: async (url, init) => {
                const key = (init?.method || 'GET') + ' ' + url;
                calls.push([key, JSON.parse(init?.body || 'null')]);
                let a = answers[key];
                assert.ok(a, 'no answer is set for ' + key);
                if (Array.isArray(a[0])) a = a.length > 1 ? a.shift() : a[0];
                return { ok: a[0], json: async () => a[1] };
            } },
        },
        globals: { window: { addEventListener: (n, f) => { heard[n] = f; }, removeEventListener: (n) => { delete heard[n]; } }, document: { visibilityState: 'visible' } },
    });
    const m = mount(await loader.load(file), props);
    await settle(6);
    assert.deepEqual(m.errors, []);
    const find = (tag, words) => m.find(n => n.tag === tag && textIn(n).includes(words))[0];
    return { m, calls, heard, find, press: async words => { find('button', words).props.onClick(); await settle(6); assert.deepEqual(m.errors, []); },
        alert: () => m.find(n => n.props?.role === 'alert').map(textIn).join(' '), copies: () => m.find(n => n.props?.['data-copy'] !== undefined).map(n => n.props['data-copy']) };
}

const signer = (over = {}) => ({ name: 'Sample A', guest: false, me: false, status: 'waiting', words: 'Not signed yet', signed_at: null, confirmed_at: null, needs_confirm: false, link: null, ...over });
const file = (n) => ({ href: '/signatures/r1/files/' + n, bytes: 10, sha256: n + '-sha' });
const req = (over = {}) => ({ id: 'r1', title: 'Sample garden share', subject: { type: 'resident', id: 'a1', href: '/economy/resident-agreements?agreement=a1' }, status: 'open', words: 'Waiting for signatures.', whole: false,
    same_text: true, sent_by_me: true, sent_at: '2026-12-25T10:00:00Z', completed_at: null, checked_at: null, problem: null, signers: [signer({ me: true, link: 'https://sign.example.org/s/mine' }), signer({ name: 'Sample B' })],
    files: { document: file('document'), signed: null, audit: null }, my: { signer: true, link: 'https://sign.example.org/s/mine', needs_confirm: false }, can_cancel: true, ...over });
const signed = (over = {}) => req({ signers: [signer({ me: true, status: 'signed', words: 'Signed. Not confirmed in the app yet.', needs_confirm: true, signed_at: '2026-12-25T11:00:00Z' }), signer({ name: 'Sample B' })],
    my: { signer: true, link: null, needs_confirm: true }, ...over });
const FOR = 'GET /signatures/for/resident/a1';
const view = (over = {}) => ({ can_send: true, why_not: null, connected: true, requests: [], ...over });

test('with no signing program, and for a person who is not a party, the page of an agreement stays as it was', async () => {
    const off = await open(SECTION, { type: 'resident', id: 'a1' }, { [FOR]: [true, view({ can_send: false, why_not: 'No signing program is connected.', connected: false })] });
    const outsider = await open(SECTION, { type: 'resident', id: 'a1' }, { [FOR]: [false, { message: 'Only the people who sign this document read its files.' }] });
    for (const p of [off, outsider]) {
        assert.equal(p.m.text().trim(), '');
        assert.equal(p.calls.length, 1);
    }
});

test('a party sends the agreement with one press, adds a guest, and sees who signs', async () => {
    const p = await open(SECTION, { type: 'resident', id: 'a1' }, { [FOR]: [[true, view()], [true, view({ can_send: false, why_not: 'This document is out for signature already.', requests: [req()] })]],
        'POST /signatures': [true, { request: req(), said: 'The document is out for signature.' }] });
    assert.equal(p.find('button', en('sgn_find')), undefined, 'the parties are known, so nobody is picked');
    await p.press(en('sgn_add_guest'));
    const [name, mail] = p.m.find(n => n.tag === 'input');
    name.props['onUpdate:modelValue'](' Sample Guest ');
    mail.props['onUpdate:modelValue']('');
    await settle(2);
    p.m.find(n => n.tag === 'form')[0].props.onSubmit({ preventDefault() {} });
    await settle(8);
    assert.deepEqual(p.calls[1], ['POST /signatures', { type: 'resident', id: 'a1', members: [], guests: [{ name: 'Sample Guest', email: null }] }]);
    assert.ok(p.m.text().includes('The document is out for signature.') && p.m.text().includes('Sample B') && p.m.text().includes(en('sgn_you', { name: 'Sample A' })));
    assert.equal(p.find('button', en('sgn_send')), undefined, 'it is out: nothing to send');
    assert.ok(!p.m.text().includes('This document is out for signature already.'), 'the request itself says it');
});

test('a refusal of the box is said as an alert and what was written stays', async () => {
    const p = await open(SECTION, { type: 'resident', id: 'a1' }, { [FOR]: [true, view()], 'POST /signatures': [false, { message: 'The signing program refused the key of the connection.' }] });
    await p.press(en('sgn_add_guest'));
    p.m.find(n => n.tag === 'input')[0].props['onUpdate:modelValue']('Sample Guest');
    await settle(2);
    p.m.find(n => n.tag === 'form')[0].props.onSubmit({ preventDefault() {} });
    await settle(8);
    assert.ok(p.alert().includes('refused the key'));
    assert.equal(p.m.find(n => n.tag === 'fieldset').length, 1);
});

test('a document of an organization asks only when it is opened, and goes out with the members that were picked', async () => {
    const at = 'GET /signatures/for/org_document/v1';
    const p = await open(SECTION, { type: 'org_document', id: 'v1', name: 'Rules', fold: true }, { [at]: [true, view()], 'GET /signatures/members/v1?q=sam%20b': [true, { people: [{ id: 'u2', name: 'Sample B' }] }], 'POST /signatures': [true, { request: req(), said: 'Out.' }] });
    assert.deepEqual(p.calls, []);
    p.m.find(n => n.tag === 'details')[0].props.onToggle({ target: { open: true } });
    await settle(6);
    assert.deepEqual(p.calls.map(c => c[0]), [at]);
    assert.equal(p.find('button', en('sgn_send')).props.disabled, true, 'nobody signs it yet');
    p.m.find(n => n.tag === 'input')[0].props['onUpdate:modelValue']('sam b');
    await settle(2);
    await p.press(en('sgn_find'));
    p.m.find(n => n.tag === 'button' && n.props['aria-label'] === en('sgn_add_name', { name: 'Sample B' }))[0].props.onClick();
    await settle(2);
    assert.equal(p.find('button', en('sgn_send')).props.disabled, false);
    p.m.find(n => n.tag === 'form')[0].props.onSubmit({ preventDefault() {} });
    await settle(8);
    assert.deepEqual(p.calls.find(c => c[0] === 'POST /signatures')[1], { type: 'org_document', id: 'v1', members: ['u2'], guests: [] });
});

test('a folded document with no signing program says so in plain words', async () => {
    const p = await open(SECTION, { type: 'org_contract', id: 'c1', fold: true }, { 'GET /signatures/for/org_contract/c1': [true, view({ connected: false, can_send: false })] });
    p.m.find(n => n.tag === 'details')[0].props.onToggle({ target: { open: true } });
    await settle(6);
    assert.ok(p.m.text().includes(en('sgn_not_connected')));
    assert.equal(p.m.find(n => n.tag === 'form').length, 0);
});

test('the signer opens the link in a new tab, comes back, and the page asks one time how it stands', async () => {
    const p = await open(PAGE, { requests: [req()] }, { 'POST /signatures/r1/check': [true, { request: signed() }], 'POST /signatures/r1/confirm': [true, { request: signed({ my: { signer: true, link: null, needs_confirm: false } }), said: 'It counts now.' }] });
    const link = p.find('a', en('sgn_sign'));
    assert.deepEqual([link.props.href, link.props.target, link.props.rel], ['https://sign.example.org/s/mine', '_blank', 'noopener noreferrer']);
    assert.equal(p.find('a', en('sgn_read')).props.href, '/signatures/r1/files/document');
    assert.ok(p.m.text().includes(en('sgn_how_sheet')));
    p.heard.focus();
    await settle(4);
    assert.deepEqual(p.calls, [], 'the person was not away');
    link.props.onClick();
    p.heard.focus();
    await settle(6);
    p.heard.focus();
    await settle(6);
    assert.deepEqual(p.calls.map(c => c[0]), ['POST /signatures/r1/check']);
    await p.press(en('sgn_confirm'));
    assert.equal(p.calls[1][0], 'POST /signatures/r1/confirm');
    assert.equal(p.find('button', en('sgn_confirm')), undefined);
    // The card went to another group of the page. Its sentence stays on the page, in a live region.
    assert.ok(p.m.find(n => n.props?.['aria-live'] === 'polite').map(textIn).join(' ').includes('It counts now.'));
});

test('after a cancel the section does not say any more that the document is out', async () => {
    const gone = req({ status: 'cancelled', words: 'A party cancelled this request.', can_cancel: false, my: { signer: true, link: null, needs_confirm: false } });
    const p = await open(SECTION, { type: 'resident', id: 'a1' }, { [FOR]: [[true, view()], [true, view({ can_send: false, requests: [req()] })], [true, view({ requests: [gone] })]],
        'POST /signatures': [true, { request: req(), said: 'The document is out for signature.' }], 'POST /signatures/r1/cancel': [true, { request: gone, said: 'The request is cancelled.' }] });
    p.m.find(n => n.tag === 'form')[0].props.onSubmit({ preventDefault() {} });
    await settle(8);
    await p.press(en('sgn_cancel'));
    await p.press(en('sgn_cancel_yes'));
    assert.ok(p.m.text().includes('The request is cancelled.'));
    assert.ok(!p.m.text().includes('The document is out for signature.'));
});

test('a request is cancelled after a second press, and the other button keeps it', async () => {
    const p = await open(PAGE, { requests: [req()] }, { 'POST /signatures/r1/cancel': [true, { request: req({ status: 'cancelled', words: 'A party cancelled this request.', can_cancel: false, my: { signer: true, link: null, needs_confirm: false } }), said: 'The request is cancelled.' }] });
    await p.press(en('sgn_cancel'));
    assert.deepEqual(p.calls, []);
    await p.press(en('sgn_cancel_no'));
    await p.press(en('sgn_cancel'));
    await p.press(en('sgn_cancel_yes'));
    assert.deepEqual(p.calls.map(c => c[0]), ['POST /signatures/r1/cancel']);
    assert.ok(p.m.text().includes('A party cancelled this request.') && p.m.text().includes(en('sgn_group_done')));
});

test('the finished document gives the signed PDF, the audit trail and their numbers', async () => {
    const p = await open(PAGE, { requests: [req({ status: 'completed', words: 'Everybody has signed.', can_cancel: false, my: { signer: true, link: null, needs_confirm: false }, files: { document: file('document'), signed: file('signed'), audit: file('audit') } })] });
    for (const [k, n] of [['sgn_get_signed', 'signed'], ['sgn_get_audit', 'audit']]) {
        const a = p.find('a', en(k));
        assert.equal(a.props.href, '/signatures/r1/files/' + n);
        assert.ok('download' in a.props);
    }
    assert.deepEqual(p.copies(), ['document-sha', 'signed-sha', 'audit-sha']);
    assert.ok(p.m.text().includes(en('sgn_none')), 'nothing waits for this person');
    assert.equal(p.find('button', en('sgn_check')), undefined);
});

test('the sender gets the link of a guest as text and as a code, and nobody gets the link of another signer', async () => {
    const p = await open(CARD, { request: req({ signers: [signer({ me: true }), signer({ name: 'Sample Guest', guest: true, link: 'https://sign.example.org/s/guest', page: 'https://box.example.org/signatures/guest/g1?signature=x' }), signer({ name: 'Sample B' })], my: { signer: true, link: null, needs_confirm: false } }) });
    assert.ok(p.copies().includes('https://box.example.org/signatures/guest/g1?signature=x'));
    assert.deepEqual(p.m.find(n => n.props?.['data-qr']).map(n => n.props['data-qr']), ['https://box.example.org/signatures/guest/g1?signature=x']);
    assert.ok(p.m.text().includes(en('sgn_guest_link_note', { name: 'Sample Guest' })));
});

test('the pages of the agreement, the contract and the organization hold the section', () => {
    assert.match(src('resources/js/Pages/Economy/ResidentAgreements.vue'), /<SignatureSection [^>]*type="resident" :id="a\.id"/);
    assert.match(src('resources/js/Pages/Economy/AgreementDetail.vue'), /<SignatureSection type="org_contract" :id="agreement\.id"/);
    const org = src('resources/js/Pages/Organizations/OrgDetail.vue');
    assert.match(org, /<SignatureSection v-if="signing && \(can\.cosign \|\| can\.contracts\)" fold type="org_contract"/);
    assert.match(org, /<SignatureSection v-if="signing && row\.version_id && \(can\.manage \|\| can\.documents\)"[^>]*fold type="org_document" :id="row\.version_id"/);
    for (const f of [SECTION, CARD, PAGE]) assert.doesNotMatch(src(f), /type="password"|margin-left|margin-right|padding-left|padding-right|text-align: (left|right)|#[0-9a-f]{6}/);
});
