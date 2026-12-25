<script setup>
/**
 * Frame/EmptyState — an honest empty state (lane F1): what is not there yet, and the step that fills it. Never invented data.
 *
 * The level of the title fits the place: an h2 where only the h1 of the page stands before it, an h3 inside a section that has
 * its own heading. It is read from the page before the first paint, so no page has to name it.
 */
import { onMounted, ref } from 'vue';
import { emptyTitleLevel } from '@/lib/headingLevel.js';
import Icon from '@/Components/Ui/Icon.vue';

defineProps({
    icon: { type: String, default: 'info' },
    title: { type: String, required: true },
    body: { type: String, default: '' },
});
const root = ref(null);
const tag = ref('h3');
onMounted(() => { tag.value = 'h' + emptyTitleLevel(root.value); });
</script>

<template>
    <div ref="root" class="frame-empty">
        <span class="frame-empty-art" aria-hidden="true"><Icon :name="icon" size="sm" /></span>
        <div>
            <component :is="tag" class="frame-empty-title">{{ title }}</component>
            <p v-if="body">{{ body }}</p>
            <div v-if="$slots.default" class="frame-card-foot"><slot /></div>
        </div>
    </div>
</template>
