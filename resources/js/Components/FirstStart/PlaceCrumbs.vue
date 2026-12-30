<script setup>
/**
 * FirstStart/PlaceCrumbs - the chain of places of one point, smallest place first, as
 * App\Services\FirstStart\PlaceChain::clean gives it ([{ id, name, level }]). The server already
 * removed repeats and empty levels; this only draws it.
 */
import { useI18n } from 'vue-i18n';

defineProps({
    chain: { type: Array, required: true },
    label: { type: String, default: '' },
});
const { t } = useI18n();
</script>

<template>
    <nav :aria-label="t('c_firststart.places_chain_label', { place: label })">
        <ol class="flex flex-wrap items-center gap-x-2 gap-y-1 text-gov-fg">
            <li v-for="(p, i) in chain" :key="p.id" class="flex items-center gap-2">
                <span>
                    <span class="font-semibold">{{ p.name }}</span>
                    <span class="ms-1 text-sm text-gov-fg-subtle">{{ t('c_firststart.level_' + p.level) }}</span>
                </span>
                <span v-if="i < chain.length - 1" aria-hidden="true" class="text-gov-fg-subtle">›</span>
            </li>
        </ol>
    </nav>
</template>
