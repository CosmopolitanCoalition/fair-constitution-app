<script setup>
/**
 * CarShell: the frame of the car home page (W-0549). It is the one shell (AppShellV2).
 * The page carries the "car" value, so the shell draws its car form: the page, the very large
 * bar with the short fixed set of pages, the Navigation link out and the voice button.
 * This file stays so that a page can still name the car frame as its layout.
 */
import AppShellV2 from '@/Layouts/AppShellV2.vue';

defineOptions({ inheritAttrs: false });
</script>

<template>
    <AppShellV2 v-bind="$attrs"><slot /></AppShellV2>
</template>
