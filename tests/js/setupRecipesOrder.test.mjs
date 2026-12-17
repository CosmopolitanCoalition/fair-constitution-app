// node --experimental-vm-modules --test tests/js/setupRecipesOrder.test.mjs
//
// Setup flow wave V2, lane connect (W-0781, W-0778). The Connect step orders the recipe cards by the
// help tiles of S1.5, folds the rest under More, hides operator-only cards from every person who is
// not the owner, and never shows Bluesky in the flow. The server holds the same rule
// (App\Services\Integrations\SetupRecipes::arrange, pinned in tests/Feature/SetupRecipesTest.php).
// The pages that show the step compile, and every word they ask for exists in c_setupconnect.json.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import { TILES, arrange, ownerLine, visibleTo } from '../../resources/js/lib/connectCards.js';

const read = rel => readFileSync(new URL(`../../${rel}`, import.meta.url), 'utf8');
const data = JSON.parse(read('resources/js/lib/setupRecipes.json'));
const words = JSON.parse(read('resources/js/i18n/locales/en/c_setupconnect.json'));
const services = data.services;

test('every recipe names a known page and known tiles', () => {
    const pages = ['no_account', 'token', 'provider_app', 'devices', 'monitoring', 'reach', 'server_tools'];
    for (const [family, map] of Object.entries(data)) {
        for (const [id, r] of Object.entries(map)) {
            assert.ok(pages.includes(r.page), `${family}.${id} has the page ${r.page}`);
            assert.ok(Array.isArray(r.tiles), `${family}.${id} has tiles`);
            for (const tile of r.tiles) assert.ok(TILES.includes(tile), `${family}.${id} names the tile ${tile}`);
            assert.ok(Array.isArray(r.steps) && r.steps.length > 0, `${family}.${id} keeps its steps`);
        }
    }
});

test('with no tiles chosen the order of the file stays and nothing folds', () => {
    const fileOrder = Object.keys(services).filter(id => services[id].page === 'token' && !services[id].operator_only && !services[id].setup_hidden);
    const out = arrange(services, { page: 'token', tiles: [], owner: true });
    assert.deepEqual(out.shown, fileOrder);
    assert.deepEqual(out.more, []);
});

test('cards of the chosen tiles come first, in the order the person chose the tiles', () => {
    const out = arrange(services, { page: 'token', tiles: ['films_music', 'phone_texts'], owner: true });
    const tmdb = out.shown.indexOf('tmdb');
    const telegram = out.shown.indexOf('telegram');
    const texts = out.shown.indexOf('texts');
    assert.ok(tmdb === 0, 'the films and music card is first');
    assert.ok(telegram > tmdb && texts > tmdb, 'the phone and texts cards follow');
    // A card that serves no chosen tile folds under More.
    assert.ok(out.more.includes('n8n'));
    assert.ok(out.more.includes('model'));
    assert.ok(!out.shown.includes('n8n'));
    // Every card of the page is either shown or under More, once.
    const all = [...out.shown, ...out.more];
    assert.equal(new Set(all).size, all.length);
});

test('a card that serves two chosen tiles ranks by the earlier one', () => {
    const out = arrange(services, { page: 'devices', tiles: ['films_music', 'home_devices'], owner: true });
    // Sonos serves home_devices and films_music: it ranks with films_music, before Home Assistant.
    assert.ok(out.shown.indexOf('sonos') < out.shown.indexOf('home_assistant'));
    assert.deepEqual(out.more, []);
});

