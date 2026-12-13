// node --test tests/js/playPosition.test.mjs
//
// THE PLAYER POSITION FOLLOWS THE PERSON (lib/playPosition.js, W-0594). Behavioural pins: the
// player saves at most once in 15 seconds while it plays and once on pause, stop and page leave,
// the resume offer is made only for an item that was begun and not finished, only the named
// fields leave the player, and a device with nobody signed in keeps a short list of its own.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { MAX_LOCAL, MIN_LENGTH, SAVE_EVERY_MS, clockText, dropLocal, isFinished, keepLocal, localContinue, readLocal, resumeOffer, saveBody, saveGate, tracked } from '../../resources/js/lib/playPosition.js';

const film = { path: 'Films/One.mp4', kind: 'video', name: 'One.mp4', dir: false };
const store = () => { const m = new Map(); return { getItem: k => (m.has(k) ? m.get(k) : null), setItem: (k, v) => m.set(k, String(v)) }; };

test('while an item plays, one save goes out in 15 seconds', () => {
    assert.equal(SAVE_EVERY_MS, 15000);
    const gate = saveGate(1000);
    let sent = 0;
    // The player reports the time four times a second for one minute.
    for (let at = 1000; at <= 61000; at += 250) {
        if (gate.wanted('tick', (at - 1000) / 1000, at)) { gate.sent('tick', (at - 1000) / 1000, at); sent++; }
    }
    assert.equal(sent, 4);
    // The first save waits 15 seconds too.
    const fresh = saveGate(0);
    assert.equal(fresh.wanted('tick', 14, 14999), false);
    assert.equal(fresh.wanted('tick', 15, 15000), true);
});

test('pause, stop and page leave save at once, and the same place is not sent twice', () => {
    const gate = saveGate(0);
    gate.sent('tick', 30, 30000);
    for (const event of ['pause', 'stop', 'leave']) assert.equal(gate.wanted(event, 31, 30100), true, event);
    gate.sent('pause', 31, 30100);
    // The page closes right after the pause, at the same place.
    assert.equal(gate.wanted('leave', 31, 30200), false);
    assert.equal(gate.wanted('stop', 31.4, 30200), false);
    // The person went on and paused later.
    assert.equal(gate.wanted('pause', 50, 30300), true);
    // The end of the item is always sent.
    gate.sent('pause', 600, 40000);
    assert.equal(gate.wanted('ended', 600, 40001), true);
});

test('the resume offer is for an item that was begun and not finished', () => {
    assert.deepEqual(resumeOffer({ position: 3725, length: 7200, finished: false }), { position: 3725, length: 7200, text: '1:02:05' });
    assert.equal(resumeOffer({ position: 754, length: null, finished: false }).text, '12:34');
    assert.equal(resumeOffer(null), null);
    assert.equal(resumeOffer({ position: 3725, length: 7200, finished: true }), null);
    // The person only just began.
    assert.equal(resumeOffer({ position: 9, length: 7200, finished: false }), null);
    // The last part of the item counts as finished, also when only the player knows the length.
    assert.equal(resumeOffer({ position: 6900, length: 7200, finished: false }), null);
    assert.equal(resumeOffer({ position: 6900, length: null, finished: false }, 7200), null);
    assert.equal(isFinished(6839, 7200), false);
    assert.equal(isFinished(6840, 7200), true);
    assert.equal(isFinished(100, 0), false);
});

test('only a film or a long sound file is kept, and only the named fields leave the player', () => {
    assert.equal(tracked(film), true);
    assert.equal(tracked({ path: 'a.jpg', kind: 'image' }), false);
    assert.equal(tracked({ path: 'Films', kind: 'folder', dir: true }), false);
    assert.equal(tracked(null), false);
    assert.equal(saveBody({ path: 'a.jpg', kind: 'image' }, 5, 0, 'tick'), null);
    // A short song is not kept.
    assert.equal(saveBody({ path: 'song.mp3', kind: 'audio', name: 'song.mp3' }, 60, MIN_LENGTH - 1, 'pause'), null);
    const body = saveBody({ ...film, token: 'never', note: 'never', art: 'x.jpg' }, 61.9, 7200.4, 'pause');
    assert.deepEqual(body, { path: 'Films/One.mp4', kind: 'video', name: 'One.mp4', position: 61, length: 7200, event: 'pause' });
    // The length is not known yet: the save still goes out.
    assert.equal(saveBody(film, 20, 0, 'tick').length, null);
});

test('a device with nobody signed in keeps a short list of its own', () => {
    const s = store();
    keepLocal(s, saveBody(film, 600, 7200, 'pause'), 1);
    assert.equal(resumeOffer(readLocal(s, film.path)).text, '10:00');
    assert.equal(readLocal(s, 'Films/Other.mp4'), null);
    // A finished item is kept as finished and is not offered.
    keepLocal(s, saveBody({ ...film, path: 'Films/Two.mp4' }, 7190, 7200, 'pause'), 2);
    assert.equal(readLocal(s, 'Films/Two.mp4').finished, true);
    assert.deepEqual(localContinue(s).map(r => r.path), [film.path]);
    keepLocal(s, saveBody(film, 700, 7200, 'ended'), 3);
    assert.deepEqual(localContinue(s), []);
    // The list stays short and the latest item is first.
    for (let i = 0; i < MAX_LOCAL + 20; i++) keepLocal(s, saveBody({ ...film, path: `Films/${i}.mp4` }, 100, 7200, 'tick'), i);
    assert.equal(JSON.parse(s.getItem('plf_positions')).length, MAX_LOCAL);
    assert.equal(localContinue(s)[0].path, `Films/${MAX_LOCAL + 19}.mp4`);
    dropLocal(s, `Films/${MAX_LOCAL + 19}.mp4`);
    assert.equal(readLocal(s, `Films/${MAX_LOCAL + 19}.mp4`), null);
    // A browser that keeps nothing gives no offer and no error.
    assert.equal(readLocal(null, film.path), null);
    keepLocal(null, saveBody(film, 600, 7200, 'pause'), 1);
});

test('the time reads as a person says it', () => {
    assert.equal(clockText(0), '0:00');
    assert.equal(clockText(307.9), '5:07');
    assert.equal(clockText(3907), '1:05:07');
    assert.equal(clockText(-4), '0:00');
});

test('the player uses these rules and holds its saves while the offer waits', async () => {
    const vue = await readFile(new URL('../../resources/js/Components/Jarvis/Player.vue', import.meta.url), 'utf8');
    assert.match(vue, /if \(held \|\| !last\) return;/);
    assert.match(vue, /gate\.wanted\(event, last\.position, at\)/);
    for (const event of ['tick', 'pause', 'stop', 'leave', 'ended']) assert.ok(vue.includes(`keep('${event}'`), event);
    assert.match(vue, /plf_resume/);
    assert.match(vue, /plf_start_again/);
    // With nobody signed in the position stays on the device.
    const lib = await readFile(new URL('../../resources/js/lib/player.js', import.meta.url), 'utf8');
    assert.match(lib, /if \(!signedIn\) \{ keepLocal\(localStore\(\), body, Date\.now\(\)\); return true; \}/);
});
