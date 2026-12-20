// node --test tests/js/connection.test.mjs
//
// CONNECTION STATE AND FAILED SENDS IN THE FRAME (work row W-0928).
// lib/connection.js, Components/Frame/ConnectionLine.vue, Layouts/AppShellV2.vue.
// A network failure is stubbed: a send starts, the request gets no answer. Pins: the frame says
// "No connection." while offline; a failed send keeps the form values and Try again sends them again.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { SEND_HEADER, createConnection, isNetworkFailure } from '../../resources/js/lib/connection.js';

const read = rel => readFile(new URL('../../' + rel, import.meta.url), 'utf8');

/* A stand-in for the router and the network. `answer` decides what the network does with a send. */
function world({ online = true } = {}) {
    const states = [];
    const connection = createConnection(s => states.push(s), { online });
    const sent = [];
    const router = {
        /* What the real router does with a visit: start, the request, then the exception or the answer, then finish. */
        visit(url, options = {}) {
            const visit = { url: new URL(url, 'https://box.example.org'), method: 'get', data: {}, headers: {}, completed: false, ...options };
            connection.startVisit(visit);
            sent.push(visit);
            const config = { headers: { ...visit.headers } };
            if (router.network === 'down') {
                const taken = connection.failRequest({ message: 'Network Error', config }); // no response: the stubbed failure
                router.taken.push(taken);
                visit.onFinish?.(visit);
            } else if (router.network === 'refused') {
                connection.failRequest({ message: 'Server error', config, response: { status: 500 } });
                visit.onFinish?.(visit);
            } else {
                visit.completed = true;
                visit.onSuccess?.({ props: {} });
                visit.onFinish?.(visit);
            }
            connection.finishVisit(visit);
        },
        network: 'up', taken: [],
    };
    return { connection, router, sent, states, last: () => states[states.length - 1] ?? connection.state() };
}

test('the frame knows when the device has no connection', () => {
    const w = world();
    assert.deepEqual(w.connection.state(), { online: true, failed: null });
    w.connection.setOnline(false);
    assert.equal(w.last().online, false);
    w.connection.setOnline(false);
    assert.equal(w.states.length, 1, 'the same state is not told twice');
    w.connection.setOnline(true);
    assert.equal(w.last().online, true);
    // A device that starts with no connection says so from the first paint.
    assert.equal(world({ online: false }).connection.state().online, false);
});

test('a send that the network dropped keeps its values, and Try again sends them again', () => {
    const w = world();
    // The form of a page: its values, and what the form does when the send ends.
    const form = { title: 'Buy milk', notes: 'Two bottles', processing: true, saved: 0 };
    const values = { title: form.title, notes: form.notes };
    const options = { method: 'post', data: values, errorBag: 'task', onFinish: () => { form.processing = false; }, onSuccess: () => { form.saved++; } };

    w.router.network = 'down';
    w.router.visit('/workspace/tasks', options);
    assert.deepEqual(w.router.taken, [true], 'the frame took the failure');
    assert.deepEqual(w.last().failed, { url: 'https://box.example.org/workspace/tasks', method: 'post' });
    // The form is as the person left it: nothing was reset, and the send button is free again.
    assert.deepEqual([form.title, form.notes, form.processing, form.saved], ['Buy milk', 'Two bottles', false, 0]);

    // The connection is back. Try again sends the same address with the same values and the callbacks of the form.
    w.router.network = 'up';
    assert.equal(w.connection.retry(w.router), true);
    const again = w.sent[1];
    assert.equal(again.url.href, 'https://box.example.org/workspace/tasks');
    assert.equal(again.method, 'post');
    assert.equal(again.data, values, 'the same values, not a copy with something lost');
    assert.equal(again.errorBag, 'task');
    assert.equal(again.preserveState, true, 'the page keeps its state, so the form still shows the values');
    assert.equal(again.preserveScroll, true);
    assert.equal(form.saved, 1, 'the form heard that the send worked');
    assert.equal(w.last().failed, null, 'the line goes away');
    assert.equal(w.connection.retry(w.router), false, 'nothing is left to send again');
    assert.equal(w.sent.length, 2);
    // Each send has its own mark.
    assert.notEqual(w.sent[0].headers[SEND_HEADER], w.sent[1].headers[SEND_HEADER]);
});

