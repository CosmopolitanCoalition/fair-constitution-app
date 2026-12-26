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

test('a way out of the first setup is never locked while something runs', () => {
    for (const name of ['WhereStep', 'UsesStep']) {
        const page = fs.readFileSync(new URL(`../../resources/js/Components/FirstStart/${name}.vue`, import.meta.url), 'utf8');
        for (const button of page.match(/<button[^>]*@click="(?:skip|emit\('done', \{ skipped: true \}\)|emit\('cancel'\))"[^>]*>/g)) {
            assert.doesNotMatch(button, /:disabled/, `${name}: ${button}`);
        }
    }
});
