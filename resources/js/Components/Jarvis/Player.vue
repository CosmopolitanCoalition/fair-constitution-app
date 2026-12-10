<script setup>
/* Large over the page, or small in the corner while you use other screens. */
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { closePlayer, mediaSrc, player, setAutoplay, stepItem, subsSrc } from '@/lib/player';

const { t } = useI18n();
const el = ref(null);
const showList = ref(false);
function subs(on) {
    player.subs = on;
    const track = el.value?.textTracks?.[0];
    if (track) track.mode = on ? 'showing' : 'disabled';
}
const ended = () => { if (player.autoplay) stepItem(1); };
function spoken(e) {
    if (e.detail.act !== 'player') return;
    const a = e.detail.arg;
    if (a === 'pause') el.value?.pause();
    else if (a === 'resume') el.value?.play?.();
    else if (a === 'close') closePlayer();
    else if (a === 'small') player.mini = true;
    else if (a === 'big') player.mini = false;
    else if (a === 'subson' || a === 'subsoff') subs(a === 'subson');
    else if (a === 'forward' || a === 'rewind') { if (el.value?.currentTime !== undefined) el.value.currentTime += a === 'forward' ? 30 : -30; }
    else if (a === 'playlist' || a === 'noplaylist') showList.value = a === 'playlist';
    else if (a.startsWith('goto:')) { if (el.value?.currentTime !== undefined) el.value.currentTime = Number(a.slice(5)); }
    else stepItem(a === 'next' ? 1 : -1);
}
onMounted(() => window.addEventListener('jarvis:act', spoken));
onBeforeUnmount(() => window.removeEventListener('jarvis:act', spoken));
</script>

<template>
    <section v-if="player.item" class="pl" :class="{ mini: player.mini }" :aria-label="player.item.name">
        <div class="plh">
            <strong>{{ player.item.name }}</strong>
            <button type="button" @click="stepItem(-1)">{{ t('c_personal.ws_prev') }}</button>
            <button type="button" @click="stepItem(1)">{{ t('c_personal.ws_next') }}</button>
            <button type="button" @click="player.mini = !player.mini">{{ player.mini ? t('c_personal.pl_big') : t('c_personal.pl_small') }}</button>
            <button v-if="player.item.kind === 'video'" type="button" :aria-pressed="player.subs" @click="subs(!player.subs)">{{ t('c_personal.pl_subs') }}</button>
            <button type="button" :aria-pressed="player.autoplay" @click="setAutoplay(!player.autoplay)">{{ t('c_personal.pl_autoplay') }}</button>
            <button type="button" :aria-pressed="showList" @click="showList = !showList">{{ t('c_personal.pl_list') }}</button>
            <button type="button" @click="closePlayer">{{ t('c_personal.md_close') }}</button>
        </div>
        <video v-if="player.item.kind === 'video'" ref="el" :key="player.item.path" :src="mediaSrc(player.item)" controls autoplay playsinline @ended="ended" @loadedmetadata="subs(player.subs)"><track kind="subtitles" :src="subsSrc(player.item)" :label="t('c_personal.pl_subs')"></video>
        <audio v-else-if="player.item.kind === 'audio'" ref="el" :key="player.item.path" :src="mediaSrc(player.item)" controls autoplay @ended="ended"></audio>
        <img v-else :src="mediaSrc(player.item)" :alt="player.item.name">
        <ol v-if="showList && !player.mini" class="plq">
            <li v-for="it in player.list.filter(i => !i.dir)" :key="it.path">
                <button type="button" :aria-current="it.path === player.item.path" @click="player.item = it">{{ it.name }}</button>
            </li>
        </ol>
    </section>
</template>

<style scoped>
.pl { position: fixed; z-index: 80; inset: 3rem 3rem 6rem; display: flex; flex-direction: column; gap: 0.5rem; padding: 0.75rem; border-radius: 1rem;
    background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); border: 1px solid var(--gov-border-strong, currentColor); box-shadow: 0 10px 36px rgb(0 0 0 / 0.6); }
.pl.mini { inset: auto auto 6rem 1.5rem; width: min(26rem, 90vw); }
.plh { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
.plh strong { margin-inline-end: auto; overflow-wrap: anywhere; }
.plh button { min-height: 2.6rem; padding: 0.3rem 0.8rem; border-radius: 0.6rem; border: 1px solid var(--gov-border, currentColor); background: transparent; color: inherit; cursor: pointer; }
.plh button[aria-pressed="true"] { background: var(--gov-primary, Highlight); color: var(--gov-primary-fg, HighlightText); }
.plh button:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 2px; }
.pl video, .pl img { flex: 1; min-height: 0; width: 100%; object-fit: contain; }
.pl.mini video, .pl.mini img { flex: none; max-height: 14rem; }
.pl audio { width: 100%; }
.plq { max-height: 30%; overflow-y: auto; margin: 0; }
.plq button { background: transparent; border: 0; color: inherit; cursor: pointer; padding: 0.35rem; text-align: start; }
.plq button[aria-current="true"] { font-weight: 700; text-decoration: underline; }
</style>
