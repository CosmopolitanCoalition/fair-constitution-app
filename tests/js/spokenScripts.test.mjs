// node --test tests/js/spokenScripts.test.mjs
//
// Pin (W-1110): the page reads the letters and digits of every script the same way as the node, a long
// name in a script with no spaces is cut at a letter, and words inside a sentence of the other direction
// stay in one piece.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { apart } from '../../resources/js/lib/bidi.js';
import { foldWords, holdsSpoken } from '../../resources/js/lib/spokenList.js';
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

test('a list the page reads needs only the words of the language', () => {
    for (const [locale, list, yes, no] of [
        ['zh-Hans', '看[一下]我的(屏幕|页面); 截(图|个图)', ['请看一下我的屏幕', '看我的 屏幕。', '帮我截图'], ['我的屏幕坏了']],
        ['ja', '(画面|ページ)を見て', ['この画面を見てください', '画面 を 見て'], ['画面が暗い']],
        ['hi', 'मेरी स्क्रीन (देखो|देखिए|पढ़ो)', ['कृपया मेरी स्क्रीन देखो।', 'मेरी स्क्रीन पढो'], ['मेरी स्क्रीन देखोगे']],
        ['ar', '(انظر|أنظر) إلى [هذه] الشاشة', ['أنظر الى الشاشه', 'اُنظُر إلى هذه الشاشة، من فضلك'], ['الشاشة مكسورة']],
        ['de', '(schau|sieh) [dir] meinen bildschirm an; was siehst du', ['Schau dir meinen Bildschirm an!', 'Was siehst du?'], ['was siehst dunkel aus']],
        ['vi', '(xóa|xem) màn hình', ['Xoá màn hình', 'xem màn hình của tôi'], ['xoa màn hình']],
        ['ko', '화면 봐(줘)', ['내 화면 봐 줘', '화면 봐줘'], ['화면 밝기']],
    ]) {
        for (const s of yes) assert.equal(holdsSpoken(list, s), true, `${locale}: ${s}`);
        for (const s of no) assert.equal(holdsSpoken(list, s), false, `${locale}: ${s}`);
    }
    assert.equal(holdsSpoken('', 'x'), false);
    assert.equal(holdsSpoken({}, 'x'), false);
    assert.equal(holdsSpoken('open {name}; a=b', 'open a b'), false, 'a place and a table row are not read here');
    assert.equal(foldWords('huỷ'), foldWords('hủy'));
    // The same groups of letters as on the node.
    const php = readFileSync(new URL('../../app/Services/Flows/Spoken/SpokenScript.php', import.meta.url), 'utf8');
    const js = readFileSync(new URL('../../resources/js/lib/spokenList.js', import.meta.url), 'utf8');
    assert.equal(js.match(/const SAME = (\[.+?\]);/)[1], php.match(/const SAME = (\[.+?\]);/)[1]);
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
