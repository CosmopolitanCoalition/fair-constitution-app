<script setup>
/* Lane follower-counts: the newest number of one account, the day it was read and the change since 30 days. */
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

defineProps({ row: { type: Object, required: true } });
const { t } = useI18n();
const fmt = useLocaleFormat();
const day = (v) => fmt.date(new Date(`${v}T12:00:00`), { dateStyle: 'medium' });
const change = (n) => (n === null ? t('c_followers.change_none') : (n === 0 ? t('c_followers.change_same') : t(n > 0 ? 'c_followers.change_up' : 'c_followers.change_down', { n: fmt.number(Math.abs(n)) })));
</script>

<template>
    <p v-if="row.count !== null" class="flc-line"><strong>{{ t(`c_followers.${row.noun}_n`, { n: fmt.number(row.count) }) }}</strong> <span class="muted">{{ t('c_followers.read_day', { day: day(row.day) }) }} {{ change(row.change) }}</span></p>
    <p v-else-if="row.message" class="flc-line muted">{{ t('c_followers.no_number') }}. {{ row.message }}</p>
</template>
