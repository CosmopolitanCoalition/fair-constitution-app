<script setup>
/**
 * Code changes of the node (W-1111). The owner asks a coding agent of the box for a change. Each
 * change request has its own working copy and its own branch, so several agents work at the same
 * time. The page shows what each agent prints while it works, then the words, the diff, the checks
 * with their real output and the reviews. The owner approves that exact change or refuses it.
 * Approved changes join the code of the box one at a time. A joined change can be offered to the
 * linked boxes, and an offer of a linked box waits here until the owner reads and approves it.
 * Text from agents, from checks and from other boxes is shown as plain text only.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({
    ready: Boolean, enabled: Boolean, two_factor_on: Boolean, box: Object, settings: Object, agents: Array, never: Array,
    changes: Array, messages: Array, linked: Array,
});
const { t } = useI18n();
const pick = p => ({ ready: p.ready, enabled: p.enabled, two_factor_on: p.two_factor_on, box: p.box || {}, settings: p.settings || {}, agents: p.agents || [],
    never: p.never || [], changes: p.changes || [], messages: p.messages || [], linked: p.linked || [] });
const state = ref(pick(props));
const busy = ref(false), error = ref(''), notice = ref('');
const code = ref('');
const askForm = ref({ request: '', task_id: '', agent: '', parts: '' });
const rules = ref({ review_needed: !!state.value.settings.review_needed, take_offers: !!state.value.settings.take_offers });
const newAgent = ref('');
const note = ref({ to: '', text: '' });
const open = ref({}); // change id -> the diff is shown
const more = ref({}); // change id -> the words for more work
const reviewer = ref({}); // change id -> the agent that reviews
const own = ref({}); // change id -> the words of the person's own review
const live = ref({}); // change id -> what the agent printed so far
let timer = null, fast = null;

async function call(path, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/node/code${path}`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data || {}) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = pick(j);
        rules.value = { review_needed: !!state.value.settings.review_needed, take_offers: !!state.value.settings.take_offers };
        if (done) notice.value = done;
        code.value = '';
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}

const builders = computed(() => state.value.agents.filter(a => a.enabled && a.builds));
const reviewersFor = c => state.value.agents.filter(a => a.enabled && a.reviews && a.name !== c.agent);
const working = c => ['waiting', 'working', 'checking', 'joining', 'rolling_back'].includes(c.status);
// The owner can stop a request at any time before it joins.
const stoppable = c => ['waiting', 'working', 'checking', 'queued'].includes(c.status);
// An offer of a linked box that waits, or that did not fit here: take it (again) or decline it.
const linkedOpen = c => c.origin === 'linked' && ['offered', 'conflict', 'failed', 'refused', 'join_failed'].includes(c.status);
const lastJoined = computed(() => state.value.changes.filter(c => c.status === 'joined').sort((a, b) => String(b.joined_at).localeCompare(String(a.joined_at)))[0] || null);
// The owner decides on a change that is staged here. A review must stand first when the rule of the box says so.
const canApprove = c => c.status === 'ready' && c.hash && (!state.value.settings.review_needed || c.reviewed);

async function ask() {
    const f = askForm.value;
    const ok = await call('/ask', { request: f.request, task_id: f.task_id.trim() || null, agent: f.agent || null,
        parts: f.parts.split('\n').map(x => x.trim()).filter(Boolean) }, t('c_personal.cdw_asked'));
    if (ok) askForm.value = { request: '', task_id: '', agent: '', parts: '' };
}
const moreWork = async c => { if (await call(`/${c.id}/more`, { request: more.value[c.id] || '' }, t('c_personal.cdw_more_sent'))) more.value[c.id] = ''; };
const agentReview = c => call(`/${c.id}/review`, { agent: reviewer.value[c.id] || (reviewersFor(c)[0] || {}).name }, t('c_personal.cdw_review_asked'));
const ownReview = async (c, verdict) => { if (await call(`/${c.id}/review`, { verdict, words: own.value[c.id] || '' }, t('c_personal.cdw_review_kept'))) own.value[c.id] = ''; };
// The hash sent is the hash of the diff shown on this page. The box joins that diff or nothing.
const approve = c => call(`/${c.id}/approve`, { hash: c.hash, code: code.value || null }, t('c_personal.cdw_approved'));
const reject = c => call(`/${c.id}/reject`, {}, t('c_personal.cdw_rejected'));
const rollback = () => call('/rollback', { code: code.value || null }, t('c_personal.cdw_rolling_back'));
const offer = c => call(`/${c.id}/offer`, { code: code.value || null }, t('c_personal.cdw_offer_sent'));
const take = c => call(`/${c.id}/take`, {}, t('c_personal.cdw_taken'));
const saveRules = () => call('/settings', { ...rules.value, code: code.value || null }, t('c_personal.cdw_rules_saved'));
const addAgent = async () => { if (await call('/agent', { label: newAgent.value }, t('c_personal.cdw_agent_added'))) newAgent.value = ''; };
const switchAgent = a => call('/agent', { id: a.id, enabled: !a.enabled });
const tell = async () => { if (await call('/tell', { to: note.value.to || null, text: note.value.text }, t('c_personal.cdw_note_sent'))) note.value = { to: '', text: '' }; };

async function refresh() {
    if (busy.value) return;
    try {
        const r = await fetch('/node/code/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) state.value = pick(await r.json());
    } catch { /* The next refresh tries again. */ }
}
// What each working agent printed so far. Lines that start with the marks of the agent are requests to the box, not words for people.
async function readLive() {
    for (const c of state.value.changes.filter(x => x.status === 'working' || x.status === 'checking')) {
        try {
            const r = await fetch(`/node/code/${c.id}/progress`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!r.ok) continue;
            const j = await r.json();
            live.value[c.id] = { text: String(j.text || '').split('\n').filter(l => !l.startsWith('@@')).join('\n').trim(), quiet: j.quiet_seconds };
            if (j.status && j.status !== c.status) refresh();
        } catch { /* The next read tries again. */ }
    }
}
onMounted(() => { timer = setInterval(refresh, 10000); fast = setInterval(readLive, 4000); readLive(); });
onBeforeUnmount(() => { clearInterval(timer); clearInterval(fast); });

