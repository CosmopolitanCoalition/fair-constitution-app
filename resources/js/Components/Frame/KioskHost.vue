<script setup>
/**
 * Frame/KioskHost — the parts of a shared display that the one frame keeps (lane F1).
 * The old screen bar (Jarvis/JarvisBar) was a second menu on top of the shell menu. The frame
 * draws one navigation, so the bar is no longer drawn. Its display parts stay, here:
 * who is speaking (SpeakerPrompt), the edge swipes (TouchGestureHost), the USB drive notice
 * (DriveNotice), the remote keys and the return to the person picker when nobody uses the
 * screen (useDisplayIdle). The device controls and "Switch person" are in the person menu.
 */
import { onBeforeUnmount, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import SpeakerPrompt from '@/Components/Display/SpeakerPrompt.vue';
import TouchGestureHost from '@/Components/Display/TouchGestureHost.vue';
import DriveNotice from '@/Components/Display/DriveNotice.vue';
import { remoteKeys } from '@/lib/remoteKeys';
import { useDisplayIdle } from '@/composables/useDisplayIdle';

const page = usePage();
onMounted(() => { if (page.props.kiosk) window.addEventListener('keydown', remoteKeys); });
onBeforeUnmount(() => { window.removeEventListener('keydown', remoteKeys); });
useDisplayIdle(() => !!page.props.kiosk);
</script>

<template>
    <div v-if="page.props.kiosk" class="frame-kiosk">
        <SpeakerPrompt />
        <TouchGestureHost />
        <DriveNotice />
    </div>
</template>
