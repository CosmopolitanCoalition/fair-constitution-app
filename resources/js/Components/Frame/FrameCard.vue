<script setup>
/**
 * Frame/FrameCard — a card of a space page (lane F1): a title, an optional "more" link and the body.
 *
 * The head can carry the space mark before the title: give `mark` (an icon name of Ui/Icon) and
 * `space` (me, household, organizations, community, box), or fill the #mark slot by hand.
 */
import { Link } from '@inertiajs/vue3';
import Icon from '@/Components/Ui/Icon.vue';

defineProps({
    title: { type: String, required: true },
    more: { type: String, default: '' },
    moreLabel: { type: String, default: '' },
    /** The icon of the space mark in the head. */
    mark: { type: String, default: '' },
    /** The space of the mark, for its colour (sp-<space>). */
    space: { type: String, default: '' },
});
</script>

<template>
    <section class="frame-card">
        <div class="frame-card-head">
            <slot name="mark">
                <span v-if="mark" class="frame-mk" :class="space ? 'sp-' + space : null" aria-hidden="true"><Icon :name="mark" size="sm" /></span>
            </slot>
            <h2>{{ title }}</h2>
            <Link v-if="more" :href="more" class="frame-card-more">{{ moreLabel }}</Link>
        </div>
        <slot />
    </section>
</template>
