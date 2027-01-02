<script setup>
/**
 * What plays now and where, as one small card inside a page (the workout page). The sound comes from the one player
 * (lib/player.js): a song of this screen, or what the chosen speaker plays. A person pauses, skips, sets the volume and
 * moves the sound between this screen and the speakers of the house. While the card stands on a page, the small player
 * and the strip of the frame stay away, so nothing lies over the page.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { SCREEN, loadNow, loadSound, onSpeaker, player, speakerAct } from '@/lib/player.js';
import { sayToPage } from '@/lib/spokenAct.js';

const { t } = useI18n();
const choosing = ref(false), busy = ref(false), error = ref('');
const sound = computed(() => player.sound);
// A song or a film that this screen started. A picture makes no sound.
const mine = computed(() => (['audio', 'video'].includes(player.item?.kind) ? player.item : null));
const remote = computed(() => (!mine.value && onSpeaker() && ['playing', 'paused'].includes(player.remote?.state) ? player.remote : null));
const any = computed(() => !!(mine.value || remote.value));
const playing = computed(() => (mine.value ? player.playing : remote.value?.state === 'playing'));
const atSpeaker = computed(() => onSpeaker() && mine.value?.kind !== 'video');
const where = computed(() => (atSpeaker.value ? sound.value.outputName || '' : t('c_personal.mdp_this_screen')));
const title = computed(() => (mine.value ? [mine.value.artist, mine.value.title || mine.value.name].filter(Boolean).join(' - ') : remote.value?.title || t('c_personal.mdp_strip_unknown')));
const places = computed(() => [{ id: SCREEN, name: t('c_personal.mdp_this_screen'), icon: 'monitor' }, ...sound.value.speakers.map(s => ({ id: s.id, name: s.name, icon: 'speaker' }))]);
const said = m => { error.value = m === 'failed' ? t('c_personal.failed') : (m || ''); };

let later = null;
const soon = () => { clearTimeout(later); later = setTimeout(loadNow, 1200); };
async function order(action) {
    said(await speakerAct(action));
    soon();
}
function toggle() {
    if (mine.value) { sayToPage('player', playing.value ? 'pause' : 'resume'); return; }
    const was = playing.value;
    if (player.remote) player.remote.state = was ? 'paused' : 'playing';
    order(was ? 'pause' : 'play');
}
function step(n) { if (mine.value) sayToPage('player', n > 0 ? 'next' : 'previous'); else order(n > 0 ? 'next' : 'previous'); }
function louder(n) {
    if (atSpeaker.value) order(n > 0 ? 'volume_up' : 'volume_down');
    else sayToPage('player', `volume:${Math.max(0, Math.min(100, (player.level ?? 100) + n * 10))}`);
}
/* The player moves the sound: it pauses the old place, keeps the choice and starts the song at the new place. */
function choose(id) {
    if (id === sound.value.output || busy.value) { choosing.value = false; return; }
    busy.value = true; error.value = '';
    sayToPage('player', `output:${id}`, { done: m => { busy.value = false; said(m); if (!m) choosing.value = false; soon(); } });
}

let timer = null;
onMounted(async () => {
    player.card = true;
    await loadSound();
    loadNow();
    timer = setInterval(() => { if (onSpeaker() && document.visibilityState === 'visible') loadNow(); }, 10000);
});
onBeforeUnmount(() => { player.card = false; clearInterval(timer); clearTimeout(later); });
</script>

<template>
    <section class="frame-card sn" :aria-label="t('c_hhpages.sn_title')">
        <div class="sn-row">
            <p class="sn-text" role="status"><strong>{{ any ? title : t('c_hhpages.sn_nothing') }}</strong>
                <span v-if="any">{{ playing ? t('c_personal.mdp_state_playing') : t('c_personal.mdp_state_paused') }} · {{ where }}</span><span v-else>{{ where }}</span></p>
            <template v-if="any">
                <button type="button" :aria-label="playing ? t('c_personal.mdp_pause') : t('c_personal.mdp_play')" @click="toggle"><Icon :name="playing ? 'pause' : 'play'" /></button>
                <button type="button" :aria-label="t('c_personal.ws_next')" @click="step(1)"><Icon name="next" /></button>
            </template>
            <Link v-else href="/workspace/music" :aria-label="t('c_hhpages.sn_open')" :title="t('c_hhpages.sn_open')"><Icon name="music" /></Link>
            <button v-if="any || (sound.speakers.length && sound.canChange)" type="button" :aria-expanded="choosing" :aria-label="t('c_hhpages.sn_where')" :title="t('c_hhpages.sn_where')" @click="choosing = !choosing"><Icon name="speaker" /></button>
            <Link v-else-if="sound.canFind" href="/settings/sound" :aria-label="t('c_hhpages.snd_find')" :title="t('c_hhpages.snd_find')"><Icon name="speaker" /></Link>
        </div>
        <template v-if="choosing">
            <div v-if="any" class="sn-btns" role="group" :aria-label="t('c_hhpages.sn_title')">
                <button type="button" :aria-label="t('c_personal.ws_prev')" @click="step(-1)"><Icon name="previous" /></button>
                <button type="button" :aria-label="t('c_personal.mdp_quieter')" @click="louder(-1)"><Icon name="volume-down" /></button>
                <button type="button" :aria-label="t('c_personal.mdp_louder')" @click="louder(1)"><Icon name="volume-up" /></button>
            </div>
            <div v-if="sound.canChange" class="sn-places" role="group" :aria-label="t('c_personal.mdp_output')">
                <button v-for="p in places" :key="p.id" type="button" :aria-pressed="p.id === sound.output" :disabled="busy" @click="choose(p.id)"><Icon :name="p.icon" />{{ p.name }}<Icon v-if="p.id === sound.output" name="check" /></button>
            </div>
        </template>
        <p v-if="error" class="sn-error" role="alert">{{ error }}</p>
    </section>
</template>

<style scoped>
.sn { display: grid; gap: var(--space-2); padding: var(--space-3); }
.sn-row { display: flex; align-items: center; gap: var(--space-2); min-inline-size: 0; }
.sn-text { margin: 0; min-inline-size: 0; flex: 1; display: grid; }
.sn-text strong { overflow: hidden; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; line-clamp: 2; overflow-wrap: anywhere; }
.sn-text span { color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.sn-btns, .sn-places { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.sn-places { flex-direction: column; }
.sn :is(button, a) { min-block-size: var(--frame-target, var(--target-min)); min-inline-size: var(--frame-target, var(--target-min)); display: inline-flex; align-items: center; justify-content: center; gap: var(--space-2);
    padding: var(--space-1) var(--space-2); border: 1px solid var(--gov-border); border-radius: var(--radius-md); background: transparent; color: inherit; font: inherit; text-decoration: none; cursor: pointer; }
.sn-places button { justify-content: flex-start; padding-inline: var(--space-3); }
.sn-places button > :last-child:not(:first-child) { margin-inline-start: auto; }
.sn button[aria-pressed="true"] { border-color: var(--gov-primary); font-weight: 700; }
.sn :is(button, a):hover { border-color: var(--gov-fg-muted); }
.sn :is(button, a):focus-visible { outline: 3px solid var(--gov-focus); outline-offset: 2px; }
.sn-btns button { flex: 1; }
.sn :deep(.icon) { inline-size: 1.25em; block-size: 1.25em; flex: none; }
.sn-error { margin: 0; color: var(--status-danger-fg, var(--gov-fg)); font-weight: 600; }
</style>