test('operator-only cards are hidden from every person who is not the owner', () => {
    for (const page of ['no_account', 'monitoring']) {
        const owner = arrange(services, { page, owner: true });
        const later = arrange(services, { page, owner: false });
        const hidden = Object.keys(services).filter(id => services[id].page === page && services[id].operator_only);
        assert.ok(hidden.length > 0, `${page} has an operator-only card`);
        for (const id of hidden) {
            assert.ok([...owner.shown, ...owner.more].includes(id), `the owner sees ${id}`);
            assert.ok(![...later.shown, ...later.more].includes(id), `a later person does not see ${id}`);
        }
    }
    assert.ok(arrange(data.node, { page: 'reach', owner: true }).shown.includes('public_access'));
    assert.deepEqual(arrange(data.node, { page: 'reach', owner: false }).shown, []);
    assert.equal(visibleTo(services.geocoder, { owner: false }), false);
    assert.equal(visibleTo(services.geocoder, { owner: true }), true);
});

test('Bluesky is never in the flow, and stays on the plain page', () => {
    const owner = arrange(services, { page: 'provider_app', owner: true });
    assert.ok(![...owner.shown, ...owner.more].includes('bluesky'));
    assert.equal(visibleTo(services.bluesky, { owner: true, setup: true }), false);
    assert.equal(visibleTo(services.bluesky, { owner: false, setup: false }), true);
});

test('Cloudflare folds under More for a later person and stays shown for the owner', () => {
    assert.ok(arrange(services, { page: 'token', owner: true }).shown.includes('cloudflare'));
    const later = arrange(services, { page: 'token', owner: false });
    assert.ok(later.more.includes('cloudflare'));
    assert.ok(!later.shown.includes('cloudflare'));
});

test('unknown tile words are ignored', () => {
    assert.deepEqual(arrange(services, { page: 'token', tiles: ['nothing'], owner: true }), arrange(services, { page: 'token', tiles: [], owner: true }));
});

test('a saved card names its owner', () => {
    assert.equal(ownerLine({ saved: null }, 'a'), null);
    assert.deepEqual(ownerLine({ saved: { owner: { id: 'a', name: 'Sam' } } }, 'a'), { you: true, name: 'Sam' });
    assert.deepEqual(ownerLine({ saved: { owner: { id: 'b', name: 'Kim' } } }, 'a'), { you: false, name: 'Kim' });
});

function compile(rel) {
    const { descriptor, errors } = parse(read(rel), { filename: rel });
    assert.deepEqual(errors, [], `${rel} parses`);
    const out = compileScript(descriptor, { id: rel, inlineTemplate: true });
    assert.ok(out.content.length > 0, `${rel} compiles`);
    return read(rel);
}

test('the pages of the step compile and every fixed word exists', () => {
    const pages = ['resources/js/Pages/Personal/Services.vue', 'resources/js/Pages/Personal/ServiceSetup.vue', 'resources/js/Pages/Node/Reach.vue',
        'resources/js/Pages/Node/Bundles.vue', 'resources/js/Pages/Setup/Steps/ConnectStep.vue'];
    const missing = [];
    for (const rel of pages) {
        const source = compile(rel);
        for (const m of source.matchAll(/c_setupconnect\.([a-z0-9_]+)['`]/g)) {
            if (!(m[1] in words)) missing.push(`${rel}: ${m[1]}`);
        }
    }
    const step = read('resources/js/Pages/Setup/Steps/ConnectStep.vue');
    for (const m of step.matchAll(/\bw\('([a-z0-9_]+)'/g)) {
        if (!(m[1] in words)) missing.push(`ConnectStep: ${m[1]}`);
    }
    assert.deepEqual(missing, []);
    for (const [key, value] of Object.entries(words)) assert.ok(!value.includes('—'), `${key} has no em dash`);
});

test('a page reads the secure address from the step context, and no secret field is a password box', () => {
    const services = read('resources/js/Pages/Personal/Services.vue');
    assert.match(services, /props\.setup\?\.context \? !!props\.setup\.context\.secure : secureAddress\(\)/);
    assert.match(services, /setSecureAddressOverride/);
    const step = read('resources/js/Pages/Setup/Steps/ConnectStep.vue');
    // The only password box is the account password that confirms a display PIN, as on the security page.
    assert.equal((step.match(/type="password"/g) || []).length, 1);
    assert.match(step, /autocomplete="current-password"/);
});
