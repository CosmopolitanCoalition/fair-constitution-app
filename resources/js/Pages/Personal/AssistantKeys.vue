<script setup>
/**
 * The Assistant keys page. A person sets which model their assistant tries first: a model on their
 * own network, their own cloud key, or a key someone shares with them. The node operator, a
 * household head and an organization's agent can share a key here with limits, see how much of it
 * was used, and end the share. The page never receives a key.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({
    kinds: Array, order: Array, saved: Boolean, sources: Object, received: Array, issued: Array, can_issue: Object, two_factor_on: Boolean,
    node_keys: { type: Object, default: () => ({ ready: false, operator: false, links: [], received: [], told: {} }) },
});
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ ...props });
const busy = ref(false), error = ref(''), notice = ref('');
const code = ref('');

// The order being edited: the kinds in use first, in order, then the kinds that are switched off.
const rows = ref([]);
function fillRows() {
    const on = state.value.order.filter(k => state.value.kinds.includes(k));
    rows.value = [...on.map(kind => ({ kind, on: true })), ...state.value.kinds.filter(k => !on.includes(k)).map(kind => ({ kind, on: false }))];
}
fillRows();

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/assistant-keys${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        fillRows();
        if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}

function move(i, step) {
    const j = i + step;
    if (j < 0 || j >= rows.value.length) return;
    const list = [...rows.value];
    [list[i], list[j]] = [list[j], list[i]];
    rows.value = list;
}
const saveOrder = () => call('/order', 'PUT', { order: rows.value.filter(r => r.on).map(r => r.kind) }, t('c_personal.aks_order_saved'));
const ready = kind => (kind === 'subkey' ? state.value.received.some(s => s.state === 'live') : !!state.value.sources[kind]?.ready);

// Sharing a key.
const blank = () => ({ as: 0, credential_id: '', email: '', label: '', endpoint: '', model: '', requests_per_day: '', requests_per_month: '', tokens_per_day: '', tokens_per_month: '', days: '' });
const form = ref(blank());
const roles = computed(() => state.value.can_issue?.as || []);
const role = computed(() => roles.value[form.value.as] || null);
// The node and a household share a key the person owns. An organization shares a key it owns.
const keysFor = computed(() => (state.value.can_issue?.credentials || []).filter(c => (role.value?.type === 'organization'
    ? c.owner_type === 'organization' && c.owner_id === role.value.id
    : c.owner_type === 'user')));
const num = v => (v === '' || v === null ? null : Number(v));
async function share() {
    const f = form.value;
    const ok = await call('/subkeys', 'POST', {
        as: role.value?.type, issuer_id: role.value?.id || null, credential_id: f.credential_id, email: f.email, label: f.label, endpoint: f.endpoint, model: f.model,
        requests_per_day: num(f.requests_per_day), requests_per_month: num(f.requests_per_month), tokens_per_day: num(f.tokens_per_day), tokens_per_month: num(f.tokens_per_month),
        days: num(f.days), code: code.value || null,
    }, t('c_personal.aks_shared'));
    if (ok) form.value = { ...blank(), as: f.as };
}
const end = s => call(`/subkeys/${s.id}`, 'DELETE', null, t('c_personal.aks_ended'));

// The use log of one shared key. It loads when the issuer opens it.
const logs = ref({});
async function toggleLog(s) {
    if (logs.value[s.id]) { const { [s.id]: _drop, ...rest } = logs.value; logs.value = rest; return; }
    try {
        const r = await csrfFetch(`/assistant-keys/subkeys/${s.id}/uses`, { headers: { Accept: 'application/json' } });
        if (!r.ok) throw new Error(t('c_personal.failed'));
        logs.value = { ...logs.value, [s.id]: await r.json() };
    } catch (e) { error.value = e.message; }
}

const day = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };
const LIMITS = ['requests_per_day', 'requests_per_month', 'tokens_per_day', 'tokens_per_month'];
// One line per limit that is set: what was used and what is allowed.
function usage(s) {
    return LIMITS.filter(k => s.limits[k] !== null).map((k) => {
        const span = k.endsWith('day') ? 'day' : 'month';
        const what = k.startsWith('requests') ? 'requests' : 'tokens';
        return t(`c_personal.aks_limit_${k}`, { used: s.used ? s.used[span][what] : 0, max: s.limits[k] });
    });
}

// Lane subkeys (W-0530): sharing a key with a linked node, and keys that other nodes share with this node.
const nodeKeys = computed(() => state.value.node_keys || { ready: false, operator: false, links: [], received: [], told: {} });
const nodeForm = ref({ link_id: '' });
async function shareWithNode() {
    const f = form.value;
    const ok = await call('/node-subkeys', 'POST', {
        as: role.value?.type, issuer_id: role.value?.id || null, credential_id: f.credential_id, link_id: nodeForm.value.link_id, label: f.label, endpoint: f.endpoint, model: f.model,
        requests_per_day: num(f.requests_per_day), requests_per_month: num(f.requests_per_month), tokens_per_day: num(f.tokens_per_day), tokens_per_month: num(f.tokens_per_month),
        days: num(f.days), code: code.value || null,
    }, t('c_personal.sbk_shared'));
    if (ok) { form.value = { ...blank(), as: f.as }; nodeForm.value = { link_id: '' }; }
}
const tellAgain = s => call(`/node-subkeys/${s.id}/tell`, 'POST', null, t('c_personal.sbk_told'));
const useNodeKey = p => call(`/peer-subkeys/${p.id}/accept`, 'POST', null, t('c_personal.sbk_accepted'));
const nodeKeyState = p => (p.state === 'offered' ? t('c_personal.sbk_state_offered') : t(`c_personal.aks_state_${p.state}`));
const stopNodeKey = p => call(`/peer-subkeys/${p.id}/release`, 'POST', null, t('c_personal.sbk_stopped'));
const notTold = s => s.to_node && nodeKeys.value.told && nodeKeys.value.told[s.id] === false;
</script>

<template>
    <MePage settings :title="t('c_personal.aks_nav')">
        <template #intro>{{ t('c_personal.aks_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="aks-order">
            <h2 id="aks-order">{{ t('c_personal.aks_order_title') }}</h2>
            <p>{{ t('c_personal.aks_order_body') }}</p>
            <ol class="settings-list">
                <li v-for="(r, i) in rows" :key="r.kind" class="cluster" style="justify-content: space-between">
                    <span>
                        <CheckboxField v-model="r.on"><strong>{{ t(`c_personal.aks_kind_${r.kind}`) }}</strong></CheckboxField>
                        <span class="muted"> · {{ t(`c_personal.aks_kind_${r.kind}_does`) }}</span>
                        <span class="settings-pill">{{ ready(r.kind) ? t('c_personal.aks_ready') : t('c_personal.aks_not_ready') }}</span>
                        <span v-if="r.kind !== 'subkey' && state.sources[r.kind]?.model" class="muted"> · {{ state.sources[r.kind].model }}</span>
                    </span>
                    <span class="cluster">
                        <a v-if="r.kind !== 'subkey'" href="/connections/services">{{ t('c_personal.aks_set_up') }}</a>
                        <Btn variant="ghost" :disabled="busy || i === 0" :aria-label="t('c_personal.aks_up_of', { name: t(`c_personal.aks_kind_${r.kind}`) })" @click="move(i, -1)">{{ t('c_personal.aks_up') }}</Btn>
                        <Btn variant="ghost" :disabled="busy || i === rows.length - 1" :aria-label="t('c_personal.aks_down_of', { name: t(`c_personal.aks_kind_${r.kind}`) })" @click="move(i, 1)">{{ t('c_personal.aks_down') }}</Btn>
                    </span>
                </li>
            </ol>
            <p class="muted">{{ state.sources.node ? t('c_personal.aks_node_yes') : t('c_personal.aks_node_no') }}</p>
            <p class="muted">{{ t('c_personal.aks_local_note') }}</p>
            <Btn variant="primary" :disabled="busy" @click="saveOrder">{{ t('c_personal.aks_save_order') }}</Btn>
        </section>

        <section class="app-setting-card" aria-labelledby="aks-received">
            <h2 id="aks-received">{{ t('c_personal.aks_received_title') }}</h2>
            <p>{{ t('c_personal.aks_received_body') }}</p>
            <p v-if="!state.received.length" class="muted">{{ t('c_personal.aks_received_none') }}</p>
            <ul class="settings-list">
                <li v-for="s in state.received" :key="s.id">
                    <div class="cluster" style="justify-content: space-between">
                        <span>
                            <strong>{{ s.label }}</strong> <span class="muted">· {{ t('c_personal.aks_from', { name: s.issuer }) }} · {{ s.model }}</span>
                            <span class="settings-pill">{{ t(`c_personal.aks_state_${s.state}`) }}</span>
                        </span>
                        <Btn v-if="s.state === 'live'" variant="ghost" :disabled="busy" @click="end(s)">{{ t('c_personal.aks_stop_using') }}</Btn>
                    </div>
                    <p v-for="line in usage(s)" :key="line" class="muted">{{ line }}</p>
                    <p v-if="s.expires_at" class="muted">{{ t('c_personal.aks_ends_on', { day: day(s.expires_at) }) }}</p>
                </li>
            </ul>
        </section>

        <section v-if="roles.length" class="app-setting-card" aria-labelledby="aks-share">
            <h2 id="aks-share">{{ t('c_personal.aks_share_title') }}</h2>
            <p>{{ t('c_personal.aks_share_body') }}</p>
            <form @submit.prevent="share">
                <Field :label="t('c_personal.aks_share_as')"><template #control="{ id }">
                    <select :id="id" v-model.number="form.as" @change="form.credential_id = ''" class="select">
                        <option v-for="(r, i) in roles" :key="`${r.type}-${r.id}`" :value="i">{{ t(`c_personal.aks_as_${r.type}`, { name: r.label }) }}</option>
                    </select>
                </template></Field>
                <Field :label="t('c_personal.aks_key')"><template #control="{ id }">
                    <select :id="id" v-model="form.credential_id" required class="select">
                        <option value="" disabled>{{ t('c_personal.aks_key_choose') }}</option>
                        <option v-for="c in keysFor" :key="c.id" :value="c.id">{{ c.name }}</option>
                    </select>
                </template></Field>
                <p v-if="!keysFor.length" class="muted">{{ t('c_personal.aks_key_none') }} <a href="/connections">{{ t('c_personal.set_nav_keys') }}</a></p>
                <Field :label="t('c_personal.aks_email')"><template #control="{ id }"><input :id="id" v-model="form.email" type="email" required maxlength="255" autocomplete="off" class="field-input"></template></Field>
                <Field :label="t('c_personal.aks_label')"><template #control="{ id }"><input :id="id" v-model="form.label" required maxlength="80" :placeholder="t('c_personal.aks_label_hint')" class="field-input"></template></Field>
                <Field :label="t('c_personal.aks_endpoint')"><template #control="{ id }"><input :id="id" v-model="form.endpoint" type="text" required maxlength="255" placeholder="https://api.example.com/v1" autocomplete="off" class="field-input"></template></Field>
                <Field :label="t('c_personal.aks_model')"><template #control="{ id }"><input :id="id" v-model="form.model" type="text" required maxlength="120" autocomplete="off" class="field-input"></template></Field>
                <fieldset>
                    <legend>{{ t('c_personal.aks_limits') }}</legend>
                    <p class="muted">{{ t('c_personal.aks_limits_note') }}</p>
                    <Field :label="t('c_personal.aks_requests_per_day')"><template #control="{ id }"><input :id="id" v-model="form.requests_per_day" type="number" min="1" inputmode="numeric" class="field-input"></template></Field>
                    <Field :label="t('c_personal.aks_requests_per_month')"><template #control="{ id }"><input :id="id" v-model="form.requests_per_month" type="number" min="1" inputmode="numeric" class="field-input"></template></Field>
                    <Field :label="t('c_personal.aks_tokens_per_day')"><template #control="{ id }"><input :id="id" v-model="form.tokens_per_day" type="number" min="1" inputmode="numeric" class="field-input"></template></Field>
                    <Field :label="t('c_personal.aks_tokens_per_month')"><template #control="{ id }"><input :id="id" v-model="form.tokens_per_month" type="number" min="1" inputmode="numeric" class="field-input"></template></Field>
                </fieldset>
                <Field :label="t('c_personal.aks_days')"><template #control="{ id }"><input :id="id" v-model="form.days" type="number" min="1" max="3650" inputmode="numeric" class="field-input"></template></Field>
                <Field v-if="state.two_factor_on" :label="t('c_personal.cred_code')"><template #control="{ id }"><input :id="id" v-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="20" class="field-input"></template></Field>
                <Btn variant="primary" type="submit" :disabled="busy || !form.credential_id">{{ t('c_personal.aks_share_button') }}</Btn>
            </form>

            <h3>{{ t('c_personal.aks_issued_title') }}</h3>
            <p v-if="!state.issued.length" class="muted">{{ t('c_personal.aks_issued_none') }}</p>
            <ul class="settings-list">
                <li v-for="s in state.issued" :key="s.id">
                    <div class="cluster" style="justify-content: space-between">
                        <span>
                            <strong>{{ s.label }}</strong> <span class="muted">· {{ t('c_personal.aks_to', { name: s.receiver }) }} · {{ s.issuer }} · {{ s.model }}</span>
                            <span class="settings-pill">{{ t(`c_personal.aks_state_${s.state}`) }}</span>
                        </span>
                        <span class="cluster">
                            <Btn variant="secondary" :aria-expanded="!!logs[s.id]" @click="toggleLog(s)">{{ logs[s.id] ? t('c_personal.aks_log_hide') : t('c_personal.aks_log_show') }}</Btn>
                            <Btn v-if="s.state === 'live'" variant="ghost" :disabled="busy" @click="end(s)">{{ t('c_personal.aks_end') }}</Btn>
                        </span>
                    </div>
                    <p v-for="line in usage(s)" :key="line" class="muted">{{ line }}</p>
                    <p v-if="s.expires_at" class="muted">{{ t('c_personal.aks_ends_on', { day: day(s.expires_at) }) }}</p>
                    <div v-if="logs[s.id]">
                        <p class="muted">{{ t('c_personal.aks_log_note') }}</p>
                        <p v-if="!logs[s.id].days.length" class="muted">{{ t('c_personal.aks_log_none') }}</p>
                        <table v-else class="psa-table me-table">
                            <thead><tr><th scope="col">{{ t('c_personal.aks_log_day') }}</th><th scope="col">{{ t('c_personal.aks_log_requests') }}</th><th scope="col">{{ t('c_me.aks_text_pieces') }}</th><th scope="col">{{ t('c_personal.aks_log_stopped') }}</th></tr></thead>
                            <tbody>
                                <tr v-for="d in logs[s.id].days" :key="d.day"><td :data-label="t('c_personal.aks_log_day')">{{ d.day }}</td><td :data-label="t('c_personal.aks_log_requests')">{{ d.requests }}</td><td :data-label="t('c_me.aks_text_pieces')">{{ d.tokens }}</td><td :data-label="t('c_personal.aks_log_stopped')">{{ d.stopped }}</td></tr>
                            </tbody>
                        </table>
                    </div>
                </li>
            </ul>
        </section>

        <!-- Lane subkeys (W-0530): share a key with a linked node, and keys other nodes share with this node. -->
        <section v-if="roles.length && nodeKeys.ready" class="app-setting-card" aria-labelledby="sbk-share">
            <h2 id="sbk-share">{{ t('c_personal.sbk_share_title') }}</h2>
            <p>{{ t('c_personal.sbk_share_body') }}</p>
            <p v-if="!nodeKeys.links.length" class="muted">{{ t('c_personal.sbk_links_none') }} <a href="/settings/sharing">{{ t('c_personal.sbk_sharing_link') }}</a></p>
            <template v-else>
                <Field :label="t('c_personal.sbk_node')"><template #control="{ id }">
                    <select :id="id" v-model="nodeForm.link_id" class="select">
                        <option value="" disabled>{{ t('c_personal.sbk_node_choose') }}</option>
                        <option v-for="l in nodeKeys.links" :key="l.id" :value="l.id">{{ l.node }}</option>
                    </select>
                </template></Field>
                <p class="muted">{{ t('c_personal.sbk_form_note') }}</p>
                <Btn variant="primary" :disabled="busy || !form.credential_id || !nodeForm.link_id || !form.label || !form.endpoint || !form.model" @click="shareWithNode">{{ t('c_personal.sbk_share_button') }}</Btn>
            </template>
            <ul v-if="state.issued.some(notTold)" class="settings-list">
                <li v-for="s in state.issued.filter(notTold)" :key="`told-${s.id}`" class="cluster" style="justify-content: space-between">
                    <span><strong>{{ s.label }}</strong> <span class="muted">· {{ t('c_personal.aks_to', { name: s.receiver }) }} · {{ t('c_personal.sbk_not_told') }}</span></span>
                    <Btn variant="secondary" :disabled="busy" @click="tellAgain(s)">{{ t('c_personal.sbk_tell_again') }}</Btn>
                </li>
            </ul>
        </section>

        <section v-if="nodeKeys.ready && nodeKeys.received.length" class="app-setting-card" aria-labelledby="sbk-received">
            <h2 id="sbk-received">{{ t('c_personal.sbk_received_title') }}</h2>
            <p>{{ t('c_personal.sbk_received_body') }}</p>
            <ul class="settings-list">
                <li v-for="p in nodeKeys.received" :key="p.id">
                    <div class="cluster" style="justify-content: space-between">
                        <span>
                            <strong>{{ p.label }}</strong> <span class="muted">· {{ t('c_personal.sbk_from_node', { name: p.issuer, node: p.node }) }} · {{ p.model }}</span>
                            <span class="settings-pill">{{ nodeKeyState(p) }}</span>
                        </span>
                        <span v-if="nodeKeys.operator" class="cluster">
                            <Btn v-if="p.state === 'offered'" variant="primary" :disabled="busy" @click="useNodeKey(p)">{{ t('c_personal.sbk_use') }}</Btn>
                            <Btn v-if="p.state === 'offered'" variant="ghost" :disabled="busy" @click="stopNodeKey(p)">{{ t('c_personal.sbk_decline') }}</Btn>
                            <Btn v-if="p.state === 'live'" variant="ghost" :disabled="busy" @click="stopNodeKey(p)">{{ t('c_personal.aks_stop_using') }}</Btn>
                        </span>
                    </div>
                    <p v-for="line in usage(p)" :key="line" class="muted">{{ line }}</p>
                    <p v-if="p.expires_at" class="muted">{{ t('c_personal.aks_ends_on', { day: day(p.expires_at) }) }}</p>
                </li>
            </ul>
            <p class="muted">{{ t('c_personal.sbk_counts_note') }}</p>
        </section>
    </MePage>
</template>
