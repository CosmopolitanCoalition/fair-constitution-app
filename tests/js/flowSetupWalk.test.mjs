// node --experimental-vm-modules --test tests/js/flowSetupWalk.test.mjs
//
// Operator order 2026-12-23 (rows W-0498, W-0673, W-0527): the guides own-domain, reach-box and
// set-up-bundle on the flow page, walked step by step in practice and in real mode, on the harness of
// flowBoxWalk.test.mjs. The network is a stub with the shapes of app/Services/Flows/Box/*Guide.php.
//   - every step resolves to a screen, leaves its loading words, and draws no raw key;
//   - the records show with a copy button for each value; the sign-in step shows a QR code, the help
//     document, and the video only when an address is set;
//   - the token goes with the act only, never into the run, and practice sends the sample;
//   - each page opens its guide with one button, and the help documents match their catalogue.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const read = (rel) => readFileSync(new URL('../../' + rel, import.meta.url), 'utf8');
const json = (rel) => JSON.parse(read(rel));
// Wave Q (rows W-0498, W-0824): manage-domain and box-certificates walk on the same harness.
// Rows W-0501, W-0673: own-mail and home-names.
const FLOWS = ['own-domain', 'manage-domain', 'box-certificates', 'reach-box', 'set-up-bundle', 'own-mail', 'home-names', 'close-box', 'private-network', 'own-device', 'signing-program', 'chat-bridges', 'link-outside-chat'];
const CAT = englishCatalogue();
const BOX = Object.fromEntries(Object.entries(CAT).filter(([k]) => k.startsWith('c_flow_setup.')).map(([k, v]) => [k.slice(13), v]));

