// Pin (W-0592): drafts follow the person. A ballot, a ranking and every kind of secret is never
// saved. While the person types, the text is saved at most once in five seconds.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { DENIED_PARTS, DENIED_WORDS, DRAFT_KINDS, SAVE_EVERY_MS, createDraft, draftDenied, draftKeyOk, nameDenied } from '../../resources/js/lib/drafts.js';

const ID = '0b9d4c1e-5a3f-4e7b-9c2d-1f6a8e0b7c55';

/** A fake server and a fake clock. Timers fire only when the test says so. */
function bench(answers = {}) {
    const calls = [];
    const timers = [];
    let clock = 0;
    const io = {
        now: () => clock,
        setTimer: (fn, ms) => { timers.push({ fn, ms, live: true }); return timers.length - 1; },
        clearTimer: id => { if (timers[id]) timers[id].live = false; },
        request: async (method, payload) => {
            calls.push({ method, payload });
            return answers[method] ? answers[method](payload) : { ok: true, status: 200, json: method === 'GET' ? { draft: null } : {} };
        },
    };
    const live = () => timers.filter(x => x.live);
    const fire = async () => { const next = live()[0]; next.live = false; next.fn(); await settle(); };
    const settle = async () => { for (let i = 0; i < 10; i++) await Promise.resolve(); };
    return { io, calls, live, fire, settle, tick: ms => { clock += ms; } };
}
const puts = b => b.calls.filter(c => c.method === 'PUT');

