// node --test tests/js/setupSubmit.test.mjs
//
// Setup flow wave V1 (W-0768): the save helper of the setup step pages. Checks that:
//   - the rehearsal posts to the check address, goes on to next_url and never reloads;
//   - the real flow posts to the one real save address and follows the server answer;
//   - a failed answer gives the first validation message;
//   - keys that hold 'password' are dropped from the answers kept for notes;
//   - after a save the rehearsal always goes on to next_url, whatever 'to' and 'reload' say;
//   - the composable sends every save through this helper and keeps the prop contract.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';
import * as Vue from 'vue';
import { afterSave, firstError, redactAnswers, submitStep } from '../../resources/js/lib/setupSubmit.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(path.join(root, rel), 'utf8');

const setup = (mode) => ({
    mode,
    step: 'S1.3',
    save_url: '/api/setup/step/S1.3',
    check_url: '/api/setup/rehearsal/check/S1.3',
    next_url: '/setup/rehearsal/S1.4?variant=owner_full',
    back_url: null,
});

function fake(status, json) {
    const calls = [];
    const fetcher = async (url, options) => {
        calls.push({ url, options });
        return { ok: status >= 200 && status < 300, status, json: async () => json };
    };
    return { calls, fetcher };
}

test('the rehearsal posts to the check address and never reloads', async () => {
    const { calls, fetcher } = fake(200, { ok: true, rehearsal: true, next: '/elsewhere', reload: true });
    const out = await submitStep({ setup: setup('rehearsal'), body: { name: 'Sam' }, fetcher });
    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, '/api/setup/rehearsal/check/S1.3');
    assert.equal(calls[0].options.method, 'POST');
    assert.deepEqual(JSON.parse(calls[0].options.body), { name: 'Sam' });
    assert.equal(out.ok, true);
    assert.equal(out.next, '/setup/rehearsal/S1.4?variant=owner_full');
    assert.equal(out.reload, false);
});

test('the real flow posts to the one save address and follows the answer', async () => {
    const { calls, fetcher } = fake(200, { ok: true, next: '/workspace', reload: true });
    for (const mode of ['real', 'again']) {
        const out = await submitStep({ setup: setup(mode), body: { name: 'Sam' }, fetcher });
        assert.equal(out.ok, true);
        assert.equal(out.next, '/workspace');
        assert.equal(out.reload, true);
    }
    assert.deepEqual(calls.map((c) => c.url), ['/api/setup/step/S1.3', '/api/setup/step/S1.3']);
});

test('a refused answer gives the first validation message, then the error', async () => {
    const { fetcher } = fake(422, { message: 'The given data was invalid.', errors: { email: ['The email field is required.'], name: ['x'] } });
    const out = await submitStep({ setup: setup('rehearsal'), body: {}, fetcher });
    assert.equal(out.ok, false);
    assert.equal(out.status, 422);
    assert.equal(firstError(out), 'The email field is required.');
    const locked = await submitStep({ setup: setup('real'), body: {}, fetcher: fake(409, { error: 'This is set once. It cannot change here.' }).fetcher });
    assert.equal(firstError(locked), 'This is set once. It cannot change here.');
    assert.equal(firstError({ message: 'Only a message' }), 'Only a message');
    assert.equal(firstError({}), null);
});

test('a network failure is a failed result, not a throw', async () => {
    const out = await submitStep({ setup: setup('real'), body: {}, fetcher: async () => { throw new Error('offline'); } });
    assert.equal(out.ok, false);
    assert.equal(out.status, 0);
    assert.equal(out.error, 'offline');
});

test('keys that hold password are dropped', () => {
    assert.deepEqual(
        redactAnswers({ name: 'Sam', password: 'a', password_confirmation: 'b', newPassword: 'c', email: 'sam@example.org' }),
        { name: 'Sam', email: 'sam@example.org' },
    );
    assert.deepEqual(redactAnswers(null), {});
});

