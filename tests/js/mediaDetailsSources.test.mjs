// node --experimental-vm-modules --test tests/js/mediaDetailsSources.test.mjs
//
// Lane media (W-0727): the details page of the media library with its two sources
// (Pages/Personal/MediaDetails.vue). The film catalogue needs the person's key. The album and
// artist catalogue needs no key and is one switch on the page. An album shows its cover and the
// facts about its artist. With nothing ready, Start is off and the page says why.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { h } from 'vue';
import { createLoader, mount, settle } from './lib/sfcMount.mjs';
import { englishCatalogue } from './lib/enI18nStub.mjs';

const CAT = englishCatalogue();
const en = (key, values = {}) => String(CAT['c_personal.' + key]).replace(/\{(\w+)\}/g, (_, k) => String(values[k]));
const PAGE = readFileSync(new URL('../../resources/js/Pages/Personal/MediaDetails.vue', import.meta.url), 'utf8');

const SOURCES = (musicOn) => [
    { id: 'tmdb', name: 'TMDB film and show details', kinds: ['film', 'show'], on: false, switch: false, attribution: { text: 'Film credit line.', link: 'https://www.themoviedb.org/' } },
    { id: 'musicbrainz', name: 'MusicBrainz', kinds: ['album'], on: musicOn, switch: true, attribution: { text: 'Album credit line.', link: 'https://musicbrainz.org/' } },
];
const run = (musicOn) => ({ state: 'none', found: 2, looked: 0, left: 0, elapsed: null, seconds_left: null, resume_at: null, message: null, counts: {},
    key: false, ready: musicOn, kinds: musicOn ? ['album'] : [], sources: SOURCES(musicOn), folder: true,
    provider: { id: 'tmdb', name: 'TMDB film and show details', kinds: ['film', 'show'], attribution: { text: 'Film credit line.', link: null } } });
const ITEMS = [
    { id: 'a1', kind: 'album', path: 'Music/Ann Band/Night Songs', name: 'Night Songs', state: 'matched', query: 'Night Songs', query_year: null, title: 'Night Songs', year: 1994, plot: null,
        people: [{ name: 'Ann Band', role: '' }], artist: 'Ann Band', poster: '/workspace/media/details/a1/art/poster',
        artist_info: { name: 'Ann Band', kind: 'group', country: 'United Kingdom', begin: 1990, end: 2005, ended: true, note: 'folk group', styles: ['ambient', 'folk'] }, backdrop: null, provider: 'musicbrainz', picked: false, error: null },
    { id: 'f1', kind: 'film', path: 'The.Long.Road.1999.mkv', name: 'The.Long.Road.1999.mkv', state: 'pending', query: 'The Long Road', query_year: 1999, title: null, year: null, plot: null,
        people: [], artist: null, artist_info: null, poster: null, backdrop: null, provider: null, picked: false, error: null },
];

async function page(musicOn) {
    const calls = [];
    let on = musicOn;
    const answer = (body) => ({ ok: true, json: async () => body });
    const loader = createLoader({
        stubs: {
            '@inertiajs/vue3': { Link: { props: ['href'], setup: (p, { slots }) => () => h('a', { href: p.href }, slots.default?.()) } },
            '@/Components/Me/MePage.vue': { default: { setup: (_, { slots }) => () => h('div', {}, [slots.intro?.(), slots.actions?.(), slots.tabs?.(), slots.default?.()]) } },
            '@/Components/Frame/EmptyState.vue': { default: { props: ['title', 'body'], setup: (p, { slots }) => () => h('div', { 'data-empty': '' }, [p.title, ' ', p.body, slots.default?.()]) } },
            '@/Components/Ui/Btn.vue': { default: { inheritAttrs: false, props: ['variant', 'pressed', 'disabled', 'size'], setup: (p, { slots, attrs }) => () => h('button', { ...attrs, disabled: p.disabled }, slots.default?.()) } },
            '@/Components/Ui/Icon.vue': { default: { render: () => null } },
            '@/Components/Ui/Field.vue': { default: { props: ['label'], setup: (p, { slots }) => () => h('label', {}, [p.label, slots.control?.({ id: 'f' })]) } },
            '@/lib/csrf': { csrfFetch: async (path, init) => { const body = JSON.parse(init.body || '{}'); calls.push([path, body]); if (path.endsWith('/source')) on = body.on; return answer({ run: run(on) }); } },
        },
        globals: {
            fetch: async (path) => { calls.push([path]); return answer({ run: run(on), list: { total: ITEMS.length, items: structuredClone(ITEMS) }, can_change: true }); },
            setInterval: () => 1, clearInterval: () => {}, encodeURIComponent,
        },
    });
    const Page = await loader.load('resources/js/Pages/Personal/MediaDetails.vue');
    const m = mount(Page, {});
    await settle(5);
    return { m, calls };
}
const textIn = (n) => (n.type === 'text' ? n.text : (n.children || []).map(textIn).join(' '));
const buttons = (m, words) => m.find((n) => n.tag === 'button' && textIn(n).includes(words));

