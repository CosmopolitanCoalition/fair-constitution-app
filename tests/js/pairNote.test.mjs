// node --experimental-vm-modules --test tests/js/pairNote.test.mjs
//
// W-0777 (lane join). The pairing API sends approve_at and approve_note. The pairing page of a new
// screen shows the note line under the pairing QR code: one line for an approval address that uses
// the home-network address, one for an address that works on this computer only. The page compiles,
// it keeps the note from the answer, it maps both note codes to the keys of c_boxaddress.json, and
// the note line comes after the QR code.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';

const read = rel => readFileSync(new URL(`../../${rel}`, import.meta.url), 'utf8');
const FILE = 'resources/js/Pages/Device/Pair.vue';
const dict = JSON.parse(read('resources/js/i18n/locales/en/c_boxaddress.json'));

function compile() {
    const { descriptor, errors } = parse(read(FILE), { filename: FILE });
    assert.deepEqual(errors, [], 'Pair.vue parses');
    const out = compileScript(descriptor, { id: FILE, inlineTemplate: true });
    assert.ok(out.content.length > 0, 'Pair.vue compiles');

    return read(FILE);
}

test('the page compiles', () => {
    compile();
});

test('the page keeps approve_note from the answer of the pairing API', () => {
    const source = compile();
    assert.match(source, /approveNote\.value = typeof j\.approve_note === 'string' \? j\.approve_note : null/);
});

test('both note codes map to keys that exist', () => {
    const source = compile();
    assert.match(source, /'lan' \? 'c_boxaddress\.note_lan'/);
    assert.match(source, /'localhost_only' \? 'c_boxaddress\.note_localhost_only'/);
    assert.ok(dict.note_lan, 'note_lan exists');
    assert.ok(dict.note_localhost_only, 'note_localhost_only exists');
});

test('the note line is shown under the pairing QR code', () => {
    const source = compile();
    const qr = source.indexOf('<QrCode v-if="pairLink"');
    const note = source.indexOf('t(approveNoteKey(approveNote))');
    assert.ok(qr > 0, 'the QR code is on the page');
    assert.ok(note > qr, 'the note comes after the QR code');
    assert.match(source, /v-if="approveNoteKey\(approveNote\)"/, 'a page with no note shows no line');
});
