<script setup>
/**
 * Ui/Avatar — initials disc. Decorative by default (aria-hidden) — pair it
 * with the visible name; pass `title` when it stands alone (the name then shows in Ui/Hint).
 */
import Hint from '@/Components/Ui/Hint.vue'; // lane F29-W3: the one hint, shown on hover, focus and tap
defineProps({
    initials: { type: String, required: true },
    title: { type: String, default: null },
});
</script>

<template>
    <!-- Lane F29-W3: a disc that stands alone carries its name in the one hint (hover, focus, tap). -->
    <Hint v-if="title" :text="title" :label="title"><span class="avatar" aria-hidden="true">{{ initials }}</span></Hint>
    <span v-else class="avatar" aria-hidden="true"><span aria-hidden="true">{{ initials }}</span></span>
</template>