/* ---- The read services, in the shapes their PHP services answer. ---- */
const G = { id: 'google', name: 'Google', made: false, page: '/connections/services/google/setup?back=%2Fflows%2Fset-up-bundle', console: 'https://console.cloud.google.com/', help: '/help/setup/google', video: null };
const MS = { id: 'microsoft', name: 'Microsoft', made: false, page: '/connections/services/microsoft/setup?back=%2Fflows%2Fset-up-bundle', console: 'https://entra.microsoft.com/', help: '/help/setup/microsoft', video: 'https://video.example.com/ms' };
function reply(service) {
    const r = { service, status: 'read' };
    switch (service) {
        case 'domain.owners': return { ...r, lines: [], items: [{ id: 'u-1', name: 'Ann', keep: { type: 'user' }, line: { key: 'dm_owner_me', args: { name: 'Ann' } } }, { id: 'o-1', name: 'Sample club', keep: { type: 'organization' }, line: { key: 'dm_owner_item', args: { name: 'Sample club' } } }] };
        case 'domain.records': return { ...r, domain: 'example.com', proved: false, lines: [{ key: 'dm_web_record' }], records: [
            { about: 'proof', type: 'TXT', host: '_box.example.com', value: 'proof-text', short: '_box' },
            { about: 'certificate', type: 'CNAME', host: '_acme-challenge.example.com', value: 'x.box.example.net', short: null },
            { about: 'site', type: 'A', host: 'example.com', value: '192.0.2.4', short: '@' }] };
        case 'domain.next': return { ...r, lines: ['dm_next_cert_on', 'dm_next_site', 'dm_next_mail'].map((key) => ({ key, args: { domain: 'example.com' } })) };
        case 'domain.mine': return { ...r, lines: [], items: [{ id: 'd-1', name: 'example.com', keep: { state: 'verified' }, line: { key: 'md_domain_proved', args: { name: 'example.com' } } }, { id: 'd-2', name: 'example.net', keep: { state: 'unverified' }, line: { key: 'md_domain_open', args: { name: 'example.net' } } }] };
        case 'domain.boxes': return { ...r, lines: [], items: [{ id: 'b-1', name: 'Birch', line: { key: 'md_box_item', args: { name: 'Birch' } } }, { id: 'b-2', name: 'Cedar', line: { key: 'md_box_item', args: { name: 'Cedar' } } }] };
        case 'domain.after': return { ...r, lines: [{ key: 'md_after_boxes', args: { name: 'example.com', n: 1 } }] };
        case 'cert.state': return { ...r, may_act: true, lines: [{ key: 'bc_service_test', args: { zone: 'example.org', email: 'owner@example.org' } }, { key: 'bc_key_kept', args: { domain: 'example.org' } }, { key: 'bc_names', args: { names: 'home.example.org' } }, { key: 'bc_rights', args: { names: 'home.example.org' } }] };
        case 'cert.console': return { ...r, service: 'cloudflare', console: 'https://dash.cloudflare.com/profile/api-tokens', help: '/help/setup/cloudflare', video: null, records: [], lines: [{ key: 'bc_key_rights' }] };
        case 'cert.boxes': return { ...r, lines: [], items: [{ id: 'b-1', name: 'Birch', line: { key: 'bc_box_item', args: { name: 'Birch' } } }, { id: 'b-2', name: 'Cedar', line: { key: 'bc_box_item', args: { name: 'Cedar' } } }] };
        case 'reach.state': return { ...r, may_act: true, lines: [['tunnel', 'on'], ['direct', 'set'], ['name', 'off']].map(([w, s]) => ({ key: `rb_way_${w}_${s}`, args: { name: 'box.example.com' } })) };
        case 'reach.console': return { ...r, service: 'tunnel', console: 'https://one.dash.cloudflare.com/', help: '/help/setup/tunnel', video: null, lines: [], records: [{ about: 'service', value: 'http://nginx:80' }] };
        case 'reach.router': return { ...r, lines: [], records: [{ about: 'router', host: 'box.example.com', value: '192.0.2.9' }, { about: 'router_line', value: '192.0.2.9 box.example.com' }], links: [{ key: 'rb_open_names', href: '/node/zone' }, { key: 'rb_open_domains', href: '//evil.example' }] };
        case 'mail.state': return { ...r, may_act: true, lines: [{ key: 'om_server_on' }, { key: 'om_name', args: { name: 'example.org' } }, { key: 'om_line_path' }, { key: 'om_by_box', args: { name: 'Birch' } }] };
        case 'mail.boxes': return { ...r, lines: [], items: [{ id: 'b-1', name: 'Birch', line: { key: 'om_box_tunnel', args: { name: 'Birch' } } }, { id: 'b-2', name: 'Cedar', line: { key: 'om_box_item', args: { name: 'Cedar' } } }] };
        case 'mail.records': return { ...r, lines: [{ key: 'om_records_self' }], links: [{ key: 'om_open_mail', href: '/settings/mail' }], records: ['mx', 'a', 'spf', 'dkim', 'dmarc'].map((a) => ({ about: 'mail_' + a, type: 'TXT', host: a + '.example.org', value: 'value of ' + a })) };
        case 'names.state': return { ...r, may_act: true, lines: [{ key: 'hn_count', args: { n: 2 } }, { key: 'hn_no_home' }, { key: 'hn_unknown', args: { name: 'Cedar' } }, { key: 'hn_untested' }] };
        case 'names.entries': return { ...r, lines: [], links: [{ key: 'hn_open_page', href: '/node/local-names' }], records: [{ about: 'override', name: 'box.example.org', value: '192.0.2.9', fields: [['host', 'box'], ['parent', 'example.org'], ['ip', '192.0.2.9'], ['note', 'This box']].map(([name, value]) => ({ name, value })) }] };
        // Row W-1112: private-network and close-box.
        case 'net.state': return { ...r, may_act: true, lines: [{ key: 'pn_none' }, { key: 'pn_offer', args: { name: 'Sample box' } }] };
        case 'net.doors': return { ...r, may_act: true, lines: [{ key: 'pn_door_first', args: { name: 'Sample box' } }, { key: 'pn_door_more', args: { name: 'Pine box' } }], links: [{ key: 'pn_open_page', href: '/node/network' }] };
        case 'net.ports': return { ...r, lines: ['pn_dns', 'pn_port_web', 'pn_port_find', 'pn_cert_ok'].map((key) => ({ key })), records: [{ about: 'meeting', value: 'net.box.example.org' }], links: [{ key: 'pn_open_page', href: '/node/network' }] };
        case 'dev.state': return { ...r, may_act: true, lines: [{ key: 'od_ready' }, { key: 'od_is_waiting', args: { name: 'Sample phone' } }, { key: 'od_address', args: { address: 'https://my.box.example.org' } }], links: [{ key: 'od_open_page', href: '/node/my-devices' }] };
        case 'ports.state': return { ...r, may_act: true, lines: [{ key: 'cb_trial', args: { n: 90 } }, { key: 'cb_said_not_kept' }] };
        case 'ports.list': return { ...r, lines: [{ key: 'cb_row', args: { name: 'Pages of this box' }, keys: { reach: 'cb_r_mesh' } }, { key: 'cb_odd_who', args: { port: '9999', who: 'sample' } }] };
        case 'ports.blocked': return { ...r, lines: [{ key: 'cb_stop_outside_tried', args: { name: 'Remote sign-in', port: '22' } }] };
        case 'signing.state': return { ...r, may_act: true, lines: [{ key: 'sg_runs' }, { key: 'sg_name_is', args: { name: 'docuseal.example.org' } }, { key: 'sg_press_test' }] };
        case 'signing.records': return { ...r, lines: [], records: [{ about: 'signing_name', value: 'docuseal.example.org' }, { about: 'service', value: 'http://nginx:80' }] };
        case 'signing.door': return { ...r, lines: [], records: [{ about: 'signing_app', value: 'https://docuseal.example.org' }], links: [{ key: 'sg_open_page', href: '/node/signing' }] };
        case 'signing.paper': return { ...r, lines: [], records: [], links: [{ key: 'sg_open_sheet', href: '/signatures/sheet.pdf' }, { key: 'sg_open_page', href: '/node/signing' }] };
        case 'signing.connect': return { ...r, lines: [], records: [{ about: 'signing_api', value: 'http://signing:3000/api' }], links: [{ key: 'sg_open_connect', href: '/connections/services/docuseal/setup?back=%2Fflows%2Fsigning-program' }] };
        // W-1118.
        case 'bridge.state': return { ...r, may_act: true, lines: [{ key: 'cbr_runs', args: { name: 'Signal' } }, { key: 'cbr_runs_not', args: { name: 'Telegram' } }] };
        case 'bridge.list': return { ...r, lines: [], items: ['Signal', 'Telegram'].map((name) => ({ id: name.toLowerCase(), name, line: { key: 'cbr_item', args: { name } }, keep: { app: name === 'Telegram' ? 'needed' : 'none' } })) };
        case 'bridge.notice': return { ...r, lines: [{ key: 'cbr_risk', args: { text: 'It can close an account.' } }, { key: 'cbr_licence', args: { name: 'Telegram', licence: 'AGPL-3.0', address: 'https://github.com/mautrix/telegram' } }] };
        case 'bridge.console': return { ...r, records: [], lines: [], services: [{ id: 'telegram_app', name: 'Telegram', made: false, page: null, console: 'https://my.telegram.org/apps', help: null, video: null }] };
        case 'chatlink.list': return { ...r, lines: [], items: ['Signal', 'Telegram'].map((name) => ({ id: name.toLowerCase(), name, line: { key: 'lc_item', args: { name } }, lines: name === 'Signal' ? [] : [{ key: 'lc_item_off' }] })) };
        case 'chatlink.notice': return { ...r, lines: [{ key: 'lc_risk', args: { text: 'It can close an account.' } }, { key: 'lc_reads' }] };
        case 'chatlink.page': return { ...r, records: [], lines: [], services: [{ id: 'signal', name: 'Signal', made: false, page: '/connections/chats?service=signal&back=%2Fflows%2Flink-outside-chat', console: null, help: null, video: null }] };
        case 'chatlink.state': return { ...r, lines: [{ key: 'lc_line', args: { text: 'Your Signal account is linked and works.' } }] };
        case 'bundle.list': return { ...r, lines: [], items: [{ id: 'mail_calendar', name: 'Mail and calendar', line: { key: 'sb_item', args: { name: 'Mail and calendar' } }, lines: [{ key: 'sb_does', args: { note: 'Your mail.' } }, { key: 'sb_needs', args: { name: 'Google or Microsoft' } }], keep: { first: 'account' } }] };
        case 'bundle.first': return { ...r, name: 'An account', made: false, required: true, services: [G, MS], lines: [{ key: 'sb_conn_need', args: { name: 'An account', why: 'It holds your mail.' } }] };
        case 'bundle.second': return { ...r, name: 'Mail', made: true, required: false, services: [{ ...G, made: true }], lines: [{ key: 'sb_conn_made', args: { name: 'Mail' } }] };
        default: throw new Error('no shape for ' + service);
    }
}

