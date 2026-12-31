/* The first start offers the lock of the device only when the device has one (virtual PC, 2026-12-26). */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs.readFileSync(new URL('../../resources/js/lib/passkeys.js', import.meta.url), 'utf8');
const lib = async (win) => {
    const code = source.replace(/^import .*$/m, 'const csrfFetch = null;').replace(/^export /gm, '');
    return new Function('window', 'navigator', `${code}; return { deviceLockAvailable };`)(win, { credentials: {} });
};
const pc = (answer) => ({ PublicKeyCredential: { isUserVerifyingPlatformAuthenticatorAvailable: answer } });

test('the lock is there only when the browser says so', async () => {
    assert.equal(await (await lib(pc(async () => true))).deviceLockAvailable(), true);
    assert.equal(await (await lib(pc(async () => false))).deviceLockAvailable(), false);
    assert.equal(await (await lib(pc(async () => { throw new Error('no'); }))).deviceLockAvailable(), false);
    assert.equal(await (await lib({})).deviceLockAvailable(), false);
});

test('an older browser that cannot say it keeps the choice', async () => {
    assert.equal(await (await lib({ PublicKeyCredential: {} })).deviceLockAvailable(), true);
});

test('the first page starts with the choice that every device can do', () => {
    const page = fs.readFileSync(new URL('../../resources/js/Components/FirstStart/WhoStep.vue', import.meta.url), 'utf8');
    assert.match(page, /const way = ref\('pair'\)/);
    assert.match(page, /lock\.value\s*\?\s*\{ value: 'passkey'/);
});

test('a step of the first setup has one Back: the one of the page', () => {
    const dir = new URL('../../resources/js/Components/FirstStart/', import.meta.url);
    for (const f of ['WhoStep', 'WhereStep', 'PlacesStep', 'FindBoxStep', 'RestoreStep']) assert.doesNotMatch(fs.readFileSync(new URL(f + '.vue', dir), 'utf8'), /c_firststart\.back'/, f);
    const who = fs.readFileSync(new URL('WhoStep.vue', dir), 'utf8');
    const back = new Function('part', 'first', 'owned', 'busy', 'known', 'go', who.match(/function goBack\(\) \{[\s\S]*?\n\}/)[0] + 'return goBack();');
    const from = (part, first = 'yes', known = null) => { let to = null; const kept = back({ value: part }, { value: first }, { value: false }, { value: false }, { value: known }, (x) => { to = x; }); return [kept, to]; };
    assert.deepEqual(from('way'), [true, 'box']);
    assert.deepEqual(from('box'), [true, 'first']);
    assert.deepEqual(from('first'), [true, 'name']);
    assert.deepEqual(from('owned', 'no'), [true, 'first']);
    assert.deepEqual(from('name'), [false, null]);
    // A box that knows the person from a linked box asks "Are you …?" first.
    assert.deepEqual(from('name', 'yes', { name: 'Ann' }), [true, 'known']);
    assert.deepEqual(from('knownBox', 'yes', { name: 'Ann' }), [true, 'known']);
    assert.deepEqual(from('known', 'yes', { name: 'Ann' }), [false, null]);
    const run = fs.readFileSync(new URL('../../resources/js/Pages/Flows/Run.vue', import.meta.url), 'utf8');
    assert.match(run, /if \(insiders\[step\.value\?\.id\]\?\.\(\) === true\) \{ blip\(\); return \}\n    await nav\.back\(\)/);
});

test('a way out of the first setup is never locked while something runs', () => {
    for (const name of ['WhereStep', 'UsesStep']) {
        const page = fs.readFileSync(new URL(`../../resources/js/Components/FirstStart/${name}.vue`, import.meta.url), 'utf8');
        for (const button of page.match(/<button[^>]*@click="(?:skip|emit\('done', \{ skipped: true \}\)|emit\('cancel'\))"[^>]*>/g)) {
            assert.doesNotMatch(button, /:disabled/, `${name}: ${button}`);
        }
    }
});
