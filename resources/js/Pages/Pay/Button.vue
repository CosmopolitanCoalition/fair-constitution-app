<script setup>
/**
 * Pay/Button (lane pay-connections, W-0750): the public page of one pay button.
 *
 * Anyone can open it, signed in or not. The payer may type an amount when the owner left it open.
 * "Continue" asks the node for a checkout page at the owner's payment provider, and the browser goes
 * there. The payer pays on the provider's own page. This node never sees a card number and never
 * holds the money. After the payment the provider sends the payer back here with the result.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { formatAmount, formatCodeMoney } from '@/lib/money.js';

const props = defineProps({ button: Object, result: { type: String, default: null }, amount: { type: String, default: null }, books: { type: Object, default: null } });
const { t } = useI18n();
const amount = ref(props.amount || ''); // a donation block names the amount in the address (W-1046)
const busy = ref(false), error = ref('');

async function go() {
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch(`/pay/${props.button.id}/checkout`, {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify(props.button.amount ? {} : { amount: amount.value }),
        }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok || typeof j.url !== 'string' || !j.url.startsWith('https://')) throw new Error(j.message || t('c_personal.pay_failed'));
        window.location.assign(j.url);
    } catch (e) { error.value = e.message; busy.value = false; }
}
</script>

<template>
    <PageScaffold :title="button.name">
        <template #intro>{{ t('c_personal.pay_page_intro', { owner: button.owner }) }}</template>
        <p v-if="result === 'paid'" role="status" class="settings-notice">{{ t('c_personal.pay_result_received') }}</p>
        <p v-else-if="result === 'waiting'" role="status" class="settings-notice">{{ t('c_personal.pay_result_paid') }}</p>
        <p v-else-if="result === 'cancelled'" role="status" class="settings-notice">{{ t('c_personal.pay_result_cancelled') }}</p>
        <p v-else-if="result === 'failed'" role="alert" class="settings-notice settings-notice--error">{{ t('c_personal.pay_result_failed') }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <!-- W-1104: dues are paid from the page of the organization, for one membership. -->
        <p v-if="button.home"><Btn as="a" variant="primary" :href="button.home">{{ t('c_personal.pay_back_org') }}</Btn></p>
        <section v-else class="app-setting-card" aria-labelledby="pay-what">
            <h2 id="pay-what">{{ button.name }}</h2>
            <p v-if="button.amount">{{ t('c_personal.pay_page_amount', { amount: formatAmount(button.amount), currency: button.currency }) }}</p>
            <div v-if="!button.amount && button.suggested?.length" class="cluster" role="group" :aria-label="t('c_personal.pay_page_offered')">
                <Btn v-for="s in button.suggested" :key="s" :variant="amount === s ? 'primary' : 'secondary'" :pressed="amount === s" @click="amount = s">{{ formatCodeMoney(s, button.currency) }}</Btn>
            </div>
            <Field v-if="!button.amount" :label="t('c_personal.pay_page_amount_open', { currency: button.currency })" :hint="button.minimum ? t('c_personal.pay_page_minimum', { amount: formatCodeMoney(button.minimum, button.currency) }) : null">
                <template #control="{ id }"><input :id="id" v-model="amount" class="field-input" inputmode="decimal" maxlength="12" autocomplete="off"></template>
            </Field>
            <p>{{ t(`c_personal.pay_interval_${button.interval}`) }}</p>
            <!-- W-1120: the costs of the organization beside its request for a gift. -->
            <p v-if="books">{{ books.says }} <a :href="books.href">{{ books.open }}</a></p>
            <p class="muted">{{ t('c_personal.pay_page_where', { provider: button.provider_name }) }}</p>
            <Btn variant="primary" :disabled="busy || (!button.amount && !amount)" @click="go">{{ t('c_personal.pay_page_continue', { provider: button.provider_name }) }}</Btn>
        </section>
    </PageScaffold>
</template>
