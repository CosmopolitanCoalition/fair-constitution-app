<script setup>
/*
 * The player of the display. A film opens over the whole screen, with one slim row of controls that goes
 * away while it plays. A song opens the same way. Small, it is the picture alone: a person drags it to any
 * place or behind an edge, and its controls show under it when they are wanted. Back makes a film and a
 * song small, and it plays on. The X closes it. One thing plays at a time (lib/oneMedia.js). A picture opens large over the page.
 * A video can have several sound tracks and caption languages. The choice is kept for the person.
 * A sound file plays on this screen or on the speaker the person chose under Sound settings.
 * The position of a film or a long sound file is saved for the person (W-0594), so another device
 * offers to resume. With nobody signed in, the position stays on this device only.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NowPlaying from '@/Components/Jarvis/NowPlaying.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { SCREEN, closePlayer, nextItem, forgetPosition, loadOffer, loadSound, mediaSrc, onSpeaker, playOnSpeaker, player, saveChoices, savePosition, setAutoplay, setOutput, speakerAct, stepItem, subsSrc } from '@/lib/player';
import { saveGate, tracked } from '@/lib/playPosition';
// Lane player-gaps (W-0745, W-0730): a copy for a file the browser cannot decode, and the media keys of the system.
import { csrfFetch } from '@/lib/csrf';
import { askMain, askPlay, knownDirect, playChoice, liveSrc } from '@/lib/playSource';
import { canStream, openStream } from '@/lib/liveStream';
import { setSessionPosition, setSessionState, showOnSession, wireMediaSession } from '@/lib/mediaSession';
import { mwkDuration } from '@/lib/mediaWorker';
import { letSliderGo, pressSlider, sliderHeld } from '@/lib/sliderHold.js';
import { boxVolume, loadBoxVolume, setBoxVolume } from '@/lib/boxVolume';
import { wireOneMedia } from '@/lib/oneMedia';
import { keepPlace, nearSide, readPlace, settle } from '@/lib/floatPlayer';

const { t } = useI18n();
const page = usePage();
// A shared display with a guest, or locked, shows no person. It keeps positions on the device only.
const signedIn = computed(() => !!page.props.auth?.user);
const root = ref(null);
const el = ref(null);
const dub = ref(null);
const playBtn = ref(null);
const showList = ref(false);
const error = ref('');

// The caption files and sound files beside the video, and the sound tracks inside it.
const tracks = ref({ captions: [], audio: [] });
const inside = ref([]);
const audioPick = ref('main');
const dubSrc = ref('');
// Time and volume, for the large controls.
const now = ref(0), length = ref(0), volume = ref(1), muted = ref(false);

const isVideo = computed(() => player.item?.kind === 'video');
const isAudio = computed(() => player.item?.kind === 'audio');
// A sound file goes to the chosen speaker. A video keeps its sound on this screen.
const toSpeakers = item => item?.kind === 'audio' && onSpeaker();
const remote = computed(() => toSpeakers(player.item));
// A song on a speaker shows as the now-playing strip only in the small size.
// A page with its own card of what plays shows a song there.
const tucked = computed(() => (remote.value || (player.card && isAudio.value)) && player.mini && !player.full);
const small = computed(() => player.mini && !player.full && !tucked.value);
// The name of a song without its file ending, and its place in the list.
const songName = computed(() => player.item?.title || (player.item?.name || '').replace(/\.[a-z0-9]{2,4}$/i, ''));
const songBy = computed(() => [player.item?.artist, player.item?.album].filter(Boolean).join(' · '));
const songArt = computed(() => (player.item?.art && !player.item.src ? mediaSrc({ path: player.item.art }) : null));
const songPlace = computed(() => {
    const list = player.list.filter(i => !i.dir);
    const at = list.findIndex(i => i.path === player.item?.path);
    return at < 0 ? '' : `${at + 1} / ${list.length}`;
});
const audioChoices = computed(() => [
    { id: 'main', lang: null, label: t('c_personal.mdp_audio_main') },
    ...inside.value,
    ...tracks.value.audio.map(a => ({ id: `file:${a.lang}`, lang: a.lang, label: a.label, path: a.path })),
]);
const capPick = computed(() => {
    if (!player.subs || !tracks.value.captions.length) return 'off';
    return tracks.value.captions.some(c => c.lang === player.sound.cap) ? player.sound.cap : tracks.value.captions[0].lang;
});
const clock = s => {
    const n = Math.max(0, Math.floor(s || 0));
    const two = v => String(v).padStart(2, '0');
    return n >= 3600 ? `${Math.floor(n / 3600)}:${two(Math.floor(n / 60) % 60)}:${two(n % 60)}` : `${Math.floor(n / 60)}:${two(n % 60)}`;
};
const fail = msg => { error.value = msg === 'failed' ? t('c_personal.failed') : (msg || ''); };

/* Lane player-gaps (W-0745). Where the video is read from: the file itself, or a copy the media worker makes.
   copyState is what shows while no picture plays: { mode, jobState, message, progress }, or null. */
const videoSrc = ref('');
const copyState = ref(null);
let copyTimer = null;
async function prepareVideo(item, again = false) {
    clearTimeout(copyTimer);
    copyTimer = null;
    if (item.source === 'main') {
        const got = await askMain(csrfFetch, item);
        if (player.item?.path !== item.path) return;
        copyState.value = null;
        live.value = got?.live !== undefined ? { src: got.src, seconds: got.live } : null;
        if (live.value) openLive(0); else videoSrc.value = got ? got.src : mediaSrc(item);
        return;
    }
    if (knownDirect(item)) { copyState.value = null; videoSrc.value = mediaSrc(item); return; }
    if (!again && !copyState.value) videoSrc.value = '';
    const out = await askPlay(csrfFetch, item.path, again);
    // The person moved to another item while the answer came.
    if (player.item?.path !== item.path) return;
    const pick = playChoice(out, item, mediaSrc);
    copyState.value = pick.state;
    live.value = pick.live !== undefined ? { src: pick.src, seconds: pick.live } : null;
    if (live.value) openLive(0); else if (pick.src !== videoSrc.value) videoSrc.value = pick.src;
    if (pick.poll > 0) copyTimer = setTimeout(() => { if (player.item?.path === item.path) prepareVideo(item); }, pick.poll);
}
/* A film that the node changes while it plays (App\Services\Media\Play\LivePlay). The stream has no length and starts
   at a point the player asks for: { src, seconds }. "base" is that point; the time of the film is base + the element. */
const live = ref(null);
let base = 0, liveTimer = null, brokeAt = -1;
const filmTime = () => (live.value ? base : 0) + (el.value?.currentTime || 0);
// The stream comes in small parts (lib/liveStream.js). A browser that cannot do that opens its address directly.
let stream = null;
function closeLive() { stream?.close(); stream = null; }
function openLive(at) {
    closeLive();
    const url = liveSrc(live.value.src, at);
    if (canStream(window)) stream = openStream(url, { time: () => el.value?.currentTime || 0, broke: liveBroke, win: window });
    videoSrc.value = stream ? stream.src : url;
}
function liveFrom(at, wait = 0) {
    const to = Math.max(0, live.value.seconds ? Math.min(at, live.value.seconds - 1) : at);
    now.value = to;
    clearTimeout(liveTimer);
    liveTimer = setTimeout(() => {
        if (!live.value) return;
        const cues = [...(el.value?.textTracks || [])].flatMap(x => [...(x.cues || [])]);
        for (const c of cues) { c.startTime += base - to; c.endTime += base - to; }
        base = to;
        openLive(to);
        if (el.value) el.value.autoplay = true;
    }, wait);
}
/* The stream ended before the film did (the box restarted, the player stood still for an hour): it starts again at that point. */
function liveBroke() {
    if (!live.value || (live.value.seconds && filmTime() > live.value.seconds - 5) || Math.abs(filmTime() - brokeAt) < 2) return false;
    brokeAt = filmTime();
    liveFrom(brokeAt, 500);
    return true;
}
const copyLeft = computed(() => mwkDuration(t, copyState.value?.progress?.left_seconds));
/* Lane player-gaps (W-0730): the system media controls (a headset button, a keyboard media key) reach this player. */
let unwireSession = () => {};
const sessionPosition = () => { if (el.value) setSessionPosition(navigator, filmTime(), length.value || el.value.duration, el.value.playbackRate); };

