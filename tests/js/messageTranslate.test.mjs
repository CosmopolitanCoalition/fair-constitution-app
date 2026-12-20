// node --test tests/js/messageTranslate.test.mjs
//
// Lane translate-button (W-0694). The translate control on messages: the language guess that
// decides when the control shows, and that the control, the privacy line and the six places that
// carry them compile. The server rule is pinned in tests/Feature/MessageTranslationTest.php.
import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc';
import { baseLanguage, detectLanguage, shouldOffer } from '../../resources/js/lib/messageLanguage.js';

const root = fileURLToPath(new URL('../../', import.meta.url));
const read = rel => readFileSync(root + rel, 'utf8');

test('a Spanish message in front of an English reader shows the control', () => {
    const lang = detectLanguage('Hola, ¿cómo estás? Nos vemos mañana en la plaza.');
    assert.equal(lang, 'es');
    assert.equal(shouldOffer(lang, 'en'), true);
});

test('a message in the reader\'s own language shows no control', () => {
    const lang = detectLanguage('Are you coming to the meeting tonight? I will bring the notes.');
    assert.equal(lang, 'en');
    assert.equal(shouldOffer(lang, 'en-US'), false);
});

test('other writing systems are known by their letters', () => {
    assert.equal(detectLanguage('Привет, как дела?'), 'ru');
    assert.equal(detectLanguage('Привіт, як справи? Їдемо'), 'uk');
    assert.equal(detectLanguage('こんにちは、元気ですか'), 'ja');
    assert.equal(detectLanguage('你好，今天见'), 'zh');
    assert.equal(detectLanguage('안녕하세요'), 'ko');
    assert.equal(detectLanguage('مرحبا كيف حالك'), 'ar');
});

test('a short or unclear text gives no guess, so no control', () => {
    assert.equal(detectLanguage('ok'), null);
    assert.equal(detectLanguage('lol 123'), null);
    assert.equal(shouldOffer(null, 'en'), false);
});

test('language codes keep only their main part', () => {
    assert.equal(baseLanguage('es-MX'), 'es');
    assert.equal(baseLanguage('pt_BR'), 'pt');
    assert.equal(baseLanguage('not a code'), null);
});

test('the control, the privacy line and the pages that carry them compile', () => {
    const files = [
        'resources/js/Components/Messages/' + 'TranslateControl.vue',
        'resources/js/Components/Messages/' + 'TranslateNote.vue',
        'resources/js/Pages/Personal/' + 'Messages.vue',
        'resources/js/Pages/Civic/' + 'PrivateRoom.vue',
        'resources/js/Pages/Civic/' + 'MatrixCommons.vue',
        'resources/js/Pages/Rooms/' + 'Institution.vue',
        'resources/js/Pages/Legislature/' + 'LiveCivicRoom.vue',
        'resources/js/Components/Shell/' + 'DockWindow.vue',
    ];
    for (const rel of files) {
        const { descriptor, errors } = parse(read(rel), { filename: rel });
        assert.equal(errors.length, 0, rel + ' parses');
        compileScript(descriptor, { id: rel });
        const tpl = compileTemplate({ source: descriptor.template.content, filename: rel, id: rel, scoped: descriptor.styles.some(x => x.scoped) });
        assert.equal(tpl.errors.length, 0, rel + ' template compiles');
    }
    // Every page that shows the control also states the rule.
    for (const rel of files.slice(2)) {
        const src = read(rel);
        assert.ok(src.includes('<TranslateControl') && src.includes('<TranslateNote'), rel + ' carries the control and the rule');
    }
});

test('every key the control uses is in the English catalogue', () => {
    const cat = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
    const src = read('resources/js/Components/Messages/TranslateControl.vue') + read('resources/js/Components/Messages/TranslateNote.vue');
    const keys = [...src.matchAll(/c_personal\.(trb_[a-z0-9_]+)/g)].map(m => m[1]);
    assert.ok(keys.length > 10);
    for (const k of keys) assert.equal(typeof cat[k], 'string', k);
});

// Wave V, W-0694: in a private room the page says that the text is not sent to an outside service.
test('a private room states that its text is never sent to an outside service', () => {
    const cat = JSON.parse(read('resources/js/i18n/locales/en/c_personal.json'));
    assert.match(cat.trb_rule_private, /never sent to an outside service/);
    assert.match(cat.trb_private_none, /not available for private messages/);
    // The privacy line picks the private sentence from the server's answer, and the control does the same when no engine on the node can translate.
    const note = read('resources/js/Components/Messages/TranslateNote.vue');
    assert.ok(note.includes("status.private ? t('c_personal.trb_rule_private')"));
    const control = read('resources/js/Components/Messages/TranslateControl.vue');
    assert.ok(control.includes("status.private ? t('c_personal.trb_private_none')"));
    // The control asks the server only through the one translate route, which holds the privacy rule.
    const lib = read('resources/js/lib/messageTranslate.js');
    assert.ok(lib.includes('/message-translation'));
});
