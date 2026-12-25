<script setup>
/**
 * W-1105: the link of a member that invites others, and how many people joined by it. An officer
 * switches the links of the members on or off here and reads which members brought people.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import DataTable from '@/Components/Ui/DataTable.vue';
import Field from '@/Components/Ui/Field.vue';
import QrCode from '@/Components/Sharing/QrCode.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ organizationId: { type: String, required: true }, officer: { type: Boolean, default: false } });
const { t } = useI18n();
const base = `/organizations/${props.organizationId}`;
const mine = ref(null);
const all = ref(null);
const error = ref('');

async function call(url, method = 'GET', body = undefined) {
    error.value = '';
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}) },
            body: body !== undefined ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (r.ok) return j;
        error.value = j.message || t('c_orgspace.mem_failed');
    } catch { error.value = t('c_orgspace.mem_failed'); }
    return null;
}
onMounted(async () => {
    mine.value = await call(`${base}/my-link`);
    if (props.officer) all.value = await call(`${base}/referrals`);
});
async function make() { mine.value = (await call(`${base}/my-link`, 'POST')) || mine.value; }
async function allow(on) {
    all.value = (await call(`${base}/referrals`, 'PUT', { on })) || { ...all.value };
    if (!error.value) mine.value = await call(`${base}/my-link`);
}
const columns = computed(() => [
    { key: 'name', label: t('c_orgspace.mem_ref_member') },
    { key: 'joined', label: t('c_orgspace.mem_report_joined'), align: 'end' },
    { key: 'paid', label: t('c_orgspace.mem_ref_paid'), align: 'end' },
]);
const rows = computed(() => (all.value?.members || []).map((m, i) => ({ key: i, ...m })));
</script>

<template>
    <div class="member-link" data-section="member-link">
        <p v-if="error" class="field-error" role="alert">{{ error }}</p>
        <template v-if="officer && all">
            <CheckboxField :model-value="all.on" @update:model-value="allow">{{ t('c_orgspace.mem_ref_allow') }}</CheckboxField>
            <DataTable v-if="rows.length" :columns="columns" :rows="rows" row-key="key" :caption="t('c_orgspace.mem_ref_caption')" />
            <p v-else class="muted">{{ t('c_orgspace.mem_ref_nobody') }}</p>
        </template>
        <template v-if="mine">
            <p v-if="!mine.on && !officer" class="muted">{{ t('c_orgspace.mem_ref_off') }}</p>
            <template v-else-if="mine.on">
                <p class="muted">{{ t('c_orgspace.mem_ref_hint') }}</p>
                <Btn v-if="!mine.url" type="button" variant="secondary" size="sm" @click="make">{{ t('c_orgspace.mem_ref_make') }}</Btn>
                <template v-else>
                    <Field :label="t('c_orgspace.mem_ref_link')"><template #control="{ id }"><input :id="id" :value="mine.url" class="field-input" readonly @focus="$event.target.select()"></template></Field>
                    <QrCode :value="mine.url" :show-text="false" :label="t('c_orgspace.mem_ref_qr')" />
                </template>
                <p role="status">{{ t('c_orgspace.mem_ref_count', { joined: mine.joined, count: mine.joined, paid: mine.paid }) }}</p>
            </template>
        </template>
    </div>
</template>

<style scoped>
.member-link { display: grid; gap: var(--space-2, 0.5rem); justify-items: start; }
</style>
