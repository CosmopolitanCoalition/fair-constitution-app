// node --test tests/js/notifierJoin.test.mjs
//
// Lane notifier-join (lib/notifierJoin.js). Behavioural pins: a display plays the notice sound of a
// new alert once, an old alert plays nothing, the played ids survive a page change in the tab's
// storage, and the busy report names only a call or a dictation.
import assert from 'node:assert/strict';
import test from 'node:test';
import { SOUND_WINDOW_MS, busyBody, loadPlayed, savePlayed, soundsToPlay } from '../../resources/js/lib/notifierJoin.js';

const now = Date.parse('2027-01-04T12:00:00Z');
const at = ms => new Date(now - ms).toISOString();

test('a new alert with a sound plays once', () => {
    const played = new Set();
    const alerts = [{ id: 'a', sound: 'notice', at: at(1000) }, { id: 'b', sound: null, at: at(1000) }];
    assert.deepEqual(soundsToPlay(alerts, played, now), ['notice']);
    assert.deepEqual(soundsToPlay(alerts, played, now), [], 'The same alert does not play again.');
});

test('an alert older than the window plays nothing and is not asked again', () => {
    const played = new Set();
    assert.deepEqual(soundsToPlay([{ id: 'old', sound: 'notice', at: at(SOUND_WINDOW_MS + 1) }], played, now), []);
    assert.ok(played.has('old'));
    assert.deepEqual(soundsToPlay([{ id: 'odd', sound: 'notice', at: 'not a time' }], played, now), []);
});

test('the played ids are kept in the tab storage, at most fifty', () => {
    const store = new Map();
    const storage = { getItem: k => store.get(k) ?? null, setItem: (k, v) => store.set(k, v) };
    const played = new Set(Array.from({ length: 60 }, (_, i) => `id${i}`));
    savePlayed(played, storage);
    const back = loadPlayed(storage);
    assert.equal(back.size, 50);
    assert.ok(back.has('id59'));
    assert.equal(loadPlayed({ getItem: () => '{bad' }).size, 0);
});

test('the busy report names a call or a dictation only', () => {
    assert.deepEqual(busyBody('call', 1), { kind: 'call', on: true });
    assert.deepEqual(busyBody('dictation', false), { kind: 'dictation', on: false });
    assert.equal(busyBody('meeting', true), null);
});
