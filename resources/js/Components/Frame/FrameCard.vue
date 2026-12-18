<script setup>
/** Frame/FrameCard — a card of a space page (lane F1): a title, an optional "more" link and the body. */
import { Link } from '@inertiajs/vue3';

defineProps({
    title: { type: String, required: true },
    more: { type: String, default: '' },
    moreLabel: { type: String, default: '' },
});
</script>

<template>
    <section class="frame-card">
        <div class="frame-card-head">
            <h2>{{ title }}</h2>
            <Link v-if="more" :href="more" class="frame-card-more">{{ moreLabel }}</Link>
        </div>
        <slot />
    </section>
</template>
