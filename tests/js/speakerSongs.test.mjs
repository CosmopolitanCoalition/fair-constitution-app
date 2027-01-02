// Songs of the Music page on a speaker of the house: they go as one list, a skip is a skip, and the screen follows the speaker.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { build } from 'esbuild';

const store = () => { const m = new Map(); return { getItem: k => m.get(k) ?? null, setItem: (k, v) => m.set(k, String(v)), removeItem: k => m.delete(k) }; };
globalThis.localStorage = store(); globalThis.sessionStorage = store();
const out = await build({ stdin: { contents: "export * from '@/lib/player'; export { queueItems } from '@/lib/musicQueue.js';", resolveDir: process.cwd() }, bundle: true, write: false, format: 'esm', platform: 'neutral', external: [], alias: { '@': './resources/js' }, mainFields: ['module', 'main'],
    plugins: [{ name: 'csrf', setup(b) { b.onLoad({ filter: /lib[\\/]csrf\.js$/ }, () => ({ contents: 'export const csrfFetch = (...a) => globalThis.fetch(...a);' })); } }], define: { 'process.env.NODE_ENV': '"production"', __VUE_OPTIONS_API__: 'false', __VUE_PROD_DEVTOOLS__: 'false', __VUE_PROD_HYDRATION_MISMATCH_DETAILS__: 'false' } });
const { player, playOnSpeaker, loadNow, setOutput, onSpeaker, queueItems } = await import(`data:text/javascript;base64,${Buffer.from(out.outputFiles[0].text).toString('base64')}`);

test('the songs go once, the next song is a skip, and the screen follows the speaker', async () => {
    const calls = [];
    let now = { state: 'playing', title: 'One' };
    globalThis.fetch = async (url, o = {}) => {
        const body = o.body ? JSON.parse(o.body) : null;
        if (o.method) calls.push([url, body]);
        const j = url.endsWith('/output') ? { connected: true, speakers: [], choices: { output: body.speaker, outputName: 'Den' } } : url.endsWith('/now') ? { output: 'device:x', speaker: now } : { ok: true, sent: body?.tracks?.length };
        return { ok: true, json: async () => j };
    };
    assert.equal(await setOutput('device:x'), '');
    assert.equal(onSpeaker(), true);
    player.list = queueItems([{ id: 'a', title: 'Zero', src: '/a' }, { id: 'b', title: 'One', src: '/b' }, { id: 'c', title: 'Two', src: '/c' }, { id: 'd', title: 'Three', src: '/d' }]);
    player.item = player.list[1];
    calls.length = 0;
    assert.equal(await playOnSpeaker(player.item), '');
    assert.deepEqual(calls, [['/settings/sound/play', { tracks: ['b', 'c', 'd'] }]], 'the song and the songs after it');
    // The same song again sends nothing. The next one is a skip of the speaker.
    await playOnSpeaker(player.item);
    player.item = player.list[2];
    await playOnSpeaker(player.item);
    assert.deepEqual(calls.slice(1), [['/settings/sound/act', { action: 'next' }]]);
    // The speaker went on by itself: the screen shows that song and gives no new order.
    now = { state: 'paused', title: 'Three' };
    await loadNow();
    assert.equal(player.item.title, 'Three');
    assert.equal(player.playing, false);
    await playOnSpeaker(player.item);
    assert.equal(calls.length, 2);
    // A song before the list starts a new list.
    player.item = player.list[0];
    await playOnSpeaker(player.item);
    assert.deepEqual(calls[2], ['/settings/sound/play', { tracks: ['a', 'b', 'c', 'd'] }]);
    // Something else plays on the speaker: the screen keeps its song.
    now = { state: 'playing', title: 'Radio' };
    await loadNow();
    assert.equal(player.item.title, 'Zero');
});
