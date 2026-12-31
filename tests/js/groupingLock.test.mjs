// The lock control of a note folder and a media library (W-0607): the folder bar offers it, sends the
// right kind to the locked area, and the two list pages read their items again after a lock.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');

test('a note folder and a media library map to a locked-area kind, and a contact book does not', () => {
    const src = read('resources/js/lib/groupings.js');
    const body = src.match(/export const lockKindOf = kind => \((\{[^}]+\})\)\[kind\] \|\| null;/);
    assert.ok(body, 'lockKindOf is one lookup');
    const table = Function(`return ${body[1]}`)();
    assert.deepEqual(table, { note_folder: 'folder', media_library: 'library' });
    assert.equal(table.contact_book, undefined);
});

test('the folder bar locks the chosen folder through the locked area and tells the page', () => {
    const src = read('resources/js/Components/Personal/GroupingBar.vue');
    assert.match(src, /lockedCall\('\/items', 'POST', \{ kind: lockKind\.value, id: chosen\.value\.id \}\)/);
    assert.match(src, /defineEmits\(\['update:modelValue', 'update:groupings', 'locked'\]\)/);
    assert.match(src, /<Btn v-if="lockKind"[^>]*@click="lock">\{\{ media \? t\('c_personal\.pvm_hide_library', \{ name: chosen\.name \}\) : t\('c_personal\.fld_lock', \{ name: chosen\.name \}\) \}\}<\/Btn>/);
    assert.match(src, /href="\/settings\/locked-area"/, 'the bar links to the page where the person unlocks');
});

test('the notes page and the media page read their list again after a lock', () => {
    assert.match(read('resources/js/Pages/Personal/Notes.vue'), /<GroupingBar kind="note_folder"[^>]*@locked="load\(\); readLocked\(\)"/);
    assert.match(read('resources/js/Pages/Personal/Media.vue'), /<GroupingBar[^>]*kind="media_library"[^>]*@locked="changed\(\)"/);
});

test('the words of the lock control are in the English language file', () => {
    const words = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
    for (const key of ['fld_lock', 'fld_lock_hint', 'lck_kind_folder', 'lck_kind_library', 'lck_title']) {
        assert.equal(typeof words[key], 'string', key);
        assert.ok(words[key].length > 0, key);
    }
    assert.match(words.fld_lock, /\{name\}/);
});