/* The position follows the person (W-0594). */
// The resume offer that waits for an answer: { position, text }, or null.
const offer = ref(null);
const offerBtn = ref(null);
/* The film is asked for and shows no picture yet. After a short moment the screen says so, so black is never a question. */
const shows = ref(false), slow = ref(false);
let slowTimer = null;
watch(() => [isVideo.value && !shows.value && !copyState.value && !offer.value, player.item?.path], ([on]) => {
    clearTimeout(slowTimer); slow.value = false;
    if (on) slowTimer = setTimeout(() => { slow.value = true; }, 700);
});
onBeforeUnmount(() => clearTimeout(slowTimer));
// True while the offer is asked for or waits for an answer. No save goes out then, so the kept position stays.
let held = false;
// The save rate: at most one save in 15 seconds while the item plays, and one on pause, stop and page leave.
let gate = saveGate(Date.now());
// What plays now and how far it is: { item, position, length }.
let last = null;
// Where the item starts when the person already chose to resume it.
let wantAt = null;
// True when the item stands still because of the offer. A press on play after that is an answer.
let stoodStill = false;

function keep(event, leaving = false) {
    if (held || !last) return;
    const at = Date.now();
    if (!gate.wanted(event, last.position, at)) return;
    if (savePosition(last.item, last.position, last.length, event, signedIn.value, leaving)) gate.sent(event, last.position, at);
}
async function askOffer(item) {
    if (!tracked(item)) return;
    const start = player.startAt?.path === item.path ? player.startAt.at : null;
    player.startAt = null;
    if (start !== null) { wantAt = start; return; }
    held = true;
    const [found] = await Promise.all([loadOffer(item, signedIn.value), loadSound()]);
    // The person moved to another item while the answer came. That item asked for itself.
    if (player.item?.path !== item.path) return;
    if (!found || toSpeakers(item)) { held = false; return; }
    offer.value = found;
    if (!el.value || el.value.paused) stoodStill = true; else el.value.pause();
    nextTick(() => offerBtn.value?.focus());
}
/* The answer to the offer: resume from the kept position, or start again from the beginning. */
function takeOffer(yes) {
    const o = offer.value;
    offer.value = null; held = false; stoodStill = false;
    if (!o || !player.item) return;
    if (yes) seekTo(o.position);
    else { seekTo(0); forgetPosition(player.item, signedIn.value); }
    gate = saveGate(Date.now());
    el.value?.play?.()?.catch(() => {});
}
function applyStart() {
    if (wantAt === null || !el.value) return;
    const at = wantAt;
    wantAt = null;
    if (at === filmTime()) return;
    if (live.value) liveFrom(at); else el.value.currentTime = at;
}
function onAudioReady(e) { if (stray(e)) return; applyVolume(); readInside(); length.value = e.target.duration || 0; applyStart(); sessionPosition(); }
const onLeave = () => keep('leave', true);
const onHidden = () => { if (document.visibilityState === 'hidden') keep('leave', true); };

/* Captions: show the chosen language and hide the others. */
function applyCaptions() {
    const list = el.value?.textTracks;
    if (!list) return;
    const want = capPick.value;
    for (let i = 0; i < list.length; i++) list[i].mode = want !== 'off' && list[i].language === want ? 'showing' : 'disabled';
}
function pickCaption(lang) {
    player.subs = lang !== 'off';
    if (lang !== 'off') player.sound.cap = lang;
    applyCaptions();
    saveChoices(lang === 'off' ? { captionsOn: false } : { cap: lang, captionsOn: true });
}
const subs = on => pickCaption(on ? (tracks.value.captions.some(c => c.lang === player.sound.cap) ? player.sound.cap : (tracks.value.captions[0]?.lang || 'off')) : 'off');

