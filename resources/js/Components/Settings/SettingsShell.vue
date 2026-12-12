<script setup>
/** Settings/SettingsShell — the page frame of the Settings area: the shared navigation beside the page's content. */
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import SettingsNav from '@/Components/Settings/SettingsNav.vue';

defineProps({ current: { type: String, default: '' }, title: { type: String, default: null } });
</script>

<template>
    <PageScaffold :title="title">
        <template v-if="$slots.intro" #intro><slot name="intro" /></template>
        <div class="settings">
            <SettingsNav :current="current" />
            <div class="settings-body"><slot /></div>
        </div>
    </PageScaffold>
</template>