test('after a save the rehearsal goes on to next_url, whatever to and reload say', () => {
    const ok = { ok: true, next: '/elsewhere', reload: true };
    assert.deepEqual(afterSave(setup('rehearsal'), ok, { to: '/workspace', reload: true }),
        { how: 'visit', url: '/setup/rehearsal/S1.4?variant=owner_full' });
    assert.deepEqual(afterSave({ ...setup('rehearsal'), next_url: null }, ok, { to: '/workspace' }), { how: 'stay', url: null });
    assert.deepEqual(afterSave(setup('rehearsal'), { ok: false }, {}), { how: 'stay', url: null });
});

test('after a real save the page follows to, then the answer, then next_url', () => {
    assert.deepEqual(afterSave(setup('real'), { ok: true, next: '/setup/walk/S1.4', reload: false }, { to: '/workspace' }),
        { how: 'visit', url: '/workspace' });
    assert.deepEqual(afterSave(setup('real'), { ok: true, next: '/setup/walk/S1.4', reload: false }, {}),
        { how: 'visit', url: '/setup/walk/S1.4' });
    assert.deepEqual(afterSave(setup('again'), { ok: true, next: null, reload: true }, {}),
        { how: 'assign', url: '/setup/rehearsal/S1.4?variant=owner_full' });
    assert.deepEqual(afterSave(setup('real'), { ok: true, next: '/workspace', reload: false }, { reload: true }),
        { how: 'assign', url: '/workspace' });
    assert.deepEqual(afterSave({ ...setup('real'), next_url: null }, { ok: true, next: null }, {}), { how: 'stay', url: null });
});

test('a real save that asks for a reload with no address reloads the page', () => {
    const none = { ...setup('real'), next_url: null };
    assert.deepEqual(afterSave(none, { ok: true, next: null, reload: true }, {}), { how: 'reload', url: null });
    assert.deepEqual(afterSave(none, { ok: true, next: null, reload: false }, { reload: true }), { how: 'reload', url: null });
    assert.deepEqual(afterSave({ ...setup('again'), next_url: null }, { ok: true, next: null, reload: true }, {}), { how: 'reload', url: null });
    // The rehearsal never reloads, and a failed save stays.
    assert.deepEqual(afterSave({ ...setup('rehearsal'), next_url: null }, { ok: true, reload: true }, { reload: true }), { how: 'stay', url: null });
    assert.deepEqual(afterSave(none, { ok: false, reload: true }, { reload: true }), { how: 'stay', url: null });
});

/** Loads the composable with stub modules: Vue, a router that records visits, and a fake csrfFetch. */
async function loadComposable(answer) {
    const calls = { fetch: [], visit: [], assign: [], reload: 0, events: [] };
    const window = {
        location: { assign: (url) => calls.assign.push(url), reload: () => { calls.reload++; } },
        dispatchEvent: (event) => calls.events.push(event),
    };
    class CustomEvent { constructor(type, init) { this.type = type; this.detail = init?.detail; } }
    const context = vm.createContext({ console, window, CustomEvent });
    const mod = new vm.SourceTextModule(read('resources/js/composables/useSetupSubmit.js'), { context });
    await mod.link(async (name) => {
        const values = name === 'vue' ? Vue
            : name === '@inertiajs/vue3' ? { router: { visit: (url) => calls.visit.push(url) } }
            : name === '@/lib/csrf' ? { csrfFetch: async (url, options) => { calls.fetch.push({ url, options }); return answer(url); } }
            : name === '@/lib/setupSubmit' ? await import('../../resources/js/lib/setupSubmit.js')
            : {};
        return new vm.SyntheticModule(Object.keys(values), function () {
            for (const [k, v] of Object.entries(values)) this.setExport(k, v);
        }, { context });
    });
    await mod.evaluate();
    return { useSetupSubmit: mod.namespace.useSetupSubmit, calls };
}

