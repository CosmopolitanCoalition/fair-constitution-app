// node --test tests/js/spokenScripts.test.mjs
//
// Pin (W-1110): the page reads the letters and digits of every script the same way as the node, a long
// name in a script with no spaces is cut at a letter, and words inside a sentence of the other direction
// stay in one piece.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { apart } from '../../resources/js/lib/bidi.js';
import { NAME_CHARS, plainWords, voiceName } from '../../resources/js/lib/pageVoice.js';

const page = (dir) => ({ documentElement: { getAttribute: (n) => (n === 'dir' ? dir : null) } });

test('digits and letters have one form', () => {
    for (const [said, want] of [['٣٫٥', '3 5'], ['१२', '12'], ['１２', '12'], ['كِتَاب', 'كتاب'], ['می\u200Cخواهم', 'می خواهم'],
        ['İstanbul', 'istanbul'], ['Don’t stop!', 'dont stop'], ['हाँ।', 'हाँ'], ['打开 TV', '打开 tv']]) {
        assert.equal(plainWords(said), want, said);
    }
});

test('a long name with no spaces is cut and is not lost', () => {
    const name = voiceName('打开客厅里的灯'.repeat(30));
    assert.equal(name.length, NAME_CHARS);
    const latin = voiceName('open the lights '.repeat(30));
    assert.ok(latin.length <= NAME_CHARS && /(?:open|the|lights)$/.test(latin));
});

test('words of the other direction are kept apart', () => {
    assert.equal(apart('Turn on the light', page('ltr')), 'Turn on the light');
    assert.equal(apart('Turn on the light', page('rtl')), '\u2068Turn on the light\u2069');
    assert.equal(apart('شغل الضوء', page('ltr')), '\u2068شغل الضوء\u2069');
    assert.equal(apart('', page('rtl')), '');
    assert.equal(apart(null), '');
});

test('each page that shows words to say keeps them apart', () => {
    for (const file of ['Components/Ui/CarSayIt.vue', 'Components/Home/DisplayToday.vue', 'Pages/Personal/Routines.vue',
        'Pages/Personal/AssistantModes.vue', 'Pages/Personal/Sound.vue', 'Pages/Personal/Music.vue']) {
        assert.match(readFileSync(new URL('../../resources/js/' + file, import.meta.url), 'utf8'), /\bapart\(/, file);
    }
});
