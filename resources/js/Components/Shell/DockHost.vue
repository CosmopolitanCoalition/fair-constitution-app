<script setup>
/**
 * Mounted once in the app shell for a signed-in person. Hosts the one floating window (the live call and
 * its chat) and the call's audio, and on first load asks the call session to rejoin a call that was left
 * running when the window closed or the connection dropped. It renders into <body> so no page's stacking
 * context (a map, a sticky header) can cover it. The shell stays mounted across page visits, so call and
 * chat keep their state while the person navigates.
 *
 * Lane F2 (the one frame): with `headerLaunch` the Messages button is in the frame's header, so no
 * launcher floats over the page. The window opens under the header at the end side and ends above
 * the touch bar. A running call keeps its small pill (mic and Leave) there.
 */
import { computed, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import CallAudio from '@/Components/Shell/CallAudio.vue';
import DockWindow from '@/Components/Shell/DockWindow.vue';
import { useCall } from '@/lib/callSession.js';

const props = defineProps({
    /** The frame's header holds the Messages button: no floating launcher. */
    headerLaunch: { type: Boolean, default: false },
});
const { t } = useI18n();
const page = usePage();
const signedIn = computed(() => !!page.props.auth?.user);
const call = useCall();
onMounted(() => { if (signedIn.value) void call.recover(); });
</script>

<template>
    <Teleport to="body">
        <aside v-if="signedIn" class="dock-host" :class="{ 'dock-host--head': props.headerLaunch }" :aria-label="t('c_dock.region', 'Messages and calls')">
            <CallAudio />
            <DockWindow :launcher="!props.headerLaunch" />
        </aside>
    </Teleport>
</template>

<style scoped>
.dock-host { position: fixed; inset-inline-end: 0.75rem; inset-block-end: calc(var(--frame-foot-h, 0rem) + 1.25rem); z-index: 5000; display: flex; flex-direction: column; align-items: flex-end; gap: 0.5rem; pointer-events: none; max-inline-size: calc(100vw - 1rem); }
.dock-host > * { pointer-events: auto; }
@media (max-width: 40rem) { .dock-host { inset-inline: 0.5rem; align-items: stretch; } }
/* Under the frame's header, above the touch bar (cga/frame.css sets --frame-head-h and --frame-foot-h). */
.dock-host--head { inset-block-start: calc(var(--frame-head-h, 4rem) + 0.5rem); inset-block-end: auto; max-block-size: calc(100dvh - var(--frame-head-h, 4rem) - var(--frame-foot-h, 0rem) - 1rem); }
.dock-host--head :deep(.dock-win__window) { max-block-size: calc(100dvh - var(--frame-head-h, 4rem) - var(--frame-foot-h, 0rem) - 1rem); }
</style>
