<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Legislature/Referendums — questions put to the people, in the one frame (lane R4b).
 *
 * The path of a question as one step line · putting a question to the people (the share
 * it needs is fixed by the kind of act, never chosen) and the chamber vote on it · the
 * questions waiting for the next ballot · the results, each with its yes share against
 * the share it needed, and the change action: off this term for an act the people passed
 * by two thirds, with the reason in words.
 */
import { computed, ref } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import ThresholdMeter from '@/Components/Ui/ThresholdMeter.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import VoteCastList from '@/Components/Legislature/VoteCastList.vue';
import CivicEndorsements from '@/Components/Civic/CivicEndorsements.vue';
import { legWords } from '@/Components/Community/legWords.js';
import { settingLabel } from '@/lib/referenceLabels.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const lw = legWords(t);

const props = defineProps({
    surface: { type: Object, required: true },
    legislature: { type: Object, required: true },
    machine: { type: Array, default: () => [] },
    pending: { type: Array, default: () => [] },
    queue: { type: Array, default: () => [] },
    results: { type: Array, default: () => [] },
    delegateForm: { type: Object, required: true },
    can: { type: Object, default: () => ({}) },
    urls: { type: Object, required: true },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);
const bicameral = computed(() => props.legislature.mode === 'bicameral');

const ACT = {
    ordinary: () => t('c_civic_leg.bl_act_ordinary'),
    setting_change: () => t('c_civic_leg.bl_act_setting'),
    supermajority: () => t('c_civic_leg.bl_act_super'),
};
const actWord = (v) => (Object.prototype.hasOwnProperty.call(ACT, v) ? ACT[v]() : t('c_civic_frame.stage_unknown'));
const THRESHOLD = {
    majority: () => t('c_civic_leg.rf_need_majority'),
    supermajority: () => t('c_civic_leg.rf_need_super'),
};
const thresholdWord = (v) => (Object.prototype.hasOwnProperty.call(THRESHOLD, v) ? THRESHOLD[v]() : t('c_civic_frame.stage_unknown'));
const ORIGIN = {
    delegation: () => t('c_legislature_pages_b.referendums.origin_delegation', 'Delegated by the chamber'),
    petition: () => t('c_legislature_pages_b.referendums.origin_petition', 'Citizen petition'),
};
const originWord = (v) => (Object.prototype.hasOwnProperty.call(ORIGIN, v) ? ORIGIN[v]() : t('c_civic_frame.stage_unknown'));

/* The path of a question; a failed or struck question stops at the result. */
const pathSteps = computed(() => ['queued', 'scheduled', 'voted', 'passed'].map((key) => ({ key, label: lw.referendum(key) })));

/* The settings a setting-change question may name (SettingsController::REGISTER_KEYS). */
const SETTING_KEYS = [
    'election_interval_months', 'voting_method', 'legislature_min_seats', 'legislature_max_seats',
    'special_election_min_days', 'special_election_max_days', 'supermajority_numerator', 'supermajority_denominator',
    'max_days_between_meetings', 'emergency_powers_max_days', 'civil_appointment_years', 'judicial_appointment_years',
    'residency_confirmation_days', 'initiative_petition_threshold_pct', 'judiciary_is_elected', 'worker_rep_min_employees',
    'worker_rep_parity_employees', 'type_b_seats_per_child', 'critical_population_threshold',
];
const settingName = (key) => settingLabel(key, { translate: (k, fallback) => t(k, fallback) });

/* ------------------------------------------------ put a question --------- */
const askOpen = ref(false);
const delegateForm = useForm({
    question: '',
    law_text: '',
    act_type: 'ordinary',
    targets_setting_key: '',
    proposed_value: '',
});

/* The share it needs comes from the kind of act; it is never chosen. */
const derivedThreshold = computed(() => {
    const entry = props.delegateForm.actTypes.find((a) => a.value === delegateForm.act_type);
    return thresholdWord(entry?.threshold_derived ?? 'majority');
});

function submitDelegation() {
    delegateForm
        .transform((data) => ({
            ...data,
            form_id: 'F-LEG-023',
            targets_setting_key: data.act_type === 'setting_change' ? data.targets_setting_key || null : null,
            proposed_value: data.act_type === 'setting_change' ? data.proposed_value || null : null,
        }))
        .post(props.urls.delegate, {
            preserveScroll: true,
            onSuccess: () => { delegateForm.reset(); askOpen.value = false; },
        });
}

/* ------------------------------------------------------------- casting -- */
const casting = ref(null);
function cast(row, { value, explanation }) {
    casting.value = row.id;
    router.post(row.vote.cast_url, { value, explanation }, {
        preserveScroll: true,
        onFinish: () => {
            casting.value = null;
        },
    });
}

/* -------------------------------------------------- change a result ----- */
const modifyTarget = ref(null);
const modifyForm = useForm({ text: '' });
function submitModify(row) {
    modifyForm
        .transform((data) => ({ ...data, form_id: 'F-LEG-034' }))
        .post(row.modify_url, {
            preserveScroll: true,
            onSuccess: () => {
                modifyForm.reset();
                modifyTarget.value = null;
            },
        });
}

function resultChip(row) {
    if (!row.passed) return { tone: 'bad', icon: 'x', label: t('c_legislature_pages_b.referendums.failed_badge', 'Failed at the population threshold') };
    if (row.shielded) return { tone: 'warn', icon: 'lock', label: t('c_civic_leg.rf_shielded') };
    if (row.lapsed) return { tone: 'muted', icon: 'check', label: t('c_civic_leg.rf_lapsed') };
    return { tone: 'ok', icon: 'check', label: t('c_civic_leg.rf_passed_majority') };
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_legislature_pages_b.referendums.page_title', { name: legislature.name })">
        <template #intro>{{ t('c_civic_leg.rf_intro') }}</template>
        <template v-if="can.delegate" #actions>
            <Btn variant="primary" :aria-expanded="askOpen ? 'true' : 'false'" aria-controls="ref-ask" @click="askOpen = !askOpen">{{ t('c_civic_leg.rf_ask') }}</Btn>
        </template>
        <template #about>
            <p>{{ t('c_civic_leg.rf_about') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" :title="t('c_civic_frame.refused_title')">{{ constitutionError }}</Banner>

        <!-- ==================================== the path ================ -->
        <FrameCard :title="t('c_civic_leg.rf_path_title')">
            <CivicSteps :steps="pathSteps" :current="null" :label="t('c_civic_leg.rf_path_title')" />
            <p class="civ-note frame-card-foot">{{ t('c_civic_leg.rf_path_note') }}</p>
        </FrameCard>

        <!-- ==================================== put a question ========== -->
        <div v-if="can.delegate && askOpen && formMeta('F-LEG-023')" id="ref-ask">
            <FormCard :form="formMeta('F-LEG-023')" :inertia-form="delegateForm" :submit-label="t('c_civic_leg.rf_ask_submit')" @submit="submitDelegation">
                <p class="civ-note">{{ t('c_civic_leg.rf_ask_note', { need: legislature.supermajority, serving: legislature.serving }) }}</p>
                <Field :label="t('c_legislature_pages_b.referendums.question_label', 'Question put to the population')" :error="delegateForm.errors.question" required>
                    <template #control="{ id, invalid, describedBy }">
                        <textarea :id="id" v-model="delegateForm.question" class="field-input" rows="2"
                                  :placeholder="t('c_legislature_pages_b.referendums.question_placeholder', { name: legislature.jurisdiction?.name ?? t('c_legislature_pages_b.referendums.this_jurisdiction', 'this jurisdiction') })"
                                  :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                    </template>
                </Field>
                <Field :label="t('c_legislature_pages_b.referendums.law_text_label', 'Law text')" :hint="t('c_legislature_pages_b.referendums.law_text_hint', 'The binding text the referendum enacts — not a summary.')" :error="delegateForm.errors.law_text" required>
                    <template #control="{ id, invalid, describedBy }">
                        <textarea :id="id" v-model="delegateForm.law_text" class="field-input" rows="3" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                    </template>
                </Field>
                <div class="civ-split">
                    <Field :label="t('c_civic_leg.bl_field_kind')" :error="delegateForm.errors.act_type">
                        <template #control="{ id }">
                            <select :id="id" v-model="delegateForm.act_type" class="select">
                                <option v-for="tp in props.delegateForm.actTypes" :key="tp.value" :value="tp.value">{{ actWord(tp.value) }}</option>
                            </select>
                        </template>
                    </Field>
                    <div class="field">
                        <span id="ref-threshold-label" class="field-label">{{ t('c_civic_leg.rf_need_label') }}</span>
                        <p aria-labelledby="ref-threshold-label" class="rf-need">
                            <CivicChip tone="info" icon="lock">{{ derivedThreshold }}</CivicChip>
                            <span class="civ-note">{{ t('c_civic_leg.rf_need_fixed') }}</span>
                        </p>
                    </div>
                </div>
                <div v-if="delegateForm.act_type === 'setting_change'" class="civ-split">
                    <Field :label="t('c_civic_leg.bl_field_setting')" :error="delegateForm.errors.targets_setting_key" required>
                        <template #control="{ id, invalid, describedBy }">
                            <select :id="id" v-model="delegateForm.targets_setting_key" class="select" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                                <option value="">{{ t('c_civic_leg.bl_setting_pick') }}</option>
                                <option v-for="key in SETTING_KEYS" :key="key" :value="key">{{ settingName(key) }}</option>
                            </select>
                        </template>
                    </Field>
                    <Field :label="t('c_legislature_pages_b.referendums.proposed_value_label', 'Proposed value')" :hint="t('c_civic_leg.rf_value_hint')" :error="delegateForm.errors.proposed_value" required>
                        <template #control="{ id, invalid, describedBy }">
                            <input :id="id" v-model="delegateForm.proposed_value" class="field-input" type="text" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                </div>
            </FormCard>
        </div>
        <p v-if="!can.delegate" class="civ-note">
            {{ t('c_civic_leg.rf_who_asks') }}
            <a href="/civic/petitions">{{ t('c_civic_leg.rf_petitions') }}</a>
        </p>

        <!-- ==================================== open chamber votes ====== -->
        <FrameCard v-if="pending.length" :title="t('c_civic_leg.rf_pending_title')">
            <ul class="frame-list">
                <li v-for="row in pending" :key="row.id" class="frame-row rf-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.label }}</span>
                        <span v-if="row.threshold_derived" class="frame-row-s">{{ t('c_civic_leg.rf_on_ballot_needs', { need: thresholdWord(row.threshold_derived) }) }}</span>
                        <span v-if="row.vote" class="rf-vote">
                            <VoteTally v-bind="row.vote.tally" basis="Art. II §6" :can-cast="can.delegate && row.vote.open && !row.vote.my_cast" :casting="casting === row.id" @cast="cast(row, $event)" />
                            <span v-if="row.vote.my_cast"><CivicChip tone="ok" icon="check">{{ t('c_civic_leg.cm_cast_recorded') }}</CivicChip></span>
                            <span v-else-if="!can.delegate" class="civ-note">{{ t('c_civic_leg.rf_who_votes') }}</span>
                            <details v-if="row.vote.casts.length">
                                <summary class="rf-summary">{{ t('c_legislature_pages_b.referendums.published_casts', { n: row.vote.casts.length }) }}</summary>
                                <div class="civ-scroll"><VoteCastList :casts="row.vote.casts" :group-by-kind="bicameral" /></div>
                            </details>
                        </span>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <!-- ==================================== waiting for the ballot === -->
        <FrameCard :title="t('c_civic_leg.rf_queue_title')">
            <ul v-if="queue.length" class="frame-list">
                <li v-for="item in queue" :key="item.id" class="frame-row rf-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ item.question }}</span>
                        <span class="frame-row-s">{{ thresholdWord(item.threshold) }} · {{ originWord(item.origin) }}</span>
                        <span class="rf-chips">
                            <CivicChip :tone="item.status === 'scheduled' ? 'ok' : 'info'" icon="clock">{{ lw.referendum(item.status) }}</CivicChip>
                        </span>
                        <CivicEndorsements kind="referendum" :subject-id="item.id" collapsed />
                    </span>
                    <span class="frame-row-end">
                        <a v-if="item.via?.petition_href" :href="item.via.petition_href" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.rf_petition') }}</a>
                        <a v-if="item.election" :href="item.election.href" class="btn btn--secondary btn--sm">{{ item.election.label }}</a>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="vote" :title="t('c_civic_leg.rf_queue_empty')" :body="t('c_civic_leg.rf_queue_empty_body')" />
        </FrameCard>

        <!-- ==================================== results ================= -->
        <FrameCard :title="t('c_civic_leg.rf_results_title')">
            <ul v-if="results.length" class="frame-list">
                <li v-for="row in results" :key="row.id" class="frame-row rf-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.title }}</span>
                        <span class="rf-chips"><CivicChip :tone="resultChip(row).tone" :icon="resultChip(row).icon">{{ resultChip(row).label }}</CivicChip></span>
                        <ThresholdMeter :value="row.yes" :max="row.eligible" :threshold="null" :label="t('c_legislature_pages_b.referendums.yes_votes_label', { title: row.title })">
                            {{ t('c_legislature_pages_b.referendums.yes_summary', { pct: row.yes_pct, yes: localeFmt.number(row.yes), eligible: localeFmt.number(row.eligible) }) }}
                            <template #note>{{ t('c_civic_leg.rf_needed', { need: thresholdWord(row.threshold) }) }}</template>
                        </ThresholdMeter>
                        <span v-if="row.law && can.modify && !row.modifiable" class="frame-row-s">
                            {{ t('c_civic_leg.rf_blocked') }}
                            <template v-if="row.shield_expires_with"> {{ t('c_civic_leg.rf_shield_ends', { label: row.shield_expires_with.election_label }) }}</template>
                        </span>
                        <span v-else-if="row.law && can.modify" class="frame-row-s">{{ t('c_civic_leg.rf_change_needs') }}</span>
                        <span v-if="modifyTarget === row.id" class="civ-form rf-modify">
                            <Field :label="t('c_legislature_pages_b.referendums.replacement_label', 'Replacement law text')" :error="modifyForm.errors.text ?? modifyForm.errors.constitution" required>
                                <template #control="{ id, invalid, describedBy }">
                                    <textarea :id="id" v-model="modifyForm.text" class="field-input" rows="3" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                                </template>
                            </Field>
                            <span class="civ-actions">
                                <Btn variant="primary" size="sm" :disabled="modifyForm.processing || !modifyForm.text.trim()" @click="submitModify(row)">{{ t('c_civic_leg.rf_file_change') }}</Btn>
                            </span>
                        </span>
                        <CivicEndorsements kind="referendum" :subject-id="row.id" collapsed />
                    </span>
                    <span class="frame-row-end">
                        <a v-if="row.law" :href="row.law.href" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.st_open_act', { act: row.law.act_number }) }}</a>
                        <Btn v-if="row.law && can.modify" variant="secondary" size="sm" :disabled="!row.modifiable" :aria-expanded="modifyTarget === row.id ? 'true' : 'false'" @click="modifyTarget = modifyTarget === row.id ? null : row.id">
                            {{ t('c_legislature_pages_b.referendums.propose_modification', 'Propose modification') }}
                        </Btn>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="bar-chart" :title="t('c_legislature_pages_b.referendums.no_resolved', 'No questions have resolved yet.')" :body="t('c_civic_leg.rf_results_empty_body')" />
            <p class="civ-note frame-card-foot">{{ t('c_civic_leg.rf_convert') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.rf-row { align-items: flex-start; }
.rf-chips { display: flex; flex-wrap: wrap; gap: var(--space-1); margin-block: var(--space-1); }
.rf-vote, .rf-modify { display: flex; flex-direction: column; gap: var(--space-2); margin-block-start: var(--space-2); min-inline-size: 0; }
.rf-need { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; margin: var(--space-2) 0 0; }
.rf-summary { cursor: pointer; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; }
</style>
