<script setup>
/**
 * Continue/ContinueCard (W-0589). Shows "Continue: <page> · <item>" when another device of the
 * signed-in person was on another page in the last 12 hours. Open goes there. Dismiss hides it.
 * When the item has an unsaved draft (a note being edited), the card says so and Open restores it.
 * It does not show when the record is from this device or when the person is already on that page.
 * The rules are in lib/continueHere.js (cardFor). The shell must have called startContinue().
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import { useContinue } from '@/composables/useContinue';

const { t } = useI18n();
const { card, open, dismiss } = useContinue();

const DEVICE_KEYS = { phone: 'cth_from_phone', tablet: 'cth_from_tablet', desktop: 'cth_from_desktop', tv: 'cth_from_tv', car: 'cth_from_car' };

const line = computed(() => {
    if (!card.value) return '';
    const page = t(card.value.pageLabelKey, card.value.pageLabel);
    return card.value.itemTitle
        ? t('c_personal.cth_line_item', { page, item: card.value.itemTitle })
        : t('c_personal.cth_line_page', { page });
});
const from = computed(() => (card.value ? t('c_personal.' + (DEVICE_KEYS[card.value.deviceKind] ?? 'cth_from_desktop')) : ''));
</script>

<template>
    <section v-if="card" class="card continue-card" role="region" :aria-label="t('c_personal.cth_region')">
        <div class="continue-card__text">
            <p class="continue-card__line">{{ line }}</p>
            <p class="continue-card__from">{{ from }}</p>
            <p v-if="card.draft" class="continue-card__from" data-continue-draft>{{ t('c_personal.cth_draft') }}</p>
        </div>
        <div class="continue-card__actions">
            <Btn variant="primary" size="sm" @click="open(card)">{{ t('c_personal.cth_open') }}</Btn>
            <Btn variant="ghost" size="sm" @click="dismiss(card.id)">{{ t('c_personal.cth_dismiss') }}</Btn>
        </div>
    </section>
</template>

<style scoped>
.continue-card {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: var(--space-3, 12px);
}
.continue-card__text {
    min-width: 0;
    flex: 1 1 240px;
}
.continue-card__line {
    margin: 0;
    font-weight: 600;
    overflow-wrap: anywhere;
}
.continue-card__from {
    margin: 2px 0 0;
    font-size: 0.875em;
    color: var(--gov-fg-muted);
}
.continue-card__actions {
    display: flex;
    gap: var(--space-2, 8px);
}
</style>
