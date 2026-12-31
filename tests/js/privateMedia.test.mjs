// Private media and the main menu, as the operator asked on 2026-12-31.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (f) => readFileSync(new URL('../../resources/js/' + f, import.meta.url), 'utf8');

test('a row of the media page has no choice of library on it: one menu holds that', () => {
    const page = read('Pages/Personal/Media.vue');
    assert.doesNotMatch(page, /<GroupingMove|<ItemLabels/);
    assert.equal(page.match(/@contextmenu\.prevent="showMenu\(it\)"/g).length, 2, 'the list and the tiles');
    assert.match(page, /ref\('default'\), libraries/, 'the general library is what shows first');
});

test('every page shows a mark while private media shows, and one press hides it', () => {
    assert.match(read('Layouts/AppShellV2.vue'), /<PrivateMark \/>/);
    assert.match(read('Components/Shell/PrivateMark.vue'), /v-if="on"[^>]*@click="hide"/);
});

test('a new PIN is asked two times, and the first one asks for no password', () => {
    const page = read('Pages/Personal/LockedArea.vue');
    assert.match(page, /again !== newPin \|\| !proven/);
    assert.match(page, /v-if="!state\.first_pin"/);
});

test('a press on a space of a TV or a phone opens its pages and moves to none of them', () => {
    const nav = read('Components/Frame/SpaceNav.vue');
    assert.match(nav, /ev\.preventDefault\(\);\s+opened\.value = opened\.value === space\.id \? null : space\.id;/);
    assert.match(nav, /querySelector\('\.frame-sub--open a'\)\?\.focus\(\)/);
});
