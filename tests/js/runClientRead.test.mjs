// W-0616: the data of a flow step is asked again when the box stopped for a moment.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createLoader } from './lib/sfcMount.mjs';
import { createRunClient } from '../../resources/js/flows/runClient.js';

const answer = (status, body = {}) => ({ ok: status < 400, status, json: async () => body });
function client(list) {
    const seen = [], waits = [];
    const c = createRunClient({ flow: 'first-start', fetcher: async (url, o) => {
        seen.push(o.method + ' ' + url);
        const a = list.shift();
        if (a instanceof Error) throw a;
        return a;
    }, wait: async (ms) => { waits.push(ms); } });
    return { c, seen, waits };
}

test('a step read goes on after a pause of the box', async () => {
    const { c, seen, waits } = client([answer(409), new TypeError('network'), answer(502), answer(200, { locales: [1] })]);
    assert.deepEqual(await c.read('language'), { locales: [1] });
    assert.equal(seen.length, 4);
    assert.deepEqual(waits, [2000, 4000, 8000]);
});

test('a refusal is final, and a pause without end gives its message', async () => {
    const no = client([answer(403, { message: 'Sign in first.' })]);
    await assert.rejects(no.c.read('who'), /Sign in first/);
    assert.equal(no.seen.length, 1);
    const off = client([answer(503), answer(503), answer(503), answer(503, { message: 'off' })]);
    await assert.rejects(off.c.read('who'), /off/);
});

test('a run that waits for a person opens the sign-in, one time, and only when the page gives the way', async () => {
    let opened = 0;
    const c = createRunClient({ flow: 'first-start', onSignIn: () => { opened++; }, fetcher: async () => answer(403, { message: 'Sign in first.' }) });
    await assert.rejects(c.next('theme'), /Sign in first/);
    assert.equal(opened, 1);
    const other = createRunClient({ flow: 'first-start', onSignIn: () => { opened++; }, fetcher: async () => answer(423, { message: 'other screen' }) });
    await assert.rejects(other.next('theme'), /other screen/);
    assert.equal(opened, 1);
});

test('a change is never sent twice', async () => {
    const { c, seen } = client([answer(502)]);
    await assert.rejects(c.next('language'));
    assert.equal(seen.length, 1);
});

test('the page that makes the first account does not take its own sign-in for one from another device', async () => {
    let end;
    let status = 200;
    const loader = createLoader({ stubs: { '@/lib/csrf': { csrfFetch: () => new Promise((ok) => { end = () => ok({ ok: status < 400, status, json: async () => ({}) }); }) }, '@/lib/tvFocus.js': { tvFocusOn: () => false } } });
    const { firstStartPost, ownAccount } = await loader.load('resources/js/Components/FirstStart/firstStartApi.js', { module: true });
    assert.equal(ownAccount(), false);
    const place = firstStartPost('where/search', {});
    assert.equal(ownAccount(), false, 'only the account counts');
    end();
    await place;
    status = 422;
    const refused = firstStartPost('who', {});
    assert.equal(ownAccount(), true, 'while the box makes the account');
    end();
    await assert.rejects(refused);
    assert.equal(ownAccount(), false, 'a refused account is no account');
    status = 200;
    const made = firstStartPost('who', {});
    end();
    await made;
    assert.equal(ownAccount(), true, 'an answer that comes late changes nothing');
    const page = readFileSync(new URL('../../resources/js/Pages/Flows/Run.vue', import.meta.url), 'utf8');
    assert.match(page, /if \(!ownAccount\(\)\) window\.location\.assign\('\/pair'\)/);
});
