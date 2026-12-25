<script setup>
/**
 * Work row W-1119: what is in the small window above every other program (lib/keepOnTop.js): the
 * call with its pictures and its buttons, or the picture of a stream. Mounted once in the shell and
 * on the page of a call guest. The sound of the call is played by CallAudio.vue as before, and the
 * floating window has everything again when this window closes.
 *
 * On a browser with a small video window only, this part keeps one <video> of the call for it: the
 * shared screen, or the person who speaks, or the first camera.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import ParticipantTile from '@/Components/Civic/Room/ParticipantTile.vue';
import { peopleOf, personLabel } from '@/Components/Civic/Room/roomPresentation.js';
import CallButtons from '@/Components/Shell/CallButtons.vue';
import MeetingControls from '@/Components/Shell/MeetingControls.vue';
import ShareChoice from '@/Components/Shell/ShareChoice.vue';
import { sending } from '@/lib/callSpeech.js';
import { useCall } from '@/lib/callSession.js';
import { closeTop, top, topMeans } from '@/lib/keepOnTop.js';
import { shareChoice } from '@/lib/screenShare.js';
import { seat, stream } from '@/lib/streamPlayer.js';
import { listText } from '@/lib/listText.js';

const { t } = useI18n();
const call = useCall();
const v = call.voice;
const status = computed(() => {
    if (call.phase.value === 'lost') return 'lost';
    if (call.phase.value === 'retrying' || call.recovering.value) return 'reconnecting';
    return ['reconnecting', 'connecting'].includes(v.connectionState.value) ? v.connectionState.value : 'connected';
});
const screens = computed(() => v.participants.value.filter((p) => p.screenTrack));
// The person who speaks comes first: the window is small.
const cameras = computed(() => v.participants.value.filter((p) => p.videoTrack).sort((a, b) => Number(b.isSpeaking) - Number(a.isSpeaking)).slice(0, screens.value.length ? 2 : 4));
const names = computed(() => listText(peopleOf(v.participants.value).map((p) => personLabel(p))));

// What was on top ended: the window closes.
watch(() => (top.kind === 'call' && !call.session.value) || (top.kind === 'stream' && !stream.item), (gone) => { if (gone) closeTop(); });

function goBack() {
    const href = top.kind === 'stream' ? stream.href : call.session.value?.href;
    closeTop();
    try { window.focus(); } catch { /* the browser keeps the focus */ }
    if (href && String(window.location.pathname) !== String(href).split('?')[0]) router.visit(href);
}

/* ------------------------------------------------ the picture of the stream */
const slot = ref(null);
watch(slot, (node) => seat('top', node), { flush: 'sync' });

/* ------------------------------------------------ the one picture for a small video window */
const oneVideo = ref(null);
const usesVideo = topMeans() === 'video';
const one = computed(() => {
    if (!usesVideo) return null;
    const p = screens.value[0];
    return p ? p.screenTrack : (v.participants.value.find((x) => x.videoTrack && x.isSpeaking && !x.isLocal) ?? v.participants.value.find((x) => x.videoTrack && !x.isLocal) ?? cameras.value[0])?.videoTrack ?? null;
});
let bound = null;
watch(() => [one.value, oneVideo.value], ([track, node]) => {
    if (bound && bound !== track && node) bound.detach(node);
    if (track && node) track.attach(node);
    bound = track;
}, { flush: 'post' });
onBeforeUnmount(() => { if (bound && oneVideo.value) bound.detach(oneVideo.value); seat('top', null); });
</script>

<template>
    <Teleport v-if="top.body" :to="top.body">
        <main class="top-win">
            <template v-if="top.kind === 'call'">
                <p class="top-win__line" role="status">
                    <strong>{{ call.session.value?.title || t('c_dock.call_default') }}</strong>
                    <span>{{ status === 'lost' ? t('c_dock.lost') : status === 'reconnecting' ? t('c_dock.reconnecting') : status === 'connecting' ? t('c_dock.connecting') : t('c_dock.people', { count: peopleOf(v.participants.value).length }) }}</span>
                    <span v-if="sending === 'sending'">{{ t('c_dock.words_sent') }}</span>
                </p>
                <div v-if="screens.length || cameras.length" class="top-win__tiles" :class="{ 'top-win__tiles--one': screens.length + cameras.length === 1 }">
                    <ParticipantTile v-for="p in screens" :key="'screen-' + p.identity" class="top-win__screen" :identity="p.identity"
                        :display-name="personLabel(p)" :is-local="p.isLocal" :video-track="p.screenTrack" :audio-track="null" presenting />
                    <ParticipantTile v-for="p in cameras" :key="'cam-' + p.identity" :identity="p.identity" :display-name="personLabel(p)"
                        :is-local="p.isLocal" :is-speaking="p.isSpeaking" :video-track="p.videoTrack" :audio-track="p.audioTrack" />
                </div>
                <p v-else class="top-win__names">{{ names }}</p>
                <ShareChoice v-if="shareChoice.open" />
                <div v-else class="top-win__acts">
                    <button v-if="status === 'lost'" type="button" class="btn btn--primary btn--sm" @click="call.startCall({ ...call.session.value })">{{ t('c_dock.rejoin') }}</button>
                    <CallButtons :status="status" on-top>
                        <button type="button" class="btn btn--ghost btn--sm" @click="goBack">{{ t('c_dock.return') }}</button>
                    </CallButtons>
                </div>
                <MeetingControls v-if="call.session.value" :room="call.session.value.room" :jurisdiction-id="call.session.value.mode === 'commons' ? call.session.value.jurisdictionId : null" :guest="call.session.value.mode === 'guest'"
                    :title="call.session.value.title || ''" compact lines always />
            </template>
            <template v-else-if="top.kind === 'stream'">
                <div ref="slot" class="top-win__stream"></div>
                <div class="top-win__acts">
                    <strong class="top-win__name">{{ stream.item?.title }}</strong>
                    <button type="button" class="btn btn--ghost btn--sm" @click="goBack">{{ t('c_dock.stream_page') }}</button>
                </div>
            </template>
        </main>
    </Teleport>
    <!-- Out of sight, never out of the page: the browser takes its small video window from it. -->
    <video v-if="usesVideo && call.session.value" id="call-top-video" ref="oneVideo" class="top-win-one" muted autoplay playsinline aria-hidden="true" tabindex="-1"></video>
</template>

<style scoped>
.top-win { display: flex; flex-direction: column; gap: 0.5rem; block-size: 100dvh; box-sizing: border-box; padding: 0.5rem; background: var(--gov-surface); color: var(--gov-fg); overflow: auto; }
.top-win__line { margin: 0; display: flex; flex-wrap: wrap; gap: 0.15rem 0.6rem; font-size: 0.85rem; }
.top-win__tiles { flex: 1; min-block-size: 0; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.4rem; align-content: center; }
.top-win__tiles--one { grid-template-columns: minmax(0, 1fr); }
.top-win__screen { grid-column: 1 / -1; }
.top-win__names { flex: 1; margin: 0; overflow-wrap: anywhere; }
.top-win__acts { display: flex; flex-wrap: wrap; gap: 0.4rem; align-items: center; }
.top-win__name { flex: 1; min-inline-size: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.top-win__stream { flex: 1; min-block-size: 0; display: flex; }
.top-win__stream :deep(.stream-video) { inline-size: 100%; block-size: 100%; object-fit: contain; }
.top-win-one { position: fixed; inset-inline-start: -200vw; inset-block-start: 0; inline-size: 40rem; block-size: 22.5rem; opacity: 0; pointer-events: none; }
</style>
