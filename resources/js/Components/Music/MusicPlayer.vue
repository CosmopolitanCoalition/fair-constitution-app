<script setup>
/**
 * Lane music-library (W-0621, W-0554): the music player of this screen.
 *
 * It plays the queue of this screen. The queue comes from the server, so a spoken "next" or
 * "pause" reaches this player too: the page reads the queue again and passes the new state in.
 * The player has a full-screen view with large controls for a remote or a keyboard.
 * When a file holds several sound tracks, the person chooses one. A browser that cannot switch
 * the sound tracks of a file plays the first one and says so.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import { setSessionState, showOnSession, wireMediaSession } from '@/lib/mediaSession';

const props = defineProps({
    tracks: { type: Array, default: () => [] },
    position: { type: Number, default: 0 },
    state: { type: String, default: 'stopped' },
    volume: { type: Number, default: null },
    version: { type: Number, default: 0 },
    canChange: { type: Boolean, default: true },
});
const emit = defineEmits(['report']);
const { t } = useI18n();

const root = ref(null), el = ref(null), playBtn = ref(null);
const at = ref(0), full = ref(false), playing = ref(false), level = ref(0.6);
const inside = ref([]), pick = ref(0), noSwitch = ref(false);
const now = computed(() => props.tracks[at.value] || null);
const audible = computed(() => !!now.value && !now.value.hidden && !!now.value.src);

const fmt = s => (s ? `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}` : '');

/* The server state wins when it changes: a spoken command or another page moved the queue. */
watch(() => props.version, () => {
    at.value = Math.max(0, Math.min(props.tracks.length - 1, props.position));
    if (props.volume !== null) setLevel(props.volume / 100, false);
    nextTick(() => { if (props.state === 'playing') start(); else el.value?.pause(); });
}, { immediate: true });

function start() { if (audible.value) el.value?.play?.()?.catch(() => {}); }
function toggle() { if (!el.value) return; if (el.value.paused) start(); else el.value.pause(); }
function go(n) {
    const next = at.value + n;
    if (next < 0 || next >= props.tracks.length) return;
    at.value = next;
    report('playing');
    nextTick(start);
}
function setLevel(v, keep = true) {
    level.value = Math.max(0, Math.min(1, v));
    if (el.value) el.value.volume = level.value;
    if (keep) report(playing.value ? 'playing' : 'paused');
}
/* Lane display (W-0730): the play and pause buttons of a headset, and the media controls of the system.
   They act on the player that started last, so this player takes them each time it starts. */
let unwire = null;
function onPlay() {
    playing.value = true;
    const hands = { play: start, pause: () => el.value?.pause(), stop: () => el.value?.pause(), next: () => go(1), previous: () => go(-1),
        seekBy: s => { if (el.value) el.value.currentTime = Math.max(0, el.value.currentTime + s); }, seekTo: s => { if (el.value) el.value.currentTime = s; } };
    if (unwire) unwire.take(); else unwire = wireMediaSession(navigator, hands);
    showOnSession(navigator, window.MediaMetadata, now.value);
    setSessionState(navigator, true);
    report('playing');
}
function onPause() {
    playing.value = false;
    if (unwire?.holds()) setSessionState(navigator, false);
    report('paused');
}
function report(state) { if (props.canChange) emit('report', { position: at.value, state }); }
const ended = () => { if (at.value + 1 < props.tracks.length) go(1); else { playing.value = false; report('stopped'); } };

/* The sound tracks inside one file. Only some browsers can switch them. */
function readInside() {
    inside.value = []; pick.value = 0; noSwitch.value = false;
    if (el.value) el.value.volume = level.value;
    const want = now.value?.audio_streams || 1;
    const list = el.value?.audioTracks;
    if (list && list.length > 1) {
        for (let i = 0; i < list.length; i++) {
            inside.value.push({ i, label: list[i].label || list[i].language || t('c_personal.mus_sound_n', { n: i + 1 }) });
            if (list[i].enabled) pick.value = i;
        }
    } else if (want > 1) noSwitch.value = true;
}
function useInside(i) {
    const list = el.value?.audioTracks;
    pick.value = Number(i);
    if (list) for (let n = 0; n < list.length; n++) list[n].enabled = n === pick.value;
}