const noop = () => {};
function network(def, run) {
    const log = [];
    const sent = [];
    const ok = (body) => ({ ok: true, status: 200, json: async () => body });
    async function fetch(url, opts = {}) {
        const method = opts.method || 'GET';
        const u = new URL(url, 'http://box');
        log.push(method + ' ' + u.pathname);
        if (method !== 'GET' && opts.body) sent.push([u.pathname, JSON.parse(opts.body)]);
        const step = u.pathname.match(/\/steps\/([a-z0-9-]+)$/)?.[1];
        if (method === 'GET' && step) return ok(reply(def.steps.find((x) => x.id === step).read.service, run.mode));
        const body = opts.body ? JSON.parse(opts.body) : {};
        if (u.pathname.endsWith('/answer')) {
            run.answers = { ...run.answers, [body.step]: body.answer };
            return ok({ ...run });
        }
        const act = u.pathname.match(/\/acts\/([a-z0-9-]+)$/)?.[1];
        if (act) {
            const rec = { status: 'accepted', practice: run.mode === 'practice', service: 'x', words: 'Done.' };
            run.acts = { ...run.acts, [act]: rec };
            return ok({ act: rec, again: false, ...run });
        }
        return ok({ ...run });
    }
    return { fetch, log, sent, reads: () => log.filter((l) => l.startsWith('GET ') && l.includes('/steps/')).length };
}

