<script setup>
/**
 * Frame/PageParts: the parts of one page, as a row of links (work row W-0579, merged pages).
 *
 * Pages that did the same job are one page with parts. Each part keeps an address
 * (?part=<id>), so a link, a spoken page name and the back button open it directly.
 * The current part is marked in words for a screen reader (aria-current), not by colour alone.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';

defineProps({
    /** [{id, href, labelKey, icon}] */
    parts: { type: Array, required: true },
    current: { type: String, required: true },
});
const { t } = useI18n();
</script>

<template>
    <nav class="page-parts" :aria-label="t('c_personal.parts_label')">
        <Link
            v-for="p in parts"
            :key="p.id"
            :href="p.href"
            class="btn btn--sm"
            :class="p.id === current ? 'btn--primary' : 'btn--ghost'"
            :aria-current="p.id === current ? 'page' : undefined"
        ><Icon :name="p.icon" size="sm" />{{ t(p.labelKey) }}</Link>
    </nav>
</template>

<style scoped>
.page-parts { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.page-parts .btn { min-block-size: var(--frame-target, 2.75rem); }
</style>
