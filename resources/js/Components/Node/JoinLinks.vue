<script setup>
/**
 * Join requests and links, on the Sharing page. A person asks to join a community, a household,
 * an organization or one person. The other side approves, refuses, or approves with less.
 * An approved request is a link. Either side ends it. The lists come from /node/links.
 */
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { listText } from '@/lib/listText.js';

const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref({ ready: true, kinds: [], scopes: [], operator: false, peers: [], links: [], requests: [], waiting: [] });
const loaded = ref(false), busy = ref(false), error = ref(''), notice = ref('');
const blank = () => ({ kind: 'household', peer_id: '', target: '', scopes: [], message: '' });
const draft = ref(blank());
const answer = ref({}); // request id -> { scopes, note }
const ending = ref(''); // the link whose end button waits for a second press

// The approver starts with everything that was asked for ticked, and unticks what they do not allow.
const answerOf = r => (answer.value[r.id] ??= { scopes: [...r.scopes], note: '' });
// One value is put into a list of ticked values, or taken out of it.
const tick = (list, value, on) => { const i = list.indexOf(value); if (on && i < 0) list.push(value); else if (!on && i >= 0) list.splice(i, 1); };
// A community or an organization on another node is asked by the node, so only its operator sends that.
const kinds = computed(() => state.value.kinds.filter(k => !draft.value.peer_id || state.value.operator || !['community', 'organization'].includes(k)));
const needsTarget = computed(() => draft.value.kind !== 'community');
const canSend = computed(() => draft.value.scopes.length > 0 && (!needsTarget.value || draft.value.target.trim() !== ''));
const day = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };
const scopeNames = list => listText((list || []).map(s => t(`c_personal.jrq_scope_${s}`)));
const tone = s => ({ pending: 'warning', approved: 'success', active: 'success', refused: 'danger' }[s] || 'neutral');

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/node/links${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        // A link that carries places ends later: the server says so in `notice`.
        if (j.notice) notice.value = j.notice; else if (done) notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; loaded.value = true; }
}
function pickPlace() {
    if (!kinds.value.includes(draft.value.kind)) draft.value.kind = kinds.value[0] || 'household';
}
const send = () => call('/requests', 'POST', { ...draft.value, peer_id: draft.value.peer_id || null, target: needsTarget.value ? draft.value.target : '' }, t('c_personal.jrq_sent'))
    .then(() => { if (!error.value) draft.value = blank(); });
const decide = (r, approve) => call(`/requests/${r.id}/decide`, 'POST', { approve, scopes: approve ? answerOf(r).scopes : null, note: answerOf(r).note || null }, approve ? t('c_personal.jrq_approved_done') : t('c_personal.jrq_refused_done'));
const withdraw = r => call(`/requests/${r.id}/withdraw`, 'POST', null, t('c_personal.jrq_withdrawn_done'));
function end(l) {
    if (ending.value !== l.id) { ending.value = l.id; return; }
    ending.value = '';
    call(`/${l.id}/end`, 'POST', null, t('c_personal.jrq_ended_done'));
}
onMounted(() => call('', 'GET'));