async function page(net) {
    const loader = createLoader({
        stubs: {
            '@/lib/csrf.js': { csrfFetch: (url, opts) => net.fetch(url, opts) },
            '@/i18n/index.js': { i18n: { global: { locale: { value: 'en' } } } },
            '@/firstStart/sound.js': { watchSpeech: noop, unlockAudio: noop, blip: noop, hush: noop, silence: noop, speak: async () => {} },
        },
        globals: {
            window: { addEventListener: noop, removeEventListener: noop, matchMedia: () => ({ matches: true }), location: { pathname: '/flows/x', assign: noop } },
            document: { documentElement: { classList: { add: noop, remove: noop }, dataset: {} }, getElementById: () => null },
            localStorage: { getItem: () => null, setItem: noop },
            navigator: { clipboard: { writeText: async () => {} } },
            URL,
            TextEncoder,
        },
    });
    const screens = {};
    for (const f of readdirSync(new URL('../../resources/js/Pages/Flows/screens/', import.meta.url))) {
        screens['./screens/' + f] = { default: await loader.load('resources/js/Pages/Flows/screens/' + f) };
    }
    loader.context.__glob = () => screens;
    return loader.load('resources/js/Pages/Flows/Run.vue');
}

const runOf = (id, at, mode, extra = {}) => ({ id: 'run-1', flow: id, version: 1, mode, subject: '', at, answers: {}, acts: {}, pass: 1, finished: false, path: [], ...extra });
const LOADING = new Set([BOX.su_loading, CAT['c_flow.loading']]);
function rawKeys(text) {
    const out = [];
    for (const m of text.matchAll(/\b(?:c_[a-z0-9_]+\.)?[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b/g)) out.push(m[0]);
    for (const m of text.matchAll(/\{[a-z_]+\}/g)) out.push(m[0]);
    return out;
}
/** The answers that put every step of a flow on the path: each branch once. */
const D = { owner: { id: 'u-1', type: 'user', name: 'Ann' }, name: { name: 'example.com' }, add: { status: 'accepted' }, look: { status: 'accepted' } };
const BOXES = { id: 'b-1', name: 'Birch' };
const MD = { domain: { id: 'd-1', name: 'example.com' }, box: BOXES, owner: D.owner, alias: { alias: 'ann' } };
const BC = { authority: { value: 'test' }, contact: { email: 'owner@example.org', zone: 'example.org' }, 'key-domain': { domain: 'example.org' }, 'key-make': { id: 'cloudflare' }, name: { domain: 'example.org', label: 'home' }, box: BOXES, address: { target: '' } };
/* The job that puts a step of the two wave Q guides on the path. */
const JOB = {
    'manage-domain': { domain: 'host', box: 'host', host: 'host', stop: 'stop', owner: 'alias', alias: 'alias', 'set-alias': 'alias', warn: 'remove', remove: 'remove' },
    'box-certificates': { authority: 'service', contact: 'service', save: 'service', 'key-domain': 'key', 'key-make': 'key', key: 'key', name: 'grant', box: 'grant', give: 'grant', address: 'request', ask: 'request', renew: 'renew' },
};
const ALL = { 'own-domain': D, 'manage-domain': MD, 'box-certificates': BC, 'reach-box': { host: { host: 'box.example.com' } }, 'own-mail': { box: BOXES, line: { value: 'tls' }, address: { host: 'home.example.org' }, service: { mx: 'mx1.example.net', spf: '' } }, 'home-names': {}, 'close-box': {}, 'private-network': {}, 'own-device': { which: { value: 'iphone' } }, 'signing-program': { name: { address: 'docuseal.example.org' } }, 'chat-bridges': { pick: { id: 'telegram', name: 'Telegram', app: 'needed' }, app: { id: 'telegram_app' }, number: { number: '1234567' } }, 'link-outside-chat': { pick: { id: 'signal', name: 'Signal' }, link: { id: 'signal' } }, 'set-up-bundle': { pick: { id: 'mail_calendar', name: 'Mail and calendar', first: 'account', second: 'mail' }, test: { status: 'accepted' } } };
const WAY = { host: 'tunnel', make: 'tunnel', token: 'tunnel', port: 'name', point: 'name', test: 'tunnel', router: 'direct', start: 'direct', home: 'direct', auto: 'auto' };
/* The way of the mail that puts a step of own-mail on the path. */
const NET_WAY = { ports: 'point', serve: 'point', join: 'join', doors: 'enter', enter: 'enter' };
const MAIL_WAY = { box: 'box', line: 'box', address: 'box', ask: 'box', permit: 'carry', service: 'service', 'save-service': 'service' };
const NOT = new Set(['not-yet']);
const answersFor = (id, step) => ({ ...ALL[id], ...(NOT.has(step) ? { look: { status: 'refused' }, test: { status: 'refused' }, home: { status: 'refused' }, keep: { status: 'refused' } } : {}), ...(id === 'reach-box' ? { way: { value: WAY[step] || 'tunnel' } } : {}), ...(id === 'private-network' ? { way: { value: NET_WAY[step] || 'join' } } : {}), ...(id === 'signing-program' ? { way: { value: step === 'records' ? 'hand' : 'tunnel' } } : {}), ...(id === 'own-mail' ? { way: { value: MAIL_WAY[step] || 'own' } } : {}), ...(JOB[id] ? { job: { value: JOB[id][step] || Object.values(JOB[id])[0] } } : {}) });

async function show(id, at, mode, answers = answersFor(id, at)) {
    const def = json('resources/flows/' + id + '.json');
    const run = runOf(id, at, mode, { answers: { ...answers } });
    const net = network(def, run);
    const P = await page(net);
    const m = mount(P, { definition: def, run: { ...run } });
    await settle(12);
    return { m, net, def };
}

for (const id of FLOWS) {
    for (const mode of ['practice', 'real']) {
        test(`${id} (${mode}): every step resolves, leaves its loading words and shows no raw key`, async () => {
            const def = json('resources/flows/' + id + '.json');
            const problems = [];
            for (const s of def.steps) {
                const answers = answersFor(id, s.id);
                const { m, net } = await show(id, s.id, mode, answers);
                const text = m.text();
                const where = `${id}/${s.id} (${s.kind}${s.screen ? ' ' + s.screen : ''})`;
                if (m.errors.length) problems.push(where + ': ' + m.errors.map((e) => e.message).join('; '));
                if (!m.find((n) => n.props.id === 'fs-h').length) problems.push(where + ': no screen title');
                for (const w of LOADING) if (w && text.includes(w)) problems.push(where + ': still shows "' + w + '"');
                const raw = rawKeys(text);
                if (raw.length) problems.push(where + ': raw text ' + raw.join(', '));
                if (net.reads() !== (s.read ? 1 : 0)) problems.push(where + ': ' + net.reads() + ' reads');
                m.unmount();
            }
            assert.deepEqual(problems, []);
        });
    }
}

test('the records of a domain show with a copy button for each value', async () => {
    const { m } = await show('own-domain', 'records', 'real');
    assert.equal(m.find((n) => n.props['data-record']).length, 3);
    assert.equal(m.find((n) => n.tag === 'button' && String(n.props['aria-label'] || '').startsWith(BOX.su_copy + ':')).length, 6);
    for (const v of ['TXT', '_box.example.com', 'proof-text', '192.0.2.4', BOX.dm_web_record]) assert.ok(m.text().includes(v), v);
    m.unmount();
    const r = await show('reach-box', 'router', 'real');
    assert.deepEqual(r.m.find((n) => n.tag === 'a').map((a) => a.props.href).filter((x) => x.startsWith('/node') || x.startsWith('//')), ['/node/zone'], 'only a page of this box opens');
    r.m.unmount();
});

test('the sign-in step: a QR code, the setup page, the help document, and the video only when it is set', async () => {
    for (const [id, video] of [['google', 0], ['microsoft', 1]]) {
        const { m } = await show('set-up-bundle', 'first', 'real', { ...ALL['set-up-bundle'], first: { id } });
        const card = m.find((n) => n.props['data-service'] === id)[0];
        assert.ok(card, id);
        assert.ok(m.find((n) => n.tag === 'svg' || n.tag === 'path').length, id + ': the code');
        const hrefs = m.find((n) => n.tag === 'a').map((a) => a.props.href);
        assert.ok(hrefs.includes(`/connections/services/${id}/setup?back=%2Fflows%2Fset-up-bundle`), id);
        assert.ok(hrefs.includes('/help/setup/' + id), id);
        assert.equal(m.find((n) => 'data-setup-video' in n.props).length, video, id + ': the video slot');
        assert.equal(m.find((n) => n.tag === 'input').length, 0, id + ': no field for a key');
        m.unmount();
    }
});

const words = (n) => (n.text || '') + (n.children || []).map(words).join('');
test('the review of an act names a picked thing once, and two answers that are equal both show', async () => {
    const lines = (m) => m.find((n) => n.tag === 'span' && n.props.class === 'fs-opt-t').map(words);
    const d = await show('own-domain', 'add', 'real');
    assert.deepEqual(lines(d.m), ['Ann', 'example.com']);
    d.m.unmount();
    const s = await show('issue-trade-shares', 'offer', 'real', { company: { id: 'c-1', name: 'Sample shop' }, price: { units: 5, price: 5 } });
    assert.deepEqual(lines(s.m), ['Sample shop', '5', '5']);
    s.m.unmount();
});

test('the token field is plain text, and the token goes with the act only; practice sends the sample', async () => {
    const TOKEN = 'typed-text-of-the-test';
    for (const mode of ['real', 'practice']) {
        const { m, net } = await show('reach-box', 'token', mode);
        const input = m.find((n) => n.tag === 'input')[0];
        assert.equal(input.props.type, 'text');
        if (mode === 'real') { input.props['onUpdate:modelValue'](TOKEN); await settle(4); }
        m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault: noop });
        await settle(12);
        const want = mode === 'real' ? TOKEN : 'sample-tunnel-text-for-practice-only-nothing-real';
        const withToken = net.sent.filter(([, b]) => JSON.stringify(b).includes(want));
        assert.equal(withToken.length, 1, mode);
        assert.match(withToken[0][0], /\/acts\/token$/, mode);
        assert.ok(!m.text().includes(TOKEN), mode);
        m.unmount();
    }
});

