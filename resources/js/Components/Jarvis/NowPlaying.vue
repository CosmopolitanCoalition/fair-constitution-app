<script setup>
/*
 * The now-playing strip of the display. It shows what plays while you use other screens:
 * what the chosen speaker plays. A song that plays on this screen has the small player.
 * Pause, play and next are on the strip. Opening it brings the player back.
 *
 * Lane R2: the strip stands at the inline end, clear of the rail and of the touch bar
 * (--frame-foot-h), so it never covers the space navigation or the voice state on the other side.
 * Play, pause and next carry a mark and a word; the speaker's name says where the sound is.
 */
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { sayToPage } from '@/lib/spokenAct';
import { loadNow, onSpeaker, player, speakerAct } from '@/lib/player';
import Icon from '@/Components/Ui/Icon.vue';

const { t } = useI18n();
const page = usePage();
let timer = null;

// A sound file that this screen sent to a speaker, in the small size. One that plays here is in the small player itself.
const local = computed(() => (player.item?.kind === 'audio' && !player.item.here && onSpeaker() && player.mini && !player.full ? player.item : null));
// What the chosen speaker plays, when this screen does not show its own strip.
const speaker = computed(() => (!local.value && onSpeaker() && player.remote && (player.remote.title || ['playing', 'paused'].includes(player.remote.state)) ? player.remote : null));
const title = computed(() => local.value?.name || speaker.value?.title || t('c_personal.mdp_strip_unknown'));
const where = computed(() => (speaker.value || (local.value && onSpeaker()) ? (player.remote?.name || player.sound.outputName || '') : t('c_personal.mdp_this_screen')));
const playing = computed(() => (local.value ? player.playing : speaker.value?.state === 'playing'));
const onSpeakerNow = computed(() => !!speaker.value || (!!local.value && onSpeaker()));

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
const open = () => sayToPage('player', 'full');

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
        <span class="np-mark" aria-hidden="true"><Icon :name="onSpeakerNow ? 'speaker' : 'monitor'" /></span>
        <p role="status" class="np-text"><strong>{{ title }}</strong><span>{{ playing ? t('c_personal.mdp_state_playing') : t('c_personal.mdp_state_paused') }} · {{ where }}</span></p>
        <div class="np-btns">
            <button type="button" :aria-label="playing ? t('c_personal.mdp_pause') : t('c_personal.mdp_play')" @click="toggle"><Icon :name="playing ? 'pause' : 'play'" /><span class="np-word">{{ playing ? t('c_personal.mdp_pause') : t('c_personal.mdp_play') }}</span></button>
            <button type="button" :aria-label="t('c_personal.ws_next')" @click="next"><Icon name="next" /></button>
            <button v-if="local" type="button" @click="open">{{ t('c_personal.mdp_strip_open') }}</button>
        </div>
    </aside>
</template>

<style scoped>
.np { position: fixed; z-index: 79; inset-block-end: calc(var(--frame-foot-h, 0rem) + var(--space-4)); inset-inline-end: var(--space-4);
    max-inline-size: min(34rem, calc(100vw - var(--shell-rail-w, 0rem) - 2 * var(--space-4))); display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2);
    padding: var(--space-2) var(--space-3); border-radius: var(--radius-lg); background: var(--gov-surface); color: var(--gov-fg); border: 1px solid var(--gov-border-strong); box-shadow: var(--shadow-md); }
.np-mark { inline-size: 2.25rem; block-size: 2.25rem; border-radius: var(--radius-full); display: grid; place-items: center; flex: none;
    background: color-mix(in oklch, var(--sp-household, var(--gov-primary)) 25%, var(--gov-surface)); }
.np-text { margin: 0; min-inline-size: 0; flex: 1 1 10rem; display: flex; flex-direction: column; }
.np-text strong { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.np-text span { font-size: var(--text-sm); color: var(--gov-fg-muted); overflow-wrap: anywhere; }
.np-btns { display: flex; gap: var(--space-2); flex-wrap: wrap; }
.np button { min-block-size: var(--frame-target, var(--target-min)); min-inline-size: var(--frame-target, var(--target-min)); display: inline-flex; align-items: center; justify-content: center; gap: var(--space-2);
    padding: var(--space-1) var(--space-3); border-radius: var(--radius-md); border: 1px solid var(--gov-border); background: transparent; color: inherit; font: inherit; cursor: pointer; }
.np button:hover { border-color: var(--gov-fg-muted); }
.np button:focus-visible { outline: 3px solid var(--gov-focus); outline-offset: 2px; }
.np button :deep(.icon) { inline-size: 1.25em; block-size: 1.25em; }
@media (max-width: 30rem) { .np-word { display: none; } }
</style>
