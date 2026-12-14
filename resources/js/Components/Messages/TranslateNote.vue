<script setup>
/**
 * Lane translate-button (W-0694). One line on a conversation or room page that states the
 * translation privacy rule for this place. The server enforces the same rule.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { translateStatus } from '@/lib/messageTranslate.js';

const props = defineProps({
    kind: { type: String, required: true },
    source: { type: String, default: null },
});
const { t } = useI18n();
const status = translateStatus(props.kind, props.source);
const line = computed(() => {
    if (status.e2ee) return t('c_personal.trb_rule_e2ee');
    return status.private ? t('c_personal.trb_rule_private') : t('c_personal.trb_rule_public');
});
</script>

<template>
    <p v-if="source && status.loaded && !status.failed" class="muted trb-rule">{{ line }}</p>
</template>

<style scoped>
.trb-rule { font-size: .8125rem; }
</style>
