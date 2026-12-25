<script setup>
/**
 * Work row W-1119: the buttons of the running call, in one place for the floating window of the app
 * (DockWindow.vue) and the small window on top of other programs (TopWindow.vue).
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { Mic, MicOff, PhoneOff, PictureInPicture2, ScreenShare, Video, VideoOff, Volume2 } from 'lucide-vue-next';
import { useCall } from '@/lib/callSession.js';
import { closeTop, openTop, top, topMeans } from '@/lib/keepOnTop.js';
import { askShare } from '@/lib/screenShare.js';

const props = defineProps({
    /** connected | connecting | reconnecting | lost */
    status: { type: String, required: true },
    /** The buttons stand in the small window on top. */
    onTop: { type: Boolean, default: false },
});
const { t } = useI18n();
const call = useCall();
const v = call.voice;
const guest = computed(() => call.session.value?.mode === 'guest'); // a guest has no screen share
const means = topMeans();
// The browser's small video window holds one picture, so somebody must show one.
const noPicture = computed(() => means === 'video' && !v.participants.value.some((p) => p.screenTrack || p.videoTrack));
const isTop = computed(() => top.kind === 'call');
const flip = () => (isTop.value ? closeTop() : openTop('call', { video: document.getElementById('call-top-video') }));
</script>

<template>
    <button v-if="v.audioBlocked.value" type="button" class="btn btn--primary btn--sm" @click="v.startAudio()">
        <Volume2 :size="14" aria-hidden="true" /> {{ t('c_dock.enable_audio') }}
    </button>
    <button type="button" class="btn btn--secondary btn--sm" :aria-pressed="v.micEnabled.value" :disabled="status !== 'connected' || v.mediaPending.value.mic"
        :aria-label="v.micEnabled.value ? t('c_dock.mute') : t('c_dock.unmute')" @click="v.toggleMic()">
        <component :is="v.micEnabled.value ? Mic : MicOff" :size="14" aria-hidden="true" />
    </button>
    <button type="button" class="btn btn--secondary btn--sm" :aria-pressed="v.cameraEnabled.value" :disabled="status !== 'connected' || v.mediaPending.value.camera"
        :aria-label="v.cameraEnabled.value ? t('c_dock.camera_off') : t('c_dock.camera_on')" @click="v.toggleCamera()">
        <component :is="v.cameraEnabled.value ? Video : VideoOff" :size="14" aria-hidden="true" />
    </button>
    <button v-if="status === 'connected' && !guest" type="button" class="btn btn--secondary btn--sm" :aria-pressed="v.screenShareEnabled.value" :disabled="v.mediaPending.value.screen"
        aria-haspopup="dialog" :aria-label="v.screenShareEnabled.value ? t('c_dock.share_change_or_stop') : t('c_dock.share_screen')" @click="askShare()">
        <ScreenShare :size="14" aria-hidden="true" />
    </button>
    <button v-if="means !== 'none'" type="button" class="btn btn--secondary btn--sm" :disabled="!isTop && noPicture" @click="flip">
        <PictureInPicture2 :size="14" aria-hidden="true" /> {{ isTop ? t('c_dock.top_back') : t('c_dock.top_keep') }}
    </button>
    <slot />
    <button type="button" class="btn btn--danger btn--sm" :aria-label="t('c_dock.leave')" @click="call.endCall()">
        <PhoneOff :size="14" aria-hidden="true" />
    </button>
    <p v-if="!props.onTop && means === 'video' && noPicture" class="call-buttons__note">{{ t('c_dock.top_needs_picture') }}</p>
    <p v-if="!props.onTop && top.fault" class="call-buttons__note" role="alert">{{ t('c_dock.top_failed') }}</p>
</template>

<style scoped>
.call-buttons__note { flex-basis: 100%; margin: 0; font-size: 0.85rem; }
</style>
