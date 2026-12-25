<script setup>
/**
 * W-1104: the dues of the person who is signed in, in one organization: what is paid and until
 * when, and the payment. A member with no level picks one. The payment page belongs to the
 * provider of the organization. This page asks for no card number.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { levelPrice } from '@/lib/levelPrice';
import { formatCodeMoney } from '@/lib/money.js';

const props = defineProps({ organizationId: { type: String, required: true } });
const { t, locale } = useI18n();
const formatDate = (iso) => new Date(iso).toLocaleDateString(locale.value);
const base = `/organizations/${props.organizationId}`;
const mine = ref(null);
const prices = ref({});
const levels = ref([]);
const picked = ref('');
const amount = ref('');
const busy = ref(false);
const error = ref('');
const loaded = ref(false);
const stopped = ref(false);

onMounted(async () => {
    try {
        const ask = (u) => csrfFetch(u, { headers: { Accept: 'application/json' } }).then((r) => { if (!r.ok) error.value = t('c_orgspace.mem_failed'); return r.ok ? r.json() : {}; });
        const [d, l] = await Promise.all([ask(`${base}/level-dues`), ask(`${base}/join-levels`)]);
        mine.value = d.mine || null; prices.value = d.prices || {}; levels.value = l.levels || [];
    } catch { mine.value = null; error.value = t('c_orgspace.mem_failed'); }
    loaded.value = true;
});
const payable = computed(() => levels.value.filter((l) => prices.value[l.id] && !l.locked));
const level = computed(() => mine.value?.level_id || picked.value);
const price = computed(() => prices.value[level.value] || null);
const levelName = computed(() => levels.value.find((l) => l.id === level.value)?.name || '');
const canPay = computed(() => mine.value && !mine.value.on_seat && !mine.value.paid && (mine.value.level_id ? Boolean(price.value) : payable.value.length > 0));

// The provider charges the next month or year by itself. The member ends that here.
async function stop() {
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch(`${base}/level-dues/stop`, { method: 'POST', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (r.ok) { mine.value = j.mine; stopped.value = true; } else error.value = j.message || t('c_orgspace.mem_failed');
    } catch { error.value = t('c_orgspace.mem_failed'); }
    busy.value = false;
}
async function pay() {
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch(`${base}/level-dues/pay`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ level_id: level.value || null, amount: price.value?.amount ? null : amount.value || null }) });
        const j = await r.json().catch(() => ({}));
        if (r.ok && j.url) { window.location.assign(j.url); return; }
        error.value = j.message || t('c_orgspace.mem_failed');
    } catch { error.value = t('c_orgspace.mem_failed'); }
    busy.value = false;
}
</script>

<template>
    <div v-if="loaded" class="level-dues" data-section="level-dues">
        <p v-if="mine?.on_seat" class="muted">{{ t('c_orgspace.mem_dues_seat') }}</p>
        <p v-else-if="mine?.paid" role="status">{{ mine.paid_until ? t('c_orgspace.mem_dues_paid_until', { date: formatDate(mine.paid_until) }) : t('c_orgspace.mem_dues_paid') }}</p>
        <form v-else-if="canPay" class="level-dues-form" @submit.prevent="pay">
            <p v-if="mine.renews" class="muted">{{ t('c_orgspace.mem_dues_renews', { date: formatDate(mine.paid_until) }) }}</p>
            <Field v-if="!mine.level_id" :label="t('c_orgspace.mem_dues_level')">
                <template #control="{ id }"><select :id="id" v-model="picked" class="select" required>
                    <option value="">{{ t('c_orgspace.mem_dues_choose') }}</option>
                    <option v-for="l in payable" :key="l.id" :value="l.id">{{ l.name }}, {{ levelPrice(t, prices[l.id]) }}</option>
                </select></template>
            </Field>
            <template v-if="price">
                <p>{{ levelName }}: {{ levelPrice(t, price) }}</p>
                <p v-if="mine.factor > 1" class="muted">{{ t('c_orgspace.mem_dues_factor', { n: mine.factor }) }}</p>
                <template v-if="!price.amount">
                    <div v-if="price.suggested.length" class="level-dues-offered" role="group" :aria-label="t('c_orgspace.mem_dues_offered')">
                        <Btn v-for="s in price.suggested" :key="s" type="button" size="sm" :variant="amount === s ? 'primary' : 'secondary'" :pressed="amount === s" @click="amount = s">{{ formatCodeMoney(s, price.currency) }}</Btn>
                    </div>
                    <Field :label="t('c_orgspace.mem_dues_amount', { currency: price.currency })">
                        <template #control="{ id }"><input :id="id" v-model="amount" class="field-input" inputmode="decimal" maxlength="12" autocomplete="off" required></template>
                    </Field>
                </template>
                <Btn type="submit" variant="primary" size="sm" :disabled="busy">{{ t('c_orgspace.mem_dues_pay') }}</Btn>
                <p class="muted">{{ t('c_orgspace.mem_dues_where') }}</p>
            </template>
        </form>
        <p v-else-if="mine || !error" class="muted">{{ t('c_orgspace.mem_dues_none') }}</p>
        <template v-if="mine?.repeats">
            <p class="muted">{{ t('c_zq_connect.du_repeats') }}</p>
            <Btn type="button" variant="ghost" size="sm" :disabled="busy" @click="stop">{{ t('c_zq_connect.du_stop') }}</Btn>
        </template>
        <p v-if="stopped" role="status">{{ t('c_zq_connect.du_stopped') }}</p>
        <p v-if="error" class="field-error" role="alert">{{ error }}</p>
    </div>
</template>

<style scoped>
.level-dues, .level-dues-form { display: grid; gap: var(--space-2, 0.5rem); justify-items: start; }
.level-dues-offered { display: flex; flex-wrap: wrap; gap: var(--space-2, 0.5rem); }
</style>
