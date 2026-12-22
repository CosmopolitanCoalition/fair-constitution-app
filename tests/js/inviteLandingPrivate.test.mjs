/* W-0702 - the join page a phone opens from the QR code of a household invite tells the truth: a
   household is private. It never says that anyone may watch, and it does not list public things. */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const page = readFileSync(new URL('../../resources/js/Pages/Invite/Landing.vue', import.meta.url), 'utf8').replace(/\r\n/g, '\n');
const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_front.json', import.meta.url), 'utf8'));

test('a household link and a link for one person have their own words', () => {
    for (const k of ['household_intro', 'person_intro', 'private_home_pill', 'kind_household', 'kind_person']) assert.ok(en['landing.' + k], k);
    assert.match(page, /isPrivateHome = computed\(\(\) => isHousehold\.value \|\| isPerson\.value\)/);
    assert.ok(page.indexOf('v-else-if="isHousehold"') < page.indexOf("'c_front.landing.open_intro_before'"), 'the private words come before the open words');
    assert.doesNotMatch(en['landing.household_intro'] + en['landing.person_intro'], /watch/i);
});

test('the public offers are not on the page of a private invite', () => {
    assert.match(page, /<Btn v-if="!isPrivateHome" as="a" href="\/"/);
    assert.match(page, /<Card v-if="!isPrivateHome" as="section" aria-labelledby="honest-h">/);
    assert.match(page, /isPrivateHome \? t\('c_front\.landing\.private_home_pill'\)/);
});

test('one colon stands after each bold word, not two', () => {
    for (const k of ['watch', 'browse']) {
        assert.match(en[`landing.honest_${k}_body`], /^:/);
        assert.match(page, new RegExp(`honest_${k}_strong'[^\\n]*</strong>\\{\\{ after\\(`));
    }
});
