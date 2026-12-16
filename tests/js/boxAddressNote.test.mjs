// node --test tests/js/boxAddressNote.test.mjs
//
// W-0777 (lane address). The household page and the invite button show a note under a handed-out
// link: one for a link that uses the home-network address, one for a link that works on this
// computer only. Both files compile, both note keys exist in c_boxaddress.json, and the household
// page shows the link as a QR code with the component the invite button already uses.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';

const read = rel => readFileSync(new URL(`../../${rel}`, import.meta.url), 'utf8');
const FILES = ['resources/js/Pages/Personal/Household.vue', 'resources/js/Components/Invite/InviteButton.vue'];
const dict = JSON.parse(read('resources/js/i18n/locales/en/c_boxaddress.json'));

function compile(rel) {
    const { descriptor, errors } = parse(read(rel), { filename: rel });
    assert.deepEqual(errors, [], `${rel} parses`);
    const out = compileScript(descriptor, { id: rel, inlineTemplate: true });
    assert.ok(out.content.length > 0, `${rel} compiles`);

    return { source: read(rel), content: out.content };
}

test('both files compile', () => {
    for (const rel of FILES) compile(rel);
});

test('both note keys exist with the plain English text', () => {
    assert.equal(dict.note_lan, 'This link uses your home-network address so phones can open it.');
    assert.equal(dict.note_localhost_only, 'This link works on this computer only. Open this page from the home-network address, or set up Reach.');
    for (const [key, value] of Object.entries(dict)) {
        assert.equal(typeof value, 'string', key);
        assert.ok(!value.includes('—'), `${key} has no em-dash`);
    }
});

test('each file maps both note codes to the keys and shows the note', () => {
    for (const rel of FILES) {
        const { source } = compile(rel);
        assert.match(source, /'lan' \? 'c_boxaddress\.note_lan'/, `${rel} maps lan`);
        assert.match(source, /'localhost_only' \? 'c_boxaddress\.note_localhost_only'/, `${rel} maps localhost_only`);
        assert.match(source, /t\(boxAddressNoteKey\(/, `${rel} shows the note`);
    }
});

test('the household page shows the link as a QR code', () => {
    const { source } = compile('resources/js/Pages/Personal/Household.vue');
    assert.match(source, /import QrCode from '@\/Components\/Sharing\/QrCode\.vue'/);
    assert.match(source, /<QrCode :value="l\.url"/);
    for (const key of ['qr_summary', 'qr_label']) {
        assert.ok(dict[key], key);
        assert.ok(source.includes(`c_boxaddress.${key}`), `Household.vue uses ${key}`);
    }
    const inviteButton = read('resources/js/Components/Invite/InviteButton.vue');
    assert.match(inviteButton, /import QrCode from '@\/Components\/Sharing\/QrCode\.vue'/, 'the same component as the invite button');
});
