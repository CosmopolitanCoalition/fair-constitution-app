<script setup>
/**
 * The household kit (W-0493) on the household page: proposals that wait for every adult,
 * succession triggers, and the switch for the organization toolkit.
 * Every action answers with the whole page state. The component passes it up with "changed".
 */
import { ref, computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ household: { type: Object, required: true } });
const emit = defineEmits(['changed']);
const { t } = useI18n();
const busy = ref(false), error = ref(''), notice = ref('');
const kit = computed(() => props.household.kit || { proposals: [], succession: { events: [], triggers: [], history: [] } });
const isHead = computed(() => props.household.my_role === 'head');
const adults = computed(() => (props.household.members || []).filter(m => m.status === 'active' && m.role === 'adult' && !m.is_minor));
const form = ref({ event: 'cannot_act', user_id: '' });
const notes = ref({}); // trigger id -> note
const base = `/household/${props.household.id}/kit`;

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(base + path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { if (j.state) emit('changed', j.state); throw new Error(j.message || t('c_personal.failed')); }
        emit('changed', j);
        if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}
const agree = p => call(`/proposals/${p.id}/agree`, 'POST', null, t('c_personal.hkt_agreed'));
const refuse = p => call(`/proposals/${p.id}/refuse`, 'POST', null, t('c_personal.hkt_refused'));
const setToolkit = on => call('/toolkit', 'POST', { on }, on ? t('c_personal.hkt_toolkit_on_saved') : t('c_personal.hkt_toolkit_off_saved'));
const nameTrigger = () => call('/succession', 'POST', form.value, t('c_personal.hkt_trigger_saved')).then(ok => { if (ok) form.value.user_id = ''; });
const drop = tr => call(`/succession/${tr.id}`, 'DELETE', null, t('c_personal.hkt_trigger_removed'));
const record = tr => call(`/succession/${tr.id}/record`, 'POST', { note: notes.value[tr.id] || null }, t('c_personal.hkt_recorded'));
const cancel = tr => call(`/succession/${tr.id}/cancel`, 'POST', null, t('c_personal.hkt_record_cancelled'));
const handOver = tr => call(`/succession/${tr.id}/hand-over`, 'POST', null, t('c_personal.hkt_handed'));
const detail = p => [p.details.person, p.details.name, p.details.email, p.details.role ? t(`c_personal.hh_role_${p.details.role}`) : '',
    p.details.preset ? t(`c_personal.hhr_rule_${p.details.preset}`) : '', p.details.on === true ? t('c_personal.hkt_on') : p.details.on === false ? t('c_personal.hkt_off') : '']
    .filter(Boolean).join(' · ');
</script>