test('the page lists are the same as the server lists', () => {
    const php = readFileSync(new URL('../../app/Services/Drafts/DraftRules.php', import.meta.url), 'utf8');
    const list = name => JSON.parse(php.match(new RegExp(`const ${name} = (\\[[^\\]]*\\])`))[1].replace(/'/g, '"'));
    assert.deepEqual(DRAFT_KINDS, list('KINDS'));
    assert.deepEqual(DENIED_PARTS, list('DENIED_PARTS'));
    assert.deepEqual(DENIED_WORDS, list('DENIED_WORDS'));
});

test('a ballot, a ranking, a vote and every kind of secret is refused', () => {
    for (const name of ['ballot', 'ranking', 'rank', 'vote', 'password', 'passkey', 'pin', 'key', 'token', 'secret', 'credential']) {
        assert.equal(nameDenied(name), true, name);
        assert.equal(draftKeyOk(`${name}:new`), false, `${name}:new`);
        assert.equal(draftKeyOk(`message:${name}`), false, `message:${name}`);
        assert.equal(draftDenied('post:new', { [name]: 'x' }), true, `field ${name}`);
    }
    for (const name of ['apiKey', 'api_key', 'PIN', 'pass_word', 'access-token', 'ballotRanking', 'client_secret', 'my.votes']) {
        assert.equal(nameDenied(name), true, name);
    }
    // Plain words that only look close are not refused.
    for (const name of ['opinion', 'keyboard', 'monkey', 'subject', 'to', 'audience', ID]) {
        assert.equal(nameDenied(name), false, name);
    }
    assert.equal(draftKeyOk(`message:${ID}`), true);
    assert.equal(draftKeyOk('post:new'), true);
    assert.equal(draftKeyOk(`mail:reply:${ID}`), true);
    assert.equal(draftKeyOk('recipe:new'), false, 'a kind that is not in the list');
    assert.equal(draftKeyOk('note:0b9d4c1e-5a3f-4e7b-9c2d-1f6a8e0b7c55'), true, 'the edit of a note is a draft (W-0589)');
    assert.equal(draftKeyOk('post'), false, 'a key needs a target');
});

test('a refused kind is never read, saved or removed', async () => {
    for (const key of ['ballot:new', 'vote:election', `message:password`, 'mail:token', 'post:pin']) {
        const b = bench();
        const d = createDraft(key, b.io);
        assert.equal(d.allowed, false);
        assert.equal(await d.load(), null);
        assert.equal(d.change('1, 2, 3'), false);
        await d.flush();
        await d.clear();
        assert.equal(b.live().length, 0);
        assert.equal(b.calls.length, 0, key);
    }
});

test('a refused field stops the save of a good key', async () => {
    const b = bench();
    const d = createDraft('mail:new', b.io);
    assert.equal(d.change('hello', { to: 'a@example.test' }), true);
    assert.equal(d.change('hello', { to: 'a@example.test', password: 'x' }), false);
    await d.flush();
    assert.equal(b.calls.length, 0);
});

test('typing is saved at most once in five seconds, with the newest text', async () => {
    const b = bench();
    const d = createDraft(`message:${ID}`, b.io);
    for (const text of ['h', 'he', 'hel', 'hell', 'hello']) { d.change(text); b.tick(200); }
    assert.equal(b.live().length, 1, 'one timer for many keys pressed');
    assert.equal(b.live()[0].ms, SAVE_EVERY_MS);
    assert.equal(b.calls.length, 0, 'nothing is sent before the wait is over');
    await b.fire();
    assert.deepEqual(puts(b).map(c => c.payload), [{ key: `message:${ID}`, text: 'hello', fields: {} }]);

    // More typing starts a new wait of the same length. The same text again sends nothing.
    d.change('hello');
    assert.equal(b.live().length, 0);
    d.change('hello there');
    d.change('hello there!');
    assert.equal(b.live().length, 1);
    assert.equal(b.live()[0].ms, SAVE_EVERY_MS);
    await b.fire();
    assert.equal(puts(b).length, 2);
});

test('leaving the field saves once, and a send removes the draft', async () => {
    const b = bench();
    const d = createDraft('post:new', b.io);
    d.change('a post', { audience: 'me:' });
    await d.flush();
    assert.equal(puts(b).length, 1);
    assert.equal(b.live().length, 0, 'the waiting save is cancelled');
    await d.flush();
    assert.equal(puts(b).length, 1, 'a second leave with no change sends nothing');

    d.change('a post, longer', { audience: 'me:' });
    await d.clear();
    assert.equal(b.live().length, 0);
    assert.equal(puts(b).length, 1, 'the text that was sent is not saved again');
    assert.deepEqual(b.calls.at(-1), { method: 'DELETE', payload: { key: 'post:new' } });
});

test('an empty field saves nothing, and emptying a saved draft removes it', async () => {
    const b = bench();
    const d = createDraft('post:new', b.io);
    d.change('   ');
    await d.flush();
    assert.equal(b.calls.length, 0);
    d.change('text');
    await d.flush();
    d.change('');
    await d.flush();
    assert.deepEqual(b.calls.map(c => c.method), ['PUT', 'DELETE']);
});

test('a loaded draft is given back and is not saved again unchanged', async () => {
    const b = bench({ GET: () => ({ ok: true, status: 200, json: { draft: { key: 'mail:new', text: 'body', fields: { to: 'a@example.test', subject: 'Hi' } } } }) });
    const d = createDraft('mail:new', b.io);
    assert.deepEqual(await d.load(), { text: 'body', fields: { to: 'a@example.test', subject: 'Hi' } });
    d.change('body', { to: 'a@example.test', subject: 'Hi' });
    await d.flush();
    assert.equal(puts(b).length, 0);
});

test('a failed save waits longer, and a refusal by the server stops the draft', async () => {
    const down = bench({ PUT: () => ({ ok: false, status: 503, json: null }) });
    const d = createDraft('post:new', down.io);
    d.change('text');
    await down.fire();
    assert.equal(puts(down).length, 1);
    assert.equal(down.live().length, 1, 'the text is tried again');
    assert.ok(down.live()[0].ms > SAVE_EVERY_MS, 'after a longer wait');

    const refused = bench({ PUT: () => ({ ok: false, status: 422, json: { denied: true } }) });
    const r = createDraft('post:new', refused.io);
    r.change('text');
    await r.flush();
    assert.equal(r.allowed, false);
    r.change('more text');
    await r.flush();
    assert.equal(puts(refused).length, 1);
});