test('Try again that fails again keeps the send', () => {
    const w = world();
    w.router.network = 'down';
    w.router.visit('/workspace/notes', { method: 'put', data: { body: 'Draft' } });
    assert.equal(w.connection.retry(w.router), true);
    assert.deepEqual(w.last().failed, { url: 'https://box.example.org/workspace/notes', method: 'put' });
    assert.equal(w.sent[1].data.body, 'Draft');
    // The person closes the line: the send is forgotten.
    w.connection.dismiss();
    assert.equal(w.last().failed, null);
    assert.equal(w.connection.retry(w.router), false);
});

test('a read, an answer with an error, and a request of another part are not failed sends', () => {
    const w = world();
    w.router.network = 'down';
    w.router.visit('/workspace/tasks');
    assert.equal(w.connection.state().failed, null, 'a page read belongs to the page progress line');
    w.router.network = 'refused';
    w.router.visit('/workspace/tasks', { method: 'post', data: {} });
    assert.equal(w.connection.state().failed, null, 'the node answered: the page shows its own error');
    // A failure with no mark (a poll, a request of another library) is not a send of the router.
    assert.equal(w.connection.failRequest({ message: 'Network Error', config: { headers: {} } }), false);
    assert.equal(w.connection.failRequest({ message: 'Network Error' }), false);
    assert.equal(isNetworkFailure({ message: 'Network Error' }), true);
    assert.equal(isNetworkFailure({ response: { status: 419 } }), false);
    assert.equal(isNetworkFailure(null), false);
    // A new send forgets an older failed one: the person sent again by hand.
    w.router.network = 'down';
    w.router.visit('/a', { method: 'post', data: { n: 1 } });
    assert.ok(w.connection.state().failed);
    w.router.network = 'up';
    w.router.visit('/b', { method: 'post', data: { n: 2 } });
    assert.equal(w.connection.state().failed, null);
});

test('the frame shows the line in every device mode, with plain words and Try again', async () => {
    const line = await read('resources/js/Components/Frame/ConnectionLine.vue');
    assert.match(line, /navigator\.onLine !== false/);
    assert.match(line, /window\.addEventListener\('online', goOnline\)/);
    assert.match(line, /window\.addEventListener\('offline', goOffline\)/);
    assert.match(line, /router\.on\('start', event => connection\.startVisit\(event\.detail\.visit\)\)/);
    assert.match(line, /if \(connection\.failRequest\(event\.detail\.exception\)\) event\.preventDefault\(\)/);
    assert.match(line, /<div v-if="!state\.online \|\| state\.failed" class="frame-connection" role="status" aria-live="polite"/);
    assert.match(line, /<p v-if="!state\.online"[^>]*>\{\{ t\('c_frame\.conn_offline'\) \}\}<\/p>/);
    assert.match(line, /@click="connection\.retry\(router\)">\{\{ t\('c_frame\.conn_retry'\) \}\}/);
    const en = JSON.parse(await read('resources/js/i18n/locales/en/c_frame.json'));
    assert.equal(en.conn_offline, 'No connection.');
    assert.equal(en.conn_retry, 'Try again');
    assert.match(en.conn_failed, /kept/);
    // The line is outside the part of the frame a lean page leaves out, and outside the one-notice slot.
    const shell = await read('resources/js/Layouts/AppShellV2.vue');
    const at = shell.indexOf('<ConnectionLine />');
    const slot = shell.indexOf('class="shell-banners frame-notice-slot"');
    assert.ok(at > 0 && at < slot);
    assert.ok(shell.lastIndexOf('<template v-if="!lean">', at) < shell.lastIndexOf('</template>', at), 'not inside the block a lean page leaves out');
});
