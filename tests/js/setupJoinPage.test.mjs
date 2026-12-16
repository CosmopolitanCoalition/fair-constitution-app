// node --experimental-vm-modules --test tests/js/setupJoinPage.test.mjs
//
// W-0780 (lane join). The page of the join steps compiles, every text key it uses exists in
// c_setupjoin.json (the fixed keys and each family built from a part, a type, a money tile or a
// share), every text is plain (no em-dash), and every save goes through useSetupSubmit.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';

const read = rel => readFileSync(new URL(`../../${rel}`, import.meta.url), 'utf8');
const FILE = 'resources/js/Pages/Setup/Steps/JoinSteps.vue';
const source = read(FILE);
const dict = JSON.parse(read('resources/js/i18n/locales/en/c_setupjoin.json'));

test('the page compiles', () => {
    const { descriptor, errors } = parse(source, { filename: FILE });
    assert.deepEqual(errors, []);
    assert.ok(compileScript(descriptor, { id: FILE, inlineTemplate: true }).content.length > 0);
});

test('every fixed key exists', () => {
    for (const [, key] of source.matchAll(/c_setupjoin\.([a-z_]+)'/g)) {
        assert.ok(dict[key], `c_setupjoin.${key}`);
    }
});

test('every key family exists', () => {
    const families = {
        title: ['household_here', 'household_away', 'pair', 'calendar', 'organization', 'search', 'community', 'tree_name'].flatMap(p => [`${p}_title`, `${p}_intro`]),
        cards: ['start', 'here', 'away'].map(c => `org_card_${c}`),
        types: ['political_party', 'business', 'nonprofit', 'informal'].map(x => `org_type_${x}`),
        money: ['dues', 'jobs', 'sell', 'shares', 'outside_payments', 'none'].map(x => `money_${x}`),
        share: ['members', 'calendar', 'messages', 'datastore', 'storage', 'compute'].map(x => `share_${x}`),
    };
    for (const keys of Object.values(families)) {
        for (const key of keys) assert.ok(dict[key], `c_setupjoin.${key}`);
    }
});

test('the texts are plain and the saves go through useSetupSubmit', () => {
    for (const [key, value] of Object.entries(dict)) {
        assert.equal(typeof value, 'string', key);
        assert.ok(!value.includes('—'), `${key} has no em-dash`);
    }
    assert.match(source, /useSetupSubmit\(\(\) => props\.setup, t\)/);
    assert.doesNotMatch(source, /csrfFetch|method: 'POST'/, 'no save outside the setup save helper');
    assert.match(source, /c_setupjoin\.payments_switch/);
    assert.match(source, /economy: payments\.value/);
});
