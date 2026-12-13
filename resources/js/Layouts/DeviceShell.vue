<script setup>
/**
 * DeviceShell: picks the frame of a page. A screen paired with the car layout gets CarShell
 * (the node shares the "car" value on every page of that session). Every other session gets the
 * usual shell, with the same values it had before.
 */
import { usePage } from '@inertiajs/vue3';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CarShell from '@/Layouts/CarShell.vue';

defineOptions({ inheritAttrs: false });
const page = usePage();
</script>

<template>
    <CarShell v-if="page.props.car"><slot /></CarShell>
    <AppShellV2 v-else v-bind="$attrs"><slot /></AppShellV2>
</template>
