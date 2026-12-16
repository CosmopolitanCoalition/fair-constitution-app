// node --test tests/js/setupSubmit.test.mjs
//
// Setup flow wave V1 (W-0768): the save helper of the setup step pages. Checks that:
//   - the rehearsal posts to the check address, goes on to next_url and never reloads;
//   - the real flow posts to the one real save address and follows the server answer;
//   - a failed answer gives the first validation message;
//   - keys that hold 'password' are dropped from the answers kept for notes;
//   - the composable sends every save through this helper and keeps the prop contract.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { firstError, redactAnswers, submitStep } from '../../resources/js/lib/setupSubmit.js';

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

test('the composable sends through the helper and keeps the rehearsal rules', () => {
    const source = read('resources/js/composables/useSetupSubmit.js');
    assert.match(source, /from '@\/lib\/csrf'/);
    assert.match(source, /submitStep\(/);
    assert.match(source, /'setup:answered'/);
    assert.match(source, /redactAnswers\(body\)/);
    assert.match(source, /window\.location\.assign/);
    assert.doesNotMatch(source, /usePage|isSecureContext|localStorage|navigator\./);
    // The helper itself has no imports, so it runs here and in the page alike.
    assert.doesNotMatch(read('resources/js/lib/setupSubmit.js'), /^\s*import /m);
    assert.doesNotMatch(read('resources/js/lib/setupFlow.js'), /^\s*import /m);
});
