<script setup>
/* TV input for every page (W-0582). Mounted once by the shell. When the device mode is "tv" it
   listens for the remote: the arrows move the focus to the nearest control in that direction,
   Enter activates, Back or Escape closes the open layer or goes back, and a text field gets the
   on-screen keyboard. In the other four modes it listens for nothing and draws nothing. */
import { onBeforeUnmount, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import OnScreenKeyboard from '@/Components/Display/OnScreenKeyboard.vue';
import { useDeviceMode } from '@/lib/deviceMode';
import { tvClick, tvKeydown } from '@/lib/tvInput';

const { mode, isTenFoot } = useDeviceMode();
const page = usePage();

/* A page that handles a key itself is heard first: this listens on the window, after the page. */
const onKey = e => tvKeydown(e, { mode: mode.value });
const onClick = e => tvClick(e, { mode: mode.value });
let bound = false;
function bind(on) {
    if (typeof window === 'undefined' || on === bound) return;
    bound = on;
    if (on) {
        window.addEventListener('keydown', onKey);
        window.addEventListener('click', onClick);
    } else {
        window.removeEventListener('keydown', onKey);
        window.removeEventListener('click', onClick);
    }
}
watch(isTenFoot, on => bind(!!on), { immediate: true });
onBeforeUnmount(() => bind(false));
</script>

<template>
    <!-- A paired kiosk display has its keyboard from the shell already. -->
    <OnScreenKeyboard v-if="isTenFoot && !page.props.kiosk" />
</template>

<style>
/* The focus ring on a television: thick, and seen from across the room. It applies in tv mode only. */
html[data-device="tv"] :focus:not(body) {
    outline: 4px solid var(--gov-focus, Highlight);
    outline-offset: 3px;
    /* Room around a control that was scrolled into view, so it does not sit under a fixed bar. */
    scroll-margin: 6rem 2rem;
}
/* A map fills its panel, so a ring outside it is cut off: the ring is drawn inside. Thicker when entered. */
html[data-device="tv"] .leaflet-container:focus { outline-offset: -6px; }
html[data-device="tv"] .leaflet-container.map-remote--entered:focus { outline-width: 8px; outline-offset: -8px; }
</style>