test('the code of a device stays on the screen: practice asks nothing, and the run never holds it', async () => {
    for (const mode of ['real', 'practice']) {
        const { m, net } = await show('own-device', 'code', mode);
        const input = m.find((n) => n.tag === 'input')[0];
        assert.equal(input.props.type, 'text');
        m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault: noop });
        await settle(12);
        const asked = net.sent.filter(([p]) => p === '/node/my-devices/act');
        assert.equal(asked.length, mode === 'real' ? 1 : 0, mode);
        if (mode === 'practice') {
            assert.ok(m.text().includes('sample-code-for-practice-only') && m.text().includes('https://net.sample-domain.example'));
            assert.ok(m.text().includes(CAT['c_personal.pdv_step_server_iphone']));
        } else {
            assert.equal(asked[0][1].kind, 'iphone');
            // The stand-in answers with no code: the step says so in words.
            assert.ok(m.text().includes(BOX.od_code_failed));
        }
        assert.ok(!net.sent.some(([p, b]) => p.startsWith('/api/flows/') && JSON.stringify(b).includes('sample-code')), mode);
        m.unmount();
    }
});

test('the DNS key field is plain text, and the key goes with the act only; practice sends the sample', async () => {
    const KEY = 'typed-text-of-the-test';
    for (const mode of ['real', 'practice']) {
        const { m, net } = await show('box-certificates', 'key', mode);
        const input = m.find((n) => n.tag === 'input')[0];
        assert.equal(input.props.type, 'text');
        assert.ok(m.text().includes(BOX.su_key), mode);
        if (mode === 'real') { input.props['onUpdate:modelValue'](KEY); await settle(4); }
        m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault: noop });
        await settle(12);
        const want = mode === 'real' ? KEY : 'sample-dns-key-text-for-practice-only-nothing-real';
        const withKey = net.sent.filter(([, b]) => JSON.stringify(b).includes(want));
        assert.equal(withKey.length, 1, mode);
        assert.match(withKey[0][0], /\/acts\/key$/, mode);
        assert.ok(!m.text().includes(KEY), mode);
        m.unmount();
    }
});

