// Work row W-1072: the guided step that names the members of the election board.
// The page is an action door (it files F-LEG-012). This test reads its source:
// the act goes to the address the server gives, only a member files, and every
// word comes from the server.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const PAGE = 'Pages/Legislature/ElectionBoardStep.vue';
const src = readFileSync(new URL('../../resources/js/' + PAGE, import.meta.url), 'utf8');

test('the step files the act at the address the server gives, with the people named', () => {
    assert.match(src, /router\.post\(props\.urls\.file, \{ nominees: chosen\.value\.map\(p => p\.id\) \}/);
    assert.match(src, /if \(!props\.can \|\| !chosen\.value\.length \|\| busy\.value\) return;/);
});

test('a person who is not a member reads the page and gets no form', () => {
    assert.match(src, /<p v-if="!member"[^>]*>\{\{ words\.not_member \}\}<\/p>/);
    assert.match(src, /<template v-else-if="can">/);
});

test('a person seated, named or chosen already is not added again', () => {
    assert.match(src, /props\.board\.seated, \.\.\.props\.board\.named, \.\.\.props\.board\.in_act, \.\.\.chosen\.value/);
    assert.match(src, /:disabled="taken\(\)\.has\(p\.id\)"/);
});

test('the page holds no sentence of its own: the words come from the server', () => {
    const template = src.slice(src.indexOf('<template>'), src.lastIndexOf('<style'));
    const text = template.replace(/<!--[\s\S]*?-->/g, '').replace(/\{\{[\s\S]*?\}\}/g, '').replace(/<[^>]+>/g, '');
    assert.equal(text.replace(/[\s:]/g, ''), '');
    assert.doesNotMatch(src, /useI18n/);
});
