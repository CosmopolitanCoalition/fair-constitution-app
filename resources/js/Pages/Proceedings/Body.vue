<script setup>
/**
 * Lane org-proceedings (W-0697, W-0699). The proceedings page of an organization or a household.
 * A member proposes a motion and the members vote on it under the body's own rule. A member opens a
 * recorded meeting with an agenda, and the minutes are written from the record when it closes. A
 * member files an internal dispute, an officer names the members who hear it, and a hearer records
 * the outcome. An internal dispute is not a court. The page says so.
 *
 * Every act is a form of the engine, sent to actHref. A member sees the whole record. Others see
 * motions and meetings only when the body chose public proceedings.
 */
import { ref, computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { csrfFetch } from '@/lib/csrf';
import { listText } from '@/lib/listText.js';

const props = defineProps({ proceedings: Object, actHref: String, settingsHref: String, backHref: String });
const { t } = useI18n();
const state = ref(props.proceedings);
const busy = ref(false), error = ref(''), notice = ref('');
const can = computed(() => state.value.can || {});
const isOrg = computed(() => state.value.body?.type === 'organization');
// The board of an organization (W-0892) uses the rule of its organization, and a dispute goes to the organization.
const isBoard = computed(() => state.value.body?.type === 'board');
const bodyId = computed(() => state.value.body?.id || '');
const openMeeting = computed(() => (state.value.meetings || []).find(m => m.status === 'open') || null);

const motion = ref({ text: '', in_meeting: true });
const meeting = ref({ title: '', agenda: '' });
const dispute = ref({ title: '', statement: '', against_user_id: '' });
const hearers = ref({}); // case id -> list of user ids
const outcome = ref({}); // case id -> text
const rules = ref({ motion_rule: props.proceedings.rule, is_public: props.proceedings.public });

const headers = { Accept: 'application/json', 'Content-Type': 'application/json' };

async function act(form, action, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(props.actHref, { method: 'POST', headers, body: JSON.stringify({ form, action, ...data }) }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok || j.ok === false) throw new Error(j.message || t('c_personal.opr_failed'));
        if (j.proceedings) state.value = j.proceedings;
        if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}

async function reload() {
    const r = await fetch(props.actHref, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (r.ok) state.value = await r.json();
}

// An organization changes its rules through its settings act (F-ORG-001). A household uses F-ORG-012.
async function saveRules() {
    if (!isOrg.value) {
        await act('motion', 'set_household_rules', { motion_rule: rules.value.motion_rule, is_public: !!rules.value.is_public }, t('c_personal.opr_rules_saved'));
        return;
    }
    busy.value = true; error.value = ''; notice.value = '';
    try {
        for (const [key, value] of [['motion_rule', rules.value.motion_rule], ['meetings_public', rules.value.is_public ? '1' : '0']]) {
            const r = await csrfFetch(props.settingsHref, { method: 'POST', headers, body: JSON.stringify({ key, value }) }, t);
            if (!r.ok) { const j = await r.json().catch(() => ({})); throw new Error(j.message || t('c_personal.opr_failed')); }
        }
        await reload();
        notice.value = t('c_personal.opr_rules_saved');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

const propose = async () => {
    const data = { text: motion.value.text };
    if (motion.value.in_meeting && openMeeting.value) data.meeting_id = openMeeting.value.id;
    if (await act('motion', 'propose', data, t('c_personal.opr_motion_made'))) motion.value.text = '';
};
const vote = (m, value) => act('motion', 'vote', { motion_id: m.id, value }, t('c_personal.opr_voted'));
const closeMotion = m => act('motion', 'close', { motion_id: m.id }, t('c_personal.opr_motion_closed'));
const startMeeting = async () => {
    const agenda = meeting.value.agenda.split('\n').map(s => s.trim()).filter(Boolean);
    if (await act('meeting', 'open', { title: meeting.value.title, agenda }, t('c_personal.opr_meeting_opened'))) meeting.value = { title: '', agenda: '' };
};
const endMeeting = m => act('meeting', 'close', { meeting_id: m.id }, t('c_personal.opr_meeting_closed'));
const fileDispute = async () => {
    const data = { title: dispute.value.title, statement: dispute.value.statement };
    if (dispute.value.against_user_id) data.against_user_id = dispute.value.against_user_id;
    if (await act('dispute', 'file', data, t('c_personal.opr_dispute_filed'))) dispute.value = { title: '', statement: '', against_user_id: '' };
};
const hearersOf = id => (hearers.value[id] ??= []);
const nameHearers = c => act('dispute', 'name_hearers', { case_id: c.id, hearers: hearersOf(c.id) }, t('c_personal.opr_hearers_named'));
const decide = c => act('dispute', 'decide', { case_id: c.id, outcome: outcome.value[c.id] || '' }, t('c_personal.opr_dispute_decided'));
const statusWord = s => t(`c_personal.opr_status_${s}`);
const ruleWord = r => t(`c_personal.opr_rule_${r}`);
</script>

<template>
    <PageScaffold :title="isBoard ? t('c_personal.opr_title_board', { name: state.body.name }) : t('c_personal.opr_title', { name: state.body.name })">
        <template #intro>{{ isBoard ? t('c_personal.opr_intro_board') : t('c_personal.opr_intro') }}</template>
        <p><Link :href="backHref">{{ t('c_personal.opr_back') }}</Link></p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <!-- W-0898 and W-0892: the same acts with a guide, one step on each screen. -->
        <FlowLaunchCards v-if="isOrg" surface="organizations.proceedings" :subject="'organization:' + bodyId" :level="3" />
        <template v-else-if="isBoard">
            <FlowLaunchCards surface="organizations.board.chair" :subject="'board:' + bodyId" :level="3" />
            <FlowLaunchCards surface="organizations.board.member" :subject="'board:' + bodyId" :level="3" />
        </template>

        <section class="app-setting-card" aria-labelledby="opr-rules">
            <h3 id="opr-rules">{{ t('c_personal.opr_rules') }}</h3>
            <p>{{ t('c_personal.opr_rule_now', { rule: ruleWord(state.rule) }) }}</p>
            <p class="muted">{{ t('c_personal.opr_rule_needs', { yes: state.thresholds.required_yes, of: state.thresholds.serving, count: state.thresholds.required_yes }) }}</p>
            <p>{{ state.public ? t('c_personal.opr_public_now') : t('c_personal.opr_private_now') }}</p>
            <p v-if="state.public_fixed" class="muted">{{ t('c_personal.opr_public_fixed') }}</p>
            <p v-if="isBoard" class="muted">{{ t('c_personal.opr_rule_of_org') }}</p>
            <template v-if="can.officer && !state.public_fixed && !isBoard">
                <Field :label="t('c_personal.opr_rule_label')"><template #control="{ id }">
                    <select :id="id" v-model="rules.motion_rule" class="field-input">
                        <option v-for="r in state.rules" :key="r" :value="r">{{ ruleWord(r) }}</option>
                    </select>
                </template></Field>
                <CheckboxField v-model="rules.is_public">{{ t('c_personal.opr_public_label') }}</CheckboxField>
                <p class="muted">{{ t('c_personal.opr_public_help') }}</p>
                <Btn variant="primary" :disabled="busy" @click="saveRules">{{ t('c_personal.opr_save') }}</Btn>
            </template>
        </section>

        <p v-if="!can.read" class="app-setting-card">{{ t('c_personal.opr_private_record') }}</p>

        <template v-else>
            <section class="app-setting-card" aria-labelledby="opr-meetings">
                <h3 id="opr-meetings">{{ t('c_personal.opr_meetings') }}</h3>
                <form v-if="can.propose && !openMeeting" class="stack" @submit.prevent="startMeeting">
                    <Field :label="t('c_personal.opr_meeting_title')"><template #control="{ id }"><input :id="id" v-model="meeting.title" required maxlength="160" class="field-input"></template></Field>
                    <Field :label="t('c_personal.opr_agenda')"><template #control="{ id }"><textarea :id="id" v-model="meeting.agenda" rows="4" class="field-input" /></template></Field>
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.opr_open_meeting') }}</Btn>
                </form>
                <p v-if="!state.meetings.length" class="muted">{{ t('c_personal.opr_no_meetings') }}</p>
                <article v-for="m in state.meetings" :key="m.id" class="settings-tile--open">
                    <h4>{{ m.title }} <span class="settings-pill">{{ statusWord(m.status) }}</span></h4>
                    <p class="muted">{{ t('c_personal.opr_opened_by', { name: m.opened_by, at: m.opened_at }) }}</p>
                    <ol v-if="m.agenda.length"><li v-for="(line, i) in m.agenda" :key="i">{{ line }}</li></ol>
                    <pre v-if="m.minutes" class="opr-minutes">{{ m.minutes }}</pre>
                    <Btn v-if="m.may_close" variant="secondary" :disabled="busy" @click="endMeeting(m)">{{ t('c_personal.opr_close_meeting') }}</Btn>
                </article>
            </section>

            <section class="app-setting-card" aria-labelledby="opr-motions">
                <h3 id="opr-motions">{{ t('c_personal.opr_motions') }}</h3>
                <form v-if="can.propose" class="stack" @submit.prevent="propose">
                    <Field :label="t('c_personal.opr_motion_text')"><template #control="{ id }"><textarea :id="id" v-model="motion.text" required maxlength="4000" rows="3" class="field-input" /></template></Field>
                    <CheckboxField v-if="openMeeting" v-model="motion.in_meeting">{{ t('c_personal.opr_in_meeting', { title: openMeeting.title }) }}</CheckboxField>
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.opr_propose') }}</Btn>
                </form>
                <p v-if="!state.motions.length" class="muted">{{ t('c_personal.opr_no_motions') }}</p>
                <article v-for="m in state.motions" :key="m.id" class="settings-tile--open">
                    <p><strong>{{ m.text }}</strong></p>
                    <p class="muted">{{ t('c_personal.opr_motion_meta', { by: m.by, rule: ruleWord(m.rule), yes: m.required_yes, of: m.serving }) }}</p>
                    <p><span class="settings-pill">{{ statusWord(m.status) }}</span>
                        {{ t('c_personal.opr_counts', { yes: m.yes, no: m.no, abstain: m.abstain }) }}</p>
                    <p v-if="m.why" class="muted">{{ m.why }}</p>
                    <ul v-if="m.votes.length" class="settings-list">
                        <li v-for="(v, i) in m.votes" :key="i">{{ v.name }}: {{ t(`c_personal.opr_vote_${v.value}`) }}</li>
                    </ul>
                    <div v-if="m.may_vote || m.may_close" class="cluster">
                        <template v-if="m.may_vote">
                            <Btn variant="primary" :disabled="busy" @click="vote(m, 'yes')">{{ t('c_personal.opr_vote_yes') }}</Btn>
                            <Btn variant="secondary" :disabled="busy" @click="vote(m, 'no')">{{ t('c_personal.opr_vote_no') }}</Btn>
                            <Btn variant="secondary" :disabled="busy" @click="vote(m, 'abstain')">{{ t('c_personal.opr_vote_abstain') }}</Btn>
                        </template>
                        <Btn v-if="m.may_close" variant="secondary" :disabled="busy" @click="closeMotion(m)">{{ t('c_personal.opr_close_motion') }}</Btn>
                    </div>
                </article>
            </section>

            <section v-if="can.member && !isBoard" class="app-setting-card" aria-labelledby="opr-disputes">
                <h3 id="opr-disputes">{{ t('c_personal.opr_disputes') }}</h3>
                <p class="muted">{{ t('c_personal.opr_not_a_court') }}</p>
                <form class="stack" @submit.prevent="fileDispute">
                    <Field :label="t('c_personal.opr_dispute_title')"><template #control="{ id }"><input :id="id" v-model="dispute.title" required maxlength="160" class="field-input"></template></Field>
                    <Field :label="t('c_personal.opr_dispute_statement')"><template #control="{ id }"><textarea :id="id" v-model="dispute.statement" required maxlength="8000" rows="3" class="field-input" /></template></Field>
                    <Field :label="t('c_personal.opr_dispute_against')"><template #control="{ id }">
                        <select :id="id" v-model="dispute.against_user_id" class="field-input">
                            <option value="">{{ t('c_personal.opr_nobody') }}</option>
                            <option v-for="p in state.people || []" :key="p.id" :value="p.id">{{ p.name }}</option>
                        </select>
                    </template></Field>
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.opr_file_dispute') }}</Btn>
                </form>
                <article v-for="c in state.cases" :key="c.id" class="settings-tile--open">
                    <h4>{{ c.title }} <span class="settings-pill">{{ statusWord(c.status) }}</span></h4>
                    <p>{{ c.statement }}</p>
                    <p class="muted">{{ t('c_personal.opr_filed_by', { name: c.by }) }}<template v-if="c.against"> {{ t('c_personal.opr_against', { name: c.against }) }}</template></p>
                    <p v-if="c.hearers.length" class="muted">{{ t('c_personal.opr_heard_by', { names: listText(c.hearers) }) }}</p>
                    <p v-if="c.outcome"><strong>{{ t('c_personal.opr_outcome') }}</strong> {{ c.outcome }}</p>
                    <div v-if="c.may_name_hearers" class="stack">
                        <Field :label="t('c_personal.opr_pick_hearers')"><template #control="{ id }">
                            <select :id="id" v-model="hearers[c.id]" multiple class="field-input" @focus="hearersOf(c.id)">
                                <option v-for="p in state.people || []" :key="p.id" :value="p.id">{{ p.name }}</option>
                            </select>
                        </template></Field>
                        <Btn variant="secondary" :disabled="busy" @click="nameHearers(c)">{{ t('c_personal.opr_name_hearers') }}</Btn>
                    </div>
                    <div v-if="c.may_decide" class="stack">
                        <Field :label="t('c_personal.opr_outcome')"><template #control="{ id }"><textarea :id="id" v-model="outcome[c.id]" rows="3" maxlength="8000" class="field-input" /></template></Field>
                        <Btn variant="primary" :disabled="busy" @click="decide(c)">{{ t('c_personal.opr_record_outcome') }}</Btn>
                    </div>
                </article>
            </section>
        </template>
    </PageScaffold>
</template>

<style scoped>
.opr-minutes { white-space: pre-wrap; font: inherit; }
</style>