test('the step that makes the DNS key shows the provider page, the help document and no field', async () => {
    const { m } = await show('box-certificates', 'key-make', 'real');
    const hrefs = m.find((n) => n.tag === 'a').map((a) => a.props.href);
    assert.ok(hrefs.includes('/help/setup/cloudflare'));
    assert.ok(hrefs.includes('https://dash.cloudflare.com/profile/api-tokens'));
    assert.ok(m.text().includes(BOX.bc_key_rights));
    assert.equal(m.find((n) => n.tag === 'input').length, 0);
    m.unmount();
});

test('each page opens its guide with one button, and the setup page shows the document, the code and the video slot', () => {
    for (const [page, surface, flow] of [['Node/Reach', 'node.reach', 'reach-box'], ['Personal/Domains', 'settings.domains', 'own-domain'], ['Personal/Domains', 'settings.domains.manage', 'manage-domain'],
        ['Operator/Dns', 'operator.dns', 'box-certificates'], ['Node/Bundles', 'node.bundles', 'set-up-bundle'], ['Components:Mail/MailLine', 'settings.mail', 'own-mail'], ['Node/LocalNames', 'node.local-names', 'home-names'], ['Node/Exposed', 'node.exposed', 'close-box'], ['Node/PrivateNetwork', 'node.network', 'private-network'], ['Node/MyDevices', 'node.my-devices', 'own-device'], ['Node/Signing', 'node.signing', 'signing-program'], ['Components:Node/ChatBridges', 'node.bundles.bridges', 'chat-bridges'], ['Personal/ChatLinks', 'connections.chats', 'link-outside-chat']]) {
        const src = read(page.startsWith('Components:') ? 'resources/js/Components/' + page.slice(11) + '.vue' : 'resources/js/Pages/' + page + '.vue');
        assert.equal(src.split(`surface="${surface}"`).length, 2, page);
        assert.ok(src.includes(`flow="${flow}"`), page);
        assert.deepEqual(json('resources/flows/' + flow + '.json').launch.map((l) => l.surface), [surface]);
    }
    const setup = read('resources/js/Pages/Personal/ServiceSetup.vue');
    for (const part of ['/help/setup/${helpId}', 'v-if="video"', '<QrCode :value="consoleLink(step)"', "v.startsWith('/flows/')"]) assert.ok(setup.includes(part), part);
});

