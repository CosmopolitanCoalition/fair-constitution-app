<script setup>
/** Mesh/StatusChip - W-1116. How a linked box stands, as a mark and a word, never as a colour alone. */
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { statusKey, statusLook } from '@/lib/meshStatus.js';

defineProps({ status: { type: String, required: true } });
const { t } = useI18n();
</script>

<template>
    <span class="frame-chip" :class="'frame-chip--' + statusLook(status).tone"><Icon :name="statusLook(status).icon" size="sm" />{{ t(statusKey(status)) }}</span>
</template>