// W-0528: the list shows live state. It is read again while the page is in view and nothing is being changed.
const LIVE_MS = 30000;
let liveTimer = null;
async function reread() {
    if (busy.value || (typeof document !== 'undefined' && document.visibilityState !== 'visible')) return;
    try {
        const r = await fetch('/node/links', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (r.ok && !busy.value) state.value = await r.json();
    } catch { /* The next read tries again. */ }
}
onMounted(() => { liveTimer = setInterval(reread, LIVE_MS); });
onUnmounted(() => { if (liveTimer) clearInterval(liveTimer); });
const pathText = l => (l.path === 'relay' ? t('c_personal.jrq_path_relay', { via: l.via || '' }) : t(`c_personal.jrq_path_${l.path}`));
</script>

<template>
    <section class="app-setting-card" aria-labelledby="jrq-title">
        <h2 id="jrq-title">{{ t('c_personal.jrq_title') }}</h2>
        <p>{{ t('c_personal.jrq_intro') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="loaded && !state.ready" class="muted">{{ t('c_personal.jrq_not_ready') }}</p>

        <template v-if="state.ready">
            <h3>{{ t('c_personal.jrq_waiting_title') }}</h3>
            <p v-if="loaded && !state.waiting.length" class="muted">{{ t('c_personal.jrq_waiting_none') }}</p>
            <ul class="settings-list">
                <li v-for="r in state.waiting" :key="r.id">
                    <p>
                        <strong>{{ r.who }}</strong>
                        <span v-if="r.node" class="muted"> · {{ t('c_personal.jrq_from_node', { node: r.node }) }}</span>
                        · {{ t(`c_personal.jrq_asks_${r.kind}`, { target: r.target }) }}
                        <span class="muted"> · {{ day(r.at) }}</span>
                    </p>
                    <p v-if="r.message">{{ t('c_personal.jrq_they_say', { message: r.message }) }}</p>
                    <template v-if="r.can_decide">
                        <fieldset>
                            <legend>{{ t('c_personal.jrq_allow_legend') }}</legend>
                            <CheckboxField v-for="s in r.scopes" :key="s" :model-value="answerOf(r).scopes.includes(s)" :value="s" @update:model-value="tick(answerOf(r).scopes, s, $event)">{{ t(`c_personal.jrq_scope_${s}`) }}</CheckboxField>
                        </fieldset>
                        <Field :label="t('c_personal.jrq_note')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="answerOf(r).note" maxlength="300" autocomplete="off"></template>
                        </Field>
                        <div class="cluster">
                            <Btn variant="primary" :disabled="busy || !answerOf(r).scopes.length" @click="decide(r, true)">
                                {{ answerOf(r).scopes.length < r.scopes.length ? t('c_personal.jrq_approve_less') : t('c_personal.jrq_approve') }}
                            </Btn>
                            <Btn variant="secondary" :disabled="busy" @click="decide(r, false)">{{ t('c_personal.jrq_refuse') }}</Btn>
                        </div>
                    </template>
                </li>
            </ul>

            <h3>{{ t('c_personal.jrq_links_title') }}</h3>
            <p v-if="loaded && !state.links.length" class="muted">{{ t('c_personal.jrq_links_none') }}</p>
            <ul class="settings-list">
                <li v-for="l in state.links" :key="l.id">
                    <p>
                        <strong>{{ l.who }}</strong> · {{ t(`c_personal.jrq_linked_${l.kind}`, { target: l.target }) }}
                        <span v-if="l.node" class="muted"> · {{ t('c_personal.jrq_other_node', { node: l.node }) }}</span>
                        <StatusBadge :tone="tone(l.status)">{{ t(`c_personal.jrq_link_${l.status}`) }}</StatusBadge>
                    </p>
                    <p class="muted">{{ t('c_personal.jrq_allows', { scopes: scopeNames(l.scopes) }) }} · {{ t('c_personal.jrq_since', { day: day(l.since) }) }}</p>
                    <!-- Work row W-1093: the two choices about copies on this link. -->
                    <template v-if="l.copy_terms">
                        <p v-for="(c, i) in l.copy_terms.copies" :key="'ct' + i" class="muted">
                            {{ t(`c_personal.jrq_copy_${c.sealing === 'open' ? 'open' : 'sealed'}`, { store: t(`c_personal.rep_store_${c.store}`) }) }}
                            <span v-if="c.accepted === false">{{ t(`c_personal.rep_theirs_${['sealed', 'open', 'none'].includes(c.holder_accepts) ? c.holder_accepts : 'other'}`, { box: l.node || t('c_personal.rep_box_unnamed') }) }} {{ t(`c_personal.rep_not_sent_${c.sealing === 'open' ? 'open' : 'sealed'}`) }}</span>
                        </p>
                        <p v-if="l.copy_terms.accepts" class="muted">{{ t(`c_personal.jrq_accepts_${l.copy_terms.accepts.sealed ? (l.copy_terms.accepts.open ? 'both' : 'sealed') : (l.copy_terms.accepts.open ? 'open' : 'none')}`) }}</p>
                        <p v-if="l.copy_terms.refused.length" class="muted">{{ t('c_personal.jrq_copy_refused', { n: l.copy_terms.refused.length }) }}</p>
                    </template>
                    <p v-if="l.path" class="muted">{{ pathText(l) }}<span v-if="l.peer_state === 'departed' || l.peer_state === 'unknown'"> · {{ t('c_personal.jrq_peer_gone') }}</span></p>
                    <p v-if="l.status === 'ended'" class="muted">
                        {{ l.ended_side === l.my_side ? t('c_personal.jrq_ended_here', { day: day(l.ended_at) }) : t('c_personal.jrq_ended_there', { day: day(l.ended_at) }) }}
                        <span v-if="l.not_told"> {{ t('c_personal.jrq_not_told') }}</span>
                    </p>
                    <!-- Ruling 2026-12-19: the owner ends a link at any time. The page says first what the box loses. -->
                    <template v-if="l.can_end">
                        <p v-if="l.returning" class="muted" role="status">{{ t('c_personal.jrq_returning', { node: l.node }) }}</p>
                        <p v-else-if="l.loses?.length" class="settings-notice">{{ t('c_personal.jrq_end_loses', { places: listText(l.loses), node: l.node }) }}</p>
                        <p v-if="l.stays?.length" class="muted">{{ t('c_personal.jrq_end_stays', { places: listText(l.stays), node: l.node }) }}</p>
                        <p v-if="ending === l.id" class="muted">{{ t('c_personal.jrq_end_keeps') }}</p>
                    </template>
                    <Btn variant="secondary" size="sm" v-if="l.can_end" :disabled="busy" @click="end(l)">
                        {{ ending === l.id ? t('c_personal.jrq_end_sure') : t('c_personal.jrq_end') }}
                    </Btn>
                </li>
            </ul>

            <h3>{{ t('c_personal.jrq_mine_title') }}</h3>
            <p v-if="loaded && !state.requests.length" class="muted">{{ t('c_personal.jrq_mine_none') }}</p>
            <ul class="settings-list">
                <li v-for="r in state.requests" :key="r.id">
                    <p>
                        {{ t(`c_personal.jrq_asked_${r.kind}`, { target: r.target }) }}
                        <span v-if="r.node" class="muted"> · {{ t('c_personal.jrq_other_node', { node: r.node }) }}</span>
                        <StatusBadge :tone="tone(r.status)">{{ t(`c_personal.jrq_status_${r.status}`) }}</StatusBadge>
                        <span class="muted"> · {{ day(r.at) }}</span>
                    </p>
                    <p class="muted">{{ t('c_personal.jrq_asked_for', { scopes: scopeNames(r.scopes) }) }}</p>
                    <p v-if="r.status === 'approved' && r.granted" class="muted">{{ t('c_personal.jrq_allowed', { scopes: scopeNames(r.granted) }) }}</p>
                    <p v-if="r.decided_by && r.status !== 'pending'" class="muted">{{ t('c_personal.jrq_decided_by', { name: r.decided_by }) }}<span v-if="r.note"> · {{ r.note }}</span></p>
                    <p v-if="r.not_told" class="muted">{{ t('c_personal.jrq_not_told') }}</p>
                    <Btn variant="secondary" size="sm" v-if="r.can_withdraw" :disabled="busy" @click="withdraw(r)">{{ t('c_personal.jrq_withdraw') }}</Btn>
                </li>
            </ul>

            <form @submit.prevent="send">
                <h3>{{ t('c_personal.jrq_new_title') }}</h3>
                <p class="muted">{{ t('c_personal.jrq_new_note') }}</p>
                <Field v-if="state.peers.length" :label="t('c_personal.jrq_where')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="draft.peer_id" @change="pickPlace">
                        <option value="">{{ t('c_personal.jrq_where_here') }}</option>
                        <option v-for="p in state.peers" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select></template>
                </Field>
                <Field :label="t('c_personal.jrq_kind')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="draft.kind">
                        <option v-for="k in kinds" :key="k" :value="k">{{ t(`c_personal.jrq_kind_${k}`) }}</option>
                    </select></template>
                </Field>
                <Field v-if="needsTarget" :label="t(`c_personal.jrq_target_${draft.kind}`)">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="draft.target" maxlength="190" autocomplete="off"></template>
                </Field>
                <fieldset>
                    <legend>{{ t('c_personal.jrq_ask_legend') }}</legend>
                    <CheckboxField v-for="s in state.scopes" :key="s" :model-value="draft.scopes.includes(s)" :value="s" @update:model-value="tick(draft.scopes, s, $event)">{{ t(`c_personal.jrq_scope_${s}`) }}</CheckboxField>
                </fieldset>
                <Field :label="t('c_personal.jrq_message')">
                    <template #control="{ id }"><textarea :id="id" class="field-input" v-model="draft.message" maxlength="500" rows="2"></textarea></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy || !canSend">{{ t('c_personal.jrq_send') }}</Btn>
            </form>
        </template>
    </section>
</template>
