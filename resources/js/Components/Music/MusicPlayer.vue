<script setup>
/**
 * Lane music-library (W-0621, W-0554): what plays from the queue of this screen, on the Music page.
 *
 * The sound comes from the one player of the app (Components/Jarvis/Player.vue), so a song has the same controls
 * as a film: full size, small size, the list, the remote. It plays on when the person leaves this page.
 * The queue comes from the server, so a spoken "next" or "pause" reaches the player too: the page reads the
 * queue again and passes the new state in, and this part gives it to the player.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { playItem, player } from '@/lib/player';
import { sayToPage } from '@/lib/spokenAct';
import { queueCommand, queueItems } from '@/lib/musicQueue.js';

const props = defineProps({
    tracks: { type: Array, default: () => [] },
    position: { type: Number, default: 0 },
    state: { type: String, default: 'stopped' },
    volume: { type: Number, default: null },
    version: { type: Number, default: 0 },
    canChange: { type: Boolean, default: true },
    /** False until the page has read the queue one time. */
    ready: { type: Boolean, default: true },
});
const emit = defineEmits(['report']);
const { t } = useI18n();

const items = computed(() => queueItems(props.tracks));
// The song of this queue that the player has now, or null.
const mine = computed(() => items.value.find(i => i.path === player.item?.path) || null);
const at = computed(() => mine.value?.place ?? Math.max(0, Math.min(props.tracks.length - 1, props.position)));
const now = computed(() => props.tracks[at.value] || null);
const audible = computed(() => !!now.value && !now.value.hidden && !!now.value.src);
const playing = computed(() => !!mine.value && player.playing);
// A browser that cannot switch the sound tracks of a file plays the first one, and the page says so.
const noSwitch = computed(() => (now.value?.audio_streams || 1) > 1 && !('audioTracks' in HTMLMediaElement.prototype));
const fmt = s => (s ? `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}` : '');

function start(place) {
    const item = items.value.find(i => i.place >= place) || items.value[0];
    if (item) playItem(item, items.value);
}
function toggle() { if (mine.value) sayToPage('player', playing.value ? 'pause' : 'resume'); else start(at.value); }
function go(n) { if (mine.value) sayToPage('player', n > 0 ? 'next' : 'previous'); else start(Math.max(0, at.value + n)); }
function setFull(on) { if (!mine.value) start(at.value); else sayToPage('player', on ? 'full' : 'small'); }

/* A new version of the queue is a command: a spoken one, or one of another page. */
let before = null;
watch(() => props.version, () => {
    const what = queueCommand(before, { state: props.state, volume: props.volume, position: props.position }, mine.value, items.value);
    before = props.ready ? { volume: props.volume } : null;
    if (what.volume !== null) sayToPage('player', `volume:${what.volume}`);
    if (what.act === 'start') start(props.position);
    else if (what.act) { player.list = items.value; sayToPage('player', what.act); }
    else if (mine.value) report();
}, { immediate: true });
watch(() => props.ready, () => { before ??= { volume: props.volume }; });

/* The node hears what plays now, so a spoken "next" or "louder" starts from the right place. */
let timer = null;
function report() {
    if (!props.canChange || !mine.value) return;
    clearTimeout(timer);
    timer = setTimeout(() => { if (mine.value) emit('report', { position: mine.value.place, state: player.playing ? 'playing' : 'paused', volume: player.level }); }, 300);
}
watch(() => [mine.value?.path, player.playing, player.level], report);
watch(mine, (is, was) => { if (was && !is && props.canChange) emit('report', { position: was.place, state: 'stopped' }); });
onBeforeUnmount(() => clearTimeout(timer));
defineExpose({ setFull });
</script>

<template>
    <section class="mus-player" :aria-label="t('c_personal.mus_player')">
        <p v-if="!tracks.length" class="muted">{{ t('c_personal.mus_queue_empty') }}</p>
        <template v-else>
            <p class="mus-title">{{ audible ? now.title : t('c_personal.mus_hidden') }}</p>
            <p v-if="audible && (now.artist || now.album)" class="mus-sub">{{ [now.artist, now.album].filter(Boolean).join(' · ') }}</p>
            <p class="muted">{{ t('c_personal.mus_of', { n: at + 1, total: tracks.length }) }}<template v-if="audible && now.duration"> · {{ fmt(now.duration) }}</template></p>
            <div class="mus-controls cluster">
                <Btn variant="secondary" :disabled="at === 0" @click="go(-1)"><Icon name="previous" size="sm" />{{ t('c_personal.mus_prev') }}</Btn>
                <Btn variant="primary" :disabled="!items.length" @click="toggle"><Icon :name="playing ? 'pause' : 'play'" size="sm" />{{ playing ? t('c_personal.mus_pause') : t('c_personal.mus_play') }}</Btn>
                <Btn variant="secondary" :disabled="at + 1 >= tracks.length" @click="go(1)"><Icon name="next" size="sm" />{{ t('c_personal.mus_next') }}</Btn>
                <Btn variant="secondary" :disabled="!items.length" @click="setFull(true)"><Icon name="fullscreen" size="sm" />{{ t('c_personal.mus_full') }}</Btn>
            </div>
            <p v-if="noSwitch" class="muted">{{ t('c_personal.mus_sound_no_switch', { n: now.audio_streams }) }}</p>
        </template>
    </section>
</template>

<style scoped>
.mus-player { padding: 1rem; border-radius: 0.75rem; border: 1px solid var(--gov-border-strong, currentColor); }
.mus-title { font-size: 1.4em; font-weight: 700; margin: 0; }
.mus-sub { margin: 0.25rem 0; }
.mus-controls { flex-wrap: wrap; gap: 0.5rem; align-items: center; margin-top: 0.5rem; }
</style>