test('the help documents: six services and more, each with its words, its file and an https console', async () => {
    const { SERVICES, helpDoc, helpPath } = await import('../../scripts/learn/write_setup_help.mjs');
    assert.ok(Object.keys(SERVICES).length >= 6);
    for (const [id, s] of Object.entries(SERVICES)) {
        assert.equal(read(helpPath(id)).replace(/\r\n/g, '\n'), helpDoc(id), id + ': run node scripts/learn/write_setup_help.mjs');
        assert.ok(s.console === '' || s.console.startsWith('https://'), id);
        assert.ok(s.video === '' || s.video.startsWith('https://'), id);
        assert.ok(s.setup.startsWith('/'), id);
        assert.ok(!CAT[`c_setuphelp.${id}_step${s.steps + 1}`], id + ': every step is counted');
    }
});

test('the words: "box", never "node", no long dash, short spoken lines, and no guide field for a secret', () => {
    for (const [k, v] of Object.entries(CAT).filter(([k]) => /^c_(flow_setup|setuphelp)\./.test(k))) {
        assert.doesNotMatch(v, /\bnodes?\b/i, k);
        assert.doesNotMatch(v, /[\u2013\u2014]/, k);
        if (k.endsWith('_say')) assert.ok(v.split(/\s+/).length <= 45, k);
    }
    for (const id of FLOWS) for (const s of json('resources/flows/' + id + '.json').steps) {
        for (const f of s.fields || []) assert.doesNotMatch(f.name, /pass|secret|key|token|code/, id + '/' + s.id);
        for (const k of s.act?.sealed || []) assert.ok(!(k in (s.act.payload || {})), id + '/' + s.id);
    }
});