test('with nothing ready the page says so, Start is off, and the album source is one switch that is off', async () => {
    const { m, calls } = await page(false);
    assert.deepEqual(m.errors, []);
    const text = m.text();
    assert.ok(text.includes(CAT['c_me_routines.mdt_no_key_t']), text);
    assert.ok(text.includes(en('mdt_src_h')) && text.includes('MusicBrainz'));
    assert.ok(text.includes(en('mdt_src_switch', { name: 'MusicBrainz' })) && text.includes(en('mdt_src_switch_note', { name: 'MusicBrainz' })));
    assert.ok(text.includes(en('mdt_src_off')) && text.includes(en('mdt_src_no_key')));
    assert.equal(buttons(m, en('mdt_start'))[0].props.disabled, true, 'Start is off');
    const box = m.find((n) => n.tag === 'input' && n.props.type === 'checkbox');
    assert.equal(box.length, 1, 'one switch: the source with no key');
    assert.equal(box[0].props.checked, false);
    assert.ok(m.find((n) => n.tag === 'a' && n.props.href === '/connections/services/tmdb/setup').length >= 1, 'the film catalogue links to its key page');
    // No wrong-match control while no source knows the kind.
    assert.equal(buttons(m, en('mdt_wrong')).length, 0);

    // The person turns the switch on: one call, and the page follows the answer.
    box[0].props.onChange({ target: { checked: true } });
    await settle(4);
    assert.equal(JSON.stringify(calls.at(-1)), JSON.stringify(['/workspace/media/details/source', { id: 'musicbrainz', on: true }]));
    assert.ok(m.text().includes(en('mdt_src_on_done')));
    assert.equal(buttons(m, en('mdt_start'))[0].props.disabled, false, 'Start is on');
    assert.ok(!m.text().includes(CAT['c_me_routines.mdt_no_key_t']));
    m.unmount();
});

test('an album shows its cover and the facts about its artist; only a kind with a ready source can be corrected', async () => {
    const { m } = await page(true);
    assert.deepEqual(m.errors, []);
    const text = m.text();
    const img = m.find((n) => n.tag === 'img');
    assert.equal(img.length, 1);
    assert.equal(img[0].props.src, '/workspace/media/details/a1/art/poster');
    assert.equal(img[0].props.alt, en('mdt_poster_alt', { name: 'Night Songs' }));
    const about = m.find((n) => n.props && n.props['data-artist-info'] !== undefined);
    assert.equal(about.length, 1);
    assert.equal(textIn(about[0]).replace(/\s+/g, ' ').trim(),
        `${en('mdt_artist_about', { name: 'Ann Band' })}: ${en('mdt_artist_kind_group')} · United Kingdom · ${en('mdt_artist_years', { from: 1990, to: 2005 })} · ambient, folk`);
    assert.ok(text.includes('folk group'));
    // The album can be corrected (its source is on). The film cannot (no key).
    assert.equal(buttons(m, en('mdt_wrong')).length, 1);
    // Both credit lines are shown, each with its link.
    assert.ok(text.includes('Film credit line.') && text.includes('Album credit line.'));
    m.unmount();
});

test('every text the page names is in the English catalogue, and the artist kinds have words', () => {
    const named = new Set([...PAGE.matchAll(/'(c_(?:personal|me_routines)\.[a-z0-9_]+)'/g)].map((x) => x[1]));
    assert.ok(named.size >= 40, String(named.size));
    for (const k of named) assert.equal(typeof CAT[k], 'string', k);
    for (const kind of ['person', 'group', 'orchestra', 'choir']) assert.equal(typeof CAT['c_personal.mdt_artist_kind_' + kind], 'string', kind);
    for (const kind of ['film', 'show', 'album']) assert.equal(typeof CAT['c_personal.mdt_kind_' + kind], 'string', kind);
    // The provider gives no other kind word.
    const php = readFileSync(new URL('../../app/Services/Media/Details/MusicBrainzProvider.php', import.meta.url), 'utf8');
    assert.match(php, /in_array\(\$kind, \['person', 'group', 'orchestra', 'choir'\], true\)/);
});
