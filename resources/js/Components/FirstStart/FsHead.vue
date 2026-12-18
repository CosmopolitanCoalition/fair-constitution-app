<script setup>
/* Lane S1: the heading of a first-start screen. The h1 takes the focus when a screen opens (Flow.vue). */
defineProps({
    eyebrow: { type: String, default: null },
    title: { type: String, required: true },
    lede: { type: String, default: null },
})
</script>

<template>
    <p v-if="eyebrow" class="fs-eyebrow">{{ eyebrow }}</p>
    <h1 id="fs-h" class="fs-h" tabindex="-1">{{ title }}</h1>
    <p v-if="lede" class="fs-lede">{{ lede }}</p>
</template>
