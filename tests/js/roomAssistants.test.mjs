// W-1113, lane 4: the panel of the assistants of a private room. It tells the room who runs each model
// and where the words go, and every sentence is in the English catalogue.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { registerViteAlias } from './lib/viteAlias.mjs';

registerViteAlias();
const { callOut, modelChoice, roomState, roomTerms } = await import('../../resources/js/lib/roomAssistants.js');

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');
const en = JSON.parse(read('resources/js/i18n/locales/en/c_assistants.json'));
const t = (key, args = {}) => {
    const words = en[key.replace('c_assistants.', '')];
    assert.equal(typeof words, 'string', key);
    return words.replace(/\{(\w+)\}/g, (_, k) => args[k]);
};
const seat = { runner: '@u-ann', kind: 'own_machine', model: 'small', host: null, tools: [] };
const KINDS = ['own_machine', 'own_account', 'lent_household', 'lent_organization', 'lent_operator', 'this_box'];

test('the terms name the person, the model and the address of every arrangement', () => {
    for (const kind of KINDS) {
        const lines = roomTerms({ ...seat, kind, host: 'model.test', tools: ['Open elections'] }, t);
        assert.equal(lines.length, 3, kind);
        assert.match(lines[0], /@u-ann .*small/);
        assert.match(lines[1], /model\.test/);
        assert.match(lines[2], /Open elections/);
        assert.match(modelChoice({ kind, model: 'small', host: 'model.test' }, t), /small.*\(model\.test\)$/);
    }
    assert.equal(roomTerms(seat, t)[1], en.room_goes_home);
    assert.equal(roomTerms(seat, t)[2], en.room_tools_none);
});

test('every state the box gives has words, and an unknown one never reads as ready', () => {
    const states = [...read('app/Services/Assistant/Rooms/RoomAssistants.php').matchAll(/^ {5}\* {3}([a-z_]+) {2,}/gm)].map((m) => m[1]);
    assert.deepEqual(states, ['gone', 'person_left', 'no_model', 'changed', 'waiting', 'limit']);
    for (const s of ['ready', ...states]) assert.equal(roomState(s, t), en[`room_state_${s}`]);
    assert.notEqual(roomState('new', t), en.room_state_ready);
});

test('"Ask" puts the name before what the person wrote, once', () => {
    assert.equal(callOut('Writer', ''), '@Writer ');
    assert.equal(callOut('Writer', 'hello'), '@Writer hello');
    assert.equal(callOut('Writer', 'hello @writer'), 'hello @writer');
});

test('the panel is on the room page, the chat marks an assistant, and every key is in the catalogue', () => {
    const page = read('resources/js/Pages/Civic/PrivateRoom.vue');
    const dock = read('resources/js/Components/Shell/DockWindow.vue');
    const panel = read('resources/js/Components/Messages/RoomAssistantsPanel.vue');
    assert.match(page, /<RoomAssistantsPanel :assistants="assistants"/);
    assert.match(page, /v-if="m\.assistant" class="msg-from"/);
    assert.match(dock, /m\.assistant \?/);
    assert.doesNotMatch(panel, /type="password"|margin-left|margin-right|padding-left|padding-right/);
    const keys = [...(panel + page + dock).matchAll(/'c_assistants\.(\w+)'/g)].map((m) => m[1]);
    assert.ok(keys.length > 30);
    for (const k of keys) assert.equal(typeof en[k], 'string', k);
});
