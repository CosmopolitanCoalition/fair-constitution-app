// node --test tests/js/screenPicture.test.mjs
//
// THE SCREEN PICTURE FOR THE ASSISTANT (lib/screenPicture.js, W-0566). Pins for the scaling math:
// a picture keeps its shape, is never made larger, and has a bounded longest side; the byte count
// of a data URL is exact; the search for a picture under the byte limit tries the largest size
// first and stops at the smallest readable size. Also pinned: the words that ask for a look, that
// the browser limits sit inside the node's limits, and that a picture is taken only from a button.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { PICTURE, dataUrlBytes, displayCaptureSupported, encodeWithin, fitSize, wantsPicture } from '../../resources/js/lib/screenPicture.js';

const root = new URL('../../', import.meta.url);

test('a picture keeps its shape and its longest side is bounded', () => {
    assert.deepEqual(fitSize(3840, 2160), { width: 1600, height: 900 });
    assert.deepEqual(fitSize(2160, 3840), { width: 900, height: 1600 });
    assert.deepEqual(fitSize(1920, 1080, 960), { width: 960, height: 540 });
    assert.deepEqual(fitSize(1600, 1600), { width: 1600, height: 1600 });
    for (const [w, h] of [[2561, 1439], [5120, 1440], [1081, 2400], [7, 9000]]) {
        const s = fitSize(w, h);
        assert.ok(Math.max(s.width, s.height) <= PICTURE.maxEdge, `${w}x${h} fits the longest side`);
        assert.ok(s.width >= 1 && s.height >= 1);
        assert.ok(Number.isInteger(s.width) && Number.isInteger(s.height));
        if (Math.min(s.width, s.height) > 20) assert.ok(Math.abs(s.width / s.height - w / h) < 0.01, `${w}x${h} keeps its shape`);
    }
});

test('a small picture is never made larger, and a broken size becomes one pixel', () => {
    assert.deepEqual(fitSize(800, 600), { width: 800, height: 600 });
    assert.deepEqual(fitSize(320.9, 200.2), { width: 320, height: 200 });
    assert.deepEqual(fitSize(0, 0), { width: 1, height: 1 });
    assert.deepEqual(fitSize(NaN, -5), { width: 1, height: 1 });
    assert.deepEqual(fitSize(10000, 1), { width: 1600, height: 1 });
});

test('the byte count of a data URL is the count of the bytes it holds', () => {
    for (const n of [0, 1, 2, 3, 4, 5, 300, 1001]) {
        const url = 'data:image/jpeg;base64,' + Buffer.alloc(n, 7).toString('base64');
        assert.equal(dataUrlBytes(url), n);
    }
    assert.equal(dataUrlBytes(''), 0);
    assert.equal(dataUrlBytes(null), 0);
});

/* A fake drawing: the bytes grow with the area and the quality, the way a real JPEG does. */
function fakeRender(bytesPerPixel) {
    const calls = [];
    const render = (w, h, q) => {
        calls.push({ w, h, q });
        return 'data:image/jpeg;base64,' + Buffer.alloc(Math.ceil(w * h * q * bytesPerPixel)).toString('base64');
    };
    return { render, calls };
}

test('a picture that fits is sent at the largest size and the best quality', () => {
    const { render, calls } = fakeRender(0.1);
    const got = encodeWithin(render, 3840, 2160);
    assert.equal(calls.length, 1);
    assert.deepEqual({ width: got.width, height: got.height, quality: got.quality, type: got.type }, { width: 1600, height: 900, quality: PICTURE.qualities[0], type: 'image/jpeg' });
    assert.ok(dataUrlBytes(got.data) <= PICTURE.maxBytes);
});

test('a picture over the limit drops quality first, then size, and always ends under the limit', () => {
    const { render, calls } = fakeRender(1.5);
    const got = encodeWithin(render, 3840, 2160);
    assert.ok(got, 'a picture is found');
    assert.ok(dataUrlBytes(got.data) <= PICTURE.maxBytes);
    assert.ok(Math.max(got.width, got.height) >= PICTURE.minEdge);
    assert.deepEqual(calls.slice(0, 3).map(c => c.q), PICTURE.qualities, 'each quality is tried at the first size');
    assert.ok(calls.slice(0, 3).every(c => c.w === 1600 && c.h === 900));
    assert.equal(calls[3].w, 1200, 'the next size is three quarters of the one before');
    for (let i = 1; i < calls.length; i++) assert.ok(calls[i].w <= calls[i - 1].w, 'the size never grows');
});

test('the search stops at the smallest readable size and gives nothing', () => {
    const { render, calls } = fakeRender(20);
    assert.equal(encodeWithin(render, 3840, 2160), null);
    assert.ok(calls.every(c => Math.max(c.w, c.h) >= PICTURE.minEdge), 'no size under the floor is drawn');
    assert.ok(calls.length <= 3 * 8, 'the search is bounded');
    // A drawing that is not the expected type is never accepted.
    assert.equal(encodeWithin(() => 'data:image/png;base64,AAAA', 800, 600), null);
    assert.equal(encodeWithin(() => null, 800, 600), null);
});

