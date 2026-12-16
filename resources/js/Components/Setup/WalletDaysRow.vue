<script setup>
/**
 * Setup flow S8.4a (W-0787): the row of the Finish card that says how many check-in days are left
 * before the community wallet opens. It reads GET /api/setup/wallet (WalletState::read) and shows
 * only while the state is 'waiting' and the days left are known.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    /** The answer of GET /api/setup/wallet. Null: the row fetches it. */
    data: { type: Object, default: null },
    url: { type: String, default: '/api/setup/wallet' },
});

const { t } = useI18n();
const answer = ref(props.data);

onMounted(async () => {
    if (props.data) return;
    try {
        const res = await fetch(props.url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (res.ok) answer.value = await res.json();
    } catch {
        answer.value = null;
    }
});

const daysLeft = computed(() => {
    const a = answer.value;
    if (!a || a.state !== 'waiting' || a.days_left === null || a.days_left === undefined) return null;
    return Number(a.days_left);
});
</script>

<template>
    <p v-if="daysLeft !== null" class="wallet-row" data-wallet-days>{{ t('c_setupcard.wallet_days_left', { n: daysLeft }, daysLeft) }}</p>
</template>
