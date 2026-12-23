<script setup>
/**
 * Personal/HomeCutover (W-0667): the home cut-over list, in the Household space.
 *
 * The list names each device of the home, the old system that runs it today, the day it was seen
 * working on this box and the day it was moved. A device is moved only after it was seen working:
 * the "Moved" button of a device is off until the device has a seen day, and the server refuses a
 * move day before the seen day. The old system stays until every device of the list is moved.
 *
 * One plain button for each device: "Check now" (the device answers this box), "I saw it work",
 * then "Moved today". Every member reads the list. The head and the adults change it.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import HhStatus from '@/Components/Household/HhStatus.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import DataTable from '@/Components/Ui/DataTable.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { cutoverNext, cutoverSummary } from '@/lib/homeCutover.js';
import { csrfFetch } from '@/lib/csrf';
import '../../../css/cga/household.css';

const props = defineProps({ view: { type: Object, required: true } });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref(props.view);
const busy = ref(false), error = ref(''), notice = ref('');
const fresh = () => ({ name: '', old_system: '', connection: '' });
const forms = ref({});
const formOf = (h) => (forms.value[h.id] ||= fresh());

async function call(method, path, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/household/cutover${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { if (j.state) state.value = j.state; throw new Error(j.message || t('c_zo_sites.hc_failed')); }
        state.value = j;
        notice.value = j.checked ? t('c_zo_sites.hc_checked', { answer: j.checked }) : (done || '');
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
async function add(h) {
    const f = formOf(h);
    const j = await call('POST', '', { household_id: h.id, name: f.name, old_system: f.old_system || null, connection: f.connection || null }, t('c_zo_sites.hc_added'));
    if (j) forms.value[h.id] = fresh();
}
const check = (d) => call('POST', `/${d.id}/check`);
const seen = (d) => call('PUT', `/${d.id}/seen`, {}, t('c_zo_sites.hc_seen_saved'));
const unseen = (d) => call('PUT', `/${d.id}/seen`, { clear: true }, t('c_zo_sites.hc_saved'));
const moved = (d) => call('PUT', `/${d.id}/moved`, {}, t('c_zo_sites.hc_moved_saved'));
const unmoved = (d) => call('PUT', `/${d.id}/moved`, { clear: true }, t('c_zo_sites.hc_saved'));
const remove = (d) => { if (window.confirm(t('c_zo_sites.hc_remove_confirm', { name: d.name }))) call('DELETE', `/${d.id}`, null, t('c_zo_sites.hc_saved')); };

const day = (s) => { if (!s) return ''; const d = new Date(`${s}T12:00:00`); return Number.isNaN(d.getTime()) ? s : localeFmt.date(d); };
const columns = computed(() => [
    { key: 'name', label: t('c_zo_sites.hc_col_device') },
    { key: 'old_system', label: t('c_zo_sites.hc_col_old') },
    { key: 'seen_on', label: t('c_zo_sites.hc_col_seen') },
    { key: 'moved_on', label: t('c_zo_sites.hc_col_moved') },
    { key: 'next', label: t('c_zo_sites.hc_col_next'), sortable: false },
]);
</script>

<template>
    <div class="frame-page hh-page">
        <SpaceHead space="household" :title="t('c_zo_sites.hc_title')" :intro="t('c_zo_sites.hc_intro')" />
        <HhStatus :notice="notice" :error="error" />

        <EmptyState v-if="!state.ready" icon="list-checks" :title="t('c_zo_sites.hc_not_ready_t')" :body="t('c_zo_sites.hc_not_ready')" />
        <div v-else class="frame-grid hc-grid">
            <FrameCard v-for="h in state.households" :key="h.id" :title="h.name" mark="list-checks" space="household">
                <p class="hc-sum" role="status">{{ t(`c_zo_sites.hc_sum_${cutoverSummary(h.counts)}`, h.counts) }}</p>
                <p v-if="!h.devices.length" class="hh-note">{{ t('c_zo_sites.hc_empty') }}</p>
                <DataTable v-else :columns="columns" :rows="h.devices" row-key="id" :caption="t('c_zo_sites.hc_caption', { name: h.name })">
                    <template #cell-seen_on="{ row }">
                        <span v-if="row.seen_on">{{ day(row.seen_on) }} <span class="hh-note">{{ t(`c_zo_sites.hc_how_${row.seen_how || 'owner'}`) }}</span></span>
                        <span v-else class="hh-note">{{ t('c_zo_sites.hc_not_seen') }}</span>
                    </template>
                    <template #cell-moved_on="{ row }">
                        <span v-if="row.moved_on">{{ day(row.moved_on) }}</span>
                        <span v-else class="hh-note">{{ t('c_zo_sites.hc_not_moved') }}</span>
                        <span v-if="!row.order_ok" class="field-error" role="alert">{{ t('c_zo_sites.hc_order_wrong') }}</span>
                    </template>
                    <template #cell-next="{ row }">
                        <span v-if="!h.may_edit" class="hh-note">{{ t(`c_zo_sites.hc_state_${row.state}`) }}</span>
                        <span v-else class="hh-actions">
                            <template v-if="cutoverNext(row) === 'see'">
                                <Btn v-if="row.can_check" variant="primary" size="sm" :disabled="busy" @click="check(row)">{{ t('c_zo_sites.hc_check') }}</Btn>
                                <Btn :variant="row.can_check ? 'ghost' : 'primary'" size="sm" :disabled="busy" @click="seen(row)">{{ t('c_zo_sites.hc_seen') }}</Btn>
                            </template>
                            <template v-else-if="cutoverNext(row) === 'move'">
                                <Btn variant="primary" size="sm" :disabled="busy" @click="moved(row)">{{ t('c_zo_sites.hc_moved') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="busy" @click="unseen(row)">{{ t('c_zo_sites.hc_unseen') }}</Btn>
                            </template>
                            <template v-else>
                                <span class="frame-chip frame-chip--ok">{{ t('c_zo_sites.hc_state_moved') }}</span>
                                <Btn variant="ghost" size="sm" :disabled="busy" @click="unmoved(row)">{{ t('c_zo_sites.hc_unmoved') }}</Btn>
                            </template>
                            <Btn variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_zo_sites.hc_remove_label', { name: row.name })" @click="remove(row)">{{ t('c_zo_sites.hc_remove') }}</Btn>
                        </span>
                    </template>
                </DataTable>

                <form v-if="h.may_edit" class="hc-form" @submit.prevent="add(h)">
                    <h3>{{ t('c_zo_sites.hc_add_title') }}</h3>
                    <Field :id="`hc-name-${h.id}`" :label="t('c_zo_sites.hc_f_name')"><template #control="{ id }">
                        <input :id="id" v-model="formOf(h).name" class="field-input" type="text" maxlength="80" autocomplete="off" required>
                    </template></Field>
                    <Field :id="`hc-old-${h.id}`" :label="t('c_zo_sites.hc_f_old')" :hint="t('c_zo_sites.hc_old_hint')"><template #control="{ id, describedBy }">
                        <input :id="id" v-model="formOf(h).old_system" class="field-input" type="text" maxlength="80" autocomplete="off" :aria-describedby="describedBy">
                    </template></Field>
                    <Field v-if="state.connections.length" :id="`hc-conn-${h.id}`" :label="t('c_zo_sites.hc_f_connection')" :hint="t('c_zo_sites.hc_connection_hint')"><template #control="{ id, describedBy }">
                        <select :id="id" v-model="formOf(h).connection" class="select" :aria-describedby="describedBy">
                            <option value="">{{ t('c_zo_sites.hc_connection_none') }}</option>
                            <option v-for="c in state.connections" :key="c.key" :value="c.key">{{ c.name }}</option>
                        </select>
                    </template></Field>
                    <div><Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_zo_sites.hc_add') }}</Btn></div>
                </form>
                <p v-else class="hh-note">{{ t('c_zo_sites.hc_read_only') }}</p>
            </FrameCard>
        </div>
    </div>
</template>

<style scoped>
.hc-grid { grid-template-columns: minmax(0, 1fr); }
.hc-sum { margin: 0; font-weight: 600; }
.hc-form { display: grid; gap: var(--space-3); margin-block-start: var(--space-4); max-inline-size: 32rem; }
.hc-form h3 { margin: 0; font-size: var(--text-base); }
</style>
