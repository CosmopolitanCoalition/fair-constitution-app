<script setup>
/* The on-screen keyboard of a page with no frame, on a television (W-0582). The sign-in page, the
   first-start pages and an error page have no frame, so the frame's keyboard is not there. The
   arrows already work on those pages (lib/tvFocus.js). This gives them the keyboard: OK on a text
   field opens it, as on every other page. It is mounted once, at the root of the app, and it
   shows only on a television and only while no page keyboard is mounted. */
import OnScreenKeyboard from '@/Components/Display/OnScreenKeyboard.vue';
import { useDeviceMode } from '@/lib/deviceMode';
import { pageKeyboards } from '@/lib/keyboardHosts.js';

const { isTenFoot } = useDeviceMode();
</script>

<template>
    <OnScreenKeyboard v-if="isTenFoot && pageKeyboards === 0" root />
</template>
