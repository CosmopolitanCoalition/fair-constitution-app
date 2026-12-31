// node --test tests/js/mediaSession.test.mjs
//
// Lane player-gaps (W-0730, W-0745): the browser Media Session of the player (headset buttons and
// keyboard media keys), and the choice between a file and its browser-playable copy.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { SESSION_ACTIONS, sessionTitle, setSessionPosition, setSessionState, showOnSession, wireMediaSession } from '../../resources/js/lib/mediaSession.js';
import { knownDirect, playChoice, POLL_MAX_MS, POLL_MIN_MS } from '../../resources/js/lib/playSource.js';

/** A navigator with a media session that records what the player sets. */
function fakeNavigator({ refuse = [] } = {}) {
    const handlers = {};
    const positions = [];
    return {
        handlers, positions,
        mediaSession: {
            metadata: undefined, playbackState: 'none',
            setActionHandler(action, fn) {
                if (refuse.includes(action)) throw new Error('unknown action');
                if (fn === null) delete handlers[action]; else handlers[action] = fn;
            },
            setPositionState(state) { positions.push(state); },
        },
    };
}

test('a headset button and the media keys reach play, pause, next, previous, stop and seek', () => {
    const nav = fakeNavigator();
    const calls = [];
    const unwire = wireMediaSession(nav, {
        play: () => calls.push('play'), pause: () => calls.push('pause'), stop: () => calls.push('stop'),
        previous: () => calls.push('previous'), next: () => calls.push('next'),
        seekBy: s => calls.push(`by:${s}`), seekTo: s => calls.push(`to:${s}`),
    });
    assert.deepEqual(Object.keys(nav.handlers).sort(), [...SESSION_ACTIONS].sort());
    nav.handlers.pause();
    nav.handlers.play();
    nav.handlers.nexttrack();
    nav.handlers.previoustrack();
    nav.handlers.seekforward({});
    nav.handlers.seekbackward({ seekOffset: 5 });
    nav.handlers.seekto({ seekTime: 42 });
    nav.handlers.seekto({});
    nav.handlers.stop();
    assert.deepEqual(calls, ['pause', 'play', 'next', 'previous', 'by:10', 'by:-5', 'to:42', 'stop']);
    unwire();
    assert.deepEqual(Object.keys(nav.handlers), [], 'Closing the player clears every action.');
});

test('an action the browser does not know is skipped, and no media session is no error', () => {
    const nav = fakeNavigator({ refuse: ['seekto', 'stop'] });
    wireMediaSession(nav, { play() {}, pause() {} });
    assert.ok(nav.handlers.play && nav.handlers.pause && !nav.handlers.seekto);
    const unwire = wireMediaSession({}, { play() {} });
    unwire();
    showOnSession({}, class {}, { name: 'a.mp4' }, p => p);
    setSessionState(undefined, true);
    setSessionPosition({}, 1, 2);
});

test('the system controls show the title, the folder and the art, and the state and position', () => {
    const nav = fakeNavigator();
    class Meta { constructor(init) { Object.assign(this, init); } }
    showOnSession(nav, Meta, { name: 'Holiday.avi', path: 'Films/Summer/Holiday.avi', art: 'Films/Summer/Holiday-thumb.jpg' }, p => `/art?path=${p}`);
    assert.equal(nav.mediaSession.metadata.title, 'Holiday');
    assert.equal(nav.mediaSession.metadata.album, 'Summer');
    assert.deepEqual(nav.mediaSession.metadata.artwork, [{ src: '/art?path=Films/Summer/Holiday-thumb.jpg' }]);
    setSessionState(nav, true);
    assert.equal(nav.mediaSession.playbackState, 'playing');
    setSessionState(nav, false);
    assert.equal(nav.mediaSession.playbackState, 'paused');
    setSessionPosition(nav, 30, NaN);
    assert.equal(nav.positions.length, 0, 'Nothing is sent before the length is known.');
    setSessionPosition(nav, 130, 120, 1);
    assert.deepEqual(nav.positions, [{ duration: 120, position: 120, playbackRate: 1 }]);
    showOnSession(nav, Meta, null);
    assert.equal(nav.mediaSession.metadata, null);
    assert.equal(nav.mediaSession.playbackState, 'none');
    assert.equal(sessionTitle({ path: 'a/b/c.d.mkv' }), 'c.d');
});

