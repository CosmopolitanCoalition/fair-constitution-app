<script setup>
/*
 * The now-playing strip of the display. It shows what plays while you use other screens:
 * a sound file of this screen that is in the small size, or what the chosen speaker plays.
 * Pause, play and next are on the strip. Opening it brings the player back.
 */
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { sayToPage } from '@/lib/spokenAct';
import { loadNow, onSpeaker, player, speakerAct } from '@/lib/player';

const { t } = useI18n();
const page = usePage();
let timer = null;

// A sound file of this screen in the small size.
const local = computed(() => (player.item?.kind === 'audio' && player.mini && !player.full ? player.item : null));
// What the chosen speaker plays, when this screen does not show its own strip.
const speaker = computed(() => (!local.value && onSpeaker() && player.remote && (player.remote.title || ['playing', 'paused'].includes(player.remote.state)) ? player.remote : null));
const title = computed(() => local.value?.name || speaker.value?.title || t('c_personal.mdp_strip_unknown'));
const where = computed(() => (speaker.value || (local.value && onSpeaker()) ? (player.remote?.name || player.sound.outputName || '') : t('c_personal.mdp_this_screen')));
const playing = computed(() => (local.value ? player.playing : speaker.value?.state === 'playing'));

async function toggle() {
    if (local.value) { sayToPage('player', playing.value ? 'pause' : 'resume'); return; }
    const was = playing.value;
    if (player.remote) player.remote.state = was ? 'paused' : 'playing';
    await speakerAct(was ? 'pause' : 'play');
}
async function next() {
    if (local.value) { sayToPage('player', 'next'); return; }
    await speakerAct('next');
    setTimeout(loadNow, 1500);
}
const open = () => sayToPage('player', 'big');

onMounted(() => {
    if (!page.props.auth?.user) return;
    loadNow();
    // A speaker is asked again every little while, and only while this page is in view.
    timer = setInterval(() => { if (onSpeaker() && document.visibilityState === 'visible') loadNow(); }, 30000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <aside v-if="local || speaker" class="np" :aria-label="t('c_personal.mdp_strip')">
        <p role="status"><strong>{{ title }}</strong><span>{{ where }}</span></p>
        <button type="button" @click="toggle">{{ playing ? t('c_personal.mdp_pause') : t('c_personal.mdp_play') }}</button>
        <button type="button" @click="next">{{ t('c_personal.ws_next') }}</button>
        <button v-if="local" type="button" @click="open">{{ t('c_personal.mdp_strip_open') }}</button>
    </aside>
</template>

<style scoped>
.np { position: fixed; z-index: 79; inset: auto auto calc(var(--cmdbar-h, 3.5rem) + 2.5rem) calc(var(--shell-rail-w, 0rem) + 1.5rem); max-width: min(34rem, 92vw); display: flex; align-items: center; gap: 0.5rem; padding: 0.5rem 0.75rem; border-radius: 0.9rem;
    background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); border: 1px solid var(--gov-border-strong, currentColor); box-shadow: var(--shadow-md); }
.np p { margin: 0 auto 0 0; min-width: 0; display: flex; flex-direction: column; }
.np strong { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 16rem; }
.np span { font-size: 0.85rem; opacity: 0.85; }
.np button { min-height: 2.6rem; padding: 0.3rem 0.8rem; border-radius: 0.6rem; border: 1px solid var(--gov-border, currentColor); background: transparent; color: inherit; cursor: pointer; }
.np button:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 2px; }
</style>
