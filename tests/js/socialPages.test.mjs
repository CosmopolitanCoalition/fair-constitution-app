/* W-1114: the pages of the social media manager. The export file goes up in pieces and goes on from the
   byte the box waits for; the pages show what the box answers; nothing is paid without the exact total;
   the guides draw every step; every text key is in the English file. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { h, ref } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue, useI18nStub } from './lib/enI18nStub.mjs';

const root = new URL('../../', import.meta.url);
const read = (p) => readFileSync(new URL(p, root), 'utf8');
const json = (p) => JSON.parse(read(p));
const words = json('resources/js/i18n/locales/en/c_outsocial.json');
const noop = () => {};
const textOf = (n) => (n.children || []).map((c) => (c.type === 'text' ? c.text : c.type === 'el' ? textOf(c) : '')).join('').trim();
const button = (m, label) => m.find((n) => n.tag === 'button' && (n.props['aria-label'] === label || textOf(n) === label))[0];
const plain = (v) => JSON.parse(JSON.stringify(v));

/* `answers`: 'METHOD /path-pattern' -> an answer, or a function of the body. An answer { fails, … } is a refusal. */
function loaderFor(answers, url = '/x') {
    const calls = [];
    const csrfFetch = async (path, o = {}) => {
        const method = o.method || 'GET';
        const body = o.body instanceof FormData ? Object.fromEntries(o.body.entries()) : o.body ? JSON.parse(o.body) : null;
        calls.push([method, path, body]);
        const hit = Object.entries(answers).find(([k]) => new RegExp(`^${k}$`).test(`${method} ${path}`));
        assert.ok(hit, `no answer for ${method} ${path}`);
        const out = typeof hit[1] === 'function' ? hit[1](body) : hit[1];
        return { ok: !out.fails, status: out.fails || 200, json: async () => out };
    };
    const slot = (name) => ({ default: { inheritAttrs: false, setup: (p, { slots, attrs }) => () => h('section', { 'data-stub': name }, [attrs.title ? h('h1', attrs.title) : null, slots.intro?.(), slots.actions?.(), slots.default?.()]) } });
    const loader = createLoader({
        stubs: {
            'vue-i18n': { useI18n: () => ({ ...useI18nStub(), locale: ref('en') }) },
            './csrf.js': { csrfFetch }, '@/lib/csrf.js': { csrfFetch },
            '@/Components/Me/MePage.vue': slot('page'), '@/Components/Organizations/OrganizationNav.vue': slot('nav'), '@/Components/Flows/FlowLaunchCards.vue': slot('guide'),
            '@inertiajs/vue3': { Head: slot('head').default, Link: { inheritAttrs: false, setup: (p, { slots, attrs }) => () => h('a', attrs, slots.default?.()) }, router: { visit: noop, reload: noop }, usePage: () => ({ url, props: { locale: 'en' } }) },
        },
        globals: { FormData, File, Blob, URL, URLSearchParams, Intl, setTimeout: () => 0, clearTimeout: noop, navigator: { clipboard: { writeText: async () => {} } }, window: { location: { href: 'http://box.test' + url } }, document: { getElementById: () => null, querySelector: () => null } },
    });
    return { loader, calls };
}
async function show(file, props, answers, url) {
    const { loader, calls } = loaderFor(answers, url);
    const m = mount(await loader.load(`resources/js/${file}.vue`), props);
    await settle(16);
    assert.deepEqual(m.errors.map((e) => e.message), []);
    for (const raw of m.text().matchAll(/c_[a-z]+\.\w+|\{\w+\}/g)) assert.fail(`${file} shows ${raw[0]}`);
    return { m, calls };
}
const lib = async (answers = {}) => {
    const { loader, calls } = loaderFor(answers);
    return { ...(await loader.load('resources/js/lib/socialPages.js', { module: true })), calls };
};
const ME = { owners: [{ owner: 'me', name: 'Ann', can_approve: true }], owner: 'me' };

