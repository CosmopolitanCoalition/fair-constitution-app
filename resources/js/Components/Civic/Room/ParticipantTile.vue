<script setup>
/**
 * A single seat in the chamber: one participant's live media. Renders the camera
 * track when published, else a pseudonymous avatar. It does NOT play audio: the
 * floating call panel (Components/Shell/CallDock.vue) plays every remote voice, so
 * sound continues when this page is left. A speaking ring is
 * driven by LiveKit's active-speaker state. The identity is the @u-<handle>
 * pseudonym, never a legal name.
 *
 * LiveKit Track objects attach to a DOM element via track.attach(el); we
 * attach/detach on track or element change and on unmount.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { MicOff, ScreenShare } from 'lucide-vue-next';
import Avatar from '@/Components/Ui/Avatar.vue';
import { isGuestIdentity, isStreamIdentity, personInitials, personLabel } from './roomPresentation.js';

const props = defineProps({
    identity: { type: String, required: true }, // @u-<handle>:domain
    displayName: { type: String, default: '' },
    isLocal: { type: Boolean, default: false },
    isSpeaking: { type: Boolean, default: false },
    audioTrack: { type: Object, default: null },
    videoTrack: { type: Object, default: null },
    // A screen-share tile: render the shared screen (contain, not cover), screen audio only, no speaking ring.
    presenting: { type: Boolean, default: false },
    // The chosen speaker (audiooutput) deviceId — applied per audio element so a NEW participant's
    // audio also plays out the selected device (Room.switchActiveDevice only touches elements that existed
    // at switch time). Empty = the system default.
    audioOutput: { type: String, default: '' },
});

const videoEl = ref(null);
const { t } = useI18n();
const text = (key, fallback) => t('c_rooms.' + key, fallback);
let boundVideo = null;

const label = computed(() => personLabel(props));
// Setup flow 19 (W-0784): a call guest with no account carries a 'Guest' tag beside the name.
const guest = computed(() => isGuestIdentity(props.identity));
// Work row W-1119: a stream of another tool carries a 'Stream' tag. It is not the screen of a person.
const stream = computed(() => isStreamIdentity(props.identity));
const initials = computed(() => personInitials(props));
const muted = () => props.audioTrack === null || props.audioTrack?.isMuted;

// Always detach from the SPECIFIC element — never the no-arg track.detach(), which
// detaches the track from EVERY element it was ever bound to (a latent hazard if a
// track is ever shown in two places). attach(el) is idempotent per element.
function bind(track, el, prev) {
    if (prev && prev !== track && el?.value) prev.detach(el.value);
    if (track && el?.value) track.attach(el.value);
    return track ?? null;
}

watch(() => [props.videoTrack, videoEl.value], () => { boundVideo = bind(props.videoTrack, videoEl, boundVideo); });
onBeforeUnmount(() => {
    if (boundVideo && videoEl.value) boundVideo.detach(videoEl.value);
});
</script>

<template>
    <div
        class="relative aspect-video overflow-hidden rounded-xl bg-black/80 ring-2 transition-shadow"
        :class="!presenting && isSpeaking ? 'ring-emerald-400 shadow-lg shadow-emerald-500/20' : (presenting ? 'ring-sky-500/40' : 'ring-transparent')"
    >
        <video v-show="videoTrack" ref="videoEl" autoplay playsinline :muted="isLocal"
            :aria-label="label"
            class="h-full w-full" :class="presenting ? 'bg-black object-contain' : 'object-cover'"></video>

        <div v-show="!videoTrack" class="flex h-full w-full items-center justify-center">
            <!-- The name is in the line below the tile: the disc needs no hint of its own (lane F29-W3). -->
            <Avatar :initials="initials" />
        </div>

        <div class="absolute inset-x-0 bottom-0 flex items-center gap-1.5 bg-gradient-to-t from-black/70 to-transparent px-2 py-1.5 text-xs text-white">
            <ScreenShare v-if="presenting && !stream" :size="14" class="shrink-0 opacity-90" :aria-label="text('screen_share', 'Screen share')" />
            <MicOff v-else-if="!stream && muted()" :size="14" class="shrink-0 opacity-90" :aria-label="text('muted', 'Muted')" />
            <span class="truncate" :title="label">{{ label }}{{ presenting && !stream ? ' · ' + text('screen', 'screen') : '' }}</span>
            <span v-if="guest" class="rounded bg-white/20 px-1 text-[0.625rem] uppercase tracking-wide">{{ t('c_guestcall.tag_guest') }}</span>
            <span v-if="stream" class="rounded bg-white/20 px-1 text-[0.625rem] uppercase tracking-wide">{{ t('c_dock.si_tag') }}</span>
            <span v-if="isLocal" class="ms-auto rounded bg-white/20 px-1 text-[0.625rem] uppercase tracking-wide">{{ text('you', 'you') }}</span>
        </div>
    </div>
</template>
