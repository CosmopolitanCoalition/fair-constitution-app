<script setup>
/**
 * Flows/PageGuides — "Guides for this page" in the Learn menu (lane GF13). One frame component: no
 * page is edited for it. It lists the guides the page places with FlowLaunchCards (the flow files'
 * `launch`, through FlowLaunch), each with "Do it now" and "Practice". On a page that places no
 * guide, the entry is absent.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import FlowGuideRow from '@/Components/Flows/FlowGuideRow.vue';
import { firstLink, nextIndex, pageGuides } from '@/flows/find.js';

const { t } = useI18n({ useScope: 'global' });
const guides = computed(() => pageGuides());
const rows = [];

function onMove(i, key) {
    const to = nextIndex(i, guides.value.length, key);
    if (to === null || to < 0) return;
    const row = rows[to];
    firstLink(row?.$el ?? row)?.focus?.();
}
</script>

<template>
    <section v-if="guides.length" class="page-guides" aria-labelledby="page-guides-h">
        <h3 id="page-guides-h" class="page-guides-h">{{ t('c_flow_launch.page_guides') }}</h3>
        <ul class="page-guides-list">
            <FlowGuideRow v-for="(c, i) in guides" :key="c.id" :ref="(el) => { rows[i] = el; }" :card="c" :learn="false" @move="(key) => onMove(i, key)" />
        </ul>
    </section>
</template>

<style scoped>
.page-guides { display: grid; gap: var(--space-1); border-block-start: 1px solid var(--gov-border); padding-block-start: var(--space-3); }
.page-guides-h { margin: 0; font-size: var(--text-sm, .875rem); font-weight: 600; }
.page-guides-list { list-style: none; margin: 0; padding: 0; }
</style>
