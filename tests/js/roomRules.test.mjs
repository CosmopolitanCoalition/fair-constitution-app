// W-0504: the rules panel of a room of messages. One panel serves the private room page and the
// group conversation, and it sends the admin set the person chose.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { ADMIN_MODES, HISTORIES, adminProblem, pickedFor, rulesBody } from '../../resources/js/lib/roomRules.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');

test('the choices are the two history rules and the three admin sets', () => {
    assert.deepEqual(HISTORIES, ['all', 'joined']);
    assert.deepEqual(ADMIN_MODES, ['everyone', 'one', 'few']);
});

test('"everybody" names nobody, "one" names one person, "a few" names two or more', () => {
    assert.deepEqual(pickedFor('everyone', ['a', 'b']), []);
    assert.deepEqual(pickedFor('one', ['a', 'b']), ['a']);
    assert.deepEqual(pickedFor('few', ['a', 'b']), ['a', 'b']);
    assert.equal(adminProblem('everyone', []), null);
    assert.equal(adminProblem('one', []), 'c_personal.rrl_need_one');
    assert.equal(adminProblem('one', ['a']), null);
    assert.equal(adminProblem('few', ['a']), 'c_personal.rrl_need_few');
    assert.equal(adminProblem('few', ['a', 'b']), null);
});

test('the request names the list of admins the way the room kind reads it', () => {
    assert.deepEqual(rulesBody('joined', 'few', ['a', 'b'], 'admin_members'), { history: 'joined', admins: 'few', admin_members: ['a', 'b'] });
    assert.deepEqual(rulesBody('all', 'everyone', ['a'], 'admin_ids'), { history: 'all', admins: 'everyone', admin_ids: [] });
});

test('the private room page and the messages page show the same panel', () => {
    const room = read('resources/js/Pages/Civic/PrivateRoom.vue');
    const messages = read('resources/js/Pages/Personal/Messages.vue');
    assert.match(room, /<RoomRulesPanel v-if="rules"[^>]*list-name="admin_members"/);
    assert.match(messages, /<RoomRulesPanel v-if="current\.rules"[^>]*list-name="admin_ids"/);
});

test('the panel shows the form to an admin only, and every sentence is in the English catalogue', () => {
    const panel = read('resources/js/Components/Messages/RoomRulesPanel.vue');
    assert.match(panel, /<form v-if="rules\.can_set"/);
    assert.match(panel, /<p v-else class="muted">\{\{ t\('c_personal\.rrl_not_admin'\) \}\}<\/p>/);
    assert.doesNotMatch(panel, /type="password"/);
    const en = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
    const keys = [...panel.matchAll(/t\('c_personal\.(rrl_[a-z_]+)'/g)].map(m => m[1]);
    assert.ok(keys.length >= 15);
    for (const k of keys) assert.equal(typeof en[k], 'string', k);
});