<template>
    <div class="stack">
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <template v-if="kit.proposals.length">
            <h4>{{ t('c_personal.hkt_proposals_title') }}</h4>
            <p class="muted">{{ t('c_personal.hkt_proposals_note') }}</p>
            <ul class="settings-list">
                <li v-for="p in kit.proposals" :key="p.id">
                    <p><strong>{{ t(`c_personal.hkt_act_${p.act}`) }}</strong><span v-if="detail(p)" class="muted"> · {{ detail(p) }}</span></p>
                    <p class="muted">{{ t('c_personal.hkt_proposed_by', { name: p.by }) }}</p>
                    <p class="muted">{{ t('c_personal.hkt_agreed_list', { names: p.agreed.join(', ') }) }}</p>
                    <p v-if="p.waiting.length" class="muted">{{ t('c_personal.hkt_waiting_list', { names: p.waiting.join(', ') }) }}</p>
                    <div v-if="p.may_answer" class="cluster">
                        <Btn v-if="!p.i_agreed" variant="primary" :disabled="busy" @click="agree(p)">{{ t('c_personal.hkt_agree') }}</Btn>
                        <Btn variant="ghost" :disabled="busy" @click="refuse(p)">{{ p.i_agreed ? t('c_personal.hkt_withdraw') : t('c_personal.hkt_say_no') }}</Btn>
                    </div>
                </li>
            </ul>
        </template>

        <h4>{{ t('c_personal.hkt_succession_title') }}</h4>
        <p class="muted">{{ t('c_personal.hkt_succession_note') }}</p>
        <ul v-if="kit.succession.triggers.length" class="settings-list">
            <li v-for="tr in kit.succession.triggers" :key="tr.id">
                <p><strong>{{ t(`c_personal.hkt_event_${tr.event}`) }}</strong> · {{ t('c_personal.hkt_takes_over', { name: tr.successor }) }}</p>
                <p v-if="tr.status === 'recorded'" class="muted">{{ t('c_personal.hkt_recorded_by', { name: tr.recorded_by }) }}<template v-if="tr.note"> · {{ tr.note }}</template></p>
                <p v-if="tr.status === 'recorded' && tr.confirmed.length" class="muted">{{ t('c_personal.hkt_confirmed_list', { names: tr.confirmed.join(', ') }) }}</p>
                <div class="cluster">
                    <template v-if="tr.may_record">
                        <Field :label="t('c_personal.hkt_note')"><template #control="{ id }"><input :id="id" v-model="notes[tr.id]" maxlength="200" autocomplete="off" class="field-input"></template></Field>
                        <Btn variant="secondary" :disabled="busy" @click="record(tr)">{{ t('c_personal.hkt_record') }}</Btn>
                    </template>
                    <Btn v-if="tr.may_take_over" variant="primary" :disabled="busy" @click="handOver(tr)">{{ t('c_personal.hkt_take_over') }}</Btn>
                    <Btn v-if="tr.may_confirm" variant="primary" :disabled="busy" @click="handOver(tr)">{{ t('c_personal.hkt_confirm') }}</Btn>
                    <Btn v-if="tr.may_cancel" variant="ghost" :disabled="busy" @click="cancel(tr)">{{ t('c_personal.hkt_cancel_record') }}</Btn>
                    <Btn v-if="tr.may_drop" variant="ghost" :disabled="busy" @click="drop(tr)">{{ t('c_personal.hkt_remove_trigger') }}</Btn>
                </div>
            </li>
        </ul>
        <p v-else class="muted">{{ t('c_personal.hkt_no_triggers') }}</p>
        <form v-if="isHead && adults.length" class="cluster" @submit.prevent="nameTrigger">
            <Field :label="t('c_personal.hkt_event')"><template #control="{ id }">
                <select :id="id" v-model="form.event" class="select"><option v-for="e in kit.succession.events" :key="e" :value="e">{{ t(`c_personal.hkt_event_${e}`) }}</option></select>
            </template></Field>
            <Field :label="t('c_personal.hkt_who')"><template #control="{ id }">
                <select :id="id" v-model="form.user_id" required class="select">
                    <option value="" disabled>{{ t('c_personal.hkt_choose_adult') }}</option>
                    <option v-for="m in adults" :key="m.user_id" :value="m.user_id">{{ m.name }}</option>
                </select>
            </template></Field>
            <Btn variant="secondary" type="submit" :disabled="busy || !form.user_id">{{ t('c_personal.hkt_name_trigger') }}</Btn>
        </form>
        <ul v-if="kit.succession.history.length" class="settings-list">
            <li v-for="(x, i) in kit.succession.history" :key="i" class="muted">{{ t('c_personal.hkt_history', { event: t(`c_personal.hkt_event_${x.event}`), name: x.successor }) }}<template v-if="x.problem"> · {{ x.problem }}</template></li>
        </ul>

        <h4>{{ t('c_personal.hkt_toolkit_title') }}</h4>
        <p class="muted">{{ t('c_personal.hkt_toolkit_note') }}</p>
        <CheckboxField :model-value="kit.toolkit" :disabled="busy || !kit.may_switch_toolkit" @change="setToolkit($event.target.checked)">{{ t('c_personal.hkt_toolkit_switch') }}</CheckboxField>
        <template v-if="kit.toolkit">
            <p v-if="!kit.organization_kit_on" class="muted">{{ t('c_personal.hkt_toolkit_node_off') }}</p>
            <p v-else-if="kit.organization_id"><Link :href="`/organizations/${kit.organization_id}`">{{ t('c_personal.hkt_toolkit_open') }}</Link></p>
            <p v-else class="muted">{{ t('c_personal.hkt_toolkit_register_first') }}</p>
        </template>
    </div>
</template>