/* Full screen: the player covers the display, and the browser's own full screen is asked for too. */
function setFull(on) {
    full.value = on;
    if (on) {
        root.value?.requestFullscreen?.()?.catch(() => {});
        nextTick(() => playBtn.value?.$el?.focus?.());
    } else if (document.fullscreenElement) document.exitFullscreen?.()?.catch(() => {});
}
const onFullChange = () => { if (!document.fullscreenElement && full.value) full.value = false; };
function onKey(e) {
    if (e.defaultPrevented) return;
    // A media key acts on one player: the one that started last. Before its first start, this player takes a key only while no other player shows an item.
    if (e.key.startsWith('Media') ? (unwire ? !unwire.holds() : !!navigator.mediaSession?.metadata) : !full.value) return;
    const keys = {
        ' ': toggle, MediaPlayPause: toggle, MediaPlay: start, MediaPause: () => el.value?.pause(), MediaStop: () => el.value?.pause(), MediaTrackNext: () => go(1), MediaTrackPrevious: () => go(-1),
        ArrowRight: () => go(1), ArrowLeft: () => go(-1), ArrowUp: () => setLevel(level.value + 0.1), ArrowDown: () => setLevel(level.value - 0.1),
        Escape: () => setFull(false), BrowserBack: () => setFull(false),
    };
    if (!keys[e.key] || (e.target.tagName === 'SELECT' && e.key.startsWith('Arrow'))) return;
    e.preventDefault();
    keys[e.key]();
}
onMounted(() => { document.addEventListener('fullscreenchange', onFullChange); window.addEventListener('keydown', onKey, true); });
onBeforeUnmount(() => { document.removeEventListener('fullscreenchange', onFullChange); window.removeEventListener('keydown', onKey, true); unwire?.(); });
defineExpose({ setFull });
</script>

<template>
    <section ref="root" class="mus-player" :class="{ full }" :aria-label="t('c_personal.mus_player')">
        <p v-if="!tracks.length" class="muted">{{ t('c_personal.mus_queue_empty') }}</p>
        <template v-else>
            <div class="mus-now">
                <p class="mus-title">{{ audible ? now.title : t('c_personal.mus_hidden') }}</p>
                <p v-if="audible && (now.artist || now.album)" class="mus-sub">{{ [now.artist, now.album].filter(Boolean).join(' · ') }}</p>
                <p class="muted">{{ t('c_personal.mus_of', { n: at + 1, total: tracks.length }) }}<template v-if="audible && now.duration"> · {{ fmt(now.duration) }}</template></p>
            </div>
            <audio v-if="audible" ref="el" :key="now.id" :src="now.src" :aria-label="now.title" :controls="!full" preload="auto"
                @loadedmetadata="readInside" @ended="ended" @play="onPlay" @pause="onPause"></audio>
            <div class="mus-controls cluster">
                <Btn variant="secondary" :disabled="at === 0" @click="go(-1)">{{ t('c_personal.mus_prev') }}</Btn>
                <Btn ref="playBtn" variant="primary" :disabled="!audible" @click="toggle">{{ playing ? t('c_personal.mus_pause') : t('c_personal.mus_play') }}</Btn>
                <Btn variant="secondary" :disabled="at + 1 >= tracks.length" @click="go(1)">{{ t('c_personal.mus_next') }}</Btn>
                <label class="mus-vol">{{ t('c_personal.mus_volume') }}
                    <input type="range" min="0" max="100" :value="Math.round(level * 100)" @change="setLevel($event.target.value / 100)">
                </label>
                <Btn variant="secondary" @click="setFull(!full)">{{ full ? t('c_personal.mus_full_leave') : t('c_personal.mus_full') }}</Btn>
            </div>
            <label v-if="inside.length" class="mus-sound">{{ t('c_personal.mus_sound_track') }}
                <select class="select" :value="pick" @change="useInside($event.target.value)">
                    <option v-for="a in inside" :key="a.i" :value="a.i">{{ a.label }}</option>
                </select>
            </label>
            <p v-else-if="noSwitch" class="muted">{{ t('c_personal.mus_sound_no_switch', { n: now.audio_streams }) }}</p>
            <div v-if="full" tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" class="mus-up"><ol>
                <li v-for="(tr, i) in tracks" :key="i" :aria-current="i === at ? 'true' : undefined">{{ tr.hidden ? t('c_personal.mus_hidden') : tr.title }}</li>
            </ol></div>
        </template>
    </section>
</template>

<style scoped>
.mus-player { padding: 1rem; border-radius: 0.75rem; border: 1px solid var(--gov-border-strong, currentColor); }
.mus-player.full { position: fixed; inset: 0; z-index: 60; display: flex; flex-direction: column; justify-content: center; align-items: center; gap: 1.5rem;
    background: var(--gov-surface); color: var(--gov-fg); border: 0; border-radius: 0; font-size: 1.5rem; overflow: auto; }
.mus-player.full .btn { font-size: 1.4rem; min-height: 3.5rem; min-width: 6rem; }
.mus-title { font-size: 1.4em; font-weight: 700; margin: 0; }
.mus-sub { margin: 0.25rem 0; }
.mus-controls { flex-wrap: wrap; gap: 0.5rem; align-items: center; margin-top: 0.5rem; }
.mus-vol, .mus-sound { display: inline-flex; gap: 0.5rem; align-items: center; }
.mus-up { max-height: 30vh; overflow: auto; }
.mus-up li[aria-current="true"] { font-weight: 700; }
</style>
