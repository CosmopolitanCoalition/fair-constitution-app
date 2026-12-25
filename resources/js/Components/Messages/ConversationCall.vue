<script setup>
/**
 * W-0548 - The running call of a conversation, inside that conversation. It says who is in the call and
 * holds the microphone, the camera, the sound and Leave as buttons of finger size. While this part is on
 * the page the floating call window stays away (callSession shownHere). When the person opens another
 * conversation or another page, the floating window takes over and the call goes on.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import ParticipantTile from '@/Components/Civic/Room/ParticipantTile.vue';
import { peopleOf, personLabel } from '@/Components/Civic/Room/roomPresentation.js';
import MeetingControls from '@/Components/Shell/MeetingControls.vue'; // W-1119
import { useCall } from '@/lib/callSession.js';
import { closeTop, openTop, top, topMeans } from '@/lib/keepOnTop.js'; // W-1119
import { askShare } from '@/lib/screenShare.js'; // W-1119

const props = defineProps({ room: { type: String, required: true } });
const { t } = useI18n();
const call = useCall();
const v = call.voice;
const status = computed(() => {
    if (call.phase.value === 'lost') return 'lost';
    if (call.phase.value === 'retrying' || call.recovering.value) return 'reconnecting';
    return ['reconnecting', 'connecting'].includes(v.connectionState.value) ? v.connectionState.value : 'connected';
});
const pictures = computed(() => v.participants.value.flatMap(p => [
    p.screenTrack ? { key: `screen-${p.identity}`, p, track: p.screenTrack, presenting: true } : null,
    p.videoTrack ? { key: `cam-${p.identity}`, p, track: p.videoTrack, presenting: false } : null,
].filter(Boolean)));
const flipTop = () => (top.kind === 'call' ? closeTop() : openTop('call', { video: document.getElementById('call-top-video') }));
const bar = ref(null);
onMounted(() => { call.shownHere.value = props.room; bar.value?.scrollIntoView?.({ block: 'nearest' }); });
onBeforeUnmount(() => { if (call.shownHere.value === props.room) call.shownHere.value = null; });
</script>

<template>
    <section ref="bar" class="conv-call" :aria-label="t('c_dock.call_region')">
        <p class="conv-call-state" role="status">
            <Icon name="call" size="sm" />
            <strong>{{ status === 'lost' ? t('c_dock.lost') : status === 'reconnecting' ? t('c_dock.reconnecting') : status === 'connecting' ? t('c_dock.connecting') : t('c_dock.people', { count: peopleOf(v.participants.value).length }) }}</strong>
        </p>
        <div v-if="pictures.length" class="conv-call-tiles">
            <ParticipantTile v-for="x in pictures" :key="x.key" :identity="x.p.identity" :display-name="personLabel(x.p)" :is-local="x.p.isLocal"
                :is-speaking="x.p.isSpeaking" :video-track="x.track" :audio-track="null" :presenting="x.presenting" />
        </div>
        <div class="me-seg">
            <Btn v-if="status === 'lost'" variant="primary" @click="call.startCall({ ...call.session.value })">{{ t('c_dock.rejoin') }}</Btn>
            <template v-else>
                <Btn v-if="v.audioBlocked.value" variant="primary" @click="v.startAudio()"><Icon name="volume" size="sm" />{{ t('c_dock.enable_audio') }}</Btn>
                <Btn :variant="v.micEnabled.value ? 'secondary' : 'primary'" :disabled="status !== 'connected' || v.mediaPending.value.mic" @click="v.toggleMic()">
                    <Icon :name="v.micEnabled.value ? 'mic' : 'mic-off'" size="sm" />{{ v.micEnabled.value ? t('c_dock.mute') : t('c_dock.unmute') }}</Btn>
                <Btn variant="secondary" :disabled="status !== 'connected' || v.mediaPending.value.camera" @click="v.toggleCamera()">
                    <Icon :name="v.cameraEnabled.value ? 'video' : 'video-off'" size="sm" />{{ v.cameraEnabled.value ? t('c_dock.camera_off') : t('c_dock.camera_on') }}</Btn>
                <Btn variant="secondary" :disabled="status !== 'connected' || v.mediaPending.value.screen" @click="askShare()"><Icon name="monitor" size="sm" />{{ v.screenShareEnabled.value ? t('c_dock.share_change_or_stop') : t('c_dock.share_screen') }}</Btn>
                <Btn v-if="topMeans() !== 'none'" variant="secondary" @click="flipTop">{{ top.kind === 'call' ? t('c_dock.top_back') : t('c_dock.top_keep') }}</Btn>
            </template>
            <Btn variant="danger" @click="call.endCall()"><Icon name="hang-up" size="sm" />{{ t('c_dock.leave') }}</Btn>
        </div>
        <MeetingControls :room="room" :title="call.session.value?.title || ''" lines />
    </section>
</template>

<style scoped>
.conv-call { display: grid; gap: var(--space-2); border: 2px solid var(--status-success); border-radius: var(--radius-lg); padding: var(--space-3); }
.conv-call-state { margin: 0; display: flex; align-items: center; gap: var(--space-2); }
.conv-call-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(8rem, 1fr)); gap: var(--space-2); }
</style>