const LOOK = JSON.parse(await readFile(new URL('resources/js/i18n/locales/en/c_personal.json', root), 'utf8')).spoken_words_look_at_screen;

test('the words that ask for a look are known, and other words are not', () => {
    for (const yes of ['Look at my screen', 'look at this page, please', "What's on my screen?", 'What is on this page', 'Can you see my screen?', 'what do you see', 'Take a screenshot', 'read my screen']) {
        assert.equal(wantsPicture(yes, LOOK), true, yes);
    }
    for (const no of ['What is on today?', 'Add a task look at the roof', 'Summarize my inbox', 'page my brother', '', null]) {
        assert.equal(wantsPicture(no, LOOK), false, String(no));
    }
    assert.equal(wantsPicture('look at my screen', undefined), false, 'no list, no picture');
});

test('the drawer reads the list of the language of the page', async () => {
    const drawer = await readFile(new URL('resources/js/Components/Node/AssistantDrawer.vue', root), 'utf8');
    assert.match(drawer, /wantsPicture\(text, tm\('c_personal\.spoken_words_look_at_screen'\)\)/);
});

test('the browser limits sit inside what the node accepts', async () => {
    const config = await readFile(new URL('config/assistant.php', root), 'utf8');
    const maxKb = Number(config.match(/'max_kb' => \(int\) env\('ASSISTANT_PICTURE_MAX_KB', (\d+)\)/)[1]);
    const maxEdge = Number(config.match(/'max_edge' => \(int\) env\('ASSISTANT_PICTURE_MAX_EDGE', (\d+)\)/)[1]);
    assert.ok(PICTURE.maxBytes <= maxKb * 1024, 'the largest picture the browser sends is accepted');
    assert.ok(PICTURE.maxEdge <= maxEdge, 'the longest side the browser sends is accepted');
    const php = await readFile(new URL('app/Services/Assistant/ScreenPictures.php', root), 'utf8');
    assert.ok(php.includes(`'${PICTURE.type}'`), 'the type the browser sends is on the node list');
    const chat = await readFile(new URL('app/Http/Controllers/Node/AssistantChatController.php', root), 'utf8');
    // Consent is checked whenever a picture is sent: with no picture the rule is skipped, with one
    // the value must be accepted (AssistantChatController, b6a4aa40).
    assert.match(chat, /'picture\.consent' => \['exclude_without:picture', 'accepted'\]/);
});

test('a picture is taken only from a button, and a guest display has no button', async () => {
    assert.equal(displayCaptureSupported(), false, 'with no browser there is nothing to capture');
    const lib = await readFile(new URL('resources/js/lib/screenPicture.js', root), 'utf8');
    assert.equal(lib.match(/getDisplayMedia\(/g).length, 1, 'the share picker is opened in one place');
    assert.ok(lib.includes('track.stop()'), 'the sharing stops when the frame is taken');
    assert.ok(!/addEventListener|setInterval|localStorage|sessionStorage|indexedDB/.test(lib), 'nothing runs on its own and nothing is stored in the browser');
    // A key field is shown as dots by a style, not by type=password. The page drawing leaves its text out.
    assert.match(lib, /getPropertyValue\('-webkit-text-security'\)/, 'a field shown as dots is never drawn with its text');
    const css = await readFile(new URL('resources/css/cga/secret-field.css', root), 'utf8');
    assert.match(css, /\.settings-secret\.is-hidden \{ -webkit-text-security: disc/, 'key fields are masked by this style until Show');
    const drawer = await readFile(new URL('resources/js/Components/Node/AssistantDrawer.vue', root), 'utf8');
    const calls = drawer.match(/capture(Display|Page)\(\)/g) || [];
    assert.equal(calls.length, 2, 'the drawer captures in one function');
    assert.match(drawer, /@click="share\('display'\)"/);
    assert.match(drawer, /@click="share\('page'\)"/);
    assert.match(drawer, /const canPicture = computed\(\(\) => !!page\.props\.auth\?\.user\)/, 'no signed-in person, no picture card');
    const keys = JSON.parse(await readFile(new URL('resources/js/i18n/locales/en/c_personal.json', root), 'utf8'));
    for (const key of new Set([...drawer.matchAll(/c_personal\.(shr_[a-z_]+)/g)].map(m => m[1]))) {
        if (key === 'shr_problem_') continue;
        assert.ok(keys[key], `c_personal.${key}`);
    }
    for (const reason of ['refused', 'unsupported', 'failed', 'page']) assert.ok(keys[`shr_problem_${reason}`], `c_personal.shr_problem_${reason}`);
    const page = await readFile(new URL('resources/js/Pages/Personal/ScreenPictures.vue', root), 'utf8');
    for (const key of new Set([...page.matchAll(/c_personal\.(shr_[a-z_]+)/g)].map(m => m[1]))) assert.ok(keys[key], `c_personal.${key}`);
});
