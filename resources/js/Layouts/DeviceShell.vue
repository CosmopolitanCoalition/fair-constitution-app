<script setup>
/**
 * DeviceShell: the default frame of every page. It is the one shell (AppShellV2), which
 * draws all five device modes: phone, tablet, desktop, tv and car. The shell reads the mode
 * from lib/deviceMode.js. A screen paired with the car layout gets the car form (the node
 * shares the "car" value on every page of that session).
 */
import AppShellV2 from '@/Layouts/AppShellV2.vue';

defineOptions({ inheritAttrs: false });
</script>

<template>
    <AppShellV2 v-bind="$attrs"><slot /></AppShellV2>
</template>