test('every text key of the pages is in the English file, and every text is used', () => {
    const files = [...readdirSync(new URL('resources/js/Components/Social/', root)).map((f) => 'Components/Social/' + f), ...['PostArchive', 'PaidAds', 'PostFigures', 'OpenProfile', 'Posts', 'OutsidePosts'].map((f) => `Pages/Personal/${f}.vue`),
        'Pages/Organizations/GroupsRooms.vue', 'Pages/Organizations/DiscordSetup.vue', 'Components/Organizations/OrganizationNav.vue', 'lib/socialPages.js', 'composables/useSocialPage.js', 'registry/surfaces.js'];
    const src = files.map((f) => read('resources/js/' + f)).join('\n');
    const whole = [...src.matchAll(/c_outsocial\.([a-z0-9_]+)(?=['"`])/g)].map((x) => x[1]);
    const starts = [...src.matchAll(/c_outsocial\.([a-z0-9_]+)\$\{/g)].map((x) => x[1]);
    assert.ok(whole.length > 250);
    assert.deepEqual(whole.filter((k) => !(k in words)), []);
    assert.deepEqual(starts.filter((p) => !Object.keys(words).some((k) => k.startsWith(p))), []);
    assert.deepEqual(Object.keys(words).filter((k) => !whole.includes(k) && !starts.some((p) => k.startsWith(p))), []);
});

test('an export file goes up in pieces, and goes on from the byte the box waits for', async () => {
    let got = 0, bad = 0;
    const row = () => ({ id: 'u1', state: got >= 10 ? 'waiting' : 'open', received_bytes: got, total_bytes: 10, piece_bytes: 4 });
    const { sendFile, percent, calls } = await lib({
        'POST /posts/archive/uploads/u1/pieces': (b) => {
            if (calls.length === 2 && !bad++) return { fails: 503 };        // the connection breaks once
            if (Number(b.offset) !== got) return { fails: 409, expected: got };
            got += b.piece.size;
            return row();
        },
    });
    const file = new Blob(['0123456789']);
    const seen = [];
    const done = await sendFile(file, { ...row(), received_bytes: 3 }, { onRow: (r) => seen.push(percent(r)), wait: async () => {} });
    assert.equal(done.state, 'waiting');
    assert.equal(got, 10);
    assert.deepEqual(calls.map((c) => Number(c[2].offset)), [3, 0, 0, 4, 8]);
    assert.equal(seen.at(-1), 100);

    // A refusal of the file ends the send at once and is told.
    const no = await lib({ 'POST .*': { fails: 422, message: 'This is not an export file.' } });
    await assert.rejects(no.sendFile(file, { ...row(), state: 'open', received_bytes: 0 }), /not an export file/);
    assert.equal(no.calls.length, 1);
});

test('the list of countries is whole and speaks the language of the reader', async () => {
    const { countries, countryNames, withQuery } = await lib();
    const de = plain(countries('de')), en = plain(countries('en'));
    assert.ok(en.length > 240 && en.length < 260, String(en.length));
    assert.equal(de.find((c) => c.code === 'DE').name, 'Deutschland');
    assert.ok(!en.some((c) => ['EU', 'UN', 'ZZ', 'DD', 'UK'].includes(c.code)));
    assert.deepEqual(plain(countryNames(['FR'], 'en')), ['France']);
    assert.equal(withQuery('/a', { x: '', y: 'b c', z: null }), '/a?y=b%20c');
});

const POST = (over = {}) => ({ id: 'p1', platform: 'mastodon', kind: 'post', text: 'The boat is ready.', title: null, posted_at: '2019-05-04T10:00:00Z', link: 'javascript:alert(1)', shared_link: null, place: null, by_other: false, author: null, files: [], visibility: 'owner', outside_audience: null, feed_post_id: null, can_open: true, ...over });
const ARCHIVE = (data) => ({ owner: 'me', can_manage: true, platforms: ['mastodon', 'x'], choices: ['owner', 'public'], have: { mastodon: data.length }, data, next: null });

test('the archive shows its posts, opens only what may be opened, and never links to a script', async () => {
    const { m, calls } = await show('Components/Social/ArchivePosts', { owner: 'me' }, {
        'GET /posts/archive\\?owner=me': ARCHIVE([POST(), POST({ id: 'p2', kind: 'message', text: 'A secret', can_open: false })]),
        'PUT /posts/archive/p1': { ...POST({ visibility: 'public' }), files_left: 0 },
    });
    assert.ok(m.text().includes('The boat is ready.'));
    assert.equal(m.find((n) => n.tag === 'a' && String(n.props.href).startsWith('javascript')).length, 0);
    const see = m.find((n) => n.tag === 'select' && n.children.some((o) => o.props?.value === 'public'));
    assert.equal(see.length, 1, 'a private message has no choice of readers');
    see[0].props.onChange({ target: { value: 'public' } });
    await settle(8);
    assert.deepEqual(plain(calls.at(-1)), ['PUT', '/posts/archive/p1', { visibility: 'public' }]);
    assert.ok(m.text().includes(words.po_opened));
});

test('a repost makes drafts for the chosen places, and a place that had the post needs a second yes', async () => {
    const target = (ref, name) => ({ account_kind: 'connection', account_ref: ref, label: name, platform: ref, platform_name: name, goes_to: name, has_sender: true, text: 'The boat', text_cut: null, files: [], left_out: [], problems: [], repeat: null });
    let asks = 0;
    const { m, calls } = await show('Components/Social/RepostPanel', { source: 'archive', post: 'p1' }, {
        'GET /posts/repost.*': { source: { owner: 'me' }, notes: [], targets: [target('mastodon', 'Mastodon'), target('x', 'X')] },
        'POST /posts/repost': (b) => (++asks === 1 ? { fails: 409, message: 'It was there before.', repeats: [{ message: 'Mastodon got it on 1 May.' }] } : { posts: [{}], again: b.again }),
    });
    const box = m.find((n) => n.tag === 'input' && n.props.type === 'checkbox')[0];
    box.props['onUpdate:modelValue'](['connection:mastodon']);
    await settle(4);
    m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault: noop });
    await settle(8);
    assert.deepEqual(plain(calls.at(-1)[2].targets), [{ account_kind: 'connection', account_ref: 'mastodon' }]);
    assert.equal(calls.at(-1)[2].again, false);
    assert.ok(m.text().includes('Mastodon got it on 1 May.'));
    button(m, words.rp_again).props.onClick();
    await settle(8);
    assert.equal(calls.at(-1)[2].again, true);
    assert.ok(m.text().includes('Drafts made: 1.'));
});

const AD = { id: 'a1', is_ad: true, owner: 'me', platform: 'facebook', platform_name: 'Facebook', account_id: 'c1', ad_account: '900', ad_account_name: 'Garden money', name: 'Open day', post: { kind: 'link', id: null, text: 'Come', url: null }, audience: { countries: ['DE'], age_min: 18, age_max: 65 },
    category: 'none', category_label: 'None', advertiser: 'Ann', total: '25.50', currency: 'EUR', total_label: '25.50 EUR', starts_at: null, ends_at: '2027-01-01T00:00:00Z', state: 'paused', state_label: 'Paused', end_reason: null, end_label: null, message: null, results: null, read_at: null,
    made_by: 'Ann', confirmed_by: null, confirmed_at: null, started_at: null, stopped_by: null, stop_asked_at: null, stopped_at: null, manage: null, can: { change: false, make: false, start: true, stop: false, remove: true } };
const ADS = { ads: [AD], accounts: [{ id: 'c1', platform: 'facebook', platform_name: 'Facebook', name: 'Ann', can: true, why: null, connected: true, on: true, manage: null, permission: { how: null, link: null, sign_in: '/s' } }], can_confirm: true, currencies: ['EUR'], most_days: 30, ages: [18, 65], categories: [{ key: 'none', label: 'None' }] };

test('an ad starts only after a tick at the exact total', async () => {
    const { m, calls } = await show('Pages/Personal/PaidAds', ME, { 'GET /posts/ads\\?owner=me': ADS, 'POST /posts/ads/a1/start': { ad: { ...AD, state: 'starting' } } });
    assert.ok(m.text().includes('25.50 EUR'));
    button(m, words.ad_start).props.onClick();
    await settle(4);
    assert.ok(button(m, 'Start and pay up to 25.50 EUR').props.disabled, 'no tick, no start');
    assert.equal(calls.filter((c) => c[0] === 'POST').length, 0);
    m.find((n) => n.tag === 'input' && n.props.type === 'checkbox')[0].props.onChange({ target: { checked: true } });
    await settle(4);
    assert.ok(!button(m, 'Start and pay up to 25.50 EUR').props.disabled);
    m.find((n) => n.tag === 'form').at(-1).props.onSubmit({ preventDefault: noop });
    await settle(8);
    assert.deepEqual(plain(calls.find((c) => c[0] === 'POST')), ['POST', '/posts/ads/a1/start', { total: '25.50', currency: 'EUR' }]);
});

test('the numbers stand beside the numbers of this site, and an ad stands apart', async () => {
    const row = { post_id: 's1', platform: 'mastodon', platform_name: 'Mastodon', url: null, text: 'The boat', sent_at: '2026-06-01T10:00:00Z', source: null, site: { liked: 3, answered: 1 }, there: { liked: 12, shared: 4 }, read_at: null, can_read: true, note: null, message: null,
        ads: [{ id: 'a1', is_ad: true, state: 'running', state_label: 'Running', results: { spent: 100, seen: 900 } }] };
    const { m, calls } = await show('Pages/Personal/PostFigures', ME, { 'GET /posts/figures\\?owner=me': { data: [row] }, 'POST /posts/figures/s1': { ...row, there: { liked: 77 } } });
    for (const w of ['12', '3', words.fig_here, 'On Mastodon', words.ad_mark, '900']) assert.ok(m.text().includes(w), w);
    m.find((n) => n.tag === 'button' && /Mastodon|Read the numbers/.test(textOf(n) + n.props['aria-label']))[0].props.onClick();
    await settle(8);
    assert.equal(calls.at(-1)[1], '/posts/figures/s1');
    assert.ok(m.text().includes('77'));
});

test('the open profile asks for a name once and shows who asks to follow', async () => {
    const on = { on: true, name: 'ann@box.example.org', handle: 'ann', link: 'https://box.example.org/ap/profiles/1', about: '', approve: true, choose: true, picture: false, since: null, moved: false, followers: 1, asked: 1, waiting: 0, blocks: [] };
    const { m, calls } = await show('Pages/Personal/OpenProfile', ME, {
        'GET /settings/open-social/data\\?owner=me': { on: false, problem_now: null, host: 'box.example.org', suggestion: 'ann' },
        'POST /settings/open-social/start': on,
        'GET /settings/open-social/followers.*': { data: [{ id: 'f1', name: 'Ben', handle: 'ben@far.example', link: 'https://far.example/ben', state: 'asked', since: null }], total: 1, page: 1, more: false },
        'POST /settings/open-social/followers/f1/accept': on,
    });
    m.find((n) => n.tag === 'form')[0].props.onSubmit({ preventDefault: noop });
    await settle(10);
    const sent = calls.find((c) => c[0] === 'POST')[2];
    assert.equal(sent.handle, 'ann');
    assert.equal(sent.approve, true, 'a new follower waits for a yes unless the person says otherwise');
    assert.ok(m.text().includes('ann@box.example.org'));
    button(m, 'Accept Ben').props.onClick();
    await settle(8);
    assert.ok(calls.some((c) => c[1].endsWith('/f1/accept')));
});

test('the plan of a Discord server is changed line by line and is sent with nothing made up', async () => {
    const { loader } = loaderFor({});
    const plan = { server: { id: 's1', name: 'Garden' }, stamp: 's', ends: 0, problems: [], makes: { levels: 0, groups: 1, rooms: 1 }, levels: [], groups: [{ id: 'g1', name: 'Helpers' }], rooms: [],
        roles: [{ id: '1', discord_name: 'Mods', to: 'group', target_id: null, name: 'Mods', state: 'new', notes: [] }],
        channels: [{ id: '2', discord_name: 'chat', to: 'room', target_id: null, name: 'chat', state: 'new', notes: [], for: 'discord', voice: false, section: null, about: null, everyone: false, seen_by: ['1'], seen_by_names: ['Mods'] }] };
    const sent = [];
    const m = mount(await loader.load('resources/js/Components/Social/DiscordPlan.vue'), { plan, onChoose: (c) => sent.push(plain(c)) });
    await settle(6);
    assert.deepEqual(m.errors.map((e) => e.message), []);
    const selects = m.find((n) => n.tag === 'select');
    selects[0].props.onChange({ target: { value: 'group:g1' } });
    selects.at(-1).props.onChange({ target: { value: 'officers' } });
    assert.deepEqual(sent, [{ roles: { 1: { to: 'group', id: 'g1' } } }, { channels: { 2: { to: 'new_room', name: 'chat', for: 'officers' } } }]);
});

const CAT = englishCatalogue();
test('the four guides draw every step in practice and for real, and ask for no key', async () => {
    const shape = (s) => ({ 'social.orgs': { status: 'read', lines: [], items: [{ id: 'x-1', name: 'Garden club', line: { key: 'so_org', args: { name: 'Garden club' } } }] } }[s] ?? { status: 'read', done: false, words: 'Not yet.', page: '/workspace/ads' });
    for (const id of ['bring-posts', 'promote-post', 'open-profile', 'discord-rooms']) {
        const def = json(`resources/flows/${id}.json`);
        for (const mode of ['practice', 'real']) for (const s of def.steps) {
            const status = ['not-yet', 'not-on'].includes(s.id) ? 'refused' : 'accepted';
            const run = { id: 'r', flow: id, version: 1, mode, subject: '', at: s.id, acts: {}, pass: 1, finished: false, path: [], answers: { org: { id: 'x-1', name: 'Garden club' }, name: { handle: 'ann' }, ask: { value: 'no' }, test: { status }, start: { status } } };
            const ok = (b) => ({ ok: true, status: 200, json: async () => b });
            const loader = createLoader({
                stubs: { '@/lib/csrf.js': { csrfFetch: async (u) => (/\/steps\//.test(u) ? ok(shape(s.read?.service)) : ok(run)) }, '@/i18n/index.js': { i18n: { global: { locale: { value: 'en' } } } },
                    '@/firstStart/sound.js': { watchSpeech: noop, unlockAudio: noop, blip: noop, hush: noop, silence: noop, speak: async () => {} } },
                globals: { window: { addEventListener: noop, removeEventListener: noop, matchMedia: () => ({ matches: true }), location: { pathname: '/flows/x', assign: noop } }, document: { documentElement: { classList: { add: noop, remove: noop }, dataset: {} }, getElementById: () => null },
                    localStorage: { getItem: () => null, setItem: noop }, navigator: { clipboard: { writeText: async () => {} } }, URL, TextEncoder },
            });
            const screens = {};
            for (const f of ['Info', 'Input', 'Choice', 'Act', 'Check', 'BoxHandover', 'Org2Pick']) screens[`./screens/${f}.vue`] = { default: await loader.load(`resources/js/Pages/Flows/screens/${f}.vue`) };
            loader.context.__glob = () => screens;
            const m = mount(await loader.load('resources/js/Pages/Flows/Run.vue'), { definition: def, run });
            await settle(10);
            const where = `${id}/${s.id} ${mode}`;
            assert.deepEqual(m.errors.map((e) => e.message), [], where);
            assert.ok(m.text().includes(CAT['c_flow_social.' + s.title]), where + ': no title');
            assert.ok(!/\b(bp|pa|of|dg|bx|so)_[a-z_]+|\{\w+\}/.test(m.text()), where + ': ' + m.text().slice(0, 300));
            assert.equal(m.find((n) => n.tag === 'input' && n.props.type === 'password').length, 0, where);
            m.unmount();
        }
        for (const l of def.launch) assert.ok(readdirSync(new URL('resources/js/Pages/', root), { recursive: true }).some((f) => String(f).endsWith('.vue') && read('resources/js/Pages/' + String(f).replaceAll('\\', '/')).includes(`surface="${l.surface}"`)), l.surface);
    }
});
