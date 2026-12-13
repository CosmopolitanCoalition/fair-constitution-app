<script setup>
/**
 * Join requests and links, on the Sharing page. A person asks to join a community, a household,
 * an organization or one person. The other side approves, refuses, or approves with less.
 * An approved request is a link. Either side ends it. The lists come from /node/links.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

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
// A community or an organization on another node is asked by the node, so only its operator sends that.
const kinds = computed(() => state.value.kinds.filter(k => !draft.value.peer_id || state.value.operator || !['community', 'organization'].includes(k)));
const needsTarget = computed(() => draft.value.kind !== 'community');
const canSend = computed(() => draft.value.scopes.length > 0 && (!needsTarget.value || draft.value.target.trim() !== ''));
const day = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };
const scopeNames = list => (list || []).map(s => t(`c_personal.jrq_scope_${s}`)).join(', ');
const tone = s => ({ pending: 'warning', approved: 'success', active: 'success', refused: 'danger' }[s] || 'neutral');

async function call(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/node/links${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        if (done) notice.value = done;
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
                            <label v-for="s in r.scopes" :key="s"><input v-model="answerOf(r).scopes" type="checkbox" :value="s"> {{ t(`c_personal.jrq_scope_${s}`) }}</label>
                        </fieldset>
                        <label>{{ t('c_personal.jrq_note') }} <input v-model="answerOf(r).note" maxlength="300" autocomplete="off"></label>
                        <div class="cluster">
                            <button type="button" class="btn btn--primary" :disabled="busy || !answerOf(r).scopes.length" @click="decide(r, true)">
                                {{ answerOf(r).scopes.length < r.scopes.length ? t('c_personal.jrq_approve_less') : t('c_personal.jrq_approve') }}
                            </button>
                            <button type="button" class="btn btn--secondary" :disabled="busy" @click="decide(r, false)">{{ t('c_personal.jrq_refuse') }}</button>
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
                    <p v-if="l.status === 'ended'" class="muted">
                        {{ l.ended_side === l.my_side ? t('c_personal.jrq_ended_here', { day: day(l.ended_at) }) : t('c_personal.jrq_ended_there', { day: day(l.ended_at) }) }}
                        <span v-if="l.not_told"> {{ t('c_personal.jrq_not_told') }}</span>
                    </p>
                    <button v-if="l.can_end" type="button" class="btn btn--secondary btn--sm" :disabled="busy" @click="end(l)">
                        {{ ending === l.id ? t('c_personal.jrq_end_sure') : t('c_personal.jrq_end') }}
                    </button>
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
                    <button v-if="r.can_withdraw" type="button" class="btn btn--secondary btn--sm" :disabled="busy" @click="withdraw(r)">{{ t('c_personal.jrq_withdraw') }}</button>
                </li>
            </ul>

            <form @submit.prevent="send">
                <h3>{{ t('c_personal.jrq_new_title') }}</h3>
                <p class="muted">{{ t('c_personal.jrq_new_note') }}</p>
                <label v-if="state.peers.length">{{ t('c_personal.jrq_where') }}
                    <select v-model="draft.peer_id" @change="pickPlace">
                        <option value="">{{ t('c_personal.jrq_where_here') }}</option>
                        <option v-for="p in state.peers" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                </label>
                <label>{{ t('c_personal.jrq_kind') }}
                    <select v-model="draft.kind">
                        <option v-for="k in kinds" :key="k" :value="k">{{ t(`c_personal.jrq_kind_${k}`) }}</option>
                    </select>
                </label>
                <label v-if="needsTarget">{{ t(`c_personal.jrq_target_${draft.kind}`) }}
                    <input v-model="draft.target" maxlength="190" autocomplete="off">
                </label>
                <fieldset>
                    <legend>{{ t('c_personal.jrq_ask_legend') }}</legend>
                    <label v-for="s in state.scopes" :key="s"><input v-model="draft.scopes" type="checkbox" :value="s"> {{ t(`c_personal.jrq_scope_${s}`) }}</label>
                </fieldset>
                <label>{{ t('c_personal.jrq_message') }}
                    <textarea v-model="draft.message" maxlength="500" rows="2"></textarea>
                </label>
                <button class="btn btn--primary" :disabled="busy || !canSend">{{ t('c_personal.jrq_send') }}</button>
            </form>
        </template>
    </section>
</template>
