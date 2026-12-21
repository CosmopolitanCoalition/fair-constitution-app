// node --experimental-vm-modules --test tests/js/placePeopleCard.test.mjs
//
// W-1094. The place page shows the people in the map data and the people on the mesh, marks the
// maps of a place with no active government as a simulation, and shows the founding notices with
// the two answers. Every word comes from the server, so the card holds no text of its own.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { compileTemplate, parse } from '@vue/compiler-sfc';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const cardFile = 'resources/js/Components/Community/PlacePeopleCard.vue';
const card = read(cardFile);
const home = read('resources/js/Pages/Jurisdictions/Home.vue');

test('the card compiles and shows both numbers', () => {
    const sfc = parse(card, { filename: cardFile });
    assert.equal(sfc.errors.length, 0);
    const out = compileTemplate({ source: sfc.descriptor.template.content, filename: cardFile, id: 'ppc' });
    assert.equal(out.errors.length, 0);
    assert.match(card, /data-test="place-people-map"><dt>\{\{ people\.map_label \}\}<\/dt><dd>\{\{ num\(people\.map_population\) \}\}/);
    assert.match(card, /data-test="place-people-mesh"><dt>\{\{ people\.mesh_label \}\}<\/dt><dd>\{\{ num\(people\.mesh_people\) \}\}/);
});

test('the simulation mark and the notices are drawn from the server values', () => {
    assert.match(card, /v-if="people\.simulation"[^>]*data-test="place-simulation"/);
    assert.match(card, /\{\{ people\.simulation\.mark \}\}/);
    assert.match(card, /v-for="n in people\.notices"/);
    assert.match(card, /v-if="n\.map_href" :href="n\.map_href"/);
    assert.match(card, /v-if="n\.can_accept"[^>]*@click="answer\(n, n\.accept_url\)"/);
    assert.match(card, /v-if="n\.can_own"[^>]*@click="answer\(n, n\.own_url\)"/);
    // The answer is a POST with the session token, and the card reads the page values again.
    assert.match(card, /csrfFetch\(url, \{ method: 'POST'/);
    assert.match(card, /router\.reload\(\{ only: \['place_people'\]/);
});

test('the card holds no text of its own', () => {
    const template = parse(card, { filename: cardFile }).descriptor.template.content;
    const text = template
        .replace(/<!--[\s\S]*?-->/g, '')
        .replace(/\{\{[\s\S]*?\}\}/g, '')
        .replace(/<[^>]+>/g, '')
        .replace(/\s+/g, '');
    assert.equal(text, '');
    assert.doesNotMatch(template, /\s(title|aria-label|placeholder)="/);
});

test('the place page draws the card and marks the district and panel maps', () => {
    assert.match(home, /import PlacePeopleCard from '@\/Components\/Community\/PlacePeopleCard\.vue'/);
    assert.match(home, /place_people: \{ type: Object, default: null \}/);
    assert.match(home, /<PlacePeopleCard v-if="place_people" :people="place_people" \/>/);
    assert.match(home, /v-if="place_people\?\.simulation && \['districts', 'panels'\]\.includes\(tool\.key\)"[^>]*data-test="map-simulation-mark">\{\{ place_people\.simulation\.mark \}\}/);
});
