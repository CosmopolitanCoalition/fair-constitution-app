<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { vStackTable } from '@/lib/stackTable.js'; // lane F29-W3: the narrow form of the tables below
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
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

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
        const args = { used: s.used ? s.used[span][what] : 0, max: s.limits[k] };
        // Lane R1b: "text pieces", never the word token.
        return what === 'tokens' ? t(`c_me.ak_limit_text_${span}`, args) : t(`c_personal.aks_limit_${k}`, args);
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
// Lane R1b: each state as a chip with an icon and a word, never a colour alone.
const CHIPS = { live: ['frame-chip--ok', 'check'], offered: ['frame-chip--info', 'info'], ended: ['frame-chip--muted', 'x'], expired: ['frame-chip--muted', 'clock'] };
const chipClass = st => (CHIPS[st] || CHIPS.ended)[0];
const chipIcon = st => (CHIPS[st] || CHIPS.ended)[1];
const kindName = k => t(`c_personal.aks_kind_${k}`);
</script>

<template>
    <MePage settings :title="t('c_personal.aks_nav')">
        <template #intro>{{ t('c_personal.aks_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="frame-card" aria-labelledby="aks-order">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="aks-order">{{ t('c_personal.aks_order_title') }}</h2></div>
            <p>{{ t('c_personal.aks_order_body') }}</p>
            <ol class="frame-list">
                <li v-for="(r, i) in rows" :key="r.kind" class="frame-row">
                    <div class="me-row-check">
                        <CheckboxField v-model="r.on">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ kindName(r.kind) }}</span>
                                <span class="frame-row-s">{{ t(`c_personal.aks_kind_${r.kind}_does`) }}<template v-if="r.kind !== 'subkey' && state.sources[r.kind]?.model"> · {{ state.sources[r.kind].model }}</template></span>
                            </span>
                        </CheckboxField>
                    </div>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="ready(r.kind) ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="ready(r.kind) ? 'check' : 'minus'" size="sm" />{{ ready(r.kind) ? t('c_personal.aks_ready') : t('c_personal.aks_not_ready') }}</span>
                        <a v-if="r.kind !== 'subkey'" href="/connections/services" class="btn btn--ghost btn--sm">{{ t('c_personal.aks_set_up') }}</a>
                        <Btn variant="ghost" size="sm" :disabled="busy || i === 0" :aria-label="t('c_personal.aks_up_of', { name: kindName(r.kind) })" @click="move(i, -1)"><Icon name="arrow-up" size="sm" />{{ t('c_personal.aks_up') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy || i === rows.length - 1" :aria-label="t('c_personal.aks_down_of', { name: kindName(r.kind) })" @click="move(i, 1)"><Icon name="arrow-down" size="sm" />{{ t('c_personal.aks_down') }}</Btn>
                    </span>
                </li>
            </ol>
            <p class="frame-row-s">{{ state.sources.node ? t('c_personal.aks_node_yes') : t('c_personal.aks_node_no') }}</p>
            <p class="frame-row-s">{{ t('c_personal.aks_local_note') }}</p>
            <div class="frame-card-foot"><Btn variant="primary" :disabled="busy" @click="saveOrder">{{ t('c_personal.aks_save_order') }}</Btn></div>
        </section>

        <section class="frame-card" aria-labelledby="aks-received">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="key" size="sm" /></span><h2 id="aks-received">{{ t('c_personal.aks_received_title') }}</h2></div>
            <p>{{ t('c_personal.aks_received_body') }}</p>
            <EmptyState v-if="!state.received.length" icon="key" :title="t('c_personal.aks_received_none')" :body="t('c_me.ak_received_none_body')" />
            <ul v-else class="frame-list">
                <li v-for="s in state.received" :key="s.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ s.label }}</span>
                        <span class="frame-row-s">{{ t('c_personal.aks_from', { name: s.issuer }) }} · {{ s.model }}</span>
                        <span v-for="line in usage(s)" :key="line" class="frame-row-s">{{ line }}</span>
                        <span v-if="s.expires_at" class="frame-row-s">{{ t('c_personal.aks_ends_on', { day: day(s.expires_at) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="chipClass(s.state)"><Icon :name="chipIcon(s.state)" size="sm" />{{ t(`c_personal.aks_state_${s.state}`) }}</span>
                        <Btn v-if="s.state === 'live'" variant="ghost" size="sm" :disabled="busy" @click="end(s)">{{ t('c_personal.aks_stop_using') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <section v-if="roles.length" class="frame-card" aria-labelledby="aks-share">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="users" size="sm" /></span><h2 id="aks-share">{{ t('c_personal.aks_share_title') }}</h2></div>
            <p>{{ t('c_personal.aks_share_body') }}</p>
            <form class="me-form" @submit.prevent="share">
                <Field :label="t('c_personal.aks_share_as')"><template #control="{ id }">
                    <select :id="id" v-model.number="form.as" class="select" @change="form.credential_id = ''">
                        <option v-for="(r, i) in roles" :key="`${r.type}-${r.id}`" :value="i">{{ t(`c_personal.aks_as_${r.type}`, { name: r.label }) }}</option>
                    </select>
                </template></Field>
                <Field :label="t('c_personal.aks_key')"><template #control="{ id }">
                    <select :id="id" v-model="form.credential_id" required class="select">
                        <option value="" disabled>{{ t('c_personal.aks_key_choose') }}</option>
                        <option v-for="c in keysFor" :key="c.id" :value="c.id">{{ c.name }}</option>
                    </select>
                </template></Field>
                <EmptyState v-if="!keysFor.length" icon="key" :title="t('c_personal.aks_key_none')">
                    <a href="/connections" class="btn btn--ghost btn--sm">{{ t('c_personal.set_nav_keys') }}</a>
                </EmptyState>
                <div class="me-form-pair">
                    <Field :label="t('c_personal.aks_email')"><template #control="{ id }"><input :id="id" v-model="form.email" type="email" required maxlength="255" autocomplete="off" class="field-input"></template></Field>
                    <Field :label="t('c_personal.aks_label')"><template #control="{ id }"><input :id="id" v-model="form.label" required maxlength="80" :placeholder="t('c_personal.aks_label_hint')" class="field-input"></template></Field>
                </div>
                <div class="me-form-pair">
                    <Field :label="t('c_personal.aks_endpoint')"><template #control="{ id }"><input :id="id" v-model="form.endpoint" type="text" required maxlength="255" data-no-i18n placeholder="https://api.example.com/v1" autocomplete="off" class="field-input"></template></Field>
                    <Field :label="t('c_personal.aks_model')"><template #control="{ id }"><input :id="id" v-model="form.model" type="text" required maxlength="120" autocomplete="off" class="field-input"></template></Field>
                </div>
                <fieldset class="me-form">
                    <legend>{{ t('c_personal.aks_limits') }}</legend>
                    <p class="frame-row-s">{{ t('c_me.ak_limits_note') }}</p>
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.aks_requests_per_day')"><template #control="{ id }"><input :id="id" v-model="form.requests_per_day" type="number" min="1" inputmode="numeric" class="field-input"></template></Field>
                        <Field :label="t('c_personal.aks_requests_per_month')"><template #control="{ id }"><input :id="id" v-model="form.requests_per_month" type="number" min="1" inputmode="numeric" class="field-input"></template></Field>
                    </div>
                    <div class="me-form-pair">
                        <Field :label="t('c_me.ak_text_day')"><template #control="{ id }"><input :id="id" v-model="form.tokens_per_day" type="number" min="1" inputmode="numeric" class="field-input"></template></Field>
                        <Field :label="t('c_me.ak_text_month')"><template #control="{ id }"><input :id="id" v-model="form.tokens_per_month" type="number" min="1" inputmode="numeric" class="field-input"></template></Field>
                    </div>
                </fieldset>
                <div class="me-form-pair">
                    <Field :label="t('c_personal.aks_days')"><template #control="{ id }"><input :id="id" v-model="form.days" type="number" min="1" max="3650" inputmode="numeric" class="field-input"></template></Field>
                    <Field v-if="state.two_factor_on" :label="t('c_personal.cred_code')"><template #control="{ id }"><input :id="id" v-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="20" class="field-input"></template></Field>
                </div>
                <div><Btn variant="primary" type="submit" :disabled="busy || !form.credential_id">{{ t('c_personal.aks_share_button') }}</Btn></div>
            </form>
        </section>

        <section v-if="roles.length" class="frame-card" aria-labelledby="aks-issued">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="bar-chart" size="sm" /></span><h2 id="aks-issued">{{ t('c_personal.aks_issued_title') }}</h2></div>
            <EmptyState v-if="!state.issued.length" icon="key" :title="t('c_personal.aks_issued_none')" :body="t('c_me.ak_issued_none_body')" />
            <ul v-else class="frame-list">
                <li v-for="s in state.issued" :key="s.id" class="frame-row ak-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ s.label }}</span>
                        <span class="frame-row-s">{{ t('c_personal.aks_to', { name: s.receiver }) }} · {{ s.issuer }} · {{ s.model }}</span>
                        <span v-for="line in usage(s)" :key="line" class="frame-row-s">{{ line }}</span>
                        <span v-if="s.expires_at" class="frame-row-s">{{ t('c_personal.aks_ends_on', { day: day(s.expires_at) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="chipClass(s.state)"><Icon :name="chipIcon(s.state)" size="sm" />{{ t(`c_personal.aks_state_${s.state}`) }}</span>
                        <Btn variant="secondary" size="sm" :aria-expanded="!!logs[s.id]" @click="toggleLog(s)">{{ logs[s.id] ? t('c_personal.aks_log_hide') : t('c_personal.aks_log_show') }}</Btn>
                        <Btn v-if="s.state === 'live'" variant="ghost" size="sm" :disabled="busy" @click="end(s)">{{ t('c_personal.aks_end') }}</Btn>
                    </span>
                    <div v-if="logs[s.id]" class="ak-log">
                        <p class="frame-row-s">{{ t('c_personal.aks_log_note') }}</p>
                        <p v-if="!logs[s.id].days.length" class="frame-row-s">{{ t('c_personal.aks_log_none') }}</p>
                        <SortedRows v-else :rows="logs[s.id].days" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="me-table">
                            <thead><tr><SortTh :sort="tableSort" col="day" scope="col">{{ t('c_personal.aks_log_day') }}</SortTh><SortTh :sort="tableSort" col="requests" scope="col">{{ t('c_personal.aks_log_requests') }}</SortTh><SortTh :sort="tableSort" col="tokens" scope="col">{{ t('c_me.aks_text_pieces') }}</SortTh><SortTh :sort="tableSort" col="stopped" scope="col">{{ t('c_personal.aks_log_stopped') }}</SortTh></tr></thead>
                            <tbody>
                                <tr v-for="d in sortedRows" :key="d.day"><td :data-label="t('c_personal.aks_log_day')">{{ d.day }}</td><td :data-label="t('c_personal.aks_log_requests')">{{ d.requests }}</td><td :data-label="t('c_me.aks_text_pieces')">{{ d.tokens }}</td><td :data-label="t('c_personal.aks_log_stopped')">{{ d.stopped }}</td></tr>
                            </tbody>
                        </table></SortedRows>
                    </div>
                </li>
            </ul>
        </section>

        <!-- Lane subkeys (W-0530): share a key with a linked node, and keys other nodes share with this node. -->
        <section v-if="roles.length && nodeKeys.ready" class="frame-card" aria-labelledby="sbk-share">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="globe" size="sm" /></span><h2 id="sbk-share">{{ t('c_personal.sbk_share_title') }}</h2></div>
            <p>{{ t('c_personal.sbk_share_body') }}</p>
            <EmptyState v-if="!nodeKeys.links.length" icon="globe" :title="t('c_personal.sbk_links_none')">
                <a href="/settings/sharing" class="btn btn--ghost btn--sm">{{ t('c_personal.sbk_sharing_link') }}</a>
            </EmptyState>
            <div v-else class="me-form">
                <Field :label="t('c_personal.sbk_node')"><template #control="{ id }">
                    <select :id="id" v-model="nodeForm.link_id" class="select">
                        <option value="" disabled>{{ t('c_personal.sbk_node_choose') }}</option>
                        <option v-for="l in nodeKeys.links" :key="l.id" :value="l.id">{{ l.node }}</option>
                    </select>
                </template></Field>
                <p class="frame-row-s">{{ t('c_personal.sbk_form_note') }}</p>
                <div><Btn variant="primary" :disabled="busy || !form.credential_id || !nodeForm.link_id || !form.label || !form.endpoint || !form.model" @click="shareWithNode">{{ t('c_personal.sbk_share_button') }}</Btn></div>
            </div>
            <ul v-if="state.issued.some(notTold)" class="frame-list">
                <li v-for="s in state.issued.filter(notTold)" :key="`told-${s.id}`" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ s.label }}</span><span class="frame-row-s">{{ t('c_personal.aks_to', { name: s.receiver }) }}</span></span>
                    <span class="frame-row-end">
                        <span class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.sbk_not_told') }}</span>
                        <Btn variant="secondary" size="sm" :disabled="busy" @click="tellAgain(s)">{{ t('c_personal.sbk_tell_again') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <section v-if="nodeKeys.ready && nodeKeys.received.length" class="frame-card" aria-labelledby="sbk-received">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="globe" size="sm" /></span><h2 id="sbk-received">{{ t('c_personal.sbk_received_title') }}</h2></div>
            <p>{{ t('c_personal.sbk_received_body') }}</p>
            <ul class="frame-list">
                <li v-for="p in nodeKeys.received" :key="p.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ p.label }}</span>
                        <span class="frame-row-s">{{ t('c_personal.sbk_from_node', { name: p.issuer, node: p.node }) }} · {{ p.model }}</span>
                        <span v-for="line in usage(p)" :key="line" class="frame-row-s">{{ line }}</span>
                        <span v-if="p.expires_at" class="frame-row-s">{{ t('c_personal.aks_ends_on', { day: day(p.expires_at) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="chipClass(p.state)"><Icon :name="chipIcon(p.state)" size="sm" />{{ nodeKeyState(p) }}</span>
                        <template v-if="nodeKeys.operator">
                            <Btn v-if="p.state === 'offered'" variant="primary" size="sm" :disabled="busy" @click="useNodeKey(p)">{{ t('c_personal.sbk_use') }}</Btn>
                            <Btn v-if="p.state === 'offered'" variant="ghost" size="sm" :disabled="busy" @click="stopNodeKey(p)">{{ t('c_personal.sbk_decline') }}</Btn>
                            <Btn v-if="p.state === 'live'" variant="ghost" size="sm" :disabled="busy" @click="stopNodeKey(p)">{{ t('c_personal.aks_stop_using') }}</Btn>
                        </template>
                    </span>
                </li>
            </ul>
            <p class="frame-row-s">{{ t('c_personal.sbk_counts_note') }}</p>
        </section>
    </MePage>
</template>

<style scoped>
/* A shared key's use log opens under its row, the full width of the row. */
.ak-row { flex-wrap: wrap; }
.ak-log { flex-basis: 100%; display: grid; gap: var(--space-2); }
</style>