/* Sound tracks: one inside the video file, or a sound file beside it that plays in step with the picture. */
function readInside() {
    const list = el.value?.audioTracks;
    inside.value = [];
    if (!list || list.length < 2) return;
    for (let i = 0; i < list.length; i++) inside.value.push({ id: `in:${i}`, lang: list[i].language || null, label: list[i].label || list[i].language || t('c_personal.mdp_audio_n', { n: i + 1 }) });
}
function useAudio(id, keep = true) {
    const v = el.value;
    const pick = audioChoices.value.find(a => a.id === id) || audioChoices.value[0];
    audioPick.value = pick.id;
    const list = v?.audioTracks;
    if (pick.id.startsWith('file:')) {
        dubSrc.value = mediaSrc({ path: pick.path });
        if (v) v.muted = true;
        nextTick(syncDub);
    } else {
        dubSrc.value = '';
        if (v) v.muted = muted.value;
        const index = pick.id.startsWith('in:') ? Number(pick.id.slice(3)) : 0;
        if (list && list.length > 1) for (let i = 0; i < list.length; i++) list[i].enabled = i === index;
    }
    if (keep) saveChoices({ audio: pick.lang });
}
function syncDub() {
    const v = el.value, d = dub.value;
    if (!v || !d || !dubSrc.value) return;
    if (Math.abs(d.currentTime - filmTime()) > 0.3) d.currentTime = filmTime();
    d.playbackRate = v.playbackRate;
    d.volume = volume.value;
    d.muted = muted.value;
    if (v.paused && !d.paused) d.pause();
    else if (!v.paused && d.paused) d.play()?.catch(() => {});
}
function ready(e) {
    if (stray(e)) return;
    applyVolume();
    readInside();
    length.value = live.value ? live.value.seconds : (el.value?.duration || 0);
    applyStart();
    sessionPosition();
    applyCaptions();
    // The person's kept sound language is used when this video has it.
    const kept = player.sound.audio;
    const match = kept ? audioChoices.value.find(a => a.lang === kept) : null;
    useAudio(match ? match.id : 'main', false);
}
async function loadTracks(item) {
    tracks.value = { captions: [], audio: [] };
    inside.value = []; audioPick.value = 'main'; dubSrc.value = '';
    // An item with its own address (a drive of the display box, a file of the main box) has no track files on this node.
    if (item?.kind !== 'video' || item.src) return;
    try {
        const r = await fetch(`/workspace/media/tracks?path=${encodeURIComponent(item.path)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok && player.item?.path === item.path) {
            tracks.value = await r.json();
            await nextTick();
            applyCaptions();
            if (el.value?.readyState >= 1) ready();
        }
    } catch { /* the video plays with its own sound and no captions */ }
}

/* Transport. With a sound file on a speaker, the speaker is asked. Else the element on this page. */
async function toSpeaker(action, value = null) { fail(await speakerAct(action, value)); }
function toggle() {
    if (remote.value) { toSpeaker(player.playing ? 'pause' : 'play'); player.playing = !player.playing; return; }
    const v = el.value;
    if (!v) return;
    if (v.paused) v.play()?.catch(() => {}); else v.pause();
}
function pause() { if (remote.value) { toSpeaker('pause'); player.playing = false; } else el.value?.pause(); }
function resume() { if (offer.value) { takeOffer(true); return; } if (remote.value) { toSpeaker('play'); player.playing = true; } else el.value?.play?.()?.catch(() => {}); }
function seek(by) { if (live.value) { liveFrom(now.value + by, 350); return; } if (el.value?.currentTime !== undefined) { el.value.currentTime = Math.max(0, el.value.currentTime + by); syncDub(); } }
function seekTo(at) { if (live.value) { liveFrom(Number(at), 350); return; } if (el.value?.currentTime !== undefined) { el.value.currentTime = Number(at); syncDub(); } }
/* On the screen of a box there is one volume, the one of the box (lib/boxVolume.js). The player itself plays at full level there. */
const ofBox = computed(() => boxVolume.on && !remote.value);
const loud = computed(() => (ofBox.value ? boxVolume.volume / 100 : volume.value));
const silent = computed(() => (ofBox.value ? boxVolume.mute : muted.value));
// The Music page tells the node this level, so a spoken "louder" starts from it.
watch(loud, v => { player.level = Math.round(v * 100); }, { immediate: true });
function applyVolume() { if (el.value) el.value.volume = ofBox.value ? 1 : volume.value; }
watch(ofBox, on => { if (on) { volume.value = 1; muted.value = false; if (el.value) el.value.muted = !!dubSrc.value; } applyVolume(); });
function setVolume(level) {
    const to = Math.max(0, Math.min(1, level));
    if (ofBox.value) { setBoxVolume(to * 100, false); return; }
    volume.value = to;
    if (remote.value) { toSpeaker('volume', Math.round(volume.value * 100)); return; }
    if (muted.value && to > 0) mute(false);
    applyVolume();
    syncDub();
}
function mute(on) {
    if (ofBox.value) { setBoxVolume(boxVolume.volume, on); return; }
    muted.value = on;
    if (remote.value) { toSpeaker(on ? 'mute' : 'unmute'); return; }
    if (el.value) el.value.muted = on || !!dubSrc.value;
    syncDub();
}
// A finished item is marked finished. Nothing more is saved for it unless the person plays it again.
const ended = e => {
    if (stray(e) || liveBroke()) return;
    keep('ended'); last = null;
    // The next item of the list plays from its start, with no question and no controls on the screen.
    const next = player.autoplay ? nextItem() : null;
    if (!next) stir();
    else { between = true; if (tracked(next)) player.startAt = { path: next.path, at: 0 }; player.item = next; }
};
/* An element that is not the one of the player now has no place on the screen and no controls, so it may not play
   (Voyager, 2026-12-31: a film was read on for three minutes after it was closed). It is stopped at its first sign of life. */
function stray(e) {
    const m = e?.target;
    if (!m || m === el.value || (m.isConnected && root.value?.contains(m))) return false;
    hush(m);
    return true;
}
function onPlay(e) {
    if (stray(e)) return;
    player.playing = true; syncDub();
    // W-0730: Chromium keeps telling the system "Playing" after the second pause of an element that still has autoplay.
    // A headset toggle then pauses for ever and never plays again. The item has started, so the mark is no longer needed.
    if (el.value) el.value.autoplay = false;
    // Lane display (W-0730): another player of the page may hold the headset buttons. The one that started last has them.
    unwireSession.take?.();
    if (player.item) showOnSession(navigator, window.MediaMetadata, player.item, path => mediaSrc({ path }));
    setSessionState(navigator, true); sessionPosition();
    // The person pressed play and did not answer the offer: the item goes on from where it is now.
    if (offer.value && stoodStill) { offer.value = null; held = false; stoodStill = false; gate = saveGate(Date.now()); }
}
function onPause(e) {
    if (e?.target && e.target !== el.value) return;
    player.playing = false; syncDub();
    setSessionState(navigator, false); sessionPosition();
    if (offer.value) stoodStill = true;
    keep('pause');
}
function onTime(e) {
    if (stray(e)) return;
    if (el.value && !el.value.seeking) now.value = filmTime();
    syncDub();
    if (player.item && el.value) { last = { item: player.item, position: now.value, length: length.value || el.value.duration || 0 }; keep('tick'); }
}
function onVolume(e) {
    if (stray(e)) return;
    const v = el.value;
    if (!v) return;
    volume.value = v.volume;
    if (!dubSrc.value) { muted.value = v.muted; return; }
    // With a sound file beside the video, the video itself stays silent. Its volume control sets the other file.
    if (!v.muted) { v.muted = true; muted.value = false; }
    syncDub();
}

/* Full screen: the player covers the display, and the browser's own full screen is asked for too. */
function setFull(on) {
    player.full = on;
    if (on) {
        player.mini = false;
        root.value?.requestFullscreen?.()?.catch(() => {});
        nextTick(() => playBtn.value?.focus());
    } else if (document.fullscreenElement) document.exitFullscreen?.()?.catch(() => {});
}
/* The film fills the screen. The controls lie over it and go away while it plays and nobody touches a key, the
 * pointer or the screen. They only become invisible, so the chosen button stays chosen and OK still pauses. */
const quiet = ref(false);
let quietTimer = null;
// True from the end of one item until the next one plays. The controls stay as they are in that time.
let between = false;
// True when the controls were away at the moment of the key. The first press of an arrow then acts on the film.
let wasQuiet = false;
let pointerAt = null;
const mustShow = computed(() => !!(showList.value || offer.value || copyState.value || error.value));
function stir(e) {
    if (e?.type === 'keydown') {
        // The volume keys show their own small level (Components/Shell/VolumeLevel.vue).
        if (String(e.key).startsWith('AudioVolume')) return;
        wasQuiet = quiet.value;
    }
    if (e?.type === 'pointermove') {
        // A new picture under a pointer that stands still, or a hand that shakes a little, is no wish to see the controls.
        if (!pointerAt) pointerAt = { x: e.clientX, y: e.clientY };
        if (Math.hypot(e.clientX - pointerAt.x, e.clientY - pointerAt.y) < 30) return;
        pointerAt = { x: e.clientX, y: e.clientY };
    }
    quiet.value = false;
    clearTimeout(quietTimer);
    if (player.full) quietTimer = setTimeout(() => { quiet.value = player.full && isVideo.value && (player.playing || between); }, 3000);
}
watch(() => player.full, () => stir());
watch(() => player.playing, on => { if (on) { between = false; if (!quiet.value) stir(); } else if (!between && !el.value?.ended) stir(); });
/* The player takes the focus when it opens, and gives it back to the place it was opened from. */
let opener = null;
watch(() => [!!player.item, player.full], ([open, full], [wasOpen, wasFull]) => {
    if (open && !wasOpen) opener = document.activeElement;
    if (open && full && !(wasOpen && wasFull)) nextTick(() => playBtn.value?.focus());
    if (!open && wasOpen) { const back = opener; opener = null; nextTick(() => { if (back?.isConnected) back.focus?.(); }); }
});
/* The browser window can still grow to the whole screen (a computer, not the screen of a box). */
const canGrow = () => !!document.fullscreenEnabled && !document.fullscreenElement && window.screen.height - window.innerHeight > 40;
function goSmall() {
    showList.value = false; setFull(false); player.mini = true;
    // The focus goes back to the page, to the place the player was opened from.
    const back = opener;
    nextTick(() => { if (back?.isConnected) back.focus?.(); });
}
/* The X of the large size: it ends, also on a speaker, and its place is kept. */
function shut() { if (remote.value) toSpeaker('stop'); setFull(false); closePlayer(); }
/* Back: the list closes first. Then a film and a song do the same: they play on in the small size. */
function leave() {
    if (showList.value) { showList.value = false; playBtn.value?.focus(); return; }
    goSmall();
}
function openList() {
    showList.value = !showList.value;
    if (showList.value) nextTick(() => (listBox.value?.querySelector('[aria-current="true"]') || listBox.value?.querySelector('button'))?.focus());
}

/* The small size. The picture is the handle: a press opens it large, a drag moves it. */
const place = ref(readPlace());
const moving = ref(false), fresh = ref(false);
let grab = null, freshTimer = null;
const room = () => ({ w: document.documentElement.clientWidth, h: window.innerHeight });
const boxNow = () => { const r = root.value.getBoundingClientRect(); return { x: r.left, y: r.top, w: r.width, h: r.height }; };
const away = computed(() => small.value && !!place.value?.side);
const placeStyle = computed(() => (small.value && place.value ? { inset: `${place.value.y}px auto auto ${place.value.x}px` } : null));
function grabStart(e) {
    if (!small.value || e.button > 0 || e.target.closest?.('button, input, select, a')) return;
    grab = { id: e.pointerId, x: e.clientX, y: e.clientY, box: boxNow(), touch: e.pointerType === 'touch' };
    root.value.setPointerCapture?.(e.pointerId);
}
function grabMove(e) {
    if (grab?.id !== e.pointerId) return;
    const dx = e.clientX - grab.x, dy = e.clientY - grab.y;
    if (!moving.value && Math.hypot(dx, dy) < 8) return;
    moving.value = true;
    place.value = { x: Math.round(grab.box.x + dx), y: Math.round(grab.box.y + dy), side: null };
}
function grabEnd(e) {
    if (grab?.id !== e.pointerId) return;
    const was = grab, moved = moving.value;
    grab = null; moving.value = false;
    if (moved) { place.value = settle(boxNow(), room()); keepPlace(place.value); return; }
    if (e.type === 'pointercancel') return;
    // A finger has no hover: the first touch shows the controls, and the next one opens the player large.
    if (was.touch && !fresh.value) tell(true); else setFull(true);
}
function putAway() { const b = boxNow(); place.value = { ...settle(b, room()), side: nearSide(b, room()) }; nextTick(() => tab.value?.focus()); }
function bringBack() { place.value = { ...place.value, side: null }; tell(true); nextTick(() => root.value?.querySelector('.plw button')?.focus()); }
const tab = ref(null), touched = ref(false);
/* The name shows for a moment when an item starts. The controls show with it after a touch only. */
function tell(withControls = false) {
    fresh.value = true; touched.value = withControls;
    clearTimeout(freshTimer);
    freshTimer = setTimeout(() => { fresh.value = false; touched.value = false; }, 4000);
}
const fit = () => { if (small.value && place.value && root.value) place.value = { ...settle(boxNow(), room()), side: place.value.side }; };
watch(() => [small.value, player.item?.path], ([on]) => { if (on) { tell(); nextTick(fit); } else if (place.value?.side) place.value = { ...place.value, side: null }; });
onMounted(() => window.addEventListener('resize', fit));
onBeforeUnmount(() => { window.removeEventListener('resize', fit); clearTimeout(freshTimer); });
/* The arrows of a remote. With the controls away, left and right move the film and show where it is.
 * With the controls on the screen, the arrows go from control to control. */
const bar = ref(null), seekBar = ref(null), listBox = ref(null);
function arrow(key) {
    const at = document.activeElement, side = key === 'ArrowLeft' ? -1 : key === 'ArrowRight' ? 1 : 0;
    if (listBox.value?.contains(at)) {
        // In the list, up and down go through it, and left or right leaves it.
        const rows = [...listBox.value.querySelectorAll('button')];
        if (side) { showList.value = false; playBtn.value?.focus(); } else rows[Math.max(0, Math.min(rows.length - 1, rows.indexOf(at) + (key === 'ArrowUp' ? -1 : 1)))]?.focus();
        return;
    }
    if (side && (wasQuiet || at === seekBar.value)) { seek(side * 10); seekBar.value?.focus(); return; }
    if (wasQuiet) { playBtn.value?.focus(); return; }
    if (!side) { (key === 'ArrowUp' && at !== seekBar.value ? seekBar.value : playBtn.value)?.focus(); return; }
    const all = [...(bar.value?.querySelectorAll('button, input, select') || [])].filter(x => x.offsetParent !== null);
    const i = all.indexOf(at);
    (i < 0 ? playBtn.value : all[Math.max(0, Math.min(all.length - 1, i + side * (document.dir === 'rtl' ? -1 : 1)))])?.focus();
}
/* A spoken "full screen" gets no full screen from the browser, which wants a key press. The menu of the frame then
 * lies over the player, so it is hidden for that time (the last style block). */
watch(() => !!(player.full && player.item), on => document.documentElement.toggleAttribute('data-film', on), { immediate: true });
const STIRS = ['keydown', 'pointermove', 'pointerdown'];
onMounted(() => STIRS.forEach(n => window.addEventListener(n, stir, { capture: true, passive: true })));
onBeforeUnmount(() => {
    STIRS.forEach(n => window.removeEventListener(n, stir, { capture: true }));
    clearTimeout(quietTimer);
    document.documentElement.removeAttribute('data-film');
});
// When the browser leaves its own full screen (Escape), the player still fills the window. The next Escape is for the player.

/* Where sound plays. */
async function pickOutput(id) {
    // The song stops at the old place first, so it never plays at two places.
    if (remote.value && player.playing && id !== player.sound.output) await speakerAct('pause');
    fail(await setOutput(id));
    if (!isAudio.value || error.value) return;
    if (remote.value) { fail(await playOnSpeaker(player.item)); player.playing = !error.value; } else player.playing = false;
}

/* A new item: read its tracks, and send a sound file to the speaker when one is chosen. */
/* The file that played until now is stopped and let go at once: only one file has the sound, and none loads on unheard. */
function hush(media) {
    if (!media) return;
    media.autoplay = false;
    media.pause();
    media.removeAttribute('src');
    media.load();
}
watch(() => player.item?.path, async () => {
    // The item that played until now gets its last save. Then the new item starts with a clean state.
    keep('stop');
    hush(el.value); hush(dub.value);
    last = null; offer.value = null; held = false; stoodStill = false; wantAt = null; gate = saveGate(Date.now());
    error.value = ''; now.value = 0; length.value = 0; shows.value = false;
    const item = player.item;
    // Lane player-gaps (W-0745, W-0730): the system controls show this item, and a video finds where it is read from.
    clearTimeout(copyTimer); copyTimer = null; copyState.value = null; videoSrc.value = '';
    closeLive(); live.value = null; base = 0; brokeAt = -1; clearTimeout(liveTimer);
    showOnSession(navigator, window.MediaMetadata, item, path => mediaSrc({ path }));
    if (item?.kind === 'video') prepareVideo(item);
    if (!item) { showList.value = false; return; }
    loadBoxVolume();
    askOffer(item);
    await loadSound();
    loadTracks(item);
    if (toSpeakers(item)) { fail(await playOnSpeaker(item)); player.playing = !error.value; }
});
/* The person chose to resume the item that is open already. The path did not change, so the watch above did not run.
   This watch stands after it: for a new item the watch above takes the start first, and this one sees nothing. */
watch(() => player.startAt, start => {
    if (!start) return;
    player.startAt = null;
    if (player.item?.path !== start.path) return;
    offer.value = null; held = false; stoodStill = false; gate = saveGate(Date.now());
    seekTo(start.at);
    el.value?.play?.()?.catch(() => {});
});

/* Keys of a keyboard and of a remote. Media keys work in every size. The other keys work in full screen. */
function onKey(e) {
    if (!player.item || e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey) return;
    // A window over the player (the power menu) has the keys.
    if (e.target?.closest?.('dialog[open]')) return;
    const tag = e.target?.tagName;
    const slider = tag === 'INPUT' && e.target.type === 'range' && player.full;
    if ((tag === 'INPUT' && !slider) || tag === 'SELECT' || tag === 'TEXTAREA' || e.target?.isContentEditable) return;
    // The volume line moves itself with left and right.
    // On a television it does so after OK, so the arrows can go past it (lib/sliderHold.js).
    const own = slider && e.target !== seekBar.value;
    if (own && !wasQuiet && sliderHeld(e.target) && ['ArrowLeft', 'ArrowRight'].includes(e.key)) return;
    if (own && e.key === 'Enter' && pressSlider(e.target)) { e.preventDefault(); return; }
    if (own && e.target.dataset.held !== undefined && ['Escape', 'Backspace', 'BrowserBack', 'GoBack'].includes(e.key)) { letSliderGo(e.target); e.preventDefault(); return; }
    const media = { MediaPlayPause: toggle, MediaPlay: resume, MediaPause: pause, MediaStop: closePlayer, MediaTrackNext: () => stepItem(1), MediaTrackPrevious: () => stepItem(-1), MediaFastForward: () => seek(30), MediaRewind: () => seek(-30) };
    const full = {
        ' ': () => { if (tag !== 'BUTTON') toggle(); else return false; }, k: toggle,
        ArrowLeft: () => arrow(e.key), ArrowRight: () => arrow(e.key), ArrowUp: () => arrow(e.key), ArrowDown: () => arrow(e.key),
        m: () => mute(!silent.value), c: () => subs(!player.subs), l: openList, n: () => stepItem(1), p: () => stepItem(-1),
        a: () => { const all = audioChoices.value; if (all.length > 1) useAudio(all[(all.findIndex(x => x.id === audioPick.value) + 1) % all.length].id); },
        f: () => { if (document.fullscreenElement) document.exitFullscreen(); else if (canGrow()) setFull(true); else leave(); }, Escape: leave, Backspace: leave, BrowserBack: leave, GoBack: leave,
    };
    const run = media[e.key] || (player.full ? full[e.key] : (e.key === 'f' && !player.mini && (isVideo.value || isAudio.value) ? () => setFull(true) : null));
    if (run && run() !== false) e.preventDefault();
}

function spoken(e) {
    if (e.detail.act !== 'player') return;
    const a = e.detail.arg;
    if (a === 'pause') pause();
    else if (a === 'resume') resume();
    else if (a === 'close') { if (remote.value) toSpeaker('stop'); closePlayer(); }
    else if (a === 'small') { setFull(false); player.mini = true; }
    else if (a === 'big') { setFull(false); player.mini = false; }
    else if (a === 'full') { if (isVideo.value || isAudio.value) setFull(true); else player.mini = false; }
    else if (a === 'subson' || a === 'subsoff') subs(a === 'subson');
    else if (a === 'forward' || a === 'rewind') seek(a === 'forward' ? 30 : -30);
    else if (a === 'playlist' || a === 'noplaylist') showList.value = a === 'playlist';
    else if (a.startsWith('volume:')) setVolume(Number(a.slice(7)) / 100);
    else if (a.startsWith('output:')) pickOutput(a.slice(7)).then(() => e.detail.done?.(error.value));
    else if (a.startsWith('goto:')) seekTo(a.slice(5));
    else if (a.startsWith('open:')) {
        // A title the assistant chose: "open:kind:path".
        const [, kind, ...rest] = a.split(':');
        const path = rest.join(':');
        player.list = []; player.item = { path, kind, name: path.split('/').pop(), dir: false }; player.mini = false; player.full = kind !== 'image';
    } else stepItem(a === 'next' ? 1 : -1);
}
let unwireOne = () => {};
onMounted(() => {
    unwireOne = wireOneMedia();
    loadBoxVolume();
    window.addEventListener('jarvis:act', spoken);
    window.addEventListener('keydown', onKey);
    // Lane player-gaps (W-0730): play, pause, stop, previous, next and seek from the system media controls.
    unwireSession = wireMediaSession(navigator, { play: resume, pause, stop: closePlayer, previous: () => stepItem(-1), next: () => stepItem(1), seekBy: seek, seekTo });
    // The player may mount with an item already open (a page with its own layout came before). The watch on the path does not run then.
    if (player.item) {
        showOnSession(navigator, window.MediaMetadata, player.item, path => mediaSrc({ path }));
        if (player.item.kind === 'video' && !videoSrc.value) prepareVideo(player.item);
    }
    window.addEventListener('pagehide', onLeave);
    document.addEventListener('visibilitychange', onHidden);
});
onBeforeUnmount(() => {
    unwireOne();
    closeLive();
    window.removeEventListener('jarvis:act', spoken);
    window.removeEventListener('keydown', onKey);
    window.removeEventListener('pagehide', onLeave);
    document.removeEventListener('visibilitychange', onHidden);
    keep('stop');
    hush(el.value); hush(dub.value);
    // Lane player-gaps (W-0745, W-0730)
    unwireSession();
    clearTimeout(copyTimer); clearTimeout(liveTimer);
});
</script>

<template>
    <section v-if="player.item" ref="root" class="pl" data-media-set 
        :data-tv-layer="small ? null : ''" :data-tv-keys="player.full ? 'own' : null" :style="placeStyle" :inert="away || null"
        @pointerdown="grabStart" @pointermove="grabMove" @pointerup="grabEnd" @pointercancel="grabEnd" @dragstart.prevent
        :class="{ mini: small, away, moving, fresh, touched, song: isAudio, full: player.full, tucked, quiet: player.full && quiet && !mustShow }" :aria-label="player.item.name">
        <div v-if="!tucked && !player.full && !small" class="plh">
            <strong>{{ player.item.name }}</strong>
            <button type="button" class="pli" :aria-label="t('c_personal.ws_prev')" :title="t('c_personal.ws_prev')" @click="stepItem(-1)"><Icon name="previous" /></button>
            <button type="button" class="pli" :aria-label="t('c_personal.ws_next')" :title="t('c_personal.ws_next')" @click="stepItem(1)"><Icon name="next" /></button>
            <button type="button" class="pli" :aria-label="t('c_personal.pl_small')" :title="t('c_personal.pl_small')" @click="goSmall"><Icon name="small-window" /></button>
            <button v-if="isVideo || isAudio" type="button" class="pli" :aria-label="t('c_personal.mdp_full')" :title="t('c_personal.mdp_full')" @click="setFull(true)"><Icon name="fullscreen" /></button>
            <button type="button" class="pli" :aria-label="t('c_personal.md_close')" :title="t('c_personal.md_close')" @click="closePlayer"><Icon name="x" /></button>
        </div>

        <!-- Track and output choices. They stay in reach in the large size and in full screen. -->
        <div v-if="!tucked && !small" class="plc">
            <label v-if="isVideo && tracks.captions.length">{{ t('c_personal.mdp_captions') }}
                <select :value="capPick" :aria-label="t('c_personal.mdp_captions')" @change="pickCaption($event.target.value)">
                    <option value="off">{{ t('c_personal.mdp_off') }}</option>
                    <option v-for="c in tracks.captions" :key="c.lang" :value="c.lang">{{ c.lang === 'und' ? t('c_personal.mdp_default') : c.label }}</option>
                </select>
            </label>
            <label v-if="audioChoices.length > 1">{{ t('c_personal.mdp_audio') }}
                <select :value="audioPick" :aria-label="t('c_personal.mdp_audio')" @change="useAudio($event.target.value)">
                    <option v-for="a in audioChoices" :key="a.id" :value="a.id">{{ a.label }}</option>
                </select>
            </label>
            <label v-if="isAudio && player.sound.connected">{{ t('c_personal.mdp_output') }}
                <select :value="player.sound.output" :aria-label="t('c_personal.mdp_output')" :disabled="!player.sound.canChange" @change="pickOutput($event.target.value)">
                    <option :value="SCREEN">{{ t('c_personal.mdp_this_screen') }}</option>
                    <option v-for="s in player.sound.speakers" :key="s.id" :value="s.id">{{ s.name }}{{ s.group ? ' · ' + t('c_personal.mdp_group', { n: s.members }) : '' }}</option>
                </select>
            </label>
            <Link v-else-if="isAudio && !player.full && player.sound.loaded" href="/settings/sound">{{ t('c_personal.mdp_connect_link') }}</Link>
        </div>
        <p v-if="error && !tucked" class="ple" role="alert">{{ error }}</p>
        <!-- The person played this item before, here or on another device. -->
        <div v-if="offer && !tucked" class="plo" role="group" :aria-label="t('c_personal.plf_offer_label')">
            <p role="status">{{ t('c_personal.plf_offer_text', { time: offer.text }) }}</p>
            <button ref="offerBtn" type="button" class="main" @click="takeOffer(true)">{{ t('c_personal.plf_resume', { time: offer.text }) }}</button>
            <button type="button" @click="takeOffer(false)">{{ t('c_personal.plf_start_again') }}</button>
        </div>

        <!-- Lane player-gaps (W-0745): a file the browser cannot decode waits for its copy. The page says why nothing plays yet. -->
        <div v-if="isVideo && copyState" class="plg" role="status" aria-live="polite">
            <template v-if="copyState.mode === 'wait'">
                <p>{{ t('c_personal.plg_making_copy') }}</p>
                <p v-if="copyState.jobState === 'queued'">{{ t('c_personal.plg_queued') }}</p>
                <p v-if="copyState.progress">{{ t('c_personal.plg_progress', { done: copyState.progress.steps_done, total: copyState.progress.steps_total }) }}
                    <template v-if="copyLeft"> {{ t('c_personal.plg_left', { time: copyLeft }) }}</template></p>
                <progress v-if="copyState.progress" :value="copyState.progress.steps_done" :max="copyState.progress.steps_total" :aria-label="t('c_personal.plg_making_copy')"></progress>
            </template>
            <p v-else-if="copyState.mode === 'needs_worker'">{{ t('c_personal.plg_needs_worker') }}</p>
            <template v-else-if="copyState.mode === 'failed'">
                <p>{{ t('c_personal.plg_failed') }} {{ copyState.message }}</p>
                <button type="button" @click="prepareVideo(player.item, true)">{{ t('c_personal.plg_try_again') }}</button>
            </template>
            <p v-else>{{ copyState.message || t('c_personal.failed') }}</p>
        </div>
        <video v-if="isVideo && videoSrc" ref="el" :key="player.item.path" :src="videoSrc" :aria-label="player.item.name" :controls="!player.full && !small && !live" autoplay playsinline
            @error="liveBroke" @loadeddata="shows = true" @playing="shows = true" @waiting="shows = false" @ended="ended" @loadedmetadata="ready" @play="onPlay" @pause="onPause" @timeupdate="onTime" @seeked="syncDub" @ratechange="syncDub" @volumechange="onVolume" @dblclick="small || setFull(!player.full)">
            <track v-for="c in tracks.captions" :key="c.lang" kind="subtitles" :srclang="c.lang" :label="c.lang === 'und' ? t('c_personal.mdp_default') : c.label" :src="subsSrc(player.item, c.lang)">
        </video>
        <p v-if="slow" class="plwait" role="status"><Icon name="clock" />{{ t('c_personal.pvm_starting') }}</p>
        <!-- The browser knows no length of a film that is changed while it plays, so the player shows its own controls. -->
        <div v-if="live && !player.full && !small && !copyState" class="pls plv">
            <button type="button" @click="toggle">{{ player.playing ? t('c_personal.mdp_pause') : t('c_personal.mdp_play') }}</button>
            <span>{{ clock(now) }}</span>
            <input type="range" min="0" :max="length || 0" step="1" :value="now" :aria-label="t('c_personal.mdp_seek')" @input="seekTo($event.target.value)">
            <span>{{ clock(length) }}</span>
        </div>
        <!-- A sound file beside the video in another language. It plays in step with the picture. -->
        <audio v-if="isVideo && dubSrc" ref="dub" :key="dubSrc" :src="dubSrc" :aria-label="t('c_personal.mdp_audio')" preload="auto" @canplay="syncDub"></audio>
        <audio v-if="isAudio && !remote" ref="el" :key="player.item.path" :src="mediaSrc(player.item)" :aria-label="player.item.name" :controls="!tucked && !player.full && !small" autoplay
            @ended="ended" @play="onPlay" @pause="onPause" @timeupdate="onTime" @loadedmetadata="onAudioReady" @volumechange="onVolume"></audio>
        <!-- A sound file that plays on a speaker: the controls ask the speaker. -->
        <div v-else-if="remote && !tucked" class="plr">
            <p role="status">{{ t('c_personal.mdp_on_speaker', { name: player.sound.outputName || '' }) }}</p>
            <div v-if="!player.full" class="plb">
                <button type="button" @click="resume">{{ t('c_personal.mdp_play') }}</button>
                <button type="button" @click="pause">{{ t('c_personal.mdp_pause') }}</button>
                <button type="button" class="frame-icon-btn" :aria-label="t('c_personal.mdp_quieter')" :title="t('c_personal.mdp_quieter')" @click="toSpeaker('volume_down')"><Icon name="volume-down" /></button>
                <button type="button" class="frame-icon-btn" :aria-label="t('c_personal.mdp_louder')" :title="t('c_personal.mdp_louder')" @click="toSpeaker('volume_up')"><Icon name="volume-up" /></button>
            </div>
        </div>
        <img v-else-if="!isVideo && !isAudio" :src="mediaSrc(player.item)" :alt="player.item.name">

        <!-- A song: its cover or a mark, its name and who plays it. -->
        <div v-if="isAudio && (player.full || small)" class="plm">
            <img v-if="songArt" :src="songArt" alt="">
            <Icon v-else name="music" />
            <div>
                <p>{{ songName }}</p>
                <span v-if="songBy">{{ songBy }}</span>
                <span v-if="player.full && player.list.length > 1">{{ songPlace }}</span>
            </div>
        </div>

        <!-- The small size: the controls stand under the picture. They show while the pointer or the focus is there. -->
        <div v-if="small" class="plw">
            <p v-if="!isAudio" class="plt">{{ player.item.name }}</p>
            <div class="plwb">
                <input v-if="isVideo || isAudio" type="range" min="0" :max="length || 0" step="1" :value="now" :aria-label="t('c_personal.mdp_seek')" @input="seekTo($event.target.value)">
                <div class="plb">
                    <button type="button" class="pli" :aria-label="t('c_personal.ws_prev')" :title="t('c_personal.ws_prev')" @click="stepItem(-1)"><Icon name="previous" /></button>
                    <button type="button" class="pli" :aria-label="player.playing ? t('c_personal.mdp_pause') : t('c_personal.mdp_play')" @click="toggle"><Icon :name="player.playing ? 'pause' : 'play'" /></button>
                    <button type="button" class="pli" :aria-label="t('c_personal.ws_next')" :title="t('c_personal.ws_next')" @click="stepItem(1)"><Icon name="next" /></button>
                    <button type="button" class="pli" :aria-label="t('c_personal.pl_big')" :title="t('c_personal.pl_big')" @click="setFull(true)"><Icon name="fullscreen" /></button>
                    <button type="button" class="pli" :aria-label="t('c_personal.pl_edge')" :title="t('c_personal.pl_edge')" @click="putAway"><Icon name="chevron-right" /></button>
                    <button type="button" class="pli" :aria-label="t('c_personal.md_close')" :title="t('c_personal.md_close')" @click="closePlayer"><Icon name="x" /></button>
                </div>
            </div>
        </div>

        <!-- One slim row of controls for the full size. A remote or a keyboard reaches every one. -->
        <div v-if="player.full" class="plf">
            <p v-if="!isAudio" class="plt">{{ player.item.name }}</p>
            <div class="pls">
                <span>{{ clock(now) }}</span>
                <input ref="seekBar" type="range" min="0" :max="length || 0" step="1" :value="now" :aria-label="t('c_personal.mdp_seek')" @input="seekTo($event.target.value)">
                <span>{{ clock(length) }}</span>
            </div>
            <div ref="bar" class="plb">
                <button type="button" class="pli" :aria-label="t('c_personal.ws_prev')" :title="t('c_personal.ws_prev')" @click="stepItem(-1)"><Icon name="previous" /></button>
                <button type="button" class="pli" :aria-label="t('c_personal.mdp_back30')" :title="t('c_personal.mdp_back30')" @click="seek(-30)"><Icon name="rewind" /></button>
                <button ref="playBtn" type="button" class="pli main" :aria-label="player.playing ? t('c_personal.mdp_pause') : t('c_personal.mdp_play')" @click="toggle"><Icon :name="player.playing ? 'pause' : 'play'" /></button>
                <button type="button" class="pli" :aria-label="t('c_personal.mdp_fwd30')" :title="t('c_personal.mdp_fwd30')" @click="seek(30)"><Icon name="fast-forward" /></button>
                <button type="button" class="pli" :aria-label="t('c_personal.ws_next')" :title="t('c_personal.ws_next')" @click="stepItem(1)"><Icon name="next" /></button>
                <span class="plz"></span>
                <button type="button" class="pli" :aria-pressed="silent" :aria-label="t('c_personal.mdp_mute')" :title="t('c_personal.mdp_mute')" @click="mute(!silent)"><Icon :name="silent ? 'mute' : 'volume'" /></button>
                <input class="plv2" type="range" min="0" max="1" step="0.05" :value="silent ? 0 : loud" :aria-label="t('c_personal.mdp_volume')" @input="setVolume(Number($event.target.value))">
                <button v-if="player.list.length > 1" type="button" class="pli" :aria-expanded="showList" :aria-label="t('c_personal.pl_list')" :title="t('c_personal.pl_list')" @click="openList"><Icon name="list-checks" /></button>
                <button v-if="tracks.captions.length" type="button" class="pli" :aria-pressed="player.subs" :aria-label="t('c_personal.pl_subs')" :title="t('c_personal.pl_subs')" @click="subs(!player.subs)"><Icon name="captions" /></button>
                <button v-if="canGrow()" type="button" class="pli" :aria-label="t('c_personal.mdp_full')" :title="t('c_personal.mdp_full')" @click="setFull(true)"><Icon name="fullscreen" /></button>
                <button type="button" class="pli" :aria-label="t('c_personal.pl_small')" :title="t('c_personal.pl_small')" @click="goSmall"><Icon name="small-window" /></button>
                <button type="button" class="pli" :aria-label="t('c_personal.md_close')" :title="t('c_personal.md_close')" @click="shut"><Icon name="x" /></button>
            </div>
        </div>

        <div v-if="showList && player.full" ref="listBox" class="plq">
            <button type="button" class="plqa" :aria-pressed="player.autoplay" @click="setAutoplay(!player.autoplay)">{{ t('c_personal.pl_autoplay') }}</button>
            <ol>
                <li v-for="it in player.list.filter(i => !i.dir)" :key="it.path">
                    <button type="button" :aria-current="it.path === player.item.path" @click="player.item = it">{{ it.title || it.name }}</button>
                </li>
            </ol>
        </div>
    </section>
    <!-- The small player is behind the edge. This tab brings it back. -->
    <button v-if="away" ref="tab" type="button" class="pltab" :class="place.side" :style="{ top: place.y + 'px' }" :aria-label="t('c_personal.pl_from_edge')" :title="t('c_personal.pl_from_edge')" @click="bringBack"><Icon :name="place.side === 'left' ? 'chevron-right' : 'chevron-left'" /></button>
    <NowPlaying />
</template>

<style scoped>
/* Under the frame's header, above the touch bar (cga/frame.css) and above the note of the microphone, so its own buttons stay in reach. */
.pl { position: fixed; z-index: 80; inset: calc(var(--frame-head-h, 4rem) + 0.75rem) 3rem calc(var(--frame-foot-h, 0rem) + 4.25rem); display: flex; flex-direction: column; gap: 0.5rem; padding: 0.75rem; border-radius: 1rem;
    background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); border: 1px solid var(--gov-border-strong, currentColor); box-shadow: var(--shadow-lg); }
.pl.mini { inset-block: auto calc(var(--cmdbar-h, 3.5rem) + 1rem); inset-inline: calc(var(--shell-rail-w, 0rem) + 1.5rem) auto; inline-size: min(24rem, 80vw); gap: 0; padding: 0; border: 0; background: none; box-shadow: none; pointer-events: none; }
.pl.mini > * { pointer-events: auto; }
.pl.mini video, .pl.mini > img, .pl.mini .plm { cursor: grab; touch-action: none; user-select: none; border-radius: 0.9rem; box-shadow: var(--shadow-lg); }
.pl.mini video { flex: none; block-size: auto; aspect-ratio: auto 16 / 9; max-block-size: 45vh; background: var(--cc-black); }
.pl.mini.moving :is(video, img, .plm) { cursor: grabbing; }
.pl.mini.away { visibility: hidden; }
.plw { margin-block-start: 0.35rem; }
.plw .plt, .plwb { border-radius: 0.9rem; background: color-mix(in oklch, var(--cc-black) 85%, transparent); color: var(--cc-white); transition: opacity 0.15s; }
.plw .plt { margin: 0 0 0.25rem; padding: 0.2rem 0.75rem; font-size: 0.85rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.plwb { padding: 0.15rem 0.5rem; }
.plwb input { display: block; inline-size: 100%; block-size: 1rem; }
.pl.mini .plb { flex-wrap: nowrap; gap: 0; justify-content: space-between; }
.pl.mini .plb button { min-height: 2.5rem; min-width: 2.5rem; padding: 0; border: 0; border-radius: 50%; background: transparent; color: var(--cc-white); }
.pl.mini .plb button:hover { background: color-mix(in oklch, var(--cc-white) 18%, transparent); }
/* Out of use, only the picture stays. The name comes for a moment with a new item, the controls with the pointer or the focus. */
.pl.mini:not(:hover, .touched, :has(:focus-visible)) .plwb, .pl.mini:not(:hover, .fresh, :has(:focus-visible)) .plw .plt { opacity: 0; }
.pl.mini:not(:hover, .touched, :has(:focus-visible)) .plw, .pl.mini.moving .plw { pointer-events: none; }
.pltab { position: fixed; z-index: 80; display: grid; place-items: center; inline-size: 2.75rem; block-size: 5.5rem; border: 1px solid color-mix(in oklch, var(--cc-white) 25%, transparent); background: color-mix(in oklch, var(--cc-black) 85%, transparent); color: var(--cc-white); cursor: pointer; }
.pltab.left { left: 0; border-radius: 0 0.9rem 0.9rem 0; }
.pltab.right { right: 0; border-radius: 0.9rem 0 0 0.9rem; }
.pltab:focus-visible { outline: 3px solid var(--cc-gold-400); outline-offset: 2px; }
/* A sound file in the small size: only the sound element stays, with no box. The strip shows it. */
.pl.tucked { inset-block: auto 0; inset-inline: 0 auto; width: 0; height: 0; padding: 0; border: 0; box-shadow: none; overflow: hidden; }
.pl.full { inset: 0; z-index: 200; border-radius: 0; border: 0; padding: 0; gap: 0; background: var(--cc-black); color: var(--cc-white); }
.plh, .plc { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
.plh strong { margin-inline-end: auto; overflow-wrap: anywhere; }
.plh button, .plb button { min-height: 2.6rem; padding: 0.3rem 0.8rem; border-radius: 0.6rem; border: 1px solid var(--gov-border, currentColor); background: transparent; color: inherit; cursor: pointer; }
.plh button[aria-pressed="true"], .plb button[aria-pressed="true"] { background: var(--gov-primary, Highlight); color: var(--gov-primary-fg, HighlightText); }
.pl button:focus-visible, .pl select:focus-visible, .pl input:focus-visible, .pl a:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 2px; }
.plc label { display: inline-flex; align-items: center; gap: 0.4rem; }
.plc select { min-height: 2.6rem; padding: 0.2rem 0.5rem; border-radius: 0.6rem; border: 1px solid var(--gov-border, currentColor); background: var(--gov-surface, Canvas); color: inherit; }
.pl.full .plc { position: absolute; z-index: 2; inset-block: 1rem auto; inset-inline: auto 1rem; padding: 0.5rem 0.75rem; border-radius: 0.75rem; background: color-mix(in oklch, var(--cc-black) 70%, transparent); font-size: 0.95rem; }
.pl.full .plc:empty { display: none; }
.pl.full .plc select { background: var(--cc-gray-950); color: var(--cc-white); border-color: var(--cc-white); min-height: 2.6rem; font-size: 0.95rem; }
.ple { margin: 0; color: var(--gov-danger); }
.plo { display: flex; flex-wrap: wrap; align-items: center; gap: 0.6rem; padding: 0.5rem 0.75rem; border-radius: 0.75rem; border: 2px solid var(--gov-primary, Highlight); }
.plo p { margin: 0 auto 0 0; }
.plo button { min-height: 2.8rem; padding: 0.4rem 1rem; border-radius: 0.6rem; border: 1px solid var(--gov-border-strong, currentColor); background: transparent; color: inherit; font: inherit; cursor: pointer; }
.plo button.main { background: var(--gov-primary, Highlight); color: var(--gov-primary-fg, HighlightText); font-weight: 700; }
.pl.full .plo { position: absolute; z-index: 3; inset: 40% 10% auto; justify-content: center; padding: 1.25rem; background: var(--cc-black); color: var(--cc-white); border-color: var(--cc-white); font-size: 1.35rem; }
.pl.full .plo p { flex-basis: 100%; margin: 0; text-align: center; }
.pl.full .plo button { min-height: 4rem; padding: 0.5rem 1.6rem; font-size: 1.35rem; border: 2px solid var(--cc-white); background: var(--cc-gray-950); color: var(--cc-white); }
.pl.full .plo button.main { background: var(--cc-white); color: var(--cc-black); }
.pl.full .ple { position: absolute; z-index: 2; inset-block: 1rem auto; inset-inline: 1rem auto; padding: 0.5rem 0.75rem; border-radius: 0.75rem; background: var(--cc-black); color: var(--status-danger-fg); }
.pl video, .pl > img { flex: 1; min-height: 0; width: 100%; object-fit: contain; }
.pl audio { width: 100%; }
.plr p { margin: 0 0 0.5rem; }
.plb .frame-icon-btn { padding-inline: 0.6rem; min-width: 2.6rem; justify-content: center; }
.plb { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 0.6rem; }
.plm { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 1rem; padding: 2rem 2rem 9rem; text-align: center; }
.plm :deep(svg) { inline-size: min(9rem, 20vh); block-size: min(9rem, 20vh); color: var(--cc-gold-400); }
.plm img { inline-size: min(20rem, 45vh); block-size: min(20rem, 45vh); object-fit: cover; border-radius: 1rem; }
.plm span { display: block; }
.pl.mini .plm { flex: none; flex-direction: row; justify-content: flex-start; gap: 0.75rem; padding: 0.6rem 0.9rem; text-align: start; background: var(--cc-gray-900); color: var(--cc-white); outline: 1px solid color-mix(in oklch, var(--cc-white) 25%, transparent); }
.pl.mini .plm > div { min-inline-size: 0; }
.pl.mini .plm :deep(svg), .pl.mini .plm img { flex: none; inline-size: 3rem; block-size: 3rem; border-radius: 0.5rem; }
.pl.mini .plm p { font-size: 1rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pl.mini .plm span { font-size: 0.85rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.plm p { margin: 0; font-size: clamp(1.6rem, 4vw, 3.2rem); font-weight: 700; overflow-wrap: anywhere; }
.plm span { font-size: 1.35rem; color: var(--cc-gray-300); font-variant-numeric: tabular-nums; }
.plf { position: absolute; z-index: 1; inset: auto 0 0; display: flex; flex-direction: column; gap: 0.15rem; padding: 2.5rem 1.25rem 0.6rem; background: linear-gradient(to top, color-mix(in oklch, var(--cc-black) 88%, transparent), transparent); transition: opacity 0.2s; }
.plwait { position: absolute; z-index: 1; inset: 0; display: flex; align-items: center; justify-content: center; gap: 0.6rem; margin: 0; pointer-events: none; color: var(--cc-white); text-shadow: 0 0 0.5rem var(--cc-black); font-size: 1.1rem; }
.pl.quiet { cursor: none; }
.pl.quiet .plf, .pl.quiet .plc { opacity: 0; pointer-events: none; }
.plf .plt { margin: 0; font-size: 1rem; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pls { display: flex; align-items: center; gap: 0.75rem; font-size: 0.9rem; font-variant-numeric: tabular-nums; }
.pls input { flex: 1; height: 1.5rem; }
.pl input[type="range"] { accent-color: var(--cc-gold-400); }
.plv { font-size: 1rem; }
.plv button { min-height: 2.6rem; padding: 0.3rem 0.8rem; border-radius: 0.6rem; border: 1px solid var(--gov-border, currentColor); background: transparent; color: inherit; cursor: pointer; }
.pli { display: inline-flex; align-items: center; justify-content: center; min-width: 2.6rem; }
.pli :deep(svg) { inline-size: 1.3rem; block-size: 1.3rem; }
.pl.full .plb { flex-wrap: nowrap; justify-content: flex-start; gap: 0.25rem; }
.pl.full .plb button { min-height: 2.75rem; min-width: 2.75rem; padding: 0; border: 0; border-radius: 50%; background: transparent; color: var(--cc-white); }
.pl.full .plb button:hover { background: color-mix(in oklch, var(--cc-white) 18%, transparent); }
.pl.full .plb button.main { background: var(--cc-white); color: var(--cc-black); }
.plz { flex: 1; }
.plv2 { inline-size: 6.5rem; }
@media (max-width: 40rem) { .plv2 { display: none; } .plf { padding-inline: 0.5rem; } }
.pl.full .plb button[aria-pressed="true"] { background: var(--cc-white); color: var(--cc-black); }
.pl.full button:focus-visible, .pl.full select:focus-visible, .pl.full input:focus-visible { outline: 4px solid var(--cc-gold-400); outline-offset: 3px; }
.plg { display: flex; flex-direction: column; gap: 0.4rem; padding: 0.75rem 1rem; border-radius: 0.75rem; border: 2px solid var(--gov-border-strong, currentColor); }
.plg p { margin: 0; }
.plg progress { width: 100%; height: 1rem; }
.plg button { align-self: flex-start; min-height: 2.8rem; padding: 0.4rem 1rem; border-radius: 0.6rem; border: 1px solid var(--gov-border-strong, currentColor); background: transparent; color: inherit; font: inherit; cursor: pointer; }
.pl.full .plg { margin: auto; max-width: 40rem; font-size: 1.35rem; border-color: var(--cc-white); }
.plq { position: absolute; z-index: 2; inset-block: 1rem 8.5rem; inset-inline: auto 1rem; inline-size: min(26rem, 90vw); overflow-y: auto; padding: 0.75rem; border-radius: 1rem; background: color-mix(in oklch, var(--cc-black) 88%, transparent); }
.plq ol { margin: 0; padding: 0; list-style: none; }
.plq button { inline-size: 100%; min-height: 2.6rem; padding: 0.35rem 0.6rem; border: 0; border-radius: 0.6rem; background: transparent; color: inherit; font: inherit; cursor: pointer; text-align: start; overflow-wrap: anywhere; }
.plq button:hover { background: color-mix(in oklch, var(--cc-white) 14%, transparent); }
.plq button[aria-current="true"] { font-weight: 700; color: var(--cc-gold-400); }
.plq .plqa { margin-block-end: 0.5rem; border: 1px solid var(--cc-white); text-align: center; }
.plq .plqa[aria-pressed="true"] { background: var(--cc-white); color: var(--cc-black); }
</style>
<style>
html[data-film] :is(.app-header, .frame-spaces) { visibility: hidden; }
html[data-film], html[data-film] :is(body, main, .app-main, .frame-main) { scrollbar-width: none; }
html[data-film] ::-webkit-scrollbar { display: none; }
/* A mark that moves behind the film made the screen draw twice as often as the film needs (a Raspberry Pi 3). */
html[data-film] :not(.pl, .pl *), html[data-film] :not(.pl, .pl *)::before, html[data-film] :not(.pl, .pl *)::after { animation: none !important; }
</style>
