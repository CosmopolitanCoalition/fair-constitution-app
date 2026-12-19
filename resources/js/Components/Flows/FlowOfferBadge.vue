<script setup>
/**
 * Flows/FlowOfferBadge — the count of new guides on the Learn menu of the frame (lane GF8).
 * It asks GET /api/flows/offers once (flows/offerStore.js, shared with the Today strip) and shows
 * the number of offers not shown yet. Nothing new: nothing is drawn. A guest asks nothing.
 */
import { computed, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import { loadOffers, offerState } from '@/flows/offerStore.js';
import { badgeText } from '@/flows/offers.js';

const props = defineProps({
    /** False for a guest: no request, no badge. */
    enabled: { type: Boolean, default: true },
});

const { t } = useI18n({ useScope: 'global' });
const text = computed(() => (props.enabled ? badgeText(offerState.fresh) : ''));

onMounted(() => {
    if (props.enabled) loadOffers();
});
</script>

<template>
    <span v-if="text" class="flow-offer-badge" role="status" :aria-label="t('c_flow_launch.badge_new', { n: offerState.fresh })">{{ text }}</span>
</template>

<style scoped>
.flow-offer-badge {
    display: inline-grid; place-items: center; min-inline-size: 1.4em; block-size: 1.4em; padding-inline: .3em;
    border-radius: 999px; background: var(--gov-primary); color: var(--gov-primary-fg);
    font-size: .75rem; font-weight: 700; line-height: 1;
}
</style>
