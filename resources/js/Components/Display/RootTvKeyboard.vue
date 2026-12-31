<script setup>
/* The on-screen keyboard of a page with no frame, on a television (W-0582). The sign-in page, the
   first-start pages and an error page have no frame, so the frame's keyboard is not there. The
   arrows already work on those pages (lib/tvFocus.js). This gives them the keyboard: OK on a text
   field opens it, as on every other page. It is mounted once, at the root of the app, and it
   shows only on a television and only while no page keyboard is mounted. The box's own screen has it too:
   a touch panel on the box has no other keyboard (a real box, 2026-12-30). There a finger on a field opens it. */
import OnScreenKeyboard from '@/Components/Display/OnScreenKeyboard.vue';
import { useDeviceMode } from '@/lib/deviceMode';
import { boxScreen } from '@/lib/boxScreen.js';
import { pageKeyboards } from '@/lib/keyboardHosts.js';

const { isTenFoot } = useDeviceMode();
const ownScreen = boxScreen() !== null;
</script>

<template>
    <OnScreenKeyboard v-if="(isTenFoot || ownScreen) && pageKeyboards === 0" root />
</template>
