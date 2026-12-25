<script setup>
/**
 * Payments/SupportHandles (lane pay-connections, W-0750): the "Support" block of a person, a household,
 * an organization or the community.
 *
 * It reads the block from the server, which gives only the handles this viewer may see and the pay
 * buttons the owner chose to show. Every value is shown as text. A link is used only when it is an
 * https address, and it opens in a new tab with rel noopener. The block shows nothing when it is empty.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatCodeMoney } from '@/lib/money.js';
import CryptoHandle from '@/Components/Payments/CryptoHandle.vue';

const props = defineProps({
    ownerType: { type: String, required: true },
    ownerId: { type: String, required: true },
});
const { t } = useI18n();
const data = ref({ handles: [], buttons: [] });

const safe = url => (typeof url === 'string' && url.startsWith('https://') ? url : null);
const isLocal = url => typeof url === 'string' && /^\/pay\/[0-9a-f-]{36}$/.test(url);
const amountText = b => (b.amount ? formatCodeMoney(b.amount, b.currency) : t('c_personal.pay_amount_open'));
const intervalText = b => t(`c_personal.pay_interval_${b.interval}`);

onMounted(async () => {
    try {
        const r = await fetch(`/pay/support/${encodeURIComponent(props.ownerType)}/${encodeURIComponent(props.ownerId)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) {
            const j = await r.json();
            data.value = { handles: j.data?.handles || [], buttons: j.data?.buttons || [] };
        }
    } catch {
        // The block stays empty when the node does not answer.
    }
});
</script>

<template>
    <section v-if="data.handles.length || data.buttons.length" class="card" :aria-label="t('c_personal.pay_support_title')">
        <h2>{{ t('c_personal.pay_support_title') }}</h2>
        <p class="muted">{{ t('c_personal.pay_straight_note') }}</p>
        <ul v-if="data.handles.length">
            <li v-for="(h, i) in data.handles" :key="`h-${i}`">
                <strong>{{ h.label }}</strong> ({{ t(`c_personal.pay_kind_${h.kind}`) }}):
                <a v-if="safe(h.url)" :href="safe(h.url)" target="_blank" rel="noopener noreferrer nofollow">{{ h.text }}</a>
                <CryptoHandle v-else-if="h.kind === 'crypto'" :text="h.text" :label="h.label" />
                <span v-else>{{ h.text }}</span>
            </li>
        </ul>
        <ul v-if="data.buttons.length">
            <li v-for="b in data.buttons" :key="b.id">
                <a v-if="isLocal(b.pay_url)" class="btn btn--secondary" :href="b.pay_url">{{ t('c_personal.pay_button_go', { name: b.name }) }}</a>
                <span class="muted"> {{ amountText(b) }} · {{ intervalText(b) }}</span>
            </li>
        </ul>
    </section>
</template>
