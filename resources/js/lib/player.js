/* The one player of this display. It lives outside the pages, so playing goes on while you move around. */
import { reactive } from 'vue';
import { csrfFetch } from '@/lib/csrf';

export const SCREEN = 'screen';

export const player = reactive({
    item: null, list: [], mini: false, subs: false, autoplay: localStorage.getItem('jv_autoplay') !== '0',
    // Full screen mode with large controls, and whether sound is playing now.
    full: false, playing: false,
    // Where sound plays and the track choices of the person. Filled by loadSound().
    sound: { loaded: false, connected: false, canChange: true, speakers: [], output: SCREEN, outputName: null, audio: null, cap: null },
    // What the chosen speaker plays now: { name, state, title, volume }, or null.
    remote: null,
});
export const mediaSrc = it => `/workspace/media/stream?path=${encodeURIComponent(it.path)}`;

export function playItem(item, siblings = []) {
    player.list = siblings.filter(i => !i.dir && i.kind !== 'image');
    player.item = item;
    player.mini = false;
}
export function stepItem(n) {
    const i = player.list.findIndex(x => x.path === player.item?.path);
    if (i >= 0 && player.list[i + n]) player.item = player.list[i + n];
}
export const subsSrc = (it, lang = '') => `/workspace/media/subtitles?path=${encodeURIComponent(it.path)}${lang ? `&lang=${encodeURIComponent(lang)}` : ''}`;
export function setAutoplay(on) {
    player.autoplay = on;
    localStorage.setItem('jv_autoplay', on ? '1' : '0');
}
export const closePlayer = () => { player.item = null; player.full = false; player.playing = false; };

/* Sound output and track choices. The server keeps them for each person. */
const JSON_HEAD = { Accept: 'application/json', 'Content-Type': 'application/json' };
const OUT_KEY = 'mdp_out';

/** True when the person chose a speaker, so sound files play there and not on this screen. */
export const onSpeaker = () => player.sound.output !== SCREEN;

function apply(j) {
    const s = player.sound;
    s.loaded = true;
    s.connected = !!j.connected;
    s.canChange = j.can_change !== false;
    s.speakers = j.speakers || [];
    s.output = j.choices?.output || SCREEN;
    s.outputName = j.choices?.outputName || null;
    s.audio = j.choices?.audio || null;
    s.cap = j.choices?.cap || null;
    player.subs = !!j.choices?.captionsOn;
    rememberOutput();
}
function rememberOutput() {
    try { sessionStorage.setItem(OUT_KEY, JSON.stringify({ output: player.sound.output, name: player.sound.outputName, at: Date.now() })); } catch { /* private mode */ }
}

/** The speakers and the person's choices. Asked once, then kept. Pass true to ask again. */
export async function loadSound(again = false) {
    if (player.sound.loaded && !again) return player.sound;
    try {
        const r = await fetch('/settings/sound/list', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) apply(await r.json());
    } catch { /* the player still plays on this screen */ }
    return player.sound;
}

/** Keep the chosen sound language, caption language or the captions switch. */
export async function saveChoices(patch) {
    if ('audio' in patch) player.sound.audio = patch.audio;
    if ('cap' in patch) player.sound.cap = patch.cap;
    if (!player.sound.canChange) return;
    try { await csrfFetch('/settings/sound/choices', { method: 'PUT', headers: JSON_HEAD, body: JSON.stringify(patch) }); } catch { /* the choice still holds for this page */ }
}

/** Choose where sound plays. Returns a message when it could not be saved, else an empty string. */
export async function setOutput(id) {
    try {
        const r = await csrfFetch('/settings/sound/output', { method: 'POST', headers: JSON_HEAD, body: JSON.stringify({ speaker: id }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) return j.message || 'failed';
        apply(j);
        if (!onSpeaker()) player.remote = null;
        return '';
    } catch (e) { return e.message || 'failed'; }
}

async function post(path, body) {
    try {
        const r = await csrfFetch(path, { method: 'POST', headers: JSON_HEAD, body: JSON.stringify(body) });
        const j = await r.json().catch(() => ({}));
        return r.ok ? '' : (j.message || 'failed');
    } catch (e) { return e.message || 'failed'; }
}
/** Play, pause, skip or volume on the chosen speaker. Returns a message when it failed. */
export const speakerAct = (action, value = null) => post('/settings/sound/act', value === null ? { action } : { action, value });
/** Send one sound file to the chosen speaker. Returns a message when it failed. */
export const playOnSpeaker = item => post('/settings/sound/play', { path: item.path });

/**
 * What the chosen speaker plays now, for the now-playing strip. With this screen chosen, the
 * answer is kept for a few minutes, so moving between pages asks nothing.
 */
export async function loadNow() {
    if (!player.sound.loaded) {
        try {
            const kept = JSON.parse(sessionStorage.getItem(OUT_KEY) || 'null');
            if (kept && kept.output === SCREEN && Date.now() - kept.at < 300000) return null;
        } catch { /* ask the server */ }
    } else if (!onSpeaker()) return null;
    try {
        const r = await fetch('/settings/sound/now', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) return null;
        const j = await r.json();
        if (!player.sound.loaded) { player.sound.output = j.output || SCREEN; player.sound.outputName = j.speaker?.name || null; rememberOutput(); }
        player.remote = j.speaker || null;
        return player.remote;
    } catch { return null; }
}
