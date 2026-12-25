<script setup>
/**
 * Offers between linked nodes and the resource settings, on the Sharing page (W-0506).
 * The node owner sends an offer to a member node, sets the community targets and their own
 * limits, and gives roles to member nodes. A person answers an offer that another node sent
 * over their link. Everything comes from /node/offers/wire. Nothing is kept in the browser.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { listText } from '@/lib/listText.js';

const { t } = useI18n();
const blankState = () => ({
    wire: { ready: true, owner: false, offers: [], sent: [], received: [], nodes: [] },
    settings: { ready: true, owner: false, roles: [], values: {}, nodes: [] },
});
const state = ref(blankState());
const loaded = ref(false), busy = ref(false), error = ref(''), notice = ref('');
const sendTo = ref({}); // offer id -> the link id chosen for it
const takes = ref({}); // incoming row id -> the amount typed for it
const roleDraft = ref({}); // link id -> the roles ticked for it
const form = ref({ replication_target: '', member_quota: '', member_minimum: '', own_disk_limit: '', own_memory_limit: '' });

// Disk is entered in GB and memory in MB. The node keeps bytes.
const STEP = { disk: 1073741824, memory: 1048576 };
const unit = base => t(base === 'memory' ? 'c_personal.rso_unit_mb' : 'c_personal.rso_unit_gb');
const toBytes = (value, base) => Math.round(Number(value) * STEP[base]);
const fromBytes = (bytes, base) => Math.round((Number(bytes) / STEP[base]) * 10) / 10;
const size = (bytes, base) => `${fromBytes(bytes, base)} ${unit(base)}`;
const tone = s => ({ offered: 'warning', taken: 'success', refused: 'danger' }[s] || 'neutral');
// The settings form: each size field and the base it is entered in.
const SIZE_FIELDS = { member_quota: 'disk', member_minimum: 'disk', own_disk_limit: 'disk', own_memory_limit: 'memory' };

function fill() {
    const v = state.value.settings.values || {};
    form.value.replication_target = v.replication_target ?? '';
    for (const [key, base] of Object.entries(SIZE_FIELDS)) form.value[key] = v[key] == null ? '' : fromBytes(v[key], base);
    const drafts = {};
    for (const n of state.value.settings.nodes || []) drafts[n.link_id] = [...n.roles];
    roleDraft.value = drafts;
}

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/node/offers${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        fill();
        if (done) notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; loaded.value = true; }
}

const load = () => call('/wire', 'GET');
const send = o => call(`/${o.id}/send`, 'POST', { link_id: sendTo.value[o.id] }, t('c_personal.rof_sent_done'));
const take = r => call(`/received/${r.id}/answer`, 'POST', { take: toBytes(takes.value[r.id], r.base) }, t('c_personal.rof_taken_done'));
const decline = r => call(`/received/${r.id}/answer`, 'POST', { take: 0 }, t('c_personal.rof_declined_done'));
const end = r => call(`/wire/${r.id}/end`, 'POST', null, t('c_personal.rof_ended_done'));
function saveSettings() {
    const data = { replication_target: form.value.replication_target === '' ? null : Number(form.value.replication_target) };
    for (const [key, base] of Object.entries(SIZE_FIELDS)) data[key] = form.value[key] === '' ? null : toBytes(form.value[key], base);
    return call('/settings', 'POST', data, t('c_personal.rof_settings_saved'));
}
const saveRoles = n => call('/roles', 'POST', { link_id: n.link_id, roles: roleDraft.value[n.link_id] || [] }, t('c_personal.rof_roles_saved'));
const tickRole = (linkId, role, on) => {
    const list = roleDraft.value[linkId] || (roleDraft.value[linkId] = []);
    const i = list.indexOf(role);
    if (on && i < 0) list.push(role); else if (!on && i >= 0) list.splice(i, 1);
};
const shown = (value, base) => value == null ? t('c_personal.rof_not_set') : size(value, base);

onMounted(load);
</script>

<template>
    <section class="app-setting-card" aria-labelledby="rof-settings">
        <h2 id="rof-settings">{{ t('c_personal.rof_settings_title') }}</h2>
        <p>{{ t('c_personal.rof_settings_intro') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="loaded && !state.settings.ready" class="muted">{{ t('c_personal.rof_not_ready') }}</p>

        <template v-if="loaded && state.settings.ready">
            <ul class="settings-list">
                <li>{{ t('c_personal.rof_target_line', { n: state.settings.values.replication_target ?? t('c_personal.rof_not_set') }) }}</li>
                <li>{{ t('c_personal.rof_quota_line', { amount: shown(state.settings.values.member_quota, 'disk') }) }}</li>
                <li>{{ t('c_personal.rof_minimum_line', { amount: shown(state.settings.values.member_minimum, 'disk') }) }}</li>
                <li>{{ t('c_personal.rof_own_disk_line', { amount: shown(state.settings.values.own_disk_limit, 'disk') }) }}</li>
                <li>{{ t('c_personal.rof_own_memory_line', { amount: shown(state.settings.values.own_memory_limit, 'memory') }) }}</li>
            </ul>
            <form v-if="state.settings.owner" @submit.prevent="saveSettings">
                <p class="muted">{{ t('c_personal.rof_settings_note') }}</p>
                <Field :label="t('c_personal.rof_target')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.replication_target" type="number" min="1" max="50" step="1" inputmode="numeric" autocomplete="off"></template>
                </Field>
                <Field :label="t('c_personal.rof_quota', { unit: unit('disk') })">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.member_quota" type="number" min="0" step="any" inputmode="decimal" autocomplete="off"></template>
                </Field>
                <Field :label="t('c_personal.rof_minimum', { unit: unit('disk') })">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.member_minimum" type="number" min="0" step="any" inputmode="decimal" autocomplete="off"></template>
                </Field>
                <Field :label="t('c_personal.rof_own_disk', { unit: unit('disk') })">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.own_disk_limit" type="number" min="0" step="any" inputmode="decimal" autocomplete="off"></template>
                </Field>
                <Field :label="t('c_personal.rof_own_memory', { unit: unit('memory') })">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.own_memory_limit" type="number" min="0" step="any" inputmode="decimal" autocomplete="off"></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.rof_save') }}</Btn>
            </form>

            <h3>{{ t('c_personal.rof_roles_title') }}</h3>
            <p class="muted">{{ t('c_personal.rof_roles_intro') }}</p>
            <p v-if="!state.settings.nodes.length" class="muted">{{ t('c_personal.rof_no_nodes') }}</p>
            <ul class="settings-list">
                <li v-for="n in state.settings.nodes" :key="n.link_id">
                    <p><strong>{{ n.node || n.who }}</strong>
                        <span class="muted"> · {{ n.roles.length ? listText(n.roles.map(r => t(`c_personal.rof_role_${r}`))) : t('c_personal.rof_no_role') }}</span></p>
                    <div v-if="state.settings.owner" class="cluster">
                        <CheckboxField v-for="r in state.settings.roles" :key="r" :model-value="(roleDraft[n.link_id] || []).includes(r)" :value="r"
                            @update:model-value="tickRole(n.link_id, r, $event)">{{ t(`c_personal.rof_role_${r}`) }}</CheckboxField>
                        <Btn variant="secondary" size="sm" :disabled="busy" @click="saveRoles(n)">{{ t('c_personal.rof_save_roles') }}</Btn>
                    </div>
                </li>
            </ul>
        </template>
    </section>

    <section v-if="loaded && state.wire.ready" class="app-setting-card" aria-labelledby="rof-wire">
        <h2 id="rof-wire">{{ t('c_personal.rof_wire_title') }}</h2>
        <p>{{ t('c_personal.rof_wire_intro') }}</p>

        <template v-if="state.wire.owner">
            <h3>{{ t('c_personal.rof_send_title') }}</h3>
            <p v-if="!state.wire.offers.length" class="muted">{{ t('c_personal.rof_no_offers') }}</p>
            <p v-else-if="!state.wire.nodes.length" class="muted">{{ t('c_personal.rof_no_nodes') }}</p>
            <ul v-else class="settings-list">
                <li v-for="o in state.wire.offers" :key="o.id" class="cluster">
                    <span><strong>{{ t(`c_personal.rso_res_${o.resource}`) }}</strong> · {{ size(o.amount, o.base) }}</span>
                    <Field :label="t('c_personal.rof_send_to')">
                        <template #control="{ id }"><select :id="id" class="select" v-model="sendTo[o.id]">
                            <option :value="undefined">{{ t('c_personal.rso_pick_one') }}</option>
                            <option v-for="n in state.wire.nodes" :key="n.link_id" :value="n.link_id">{{ n.node || n.who }}</option>
                        </select></template>
                    </Field>
                    <Btn variant="primary" size="sm" :disabled="busy || !sendTo[o.id]" @click="send(o)">{{ t('c_personal.rof_send') }}</Btn>
                </li>
            </ul>

            <h3>{{ t('c_personal.rof_sent_title') }}</h3>
            <p v-if="!state.wire.sent.length" class="muted">{{ t('c_personal.rof_sent_none') }}</p>
            <ul class="settings-list">
                <li v-for="r in state.wire.sent" :key="r.id">
                    {{ t('c_personal.rof_sent_line', { what: t(`c_personal.rso_res_${r.resource}`), amount: size(r.amount, r.base), node: r.node || '' }) }}
                    <StatusBadge :tone="tone(r.status)">{{ t(`c_personal.rof_status_${r.status}`) }}</StatusBadge>
                    <span v-if="r.status === 'taken'" class="muted"> · {{ t('c_personal.rof_taken_line', { amount: size(r.taken, r.base) }) }}</span>
                    <span v-if="r.not_told" class="muted"> · {{ t('c_personal.rof_not_told') }}</span>
                    <Btn variant="secondary" size="sm" v-if="r.can_end" :disabled="busy" @click="end(r)">{{ t('c_personal.rof_withdraw') }}</Btn>
                </li>
            </ul>
        </template>

        <h3>{{ t('c_personal.rof_received_title') }}</h3>
        <p class="muted">{{ t('c_personal.rof_received_note') }}</p>
        <p v-if="!state.wire.received.length" class="muted">{{ t('c_personal.rof_received_none') }}</p>
        <ul class="settings-list">
            <li v-for="r in state.wire.received" :key="r.id">
                <p>
                    {{ t('c_personal.rof_received_line', { what: t(`c_personal.rso_res_${r.resource}`), amount: size(r.amount, r.base), node: r.node || '' }) }}
                    <StatusBadge :tone="tone(r.status)">{{ t(`c_personal.rof_status_${r.status}`) }}</StatusBadge>
                    <span v-if="r.waiting" class="muted"> · {{ t('c_personal.rof_waiting') }}</span>
                    <span v-if="r.status === 'taken'" class="muted"> · {{ t('c_personal.rof_taken_line', { amount: size(r.taken, r.base) }) }}</span>
                </p>
                <div v-if="r.can_answer" class="cluster">
                    <Field :label="t('c_personal.rso_amount', { unit: unit(r.base) })">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="takes[r.id]" type="number" min="0" step="any" inputmode="decimal" autocomplete="off"></template>
                    </Field>
                    <Btn variant="primary" size="sm" :disabled="busy || !(Number(takes[r.id]) > 0)" @click="take(r)">{{ t('c_personal.rof_take') }}</Btn>
                    <Btn variant="secondary" size="sm" :disabled="busy" @click="decline(r)">{{ t('c_personal.rof_decline') }}</Btn>
                </div>
                <Btn variant="secondary" size="sm" v-if="r.can_end" :disabled="busy" @click="end(r)">{{ t('c_personal.rof_end') }}</Btn>
            </li>
        </ul>
    </section>
</template>