test('the headset buttons act on the player that started last, and go back when it leaves', () => {
    const nav = fakeNavigator();
    const calls = [];
    const films = wireMediaSession(nav, { pause: () => calls.push('film') });
    nav.mediaSession.metadata = { title: 'Film' }; nav.mediaSession.playbackState = 'paused';
    const music = wireMediaSession(nav, { pause: () => calls.push('music') });
    nav.handlers.pause();
    films.take();
    nav.handlers.pause();
    assert.deepEqual([films.holds(), music.holds()], [true, false]);
    music.take();
    nav.mediaSession.metadata = { title: 'Song' }; nav.mediaSession.playbackState = 'playing';
    music();
    assert.deepEqual([nav.mediaSession.metadata.title, nav.mediaSession.playbackState], ['Film', 'paused'], 'the title of the song leaves with it');
    nav.handlers.pause();
    assert.deepEqual(calls, ['music', 'film', 'film']);
    films();
    assert.deepEqual(Object.keys(nav.handlers), []);
    assert.deepEqual([nav.mediaSession.metadata, nav.mediaSession.playbackState], [null, 'none']);
    const vue = readFileSync(new URL('../../resources/js/Components/Music/MusicPlayer.vue', import.meta.url), 'utf8');
    // Since 2026-12-31 the Music page has no player of its own: its songs play in the one player, which holds the buttons.
    assert.doesNotMatch(vue, /<audio|wireMediaSession/);
    assert.match(vue, /playItem\(item, items\.value\)/);
    assert.match(readFileSync(new URL('../../resources/js/Components/Jarvis/Player.vue', import.meta.url), 'utf8').split('function onPlay(e) {')[1].split('\n}')[0], /unwireSession\.take\?\.\(\);/);
});

test('the player wires the media session and reads a video from its copy when it needs one', () => {
    const vue = readFileSync(new URL('../../resources/js/Components/Jarvis/Player.vue', import.meta.url), 'utf8');
    assert.match(vue, /wireMediaSession\(navigator, \{ play: resume, pause, stop: closePlayer, previous: \(\) => stepItem\(-1\), next: \(\) => stepItem\(1\), seekBy: seek, seekTo \}\)/);
    assert.match(vue, /unwireSession\(\);/);
    assert.match(vue, /showOnSession\(navigator, window\.MediaMetadata, item,/);
    assert.match(vue, /setSessionState\(navigator, true\)/);
    assert.match(vue, /setSessionState\(navigator, false\)/);
    assert.match(vue, /<video v-if="isVideo && videoSrc" [^>]*:src="videoSrc"/);
    const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en/c_personal.json', import.meta.url), 'utf8'));
    for (const file of ['Components/Jarvis/Player.vue', 'Pages/Personal/Media.vue']) {
        const src = readFileSync(new URL(`../../resources/js/${file}`, import.meta.url), 'utf8');
        for (const [, key] of src.matchAll(/c_personal\.(plg_[a-z_]+)/g)) assert.ok(en[key] !== undefined, `${file} uses ${key}, which is not in c_personal.json`);
    }
});

test('a file the browser plays is read directly, a copy is read when ready, and the wait asks again', () => {
    const direct = it => `/direct?path=${it.path}`;
    const item = { path: 'film.avi' };
    assert.deepEqual(playChoice(null, item, direct), { src: '/direct?path=film.avi', state: null, poll: 0 });
    assert.deepEqual(playChoice({ mode: 'direct' }, item, direct), { src: '/direct?path=film.avi', state: null, poll: 0 });
    assert.deepEqual(playChoice({ mode: 'copy', src: '/copy/1' }, item, direct), { src: '/copy/1', state: null, poll: 0 });
    const wait = playChoice({ mode: 'wait', job: { state: 'running', progress: { steps_done: 1, steps_total: 5, step_seconds: 20 } } }, item, direct);
    assert.equal(wait.src, '');
    assert.equal(wait.state.mode, 'wait');
    assert.equal(wait.poll, 10000);
    assert.equal(playChoice({ mode: 'wait', job: { progress: { step_seconds: null } } }, item, direct).poll, POLL_MIN_MS);
    assert.equal(playChoice({ mode: 'wait', job: { progress: { step_seconds: 900 } } }, item, direct).poll, POLL_MAX_MS);
    const off = playChoice({ mode: 'needs_worker' }, item, direct);
    assert.deepEqual([off.src, off.state.mode, off.poll], ['', 'needs_worker', 0]);
    assert.equal(knownDirect({ play: 'direct' }), true);
    assert.equal(knownDirect({ play: 'convert' }), false);
    assert.equal(knownDirect({}), false);
});

// Found on a real screen with headset events over the media bus of the system (W-0730): with autoplay still on the
// element, the second pause left the system on "Playing", and the play/pause button of a headset could not start it again.
test('a started item gives up its autoplay mark, and "full screen" by voice fills the display', () => {
    const src = readFileSync(new URL('../../resources/js/Components/Jarvis/Player.vue', import.meta.url), 'utf8');
    assert.match(src.split('function onPlay(e) {')[1].split('\n}')[0], /el\.value\.autoplay = false;/);
    const spoken = src.split('function spoken(e) {')[1].split('\n}')[0];
    assert.match(spoken, /a === 'full'\) \{ if \(isVideo\.value \|\| isAudio\.value\) setFull\(true\); else player\.mini = false; \}/);
    assert.match(spoken, /a === 'big'\) \{ setFull\(false\); player\.mini = false; \}/);
});
