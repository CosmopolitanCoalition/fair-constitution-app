/* The one player of this display. It lives outside the pages, so playing goes on while you move around. */
import { reactive } from 'vue';
import { csrfFetch } from '@/lib/csrf';
import { dropLocal, keepLocal, localContinue, readLocal, resumeOffer, saveBody } from '@/lib/playPosition';

export const SCREEN = 'screen';

export const player = reactive({
    item: null, list: [], mini: false, subs: false, autoplay: localStorage.getItem('jv_autoplay') !== '0',
    // Full screen mode with large controls, and whether sound is playing now.
    full: false, playing: false,
    // The volume that a person hears now, 0 to 100 (Player.vue keeps it).
    level: null,
    // Where sound plays and the track choices of the person. Filled by loadSound().
    sound: { loaded: false, connected: false, canChange: true, canFind: false, speakers: [], output: SCREEN, outputName: null, audio: null, cap: null },
    // What the chosen speaker plays now: { name, state, title, volume }, or null.
    remote: null,
    // True while a page shows what plays in a card of its own (Components/Music/SoundNow.vue).
    card: false,
    // Where the next item starts, in seconds, when the person already chose to resume it: { path, at }, or null.
    startAt: null,
});
// Lane box-files (W-0741): an item from a USB drive of the display box carries its own address (src), the box's stream.
export const mediaSrc = it => it.src || `/workspace/media/stream?path=${encodeURIComponent(it.path)}`;

export function playItem(item, siblings = [], startAt = null) {
    player.list = siblings.filter(i => !i.dir && i.kind !== 'image');
    // A title that is open already starts again from its beginning: its address does not change, so nothing else starts it.
    const again = !!item && player.item?.path === item.path;
    player.startAt = item && (startAt !== null || again) ? { path: item.path, at: Number(startAt) || 0 } : null;
    player.item = item;
    player.mini = false;
    // A film and a song open over the whole screen.
    player.full = item?.kind === 'video' || item?.kind === 'audio';
}
/** The item after the one that is open, or null at the end of the list. */
export function nextItem() {
    const i = player.list.findIndex(x => x.path === player.item?.path);
    return i >= 0 ? player.list[i + 1] ?? null : null;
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
    s.canFind = !!j.can_find;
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
    sent = []; sentAt = -1;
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
/* The songs of the Music page that the speaker has in its own queue from this screen, and the one it plays. */
let sent = [], sentAt = -1;
const SONGS = 25;
/**
 * Send a sound file to the chosen speaker. Returns a message when it failed. A song of the Music page goes with the
 * songs after it, so the speaker plays on when this screen is off. The song beside the one that plays is a skip.
 */
export async function playOnSpeaker(item) {
    if (!item.here) { sent = []; sentAt = -1; return post('/settings/sound/play', { path: item.path }); }
    const to = sent.findIndex(s => s.path === item.path);
    if (to >= 0 && to === sentAt) return '';
    if (to >= 0 && Math.abs(to - sentAt) === 1) {
        const said = await speakerAct(to > sentAt ? 'next' : 'previous');
        if (!said) sentAt = to;
        return said;
    }
    const from = player.list.findIndex(i => i.path === item.path);
    const songs = (from < 0 ? [item] : player.list.slice(from, from + SONGS)).filter(i => i.here);
    try {
        const r = await csrfFetch('/settings/sound/play', { method: 'POST', headers: JSON_HEAD, body: JSON.stringify({ tracks: songs.map(i => i.path.split(':').pop()) }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { sent = []; sentAt = -1; return j.message || 'failed'; }
        sent = songs.slice(0, j.sent || 1); sentAt = 0;
        return '';
    } catch (e) { return e.message || 'failed'; }
}
/** The speaker goes to its next song by itself. The song this screen shows follows it. */
function follow() {
    const r = player.remote;
    if (!r || !onSpeaker() || !sent.length || player.item?.path !== sent[sentAt]?.path) return;
    if (r.state) player.playing = r.state === 'playing';
    if (!r.title || r.title === sent[sentAt].title) return;
    const at = [...sent.keys()].find(i => i > sentAt && sent[i].title === r.title) ?? sent.findIndex(s => s.title === r.title);
    if (at >= 0) { sentAt = at; player.item = sent[at]; }
}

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
        follow();
        return player.remote;
    } catch { return null; }
}

/* The position of what plays (W-0594). With a person signed in the node keeps it, so it follows
   the person to their other devices. With nobody signed in (a shared TV) this device keeps it. */
const localStore = () => { try { return window.localStorage; } catch { return null; } };

/** The resume offer for one item: { position, length, text }, or null. A slow or missing answer gives null. */
export async function loadOffer(item, signedIn) {
    if (!signedIn) return resumeOffer(readLocal(localStore(), item.path));
    try {
        const r = await fetch(`/workspace/media/position?path=${encodeURIComponent(item.path)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: AbortSignal.timeout?.(4000) });
        return r.ok ? resumeOffer((await r.json()).offer) : null;
    } catch { return null; }
}

/**
 * Saves the position of one item. `leaving` is true when the page closes, so the browser still sends it.
 * Returns true when a save went out or was kept on this device.
 */
export function savePosition(item, position, length, event, signedIn, leaving = false) {
    const body = saveBody(item, position, length, event);
    if (!body) return false;
    if (!signedIn) { keepLocal(localStore(), body, Date.now()); return true; }
    csrfFetch('/workspace/media/position', { method: 'PUT', headers: JSON_HEAD, body: JSON.stringify(body), keepalive: leaving }).catch(() => { /* the next save tries again */ });
    return true;
}

/** The person starts one item again, or takes it off the continue list. */
export async function forgetPosition(item, signedIn) {
    if (!signedIn) { dropLocal(localStore(), item.path); return; }
    try { await csrfFetch('/workspace/media/position', { method: 'DELETE', headers: JSON_HEAD, body: JSON.stringify({ path: item.path }) }); } catch { /* the next save replaces it */ }
}

/** The items the person began and did not finish, the latest first. */
export async function loadContinue(signedIn) {
    if (!signedIn) return localContinue(localStore());
    try {
        const r = await fetch('/workspace/media/continue', { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: AbortSignal.timeout?.(4000) });
        return r.ok ? ((await r.json()).items || []) : [];
    } catch { return []; }
}
