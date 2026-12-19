<script setup>
/** Frame/SpaceHead — the head of a space page (lane F1): the space eyebrow, the title, a short intro and the actions. */
import { computed } from 'vue';
import { claimFrameTitle } from '@/lib/frameTitle.js';
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { spaceById } from '@/lib/spaces.js';

const props = defineProps({
    space: { type: String, required: true },
    title: { type: String, required: true },
    intro: { type: String, default: '' },
});
const { t } = useI18n({ useScope: 'global' });
claimFrameTitle(() => props.title);
const sp = computed(() => spaceById(props.space));
</script>

<template>
    <Head :title="title" />
    <header class="frame-page-head" :class="'sp-' + space">
        <div class="frame-ph-text">
            <p v-if="sp" class="frame-eyebrow"><span class="frame-dotmark" aria-hidden="true"></span>{{ t(sp.labelKey, sp.label) }}</p>
            <h1>{{ title }}</h1>
            <p v-if="intro" class="frame-intro">{{ intro }}</p>
        </div>
        <div v-if="$slots.default" class="frame-card-foot"><slot /></div>
    </header>
</template>
