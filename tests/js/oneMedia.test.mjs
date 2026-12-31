// One thing plays at a time, and Back does the same for a film as for a song (operator, 2026-12-31).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { othersToPause } from '../../resources/js/lib/oneMedia.js';

const el = (o = {}, set = null) => ({ paused: false, muted: false, srcObject: null, closest: () => set, ...o });

test('what starts pauses every other thing that is heard', () => {
    const film = el(), song = el(), still = el({ paused: true });
    assert.deepEqual(othersToPause(song, [film, song, still]), [film]);
});
test('a call and a silent preview go on, and they stop nothing', () => {
    const call = el({ srcObject: {} }), preview = el({ muted: true }), film = el();
    assert.deepEqual(othersToPause(film, [call, preview, film]), []);
    assert.deepEqual(othersToPause(preview, [call, preview, film]), []);
    assert.deepEqual(othersToPause(call, [call, preview, film]), []);
});
test('a film with its sound in a second file is one thing: both start together and both stop together', () => {
    const part = {}, picture = el({ muted: true }, part), sound = el({}, part), song = el();
    assert.deepEqual(othersToPause(sound, [picture, sound]), []);
    assert.deepEqual(othersToPause(song, [picture, sound, song]), [picture, sound]);
});
test('Back makes a film small like a song, the X ends it, and an element without a place is stopped', () => {
    const src = readFileSync(new URL('../../resources/js/Components/Jarvis/Player.vue', import.meta.url), 'utf8');
    const leave = src.match(/function leave\(\) \{[\s\S]*?\n\}/)[0];
    assert.match(leave, /goSmall\(\);/);
    assert.doesNotMatch(leave, /isVideo|closePlayer/);
    assert.match(src, /@click="shut"/);
    for (const f of ['onPlay', 'onTime', 'onVolume', 'ready']) assert.match(src, new RegExp(`function ${f}\\(e\\) \\{\\s+if \\(stray\\(e\\)\\) return;`), f);
});
test('every page with the frame has the same one, so the player is never built anew on the way to another page', () => {
    const app = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
    assert.match(app, /page\.default\.layout === AppShellV2\) \{\s+page\.default\.layout = DeviceShell;/);
});
test('a player behind the edge is not a stray one: it plays on and its tab stays', () => {
    const src = readFileSync(new URL('../../resources/js/Components/Jarvis/Player.vue', import.meta.url), 'utf8');
    assert.match(src, /m === el\.value \|\| \(m\.isConnected && root\.value\?\.contains\(m\)\)\) return false;/);
    assert.match(src, /<button v-if="away" ref="tab"/);
});
