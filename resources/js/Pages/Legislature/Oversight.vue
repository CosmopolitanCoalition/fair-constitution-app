<script setup>
/**
 * Legislature/Oversight — complaints, investigations, removal and empty seats, in the
 * one frame (lane R4b).
 *
 * The independent office that keeps the record (its creation vote and staff consents) ·
 * a complaint from any resident · the investigations as rows · each removal proceeding
 * with its path as a step line and its two-thirds vote (empty seats stay in the count) ·
 * the empty seats, each with its path to a filled seat. Oversight is public: everyone
 * reads it; a role gates only the actions, and each action says who may take it.
 */
import { computed, ref } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import PersonPicker from '@/Components/Community/PersonPicker.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import ConsentVoteCard from '@/Components/Legislature/ConsentVoteCard.vue';
import VoteCastList from '@/Components/Legislature/VoteCastList.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import { legWords } from '@/Components/Community/legWords.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const words = civicWords(t);
const lw = legWords(t);

const props = defineProps({
    surface: { type: Object, required: true },
    legislature: { type: Object, required: true },
    adminOffice: { type: Object, default: null },
    investigations: { type: Array, default: () => [] },
    proceedings: { type: Array, default: () => [] },
    vacancies: { type: Array, default: () => [] },
    vacancyMachine: { type: Array, default: () => [] },
    members: { type: Array, default: () => [] },
    viewerMemberId: { type: String, default: null },
    can: { type: Object, default: () => ({}) },
    urls: { type: Object, required: true },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

/* Oversight is public to watch. A watcher sees the same page; every action is can.*-gated. */
const isGallery = computed(() => props.can?.isGallery ?? false);

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);
const bicameral = computed(() => props.legislature.mode === 'bicameral');

/* ------------------------------------------------------ words ---------- */
const OFFICE = {
    created: () => t('c_civic_leg.ov_office_created'),
    staffed: () => t('c_civic_leg.ov_office_staffed'),
    dissolved: () => t('c_civic_leg.ov_office_dissolved'),
};
const officeWord = (s) => (OFFICE[s] ? OFFICE[s]() : t('c_civic_frame.stage_unknown'));
const INVESTIGATION = {
    intake: { tone: 'info', icon: 'file-text', key: 'ov_inv_intake' },
    investigating: { tone: 'warn', icon: 'search', key: 'ov_inv_investigating' },
    referred: { tone: 'bad', icon: 'arrow-right', key: 'ov_inv_referred' },
    closed_no_finding: { tone: 'muted', icon: 'check', key: 'ov_inv_closed' },
};
const invChip = (s) => {
    const e = INVESTIGATION[s];
    return e ? { ...e, label: t('c_civic_leg.' + e.key) } : { tone: 'muted', icon: 'minus', label: t('c_civic_frame.stage_unknown') };
};
const OUTCOME = {
    removed: () => t('c_civic_leg.ov_out_removed'),
    censured: () => t('c_civic_leg.ov_out_censured'),
    expelled: () => t('c_civic_leg.ov_out_expelled'),
    retained: () => t('c_civic_leg.ov_out_retained'),
};
const outcomeWord = (s) => (OUTCOME[s] ? OUTCOME[s]() : t('c_civic_frame.stage_unknown'));

/* The path of a removal proceeding, and of an empty seat. */
const proceedingSteps = computed(() => ['opened', 'presiding_designated', 'voted', 'closed'].map((key) => ({ key, label: lw.removalStatus(key) })));
const VACANCY_PATH = ['detected', 'declared', 'countback_running', 'filled'];
const vacancySteps = (status) => {
    const path = VACANCY_PATH.includes(status) ? VACANCY_PATH : [...VACANCY_PATH.slice(0, 3), status];
    return path.map((key) => ({ key, label: words.vacancy(key) }));
};

/* ------------------------------------------------ office creation ------ */
const officeForm = useForm({ nominees: [] });
function submitOffice() {
    officeForm
        .transform((data) => ({
            form_id: 'F-LEG-013',
            nominees: [...data.nominees],
        }))
        .post(props.urls.createOffice, { preserveScroll: true });
}

/* ------------------------------------------------ a complaint ---------- */
const intakeForm = useForm({ subject_member_id: '', summary: '' });
function submitIntake() {
    intakeForm.post(props.urls.intake, {
        preserveScroll: true,
        onSuccess: () => intakeForm.reset(),
    });
}

/* ------------------------------------------ investigation actions ----- */
const advancing = ref(null);
function advance(investigation) {
    advancing.value = investigation.id;
    router.post(investigation.urls.refer, { action: 'investigate' }, {
        preserveScroll: true,
        onFinish: () => {
            advancing.value = null;
        },
    });
}

const referTarget = ref(null);
const referForm = useForm({ findings: '', refer: true, kind: 'impeachment', action: 'findings' });
function submitRefer(investigation) {
    referForm.post(investigation.urls.refer, {
        preserveScroll: true,
        onSuccess: () => {
            referForm.reset();
            referTarget.value = null;
        },
    });
}

/* ------------------------------------------ proceedings ---------------- */
const proceedingForm = useForm({ kind: 'impeachment', subject_member_id: '' });
function submitProceeding() {
    proceedingForm.post(props.urls.proceedings, {
        preserveScroll: true,
        onSuccess: () => proceedingForm.reset(),
    });
}

const designateForms = ref({}); // proceeding id → member id
const designating = ref(null);
function designate(proceeding) {
    designating.value = proceeding.id;
    router.post(proceeding.urls.lifecycle, {
        action: 'designate',
        proceeding_id: proceeding.id,
        presider_member_id: designateForms.value[proceeding.id],
    }, {
        preserveScroll: true,
        onFinish: () => {
            designating.value = null;
        },
    });
}

const openingVote = ref(null);
function openVote(proceeding) {
    openingVote.value = proceeding.id;
    router.post(proceeding.urls.lifecycle, { action: 'open_vote', proceeding_id: proceeding.id }, {
        preserveScroll: true,
        onFinish: () => {
            openingVote.value = null;
        },
    });
}

const casting = ref(null);
function castRemoval(proceeding, { value, explanation }) {
    casting.value = proceeding.id;
    router.post(proceeding.urls.lifecycle, {
        action: 'cast',
        proceeding_id: proceeding.id,
        value,
        explanation,
    }, {
        preserveScroll: true,
        onFinish: () => {
            casting.value = null;
        },
    });
}

/* -------------------------------------------------- an empty seat ------ */
const vacancyForm = useForm({ member_id: '', reason: 'resigned' });
function submitVacancy() {
    vacancyForm.post(props.urls.vacancies, {
        preserveScroll: true,
        onSuccess: () => vacancyForm.reset(),
    });
}

const REASON_OPTIONS = [
    { value: 'resigned', label: t('c_legislature_pages_b.oversight.reason_resigned', 'Resigned') },
    { value: 'deceased', label: t('c_legislature_pages_b.oversight.reason_deceased', 'Deceased') },
    { value: 'removed', label: t('c_legislature_pages_b.oversight.reason_removed', 'Removed') },
    { value: 'relocation', label: t('c_legislature_pages_b.oversight.reason_relocation', 'Relocation') },
    { value: 'other', label: t('c_legislature_pages_b.oversight.reason_other', 'Other') },
];
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_legislature_pages_b.oversight.page_title', { name: legislature.name })">
        <template #intro>{{ t('c_civic_leg.ov_intro') }}</template>
        <template #about>
            <p>{{ t('c_civic_leg.ov_about') }}</p>
        </template>

        <Banner v-if="isGallery" tone="neutral" role="status">{{ t('c_civic_leg.ov_watching') }}</Banner>
        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" :title="t('c_civic_frame.refused_title')">{{ constitutionError }}</Banner>

        <!-- ================================== the office ================ -->
        <FrameCard :title="t('c_civic_leg.ov_office_title')">
            <template v-if="adminOffice">
                <p class="ov-chips">
                    <CivicChip :tone="adminOffice.status === 'staffed' ? 'ok' : 'info'" :icon="adminOffice.status === 'staffed' ? 'check' : 'clock'">{{ officeWord(adminOffice.status) }}</CivicChip>
                    <span class="civ-note">{{ t('c_civic_leg.ov_office_neutral') }}</span>
                </p>
                <ul v-if="adminOffice.staff?.length" class="frame-list frame-card-foot" :aria-label="t('c_civic_leg.ov_staff')">
                    <li v-for="(person, pi) in adminOffice.staff" :key="pi" class="frame-row">
                        <span class="civ-row-mark" aria-hidden="true">{{ (person.name ?? '?').slice(0, 1) }}</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ person.name }}</span>
                            <span class="frame-row-s">{{ t('c_legislature_pages_b.oversight.staff_term', { ends: person.term_ends }) }}</span>
                        </span>
                    </li>
                </ul>

                <template v-if="adminOffice.pending">
                    <h3 class="civ-section-title frame-card-foot">{{ t('c_civic_leg.ov_creation_vote') }}</h3>
                    <ConsentVoteCard :consent="adminOffice.pending" :can-cast="can.vote" />
                </template>

                <template v-if="adminOffice.consents?.length">
                    <h3 class="civ-section-title frame-card-foot">{{ t('c_civic_leg.ov_staff_votes') }}</h3>
                    <ul class="frame-list">
                        <li v-for="consent in adminOffice.consents" :key="consent.cast_url" class="frame-row ov-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ consent.nominee }}</span>
                                <ConsentVoteCard :consent="consent" :can-cast="can.vote" />
                            </span>
                        </li>
                    </ul>
                </template>
                <p v-if="(adminOffice.pending || adminOffice.consents?.length) && !can.vote" class="civ-note frame-card-foot">{{ t('c_civic_leg.ov_who_votes') }}</p>
            </template>

            <template v-else>
                <EmptyState icon="shield" :title="t('c_civic_leg.ov_no_office')" :body="can.createOffice ? t('c_civic_leg.ov_no_office_member') : t('c_civic_leg.ov_no_office_reader')" />
                <div v-if="can.createOffice" class="frame-card-foot ov-block">
                    <FormCard
                        :form="{ id: 'F-LEG-013', name: t('c_civic_leg.ov_office_form'), availableTo: ['R-09'] }"
                        :inertia-form="officeForm"
                        :submit-label="t('c_legislature_pages_b.oversight.file_creation', 'File creation act')"
                        @submit="submitOffice"
                    >
                        <Field :label="t('c_civic_leg.ov_nominees')" :hint="t('c_civic_leg.ov_nominees_hint')" :error="officeForm.errors.nominees ?? officeForm.errors.constitution">
                            <template #control="{ id, invalid, describedBy }">
                                <PersonPicker :id="id" v-model="officeForm.nominees" multiple :search-url="urls.nomineeSearch" :invalid="invalid" :described-by="describedBy" />
                            </template>
                        </Field>
                    </FormCard>
                </div>
            </template>
        </FrameCard>

        <div class="civ-split">
            <!-- ============================== a complaint ================ -->
            <FrameCard :title="t('c_legislature_pages_b.oversight.intake_heading', 'Misconduct intake')">
                <p class="civ-note">{{ t('c_civic_leg.ov_intake_note') }}</p>
                <div v-if="can.intake" class="civ-form frame-card-foot">
                    <Field :label="t('c_civic_leg.ov_subject')" :error="intakeForm.errors.subject_member_id" required>
                        <template #control="{ id, invalid, describedBy }">
                            <select :id="id" v-model="intakeForm.subject_member_id" class="select" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                                <option value="" disabled>{{ t('c_civic_leg.ov_choose') }}</option>
                                <option v-for="member in members" :key="member.id" :value="member.id">{{ member.name }}{{ member.is_speaker ? t('c_legislature_pages_b.oversight.speaker_suffix', ' (Speaker)') : '' }}</option>
                            </select>
                        </template>
                    </Field>
                    <Field :label="t('c_legislature_pages_b.oversight.complaint_summary', 'Complaint summary')" :error="intakeForm.errors.summary ?? intakeForm.errors.constitution" required>
                        <template #control="{ id, invalid, describedBy }">
                            <textarea :id="id" v-model="intakeForm.summary" class="field-input" rows="3" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                        </template>
                    </Field>
                    <div class="civ-actions">
                        <Btn variant="primary" size="sm" :disabled="intakeForm.processing || !intakeForm.subject_member_id || !intakeForm.summary.trim()" @click="submitIntake">{{ t('c_civic_leg.ov_file_complaint') }}</Btn>
                    </div>
                </div>
                <p v-else class="civ-note frame-card-foot">{{ adminOffice ? t('c_civic_leg.ov_intake_signin') : t('c_civic_leg.ov_intake_needs_office') }}</p>
            </FrameCard>

            <!-- ============================== investigations ============= -->
            <FrameCard :title="t('c_legislature_pages_b.oversight.docket_heading', 'Investigations docket')">
                <ul v-if="investigations.length" class="frame-list">
                    <li v-for="inv in investigations" :key="inv.id" class="frame-row ov-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ inv.subject }}</span>
                            <span class="frame-row-s">{{ t('c_civic_leg.ov_case', { code: inv.code }) }}</span>
                            <span class="frame-row-s">{{ inv.re }}</span>
                            <span class="ov-chips"><CivicChip :tone="invChip(inv.state).tone" :icon="invChip(inv.state).icon">{{ invChip(inv.state).label }}</CivicChip></span>
                            <span v-if="referTarget === inv.id" class="civ-form ov-refer">
                                <Field :label="t('c_legislature_pages_b.oversight.findings_label', 'Findings (published to the public record)')" :error="referForm.errors.findings ?? referForm.errors.constitution" required>
                                    <template #control="{ id, invalid, describedBy }">
                                        <textarea :id="id" v-model="referForm.findings" class="field-input" rows="3" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                                    </template>
                                </Field>
                                <RadioGroup
                                    v-model="referForm.refer"
                                    :label="t('c_civic_leg.ov_disposition')"
                                    :options="[
                                        { value: true, label: t('c_legislature_pages_b.oversight.refer_option', 'Refer to a removal proceeding') },
                                        { value: false, label: t('c_legislature_pages_b.oversight.close_option', 'Close with no finding') },
                                    ]"
                                />
                                <Field v-if="referForm.refer" :label="t('c_civic_leg.ov_kind')">
                                    <template #control="{ id }">
                                        <select :id="id" v-model="referForm.kind" class="select">
                                            <option value="impeachment">{{ lw.removalKind('impeachment') }}</option>
                                            <option value="censure">{{ lw.removalKind('censure') }}</option>
                                            <option value="expulsion">{{ lw.removalKind('expulsion') }}</option>
                                        </select>
                                    </template>
                                </Field>
                                <span class="civ-actions">
                                    <Btn variant="primary" size="sm" :disabled="referForm.processing || !referForm.findings.trim()" @click="submitRefer(inv)">{{ t('c_legislature_pages_b.oversight.publish_findings', 'Publish findings') }}</Btn>
                                </span>
                            </span>
                        </span>
                        <span class="frame-row-end">
                            <a v-if="inv.findings_record_href" :href="inv.findings_record_href" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.ov_findings') }}</a>
                            <Btn v-if="can.refer && inv.state === 'intake'" variant="secondary" size="sm" :disabled="advancing === inv.id" @click="advance(inv)">{{ t('c_legislature_pages_b.oversight.begin_investigating', 'Begin investigating') }}</Btn>
                            <Btn v-if="can.refer && inv.state === 'investigating'" variant="secondary" size="sm" :aria-expanded="referTarget === inv.id ? 'true' : 'false'" @click="referTarget = referTarget === inv.id ? null : inv.id">{{ t('c_civic_leg.ov_write_findings') }}</Btn>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="search" :title="t('c_civic_leg.ov_docket_empty')" :body="t('c_civic_leg.ov_docket_empty_body')" />
                <p v-if="investigations.length && !can.refer" class="civ-note frame-card-foot">{{ t('c_civic_leg.ov_who_investigates') }}</p>
            </FrameCard>
        </div>

        <!-- ================================== removal =================== -->
        <FrameCard :title="t('c_legislature_pages_b.oversight.removal_title', 'Removal proceedings')">
            <p class="civ-note">{{ t('c_civic_leg.ov_removal_note') }}</p>

            <div v-if="can.openProceeding && formMeta('F-LEG-022')" class="frame-card-foot ov-block">
                <FormCard
                    :form="{ id: 'F-SPK-007', name: t('c_civic_leg.ov_open_form'), availableTo: ['R-10'] }"
                    :inertia-form="proceedingForm"
                    :submit-label="t('c_legislature_pages_b.oversight.open_proceeding', 'Open proceeding')"
                    @submit="submitProceeding"
                >
                    <Field :label="t('c_civic_leg.ov_kind')" required>
                        <template #control="{ id }">
                            <select :id="id" v-model="proceedingForm.kind" class="select">
                                <option value="impeachment">{{ lw.removalKind('impeachment') }}</option>
                                <option value="censure">{{ lw.removalKind('censure') }}</option>
                                <option value="expulsion">{{ lw.removalKind('expulsion') }}</option>
                            </select>
                        </template>
                    </Field>
                    <Field :label="t('c_civic_leg.ov_subject')" :error="proceedingForm.errors.subject_member_id ?? proceedingForm.errors.constitution" required>
                        <template #control="{ id, invalid, describedBy }">
                            <select :id="id" v-model="proceedingForm.subject_member_id" class="select" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                                <option value="" disabled>{{ t('c_civic_leg.ov_choose') }}</option>
                                <option v-for="member in members" :key="member.id" :value="member.id">{{ member.name }}{{ member.is_speaker ? t('c_civic_leg.ov_speaker_own') : '' }}</option>
                            </select>
                        </template>
                    </Field>
                </FormCard>
            </div>

            <ul v-if="proceedings.length" class="frame-list frame-card-foot">
                <li v-for="proceeding in proceedings" :key="proceeding.id" class="frame-row ov-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ lw.removalKind(proceeding.kind) }}: {{ proceeding.subject }}</span>
                        <span class="ov-chips">
                            <CivicChip v-if="proceeding.outcome" :tone="proceeding.outcome === 'retained' ? 'muted' : 'bad'" :icon="proceeding.outcome === 'retained' ? 'check' : 'alert-triangle'">{{ outcomeWord(proceeding.outcome) }}</CivicChip>
                        </span>
                        <span class="ov-steps">
                            <CivicSteps :steps="proceedingSteps" :current="proceeding.status === 'closed' ? null : proceeding.status" :finished="proceeding.status === 'closed'" :label="t('c_civic_leg.ov_proc_steps')" />
                        </span>
                        <span class="frame-row-s">{{ proceeding.presided_by ? t('c_civic_leg.ov_presiding', { name: proceeding.presided_by }) : t('c_civic_leg.ov_no_presider') }}</span>

                        <!-- Name a presiding member (the subject never presides). -->
                        <span v-if="proceeding.status === 'opened' && can.designate" class="civ-actions ov-designate">
                            <select v-model="designateForms[proceeding.id]" class="select" :aria-label="t('c_civic_leg.ov_designate_aria')">
                                <option :value="undefined" disabled>{{ t('c_civic_leg.ov_designate_pick') }}</option>
                                <option v-for="member in members.filter((m) => m.id !== proceeding.subject_member_id)" :key="member.id" :value="member.id">{{ member.name }}</option>
                            </select>
                            <Btn variant="secondary" size="sm" :disabled="!designateForms[proceeding.id] || designating === proceeding.id" @click="designate(proceeding)">{{ t('c_civic_leg.ov_designate') }}</Btn>
                        </span>
                        <span v-else-if="proceeding.status === 'opened'" class="frame-row-s">{{ t('c_civic_leg.ov_who_designates') }}</span>

                        <span v-if="proceeding.vote" class="ov-vote">
                            <VoteTally v-bind="proceeding.vote.tally" basis="Art. VII" :can-cast="can.vote && proceeding.vote.open && !proceeding.vote.my_cast" :casting="casting === proceeding.id" @cast="castRemoval(proceeding, $event)" />
                            <span class="civ-note">{{ t('c_civic_leg.ov_needs_two_thirds') }}</span>
                            <span v-if="proceeding.vote.open && !can.vote" class="civ-note">{{ t('c_civic_leg.ov_who_votes') }}</span>
                            <details v-if="proceeding.vote.casts.length">
                                <summary class="ov-summary">{{ t('c_legislature_pages_b.oversight.published_casts', { n: proceeding.vote.casts.length }) }}</summary>
                                <div class="civ-scroll"><VoteCastList :casts="proceeding.vote.casts" :group-by-kind="bicameral" /></div>
                            </details>
                        </span>

                        <span v-if="proceeding.vacancy" class="ov-chips">
                            <CivicChip tone="warn" icon="alert-triangle">{{ t('c_civic_leg.ov_seat_emptied') }}</CivicChip>
                            <span class="frame-row-s">{{ words.vacancy(proceeding.vacancy.status) }}</span>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <Btn v-if="proceeding.status === 'presiding_designated' && can.vote" variant="primary" size="sm" :disabled="openingVote === proceeding.id" @click="openVote(proceeding)">{{ t('c_civic_leg.ov_open_vote') }}</Btn>
                        <a v-if="proceeding.vacancy" :href="proceeding.vacancy.href" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.ov_vacancy_open') }}</a>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="scale" :title="t('c_civic_leg.ov_no_proceedings')" :body="t('c_civic_leg.ov_no_proceedings_body')" />
        </FrameCard>

        <!-- ================================== empty seats =============== -->
        <FrameCard :title="t('c_legislature_pages_b.oversight.vacancies_title', 'Vacancies')">
            <ul v-if="vacancies.length" class="frame-list">
                <li v-for="vacancy in vacancies" :key="vacancy.id" class="frame-row ov-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_legislature_pages_b.oversight.seat_label', { seat: vacancy.seat ?? noneWord() }) }}: {{ vacancy.member }}</span>
                        <span class="ov-steps">
                            <CivicSteps :steps="vacancySteps(vacancy.status)" :current="vacancy.status === 'filled' ? null : vacancy.status" :finished="vacancy.status === 'filled'" :stopped="vacancy.status === 'countback_failed'" :label="t('c_civic_leg.ov_vac_steps')" />
                        </span>
                        <span v-if="vacancy.special" class="frame-row-s">{{ t('c_civic_leg.ov_special', { when: vacancy.special.scheduled_for }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <a :href="vacancy.countback_href" class="btn btn--ghost btn--sm">{{ t('c_civic_leg.ov_countback') }}</a>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="check" :title="t('c_civic_leg.ov_no_vacancies')" />

            <div v-if="can.declareVacancy && formMeta('F-LEG-036')" class="frame-card-foot ov-block">
                <FormCard :form="formMeta('F-LEG-036')" :inertia-form="vacancyForm" :submit-label="t('c_legislature_pages_b.oversight.declare_vacancy', 'Declare vacancy')" @submit="submitVacancy">
                    <p class="civ-note">{{ t('c_civic_leg.ov_declare_rule') }}</p>
                    <Field :label="t('c_legislature_pages_b.oversight.member_label', 'Member')" :error="vacancyForm.errors.member_id ?? vacancyForm.errors.constitution" required>
                        <template #control="{ id, invalid, describedBy }">
                            <select :id="id" v-model="vacancyForm.member_id" class="select" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                                <option value="" disabled>{{ t('c_civic_leg.ov_choose') }}</option>
                                <option v-for="member in members" :key="member.id" :value="member.id">{{ member.name }}{{ member.id === viewerMemberId ? t('c_legislature_pages_b.oversight.you_suffix', ' (you)') : '' }}</option>
                            </select>
                        </template>
                    </Field>
                    <RadioGroup v-model="vacancyForm.reason" :label="t('c_legislature_pages_b.oversight.reason_label', 'Reason')" :options="REASON_OPTIONS" />
                </FormCard>
            </div>
            <p v-else class="civ-note frame-card-foot">{{ t('c_civic_leg.ov_who_declares') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ov-row { align-items: flex-start; }
.ov-chips { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; margin-block: var(--space-1) 0; }
.ov-steps { display: block; margin-block: var(--space-2); }
.ov-vote, .ov-refer { display: flex; flex-direction: column; gap: var(--space-2); margin-block-start: var(--space-2); min-inline-size: 0; }
.ov-designate { margin-block-start: var(--space-2); }
.ov-designate .select { inline-size: auto; max-inline-size: 100%; }
.ov-summary { cursor: pointer; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; }
.ov-block { display: block; }
</style>