const reply = (status, json) => () => ({ ok: status >= 200 && status < 300, status, json: async () => json });

test('useSetupSubmit: a real save with reload and no address reloads the page', async () => {
    const { useSetupSubmit, calls } = await loadComposable(reply(200, { ok: true, next: null, reload: true }));
    const { busy, error, send } = useSetupSubmit(() => ({ ...setup('real'), next_url: null }));
    const out = await send({ locale: 'fr' });
    assert.equal(out.ok, true);
    assert.equal(calls.reload, 1);
    assert.deepEqual(calls.assign, []);
    assert.deepEqual(calls.visit, []);
    assert.equal(calls.fetch[0].url, '/api/setup/step/S1.3');
    assert.equal(busy.value, false);
    assert.equal(error.value, null);
});

test('useSetupSubmit: a real save follows the answer, and a refused save keeps the messages', async () => {
    let { useSetupSubmit, calls } = await loadComposable(reply(200, { ok: true, next: '/setup/walk/S1.4', reload: false }));
    await useSetupSubmit(() => setup('real')).send({ name: 'Sam' });
    assert.deepEqual(calls.visit, ['/setup/walk/S1.4']);
    assert.equal(calls.reload, 0);

    ({ useSetupSubmit, calls } = await loadComposable(reply(200, { ok: true, next: '/workspace', reload: true })));
    await useSetupSubmit(() => setup('real')).send({ name: 'Sam' });
    assert.deepEqual(calls.assign, ['/workspace']);

    ({ useSetupSubmit, calls } = await loadComposable(reply(422, { errors: { name: ['The name field is required.'] } })));
    const refused = useSetupSubmit(() => setup('real'));
    const out = await refused.send({});
    assert.equal(out.ok, false);
    assert.equal(refused.error.value, 'The name field is required.');
    assert.deepEqual(refused.errors.value, { name: ['The name field is required.'] });
    assert.equal(calls.reload + calls.visit.length + calls.assign.length, 0);
});

test('useSetupSubmit: the rehearsal checks, tells the notes, never reloads and goes on', async () => {
    const { useSetupSubmit, calls } = await loadComposable(reply(200, { ok: true, rehearsal: true, reload: true }));
    await useSetupSubmit(() => setup('rehearsal')).send({ name: 'Sam', password: 'secret' }, { reload: true, to: '/workspace' });
    assert.equal(calls.fetch[0].url, '/api/setup/rehearsal/check/S1.3');
    assert.equal(calls.reload, 0);
    assert.deepEqual(calls.assign, []);
    assert.deepEqual(calls.visit, ['/setup/rehearsal/S1.4?variant=owner_full']);
    assert.equal(calls.events.length, 1);
    assert.equal(calls.events[0].type, 'setup:answered');
    assert.deepEqual(JSON.parse(JSON.stringify(calls.events[0].detail)), { step: 'S1.3', body: { name: 'Sam' } });
});

test('the composable sends through the helper and keeps the rehearsal rules', () => {
    const source = read('resources/js/composables/useSetupSubmit.js');
    assert.match(source, /from '@\/lib\/csrf'/);
    assert.match(source, /submitStep\(/);
    assert.match(source, /'setup:answered'/);
    assert.match(source, /redactAnswers\(body\)/);
    assert.match(source, /window\.location\.assign/);
    // The composable reads where to go from afterSave only, so the rehearsal rule holds there too.
    assert.match(source, /afterSave\(setup, result, \{ reload, to \}\)/);
    assert.doesNotMatch(source, /to \?\? result\.next/);
    assert.doesNotMatch(source, /usePage|isSecureContext|localStorage|navigator\./);
    // The helper itself has no imports, so it runs here and in the page alike.
    assert.doesNotMatch(read('resources/js/lib/setupSubmit.js'), /^\s*import /m);
    assert.doesNotMatch(read('resources/js/lib/setupFlow.js'), /^\s*import /m);
});
