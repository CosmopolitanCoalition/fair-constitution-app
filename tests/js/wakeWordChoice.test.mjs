// node --experimental-vm-modules --test tests/js/wakeWordChoice.test.mjs
//
// Work row W-0743: the word of a room box is a setting of the box, and a person chooses it on
// Settings, Voice sounds. The page offers the words the box holds, and says when the box has not
// taken the choice yet.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');

test('W-0743 each box has the list of its words, and a choice goes to the box', () => {
    const page = read('resources/js/Pages/Personal/VoiceSounds.vue');
    assert.match(page, /<Field v-if="b\.model !== null && b\.model !== undefined" class="frame-row-s vsn-word" :label="t\('c_personal\.vsn_word_label'\)">/, 'an older loop gets no list');
    assert.match(page, /<select :id="id" class="field-input" :value="wordOf\(b\)" :disabled="busy" @change="saveWord\(b, \$event\.target\.value\)">/);
    assert.match(page, /<option v-for="a in b\.available" :key="a\.name" :value="a\.name">\{\{ a\.word \}\}<\/option>/);
    assert.match(page, /const wordOf = \(b\) => b\.asked \?\? b\.model \?\? '';/, 'the list shows the choice while the box has not taken it');
    assert.match(page, /call\('PUT', `\/settings\/voice-sounds\/boxes\/\$\{b\.id\}\/wake-word`, \{ word \}\)/);
    assert.match(page, /role="status">\{\{ t\('c_personal\.vsn_word_waits'\) \}\}/);
    assert.doesNotMatch(page, /type="password"/);
    assert.match(read('routes/web.php'), /Route::put\('\/settings\/voice-sounds\/boxes\/\{box\}\/wake-word'/);
});

test('W-0743 the words of the page are in the English catalogue, and the word is Computer with Hey Jarvis kept', () => {
    const words = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
    for (const key of ['vsn_word_label', 'vsn_word_none', 'vsn_word_absent', 'vsn_word_waits']) assert.ok(words[key], key);
    assert.match(words.vsn_wake_note, /Computer/);
    assert.match(words.vsn_wake_note, /Hey Jarvis/);
    const config = read('voice-assistant/statecraft_voice/config.py');
    assert.match(config, /"wake_model": "computer",/);
    assert.match(config, /"wake_aliases": \["hey_jarvis"\],/);
});
