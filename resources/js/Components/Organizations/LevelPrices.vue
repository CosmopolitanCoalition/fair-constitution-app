<script setup>
/**
 * W-1104: the people who act for the money of an organization set the price of each membership
 * level: a fixed amount or an amount the member chooses, how often it is paid, and a price of its
 * own for a place. A person who may not set prices is told so.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ organizationId: { type: String, required: true } });
const { t } = useI18n();
const base = `/organizations/${props.organizationId}`;
const setup = ref(null);
const rows = ref([]);
const message = ref('');
const failed = ref(false);
const find = ref({ level: '', q: '', rows: [], done: false });

async function call(url, method = 'GET', body = undefined) {
    message.value = ''; failed.value = false;
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}) },
            body: body !== undefined ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (r.ok) return j;
        message.value = j.message || t('c_orgspace.mem_failed');
    } catch { message.value = t('c_orgspace.mem_failed'); }
    failed.value = true;
    return null;
}
const intervalsOf = (provider) => (setup.value.providers.find((p) => p.id === provider)?.recurring ? setup.value.intervals : ['once']);
/* A provider that takes no repeat payment offers one choice only. The form always holds a choice that the list shows. */
const fitting = (interval, provider) => (intervalsOf(provider).includes(interval) ? interval : intervalsOf(provider)[0]);
function form(level) {
    const p = setup.value.prices[level.id];
    const provider = p?.provider || setup.value.providers[0]?.id || '';
    return { id: level.id, name: level.name, has: Boolean(p), open: Boolean(p && !p.amount), provider, currency: p?.currency || 'USD', interval: fitting(p?.interval || 'year', provider),
        amount: p?.amount || '', minimum: p?.minimum || '', suggested: (p?.suggested || []).join(' '), places: (p?.places || []).map((x) => ({ ...x })) };
}
onMounted(async () => {
    const s = await call(`${base}/level-prices`);
    if (!s) return;
    const l = await call(`${base}/join-levels`);
    if (!l) return;
    setup.value = s;
    rows.value = l.levels.map(form);
});
async function save(row) {
    const j = await call(`${base}/levels/${row.id}/price`, 'PUT', { provider: row.provider, currency: row.currency, interval: row.interval,
        amount: row.open ? null : row.amount, minimum: row.open ? row.minimum || null : null, suggested: row.open ? row.suggested.split(/[\s;]+/).filter(Boolean) : [],
        places: row.places.map((p) => ({ id: p.id, amount: p.amount })) });
    if (j) { row.has = true; message.value = t('c_orgspace.mem_price_saved', { name: row.name }); }
}
async function clear(row) {
    const j = await call(`${base}/levels/${row.id}/price`, 'DELETE');
    if (!j) return;
    setup.value.prices = j.prices;
    Object.assign(row, form(row));
    message.value = t('c_orgspace.mem_price_cleared', { name: row.name });
}
async function search(row) {
    find.value.level = row.id; find.value.done = false;
    const j = await call(`/civic/jurisdictions/search?q=${encodeURIComponent(find.value.q.trim())}`);
    find.value.rows = j?.results || [];
    find.value.done = true;
}
function add(row, p) {
    if (!row.places.some((x) => x.id === p.id)) row.places.push({ id: p.id, name: p.name, amount: '' });
    find.value = { level: '', q: '', rows: [], done: false };
}
</script>