const when = v => (v ? lf.dateTime(v) : '');
const checkWord = c => (c.ok === true ? t('c_personal.lab_check_passed') : c.ok === false ? t('c_personal.lab_check_failed') : t('c_personal.lab_check_not_run'));
const STATUSES = ['waiting', 'working', 'checking', 'ready', 'conflict', 'refused', 'failed', 'queued', 'joining', 'joined', 'join_failed', 'rolling_back', 'rolled_back',
    'rejected', 'cancelled', 'offered', 'declined'];
const statusWord = s => (STATUSES.includes(s) ? t(`c_personal.cdw_status_${s}`) : s);
const OFFER = ['offered', 'kept', 'applied', 'declined', 'refused', 'off', 'no_link', 'invalid', 'failed'];
const offerWord = s => (OFFER.includes(s) ? t(`c_personal.cdw_ost_${s}`) : s);
</script>

<template>
    <NodeFrame page="node-code-work" :title="t('c_personal.cdw_title')">
        <template #intro>{{ t('c_personal.cdw_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice">{{ t('c_personal.cdw_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="cdw-what">
            <h3 id="cdw-what">{{ t('c_personal.cdw_what_title') }}</h3>
            <ol class="cdw-list">
                <li>{{ t('c_personal.cdw_what_1') }}</li>
                <li>{{ t('c_personal.cdw_what_2') }}</li>
                <li>{{ t('c_personal.cdw_what_3') }}</li>
                <li>{{ t('c_personal.cdw_what_4') }}</li>
                <li>{{ t('c_personal.cdw_what_5') }}</li>
            </ol>
            <p>{{ t('c_personal.cdw_voice') }}</p>
            <p v-if="state.ready && !state.enabled">{{ t('c_personal.cdw_off') }} <Link href="/node/lab/changes">{{ t('c_personal.cdw_open_lab') }}</Link></p>
        </section>

        <template v-if="state.ready && state.enabled">
            <section class="app-setting-card" aria-labelledby="cdw-ask">
                <h3 id="cdw-ask">{{ t('c_personal.cdw_ask_title') }}</h3>
                <p v-if="!state.box.reached" class="field-error">{{ t('c_personal.lab_box_unreached') }} {{ state.box.error }}</p>
                <template v-else-if="!state.box.agent">
                    <p>{{ t('c_personal.cdw_no_agent') }}</p>
                    <ol class="cdw-list">
                        <li>{{ t('c_personal.cdw_install_1') }}</li>
                        <li>{{ t('c_personal.cdw_install_2') }}</li>
                        <li>{{ t('c_personal.cdw_install_3') }} <code data-no-i18n>python3 host-admin/box_admin.py lab agent-set PROGRAM</code></li>
                    </ol>
                </template>
                <template v-else>
                    <p class="muted">{{ t('c_personal.cdw_program', { program: state.box.program || '' }) }}</p>
                    <template v-if="!state.box.runs">
                        <p class="field-error">{{ t('c_personal.cdw_not_contained') }}</p>
                        <p>{{ t('c_personal.cdw_contain_install') }} <code data-no-i18n>sudo apt install bubblewrap</code></p>
                    </template>
                    <p v-else-if="!state.box.contained" class="field-error">{{ t('c_personal.cdw_runs_open') }}</p>
                    <form v-if="state.box.runs" class="cdw-form" @submit.prevent="ask">
                        <Field :label="t('c_personal.cdw_request')" :hint="t('c_personal.cdw_request_hint')">
                            <template #control="{ id }"><textarea :id="id" v-model="askForm.request" class="field-input" rows="4" maxlength="4000" required></textarea></template>
                        </Field>
                        <div class="cdw-pair">
                            <Field v-if="builders.length > 1" :label="t('c_personal.cdw_agent')">
                                <template #control="{ id }"><select :id="id" v-model="askForm.agent" class="select">
                                    <option value="">{{ t('c_personal.cdw_agent_first') }}</option>
                                    <option v-for="a in builders" :key="a.id" :value="a.name">{{ a.label }}</option>
                                </select></template>
                            </Field>
                            <Field :label="t('c_personal.cdw_task')" :hint="t('c_personal.cdw_task_hint')">
                                <template #control="{ id }"><input :id="id" v-model="askForm.task_id" class="field-input" type="text" maxlength="64" spellcheck="false" autocomplete="off"></template>
                            </Field>
                        </div>
                        <Field :label="t('c_personal.cdw_parts')" :hint="t('c_personal.cdw_parts_hint')">
                            <template #control="{ id }"><textarea :id="id" v-model="askForm.parts" class="field-input" rows="2" spellcheck="false"></textarea></template>
                        </Field>
                        <div class="cluster"><Btn type="submit" variant="primary" :disabled="busy || !askForm.request.trim()">{{ t('c_personal.cdw_ask_send') }}</Btn></div>
                    </form>
                </template>
            </section>
        </template>

        <section v-if="state.ready" class="app-setting-card" aria-labelledby="cdw-changes">
            <h3 id="cdw-changes">{{ t('c_personal.cdw_changes_title') }}</h3>
            <Field v-if="state.two_factor_on" :label="t('c_personal.lab_code')" :hint="t('c_personal.cdw_code_hint')">
                <template #control="{ id }"><input :id="id" v-model="code" class="field-input" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="20"></template>
            </Field>
            <div v-if="lastJoined" class="cluster">
                <Btn variant="danger" :disabled="busy" @click="rollback">{{ t('c_personal.cdw_rollback', { ref: lastJoined.ref }) }}</Btn>
            </div>
            <p v-if="!state.changes.length">{{ t('c_personal.cdw_changes_none') }}</p>
            <article v-for="c in state.changes" :key="c.id" class="cdw-item" :aria-labelledby="`cdw-c-${c.id}`">
                <h4 :id="`cdw-c-${c.id}`" class="cdw-head">
                    <span class="settings-pill">{{ statusWord(c.status) }}</span>
                    <span>{{ c.summary || c.request }}</span>
                </h4>
                <p class="muted">
                    <span data-no-i18n>{{ c.ref }}</span> · {{ when(c.created_at) }} ·
                    <template v-if="c.origin === 'linked'">{{ t('c_personal.cdw_from_box', { box: c.peer_name || '' }) }}</template>
                    <template v-else>{{ t('c_personal.cdw_by', { person: c.asked_by, agent: c.agent }) }}</template>
                    <template v-if="c.task_id"> · {{ t('c_personal.cdw_task_of', { task: c.task_id }) }}</template>
                </p>
                <p v-if="c.summary"><strong>{{ t('c_personal.cdw_asked_label') }}</strong> {{ c.request }}</p>
                <p v-if="c.queue_place" role="status">{{ t('c_personal.cdw_queue_place', { n: c.queue_place }) }}</p>
                <p v-if="c.problem" class="field-error">{{ c.problem }}</p>

                <!-- The seconds change every few seconds. They stand outside the status, so that a screen reader does not say them each time. -->
                <p v-if="working(c)"><span role="status">{{ statusWord(c.status) }}</span><span v-if="live[c.id] && live[c.id].quiet != null" class="muted"> {{ t('c_personal.cdw_quiet', { n: live[c.id].quiet }) }}</span></p>
                <pre v-if="live[c.id] && live[c.id].text && working(c)" tabindex="0" role="region" :aria-label="t('c_personal.cdw_live_label', { ref: c.ref })" class="cdw-pre">{{ live[c.id].text }}</pre>

                <pre v-if="c.words && !working(c)" tabindex="0" role="region" :aria-label="t('c_personal.cdw_words_label', { ref: c.ref })" class="cdw-pre">{{ c.words }}</pre>
                <p v-if="c.files.length" class="muted">{{ t('c_personal.lab_files', { list: listText(c.files) }) }}</p>
                <p v-if="c.holds.length" class="muted">{{ t('c_personal.cdw_holds', { list: listText(c.holds) }) }}</p>
                <p v-if="c.migration" class="muted">{{ t('c_personal.lab_migration') }}</p>
                <p v-if="c.contained === false" class="field-error">{{ t('c_personal.cdw_ran_open') }}</p>
                <ul v-if="c.checks.length" class="cdw-list">
                    <li v-for="(k, i) in c.checks" :key="i">
                        {{ k.name }} · {{ checkWord(k) }}
                        <pre v-if="k.output" tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" class="cdw-pre">{{ k.output }}</pre>
                    </li>
                </ul>

                <ul v-if="c.reviews.length" class="cdw-list" :aria-label="t('c_personal.cdw_reviews_label')">
                    <li v-for="(r, i) in c.reviews" :key="i">
                        <strong>{{ r.verdict === 'pass' ? t('c_personal.cdw_review_pass') : t('c_personal.cdw_review_change') }}</strong>
                        · {{ r.kind === 'person' ? r.by : t('c_personal.cdw_review_by_agent', { agent: r.by }) }} · {{ when(r.at) }}
                        <span v-if="!r.current" class="muted"> · {{ t('c_personal.cdw_review_old') }}</span>
                        <pre v-if="r.words" tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" class="cdw-pre">{{ r.words }}</pre>
                    </li>
                </ul>

                <p v-if="c.hash" class="muted">{{ t('c_personal.lab_hash', { hash: c.hash }) }}</p>
                <div v-if="c.diff" class="cluster">
                    <Btn size="sm" :pressed="!!open[c.id]" @click="open[c.id] = !open[c.id]">{{ open[c.id] ? t('c_personal.lab_hide_diff') : t('c_personal.lab_show_diff') }}</Btn>
                </div>
                <pre v-if="c.diff && open[c.id]" tabindex="0" role="region" :aria-label="t('c_personal.cdw_diff_label', { ref: c.ref })" class="cdw-pre cdw-diff">{{ c.diff }}</pre>
                <pre v-if="c.result" tabindex="0" role="region" :aria-label="t('c_frame.scroll_box')" class="cdw-pre">{{ c.result }}</pre>

                <template v-if="state.enabled">
                    <div v-if="stoppable(c)" class="cluster">
                        <Btn variant="secondary" :disabled="busy" @click="reject(c)">{{ c.status === 'queued' ? t('c_personal.cdw_cancel_queued') : t('c_personal.cdw_stop') }}</Btn>
                    </div>
                    <div v-if="linkedOpen(c)" class="cluster">
                        <Btn v-if="c.status !== 'refused'" variant="primary" :disabled="busy" @click="take(c)">{{ t('c_personal.cdw_take') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="reject(c)">{{ t('c_personal.cdw_decline') }}</Btn>
                    </div>
                    <p v-if="c.status === 'offered'" class="muted">{{ t('c_personal.cdw_take_hint') }}</p>

                    <template v-if="c.status === 'ready'">
                        <p v-if="state.settings.review_needed && !c.reviewed" role="status">{{ t('c_personal.cdw_needs_review') }}</p>
                        <form class="cdw-form" @submit.prevent="ownReview(c, 'pass')">
                            <Field v-if="reviewersFor(c).length" :label="t('c_personal.cdw_review_agent')">
                                <template #control="{ id }"><select :id="id" v-model="reviewer[c.id]" class="select">
                                    <option v-for="a in reviewersFor(c)" :key="a.id" :value="a.name">{{ a.label }}</option>
                                </select></template>
                            </Field>
                            <div v-if="reviewersFor(c).length" class="cluster"><Btn :disabled="busy" @click="agentReview(c)">{{ t('c_personal.cdw_review_ask') }}</Btn></div>
                            <Field :label="t('c_personal.cdw_review_own')" :hint="t('c_personal.cdw_review_own_hint')">
                                <template #control="{ id }"><textarea :id="id" v-model="own[c.id]" class="field-input" rows="2" maxlength="4000"></textarea></template>
                            </Field>
                            <div class="cluster">
                                <Btn type="submit" :disabled="busy || !open[c.id]">{{ t('c_personal.cdw_review_own_pass') }}</Btn>
                                <Btn :disabled="busy || !open[c.id]" @click="ownReview(c, 'change')">{{ t('c_personal.cdw_review_own_change') }}</Btn>
                            </div>
                        </form>
                        <div class="cluster">
                            <Btn variant="primary" :disabled="busy || !open[c.id] || !canApprove(c)" @click="approve(c)">{{ t('c_personal.cdw_approve') }}</Btn>
                            <Btn variant="secondary" :disabled="busy" @click="reject(c)">{{ t('c_personal.lab_reject') }}</Btn>
                        </div>
                        <p v-if="!open[c.id]" class="muted">{{ t('c_personal.lab_read_first') }}</p>
                    </template>

                    <form v-if="['ready', 'conflict', 'refused', 'failed', 'join_failed'].includes(c.status) && c.origin !== 'linked'" class="cdw-form" @submit.prevent="moreWork(c)">
                        <Field :label="t('c_personal.cdw_more')" :hint="t('c_personal.cdw_more_hint')">
                            <template #control="{ id }"><textarea :id="id" v-model="more[c.id]" class="field-input" rows="2" maxlength="2000"></textarea></template>
                        </Field>
                        <div class="cluster">
                            <Btn type="submit" :disabled="busy || !(more[c.id] || '').trim()">{{ t('c_personal.cdw_more_send') }}</Btn>
                            <Btn v-if="c.status !== 'ready'" variant="secondary" :disabled="busy" @click="reject(c)">{{ t('c_personal.cdw_close') }}</Btn>
                        </div>
                    </form>

                    <template v-if="c.status === 'joined' && c.origin !== 'linked'">
                        <p v-if="!state.linked.length" class="muted">{{ t('c_personal.cdw_no_linked') }}</p>
                        <div v-else class="cluster">
                            <Btn :disabled="busy" @click="offer(c)">{{ t('c_personal.cdw_offer') }}</Btn>
                        </div>
                    </template>
                </template>
                <ul v-if="c.offers.length" class="cdw-list" :aria-label="t('c_personal.cdw_offers_label')">
                    <li v-for="(o, i) in c.offers" :key="i">{{ o.box }} · {{ offerWord(o.status) }}</li>
                </ul>
                <details v-if="c.steps.length">
                    <summary>{{ t('c_personal.cdw_steps') }}</summary>
                    <ul class="cdw-list">
                        <li v-for="(s, i) in c.steps" :key="i">{{ when(s.at) }} · {{ s.words }}</li>
                    </ul>
                </details>
            </article>
        </section>

        <template v-if="state.ready && state.enabled">
            <section class="app-setting-card" aria-labelledby="cdw-notes">
                <h3 id="cdw-notes">{{ t('c_personal.cdw_notes_title') }}</h3>
                <p>{{ t('c_personal.cdw_notes_body') }}</p>
                <form class="cdw-form" @submit.prevent="tell">
                    <Field :label="t('c_personal.cdw_note_to')">
                        <template #control="{ id }"><select :id="id" v-model="note.to" class="select">
                            <option value="">{{ t('c_personal.cdw_note_all') }}</option>
                            <option v-for="c in state.changes.filter(x => ['waiting', 'working', 'ready', 'conflict'].includes(x.status))" :key="c.id" :value="c.id">{{ c.ref }} · {{ c.summary || c.request }}</option>
                        </select></template>
                    </Field>
                    <Field :label="t('c_personal.cdw_note_text')">
                        <template #control="{ id }"><textarea :id="id" v-model="note.text" class="field-input" rows="2" maxlength="2000"></textarea></template>
                    </Field>
                    <div class="cluster"><Btn type="submit" :disabled="busy || !note.text.trim()">{{ t('c_personal.cdw_note_send') }}</Btn></div>
                </form>
                <ul v-if="state.messages.length" class="cdw-list">
                    <li v-for="(m, i) in state.messages" :key="i">
                        <span class="muted">{{ when(m.at) }} · {{ m.from_kind === 'person' ? m.from : t('c_personal.cdw_review_by_agent', { agent: m.from }) }}<template v-if="m.to_ref"> · {{ t('c_personal.cdw_note_for', { ref: m.to_ref }) }}</template></span>
                        <span class="cdw-note">{{ m.text }}</span>
                    </li>
                </ul>
            </section>

            <section class="app-setting-card" aria-labelledby="cdw-agents">
                <h3 id="cdw-agents">{{ t('c_personal.cdw_agents_title') }}</h3>
                <p>{{ t('c_personal.cdw_agents_body') }}</p>
                <ul class="cdw-list">
                    <li v-for="a in state.agents" :key="a.id">
                        {{ a.label }} <span class="muted" data-no-i18n>{{ a.name }}</span>
                        <span class="settings-pill">{{ a.enabled ? t('c_personal.lab_on') : t('c_personal.lab_off') }}</span>
                        <Btn size="sm" :disabled="busy" @click="switchAgent(a)">{{ a.enabled ? t('c_personal.cdw_agent_off') : t('c_personal.cdw_agent_on') }}</Btn>
                    </li>
                </ul>
                <form class="cdw-form" @submit.prevent="addAgent">
                    <Field :label="t('c_personal.cdw_agent_new')" :hint="t('c_personal.cdw_agent_new_hint')">
                        <template #control="{ id }"><input :id="id" v-model="newAgent" class="field-input" type="text" maxlength="40"></template>
                    </Field>
                    <div class="cluster"><Btn type="submit" :disabled="busy || !newAgent.trim()">{{ t('c_personal.cdw_agent_add') }}</Btn></div>
                </form>
            </section>

            <section class="app-setting-card" aria-labelledby="cdw-rules">
                <h3 id="cdw-rules">{{ t('c_personal.cdw_rules_title') }}</h3>
                <form class="cdw-form" @submit.prevent="saveRules">
                    <CheckboxField v-model="rules.review_needed"><span>{{ t('c_personal.cdw_rule_review') }}</span></CheckboxField>
                    <CheckboxField v-model="rules.take_offers"><span>{{ t('c_personal.cdw_rule_offers') }}</span></CheckboxField>
                    <p class="muted">{{ t('c_personal.cdw_rule_offers_hint') }}</p>
                    <div class="cluster"><Btn type="submit" :disabled="busy">{{ t('c_personal.cdw_rules_save') }}</Btn></div>
                </form>
                <p>{{ t('c_personal.cdw_never') }} <Link href="/node/lab/changes">{{ t('c_personal.cdw_open_lab') }}</Link></p>
            </section>
        </template>
    </NodeFrame>
</template>

<style scoped>
.cdw-form { display: grid; gap: 0.75rem; margin-block-start: 0.75rem; }
.cdw-pair { display: grid; gap: 0.75rem; grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr)); }
.cdw-list { margin-block: 0.5rem; margin-inline: 0; padding-inline-start: 1.25rem; }
.cdw-item { border-block-start: 1px solid var(--border, currentColor); padding-block: 0.75rem; }
.cdw-head { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: baseline; margin: 0; font-size: 1em; }
.cdw-pre { white-space: pre-wrap; overflow-wrap: anywhere; max-block-size: 20rem; overflow: auto; margin-block: 0.25rem; margin-inline: 0; }
.cdw-diff { max-block-size: 40rem; direction: ltr; text-align: start; unicode-bidi: plaintext; }
.cdw-note { display: block; white-space: pre-wrap; overflow-wrap: anywhere; }
</style>
