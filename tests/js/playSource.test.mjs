// node --experimental-vm-modules --test tests/js/playSource.test.mjs
//
// W-0745: where the player of the media page reads a video from. A file the browser plays uses the
// browser player directly. A file it cannot decode (AVI, WMV, AC3 sound) waits for the copy of the
// media worker and then plays the copy in the same player, which has a full screen control.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { askMain, askPlay, knownDirect, liveSrc, playChoice, POLL_MAX_MS, POLL_MIN_MS } from '../../resources/js/lib/playSource.js';

const direct = (item) => `/workspace/media/stream?path=${encodeURIComponent(item.path)}`;

test('a file the browser plays uses the browser player and asks nothing more', () => {
    const item = { path: 'talk.mp4', play: 'direct' };
    assert.equal(knownDirect(item), true);
    assert.deepEqual(playChoice({ mode: 'direct' }, item, direct), { src: direct(item), state: null, poll: 0 });
    // With no answer from the node the file is tried directly, as before.
    assert.deepEqual(playChoice(null, item, direct), { src: direct(item), state: null, poll: 0 });
});

test('a file the browser cannot decode waits for the copy and then plays the copy', () => {
    for (const path of ['film.avi', 'clip.wmv', 'dvd.mp4']) {
        const item = { path, play: 'convert' };
        assert.equal(knownDirect(item), false, path);
        const wait = playChoice({ mode: 'wait', job: { state: 'running', progress: { step_seconds: 20 } } }, item, direct);
        assert.equal(wait.src, '', `${path}: nothing plays before the copy is made`);
        assert.equal(wait.state.mode, 'wait');
        assert.equal(wait.poll, 10000);
        const copy = playChoice({ mode: 'copy', src: '/workspace/media/play/copy/abc' }, item, direct);
        assert.deepEqual(copy, { src: '/workspace/media/play/copy/abc', state: null, poll: 0 });
    }
    // The pace of the question stays inside its bounds.
    assert.equal(playChoice({ mode: 'wait', job: { progress: { step_seconds: 0.1 } } }, {}, direct).poll, POLL_MIN_MS);
    assert.equal(playChoice({ mode: 'wait', job: { progress: { step_seconds: 9999 } } }, {}, direct).poll, POLL_MAX_MS);
    // A worker that is off is said, and nothing plays.
    const off = playChoice({ mode: 'needs_worker', message: 'off' }, {}, direct);
    assert.deepEqual([off.src, off.state.mode, off.poll], ['', 'needs_worker', 0]);
});

test('the question goes to the node once with the path', async () => {
    const sent = [];
    const send = async (url, init) => { sent.push([url, JSON.parse(init.body)]); return { json: async () => ({ mode: 'wait' }) }; };
    assert.deepEqual(await askPlay(send, 'film.avi'), { mode: 'wait' });
    assert.deepEqual(await askPlay(send, 'film.avi', true), { mode: 'wait' });
    assert.deepEqual(sent, [['/workspace/media/play', { path: 'film.avi' }], ['/workspace/media/play', { path: 'film.avi', again: true }]]);
    assert.equal(await askPlay(async () => { throw new Error('down'); }, 'x.avi'), null);
});

test('the media player reads the choice and offers full screen', async () => {
    const player = await readFile(new URL('../../resources/js/Components/Jarvis/Player.vue', import.meta.url), 'utf8');
    assert.match(player, /import \{ askMain, askPlay, knownDirect, playChoice, liveSrc \} from '@\/lib\/playSource'/);
    assert.match(player, /playChoice\(out, item, mediaSrc\)/);
    assert.match(player, /requestFullscreen\?\.\(\)/);
});

test('a film that is changed while it plays starts at once and takes a start time', async () => {
    const pick = playChoice({ mode: 'live', src: '/workspace/media/play/live?path=a.mkv', seconds: 5400.5 }, { path: 'a.mkv' }, direct);
    assert.deepEqual(pick, { src: '/workspace/media/play/live?path=a.mkv', state: null, poll: 0, live: 5400.5 });
    assert.equal(liveSrc(pick.src), pick.src);
    assert.equal(liveSrc(pick.src, 61.9), '/workspace/media/play/live?path=a.mkv&at=61');
    assert.equal(liveSrc('https://main/sound/out/x', 5), 'https://main/sound/out/x?at=5');
    // The main box says whether it changes the film. A plain film has no "live".
    const send = answer => async (url, o) => { assert.equal(JSON.parse(o.body).path, 'F/a.avi'); return { ok: true, json: async () => answer }; };
    assert.equal((await askMain(send({ address: 'https://main/x', live: 90 }), { path: 'main:F/a.avi' })).live, 90);
    assert.equal('live' in (await askMain(send({ address: 'https://main/x' }), { path: 'main:F/a.avi' })), false);
    assert.equal(await askMain(async () => ({ ok: false }), { path: 'main:F/a.avi' }), null);
});