<template>
    <div class="level-prices" data-section="level-prices">
        <p v-if="message" :role="failed ? 'alert' : 'status'" :class="failed ? 'field-error' : 'muted'">{{ message }}</p>
        <template v-if="setup">
            <template v-if="setup.problems?.length">
                <p class="field-error" role="status">{{ t('c_zq_connect.pr_problems') }}</p>
                <ul class="frame-list">
                    <li v-for="(p, i) in setup.problems" :key="i" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ p.name }}</span><span class="frame-row-s">{{ p.message }}</span></span></li>
                </ul>
            </template>
            <p v-if="!setup.providers.length" class="muted">{{ t('c_orgspace.mem_price_no_provider') }} <a :href="`/connections/payments?owner_type=organization&owner_id=${organizationId}`">{{ t('c_orgspace.mem_price_connect') }}</a></p>
            <p v-else-if="!rows.length" class="muted">{{ t('c_orgspace.mem_levels_none') }}</p>
            <template v-else>
                <p class="muted">{{ t('c_orgspace.mem_price_hint') }}</p>
                <p class="muted">{{ t('c_zq_connect.pr_running') }}</p>
                <fieldset v-for="row in rows" :key="row.id" class="level-price">
                    <legend>{{ row.name }}</legend>
                    <Field v-if="setup.providers.length > 1" :label="t('c_orgspace.mem_price_provider')"><template #control="{ id }"><select :id="id" v-model="row.provider" class="select" @change="row.interval = fitting(row.interval, row.provider)">
                        <option v-for="p in setup.providers" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select></template></Field>
                    <CheckboxField v-model="row.open">{{ t('c_orgspace.mem_price_choose') }}</CheckboxField>
                    <Field v-if="!row.open" :label="t('c_orgspace.mem_price_amount')"><template #control="{ id }"><input :id="id" v-model="row.amount" class="field-input" inputmode="decimal" maxlength="12" autocomplete="off"></template></Field>
                    <template v-else>
                        <Field :label="t('c_orgspace.mem_price_minimum')"><template #control="{ id }"><input :id="id" v-model="row.minimum" class="field-input" inputmode="decimal" maxlength="12" autocomplete="off"></template></Field>
                        <Field :label="t('c_orgspace.mem_price_suggested')" :hint="t('c_orgspace.mem_price_suggested_hint')"><template #control="{ id }"><input :id="id" v-model="row.suggested" class="field-input" maxlength="80" autocomplete="off"></template></Field>
                    </template>
                    <Field :label="t('c_orgspace.mem_price_currency')"><template #control="{ id }"><select :id="id" v-model="row.currency" class="select">
                        <option v-for="c in setup.currencies" :key="c" :value="c">{{ c }}</option>
                    </select></template></Field>
                    <Field :label="t('c_orgspace.mem_price_interval')"><template #control="{ id }"><select :id="id" v-model="row.interval" class="select">
                        <option v-for="i in intervalsOf(row.provider)" :key="i" :value="i">{{ t(`c_orgspace.mem_every_${i}`) }}</option>
                    </select></template></Field>
                    <ul v-if="row.places.length" class="frame-list">
                        <li v-for="p in row.places" :key="p.id" class="frame-row">
                            <Field :label="t(row.open ? 'c_orgspace.mem_price_minimum_in' : 'c_orgspace.mem_price_amount_in', { place: p.name })"><template #control="{ id }"><input :id="id" v-model="p.amount" class="field-input" inputmode="decimal" maxlength="12" autocomplete="off"></template></Field>
                            <Btn type="button" variant="ghost" size="sm" :aria-label="t('c_orgspace.mem_price_place_remove', { place: p.name })" @click="row.places = row.places.filter((x) => x.id !== p.id)">{{ t('c_orgspace.mem_price_remove') }}</Btn>
                        </li>
                    </ul>
                    <form class="level-price-find" role="search" @submit.prevent="search(row)">
                        <Field :label="t('c_orgspace.mem_price_find')"><template #control="{ id }"><input :id="id" :value="find.level === row.id || find.level === '' ? find.q : ''" class="field-input" maxlength="80" autocomplete="off" @input="find.level = row.id; find.done = false; find.q = $event.target.value"></template></Field>
                        <Btn type="submit" variant="secondary" size="sm">{{ t('c_orgspace.mem_price_search') }}</Btn>
                    </form>
                    <template v-if="find.level === row.id && find.done">
                        <p v-if="!find.rows.length" class="muted" role="status">{{ t('c_orgspace.mem_price_not_found') }}</p>
                        <ul v-else class="frame-list">
                            <li v-for="p in find.rows" :key="p.id"><Btn type="button" variant="ghost" size="sm" @click="add(row, p)">{{ p.parent_name ? `${p.name}, ${p.parent_name}` : p.name }}</Btn></li>
                        </ul>
                    </template>
                    <div class="level-price-go">
                        <Btn type="button" variant="primary" size="sm" @click="save(row)">{{ t('c_orgspace.mem_price_save') }}</Btn>
                        <Btn v-if="row.has" type="button" variant="ghost" size="sm" @click="clear(row)">{{ t('c_orgspace.mem_price_clear') }}</Btn>
                    </div>
                </fieldset>
            </template>
        </template>
    </div>
</template>

<style scoped>
.level-prices, .level-price { display: grid; gap: var(--space-2, 0.5rem); }
.level-price { margin-block: var(--space-2, 0.5rem); }
.level-price-find, .level-price-go { display: flex; flex-wrap: wrap; align-items: end; gap: var(--space-2, 0.5rem); }
</style>
