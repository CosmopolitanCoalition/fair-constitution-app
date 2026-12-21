<script setup>
/**
 * Judiciary/AdvocateConsole — a registered advocate's desk, in the one frame (lane R4c).
 *
 *  · Registration: the two conditions (a confirmed residency, a court that
 *    sits) and the registration form when unregistered; the registration
 *    facts when registered.
 *  · Your cases: one bounded page of the cases the advocate opened for a
 *    client, searchable by title or docket number.
 *  · New filing: a new case for a client, or a motion, evidence or a brief on
 *    a case already open. The case picker loads on demand. A new case posts to
 *    /judiciaries/{j}/cases; the others post to /cases/{id}/filings. The engine
 *    decides at which stage of the case each filing may attach.
 *  · Filing history: the advocate's own docketed filings, newest first.
 *
 * Everyone reads the page. Filing needs a registration (`can.file`); the engine
 * has the last word on every filing.
 */
import { computed, reactive, ref, watch } from 'vue';
import { Link, router, useForm, usePage, useRemember } from '@inertiajs/vue3';
import { FILE_ACCEPT, PHOTO_ACCEPT, fileProblem, filingBody, sizeParts, takesFile } from '@/lib/filingFiles.js';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Field from '@/Components/Ui/Field.vue';
import HistoryPager from '@/Components/Ui/HistoryPager.vue';
// Lane GF5-B: the guided first case of an advocate (resources/flows/advocate-first-case.json launch).
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import '../../../css/cga/community-courts.css';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    /** §B.5 advocate block; null = unregistered viewer (registration card renders). */
    advocate: { type: Object, default: null },
    /** One bounded page of the viewer's cases, in title or docket order. */
    myCases: { type: Array, default: () => [] },
    case_pages: { type: Object, default: () => ({ query: '', by: 'title', previous: null, next: null, first: '/judiciary/advocate' }) },
    /** The viewer's own docketed filings (append-only), newest first. */
    filings: { type: Array, default: () => [] },
    filing_pages: { type: Object, default: () => ({ previous: null, next: null, first: '/judiciary/advocate' }) },
    composer: { type: Object, default: () => ({ types: [] }) },
    composer_cases: { type: Array, default: () => [] },
    composer_case_pages: { type: Object, default: () => ({ query: '', by: 'title', loaded: false, previous: null, next: null, first: '/judiciary/advocate' }) },
    /** Unregistered viewer: the judiciary the F-IND-015 form registers with. */
    registerTargetId: { type: String, default: null },
    /** { judiciary:{met,court_name,jurisdiction,type,status,operating}, residency:{met,name} }
        or null for an already-registered viewer — the prerequisites checklist. */
    prerequisites: { type: Object, default: null },
    /** Courts the viewer may register with (excludes ones already joined). When
        more than one, the form shows a jurisdiction-of-practice selector. */
    practiceOptions: { type: Array, default: () => [] },
    can: { type: Object, default: () => ({ register: false, file: false, isRegistered: false }) },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
/* The engine 422: ConstitutionalViolation surfaces as errors.constitution
   carrying "{message} ({citation})" — the verbatim rejection. */
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const surfaceForm = (id) => props.surface.forms.find((f) => f.id === id) ?? null;

const registrationForm = surfaceForm('F-IND-015');

/* The four kinds of filing, in plain words (the server labels carry form ids). */
const FILING_KIND = {
    'F-ADV-001': ['av_kind_case', 'av_kind_case_body'],
    'F-ADV-002': ['av_kind_motion', 'av_kind_motion_body'],
    'F-ADV-003': ['av_kind_evidence', 'av_kind_evidence_body'],
    'F-ADV-004': ['av_kind_brief', 'av_kind_brief_body'],
};
const filingKind = (id, fallback) => (FILING_KIND[id] ? t('c_civic_courts.' + FILING_KIND[id][0]) : fallback ?? t('c_civic_frame.stage_unknown'));
const filingKindBody = (id) => (FILING_KIND[id] ? t('c_civic_courts.' + FILING_KIND[id][1]) : '');
const STATE_TONE = { success: 'ok', info: 'info', warning: 'warn', danger: 'bad', neutral: 'muted' };

function fmtDate(iso) {
    if (!iso) return '';
    try {
        return new Intl.DateTimeFormat(page.props.locale ?? undefined, { dateStyle: 'long' }).format(new Date(iso));
    } catch {
        return iso;
    }
}

/* --------------------------------------------------- registration ------ */
const regForm = useForm({ judiciary_id: props.registerTargetId ?? '', qualifications_note: '' });
function submitRegistration() {
    if (!props.registerTargetId) return;
    /* FormCard's onMounted already wires regForm.transform() to inject the
       canonical form_id (F-IND-015); judiciary_id rides as a form field. */
    regForm.post('/advocate/registration', {
        preserveScroll: true,
        onSuccess: () => regForm.reset('qualifications_note'),
    });
}

/* ------------------------------------------------------- composer ------ */
const draftKey = `advocate-filing:${page.props.auth?.user?.id ?? 'guest'}:${props.advocate?.id ?? 'unregistered'}`;
const composerType = useRemember(ref(props.composer.types[0]?.id ?? 'F-ADV-001'), `${draftKey}:type`);
const isNewCase = computed(() => composerType.value === 'F-ADV-001');
const selectedCase = useRemember(ref(null), `${draftKey}:case`);
const filingBusy = ref(false);
const filingForm = useForm(draftKey, {
    case_id: '',
    client: '',
    title: '',
    body: '',
});
const selectedCaseLabel = computed(() => selectedCase.value?.id === filingForm.case_id ? selectedCase.value : { id: filingForm.case_id, title: t('c_institutions.advocate_console.selected_case_fallback', 'Selected case'), docket_no: '' });
const directories = reactive({
    roster: { query: props.case_pages.query ?? '', by: props.case_pages.by ?? 'title', busy: false, error: '' },
    composer: { query: props.composer_case_pages.query ?? '', by: props.composer_case_pages.by ?? 'title', busy: false, error: '' },
});
watch(() => props.case_pages, value => { directories.roster.query = value.query ?? ''; directories.roster.by = value.by ?? 'title'; });
watch(() => props.composer_case_pages, value => { directories.composer.query = value.query ?? ''; directories.composer.by = value.by ?? 'title'; });
watch(() => props.composer_cases, cases => {
    const current = cases.find(item => item.id === filingForm.case_id);
    if (current) selectedCase.value = { ...current };
}, { immediate: true });
function browseCases(kind, url = null) {
    const state = directories[kind];
    if (state.busy || !props.can.file) return;
    const prefix = kind === 'roster' ? 'case_' : 'compose_case_';
    // A partial visit updates one list, but its URL is the whole page's saved
    // location. Preserve the other case list and filing history on refresh/back.
    const current = new URL(page.url ?? '/judiciary/advocate', 'http://localhost');
    const target = url ? new URL(url, current) : null;
    for (const part of ['q', 'by', 'cursor']) {
        current.searchParams.delete(prefix + part);
        if (target?.searchParams.has(prefix + part)) current.searchParams.set(prefix + part, target.searchParams.get(prefix + part));
    }
    if (!target) {
        current.searchParams.set(prefix + 'q', state.query.trim());
        current.searchParams.set(prefix + 'by', state.by);
    }
    const query = current.searchParams.toString();
    router.get('/judiciary/advocate' + (query ? '?' + query : ''), {}, {
        only: kind === 'roster' ? ['myCases', 'case_pages'] : ['composer_cases', 'composer_case_pages'],
        preserveState: true, preserveScroll: true,
        onStart: () => { state.busy = true; state.error = ''; },
        onFinish: () => { state.busy = false; },
        onError: errors => { state.error = Object.values(errors)[0] || t('c_institutions.advocate_console.cases_load_error', 'Cases could not be loaded. Try again.'); },
    });
}
watch(isNewCase, value => { if (!value && !props.composer_case_pages.loaded) browseCases('composer'); }, { immediate: true });
function chooseCase(item) {
    filingForm.case_id = item.id;
    selectedCase.value = { ...item };
    filingForm.clearErrors('case_id');
}
function clearCase() { filingForm.case_id = ''; selectedCase.value = null; }

/* W-0936: a photo or a file with evidence or a brief. One file a filing. The server reads the kind from
   the bytes and checks the size again; the page says a problem before the upload starts. */
const attachment = ref(null);
const attachmentError = ref('');
const takesAttachment = computed(() => takesFile(composerType.value));
function pickAttachment(event) {
    const file = event.target.files?.[0] ?? null;
    event.target.value = ''; // the same file can be chosen again after it was removed
    const problem = fileProblem(file, props.composer.files?.max_bytes ?? 0);
    attachmentError.value = problem ? t('c_civic_courts.ff_problem_' + problem, { mb: Math.floor((props.composer.files?.max_bytes ?? 0) / 1048576) }) : '';
    attachment.value = problem ? null : file;
}
function removeAttachment() { attachment.value = null; attachmentError.value = ''; }
const attachmentSize = computed(() => { const p = sizeParts(attachment.value?.size ?? 0); return t('c_civic_courts.ff_' + p.key, { n: p.n }); });
watch(takesAttachment, (takes) => { if (!takes) removeAttachment(); });

const activeHint = computed(
    () => props.composer.types.find((ct) => ct.id === composerType.value)?.hint ?? '',
);

function submitFiling() {
    if (!props.can.file || filingBusy.value) return;
    if (!isNewCase.value && !filingForm.case_id) {
        filingForm.setError('case_id', t('c_institutions.advocate_console.choose_case', 'Choose the case this filing belongs to.'));
        return;
    }
    const options = {
        preserveScroll: true,
        onStart: () => { filingBusy.value = true; filingForm.clearErrors(); },
        onFinish: () => { filingBusy.value = false; },
        onError: errors => filingForm.setError(errors),
    };

    if (isNewCase.value) {
        /* F-ADV-001 — a new case on behalf of a client (a different endpoint:
           it OPENS a case, it does not append to one). */
        router.post(
            `/judiciaries/${props.advocate.judiciary.id}/cases`,
            {
                form_id: 'F-ADV-001',
                judiciary_id: props.advocate.judiciary.id,
                title: filingForm.title,
                statement_of_claim: filingForm.body,
                client: filingForm.client,
            },
            {
                ...options,
                onSuccess: () => filingForm.reset('title', 'body', 'client'),
            },
        );
        return;
    }

    /* F-ADV-002/003/004 — append to an existing case under the attach-window. */
    router.post(
        `/cases/${filingForm.case_id}/filings`,
        filingBody(composerType.value, filingForm.title, filingForm.body, attachment.value),
        {
            ...options,
            // A file is sent as a form with parts.
            forceFormData: !!attachment.value && takesAttachment.value,
            onSuccess: () => { filingForm.reset('title', 'body'); removeAttachment(); },
        },
    );
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_civic_courts.av_title')">
        <template #intro>{{ t('c_civic_courts.av_intro') }}</template>
        <template #actions>
            <a v-if="can.file" href="#new-filing" class="btn btn--primary">{{ t('c_institutions.advocate_console.new_filing_title', 'New filing') }}</a>
            <Link v-if="can.isRegistered && advocate?.judiciary?.href" :href="advocate.judiciary.href" class="btn btn--ghost">{{ t('c_civic_courts.dk_court_home') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_courts.av_about') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" role="alert">{{ constitutionError }}</Banner>

        <!-- ====================================== registration ============ -->
        <FrameCard v-if="can.isRegistered" :title="t('c_institutions.advocate_console.registration_status', 'Registration status')">
            <p class="cj-chips">
                <CivicChip tone="ok" icon="check">{{ t('c_institutions.advocate_console.registered_advocate', 'Registered advocate') }}</CivicChip>
            </p>
            <dl class="civ-facts frame-card-foot">
                <dt>{{ t('c_civic_courts.av_court') }}</dt>
                <dd>{{ advocate.judiciary.name }}</dd>
                <dt>{{ t('c_civic_courts.av_since') }}</dt>
                <dd>{{ fmtDate(advocate.granted_at) }}</dd>
                <dt>{{ t('c_civic_courts.av_as') }}</dt>
                <dd>{{ advocate.persona.name }}</dd>
                <template v-if="advocate.practice_scope">
                    <dt>{{ t('c_civic_courts.av_scope') }}</dt>
                    <dd>{{ advocate.practice_scope }}</dd>
                </template>
            </dl>
        </FrameCard>

        <template v-else>
            <!-- What registration needs, and whether the reader meets it. -->
            <FrameCard v-if="prerequisites" :title="t('c_institutions.advocate_console.before_register', 'Before you register')">
                <ul class="frame-list">
                    <li class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_civic_courts.av_need_residency') }}</span>
                            <span class="frame-row-s">
                                <template v-if="prerequisites.residency.met">{{ t('c_civic_courts.av_residency_met', { place: prerequisites.residency.name }) }}</template>
                                <template v-else>{{ t('c_institutions.advocate_console.residency_not_met', 'You need a confirmed residency first. Say where you live, and the courts of that place open to you.') }}</template>
                            </span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip :tone="prerequisites.residency.met ? 'ok' : 'warn'" :icon="prerequisites.residency.met ? 'check' : 'clock'">
                                {{ prerequisites.residency.met ? t('c_institutions.advocate_console.met', 'Met') : t('c_institutions.advocate_console.not_yet', 'Not yet') }}
                            </CivicChip>
                            <Link v-if="!prerequisites.residency.met" href="/civic/residency" class="btn btn--ghost btn--sm">{{ t('c_civic_courts.dk_residency_link') }}</Link>
                        </span>
                    </li>
                    <li class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_civic_courts.av_need_court') }}</span>
                            <span class="frame-row-s">
                                <template v-if="prerequisites.judiciary.met">{{ t('c_civic_courts.av_court_sits', { court: prerequisites.judiciary.court_name, place: prerequisites.judiciary.jurisdiction }) }}</template>
                                <template v-else-if="prerequisites.judiciary.court_name">{{ t('c_civic_courts.av_court_forming', { court: prerequisites.judiciary.court_name, place: prerequisites.judiciary.jurisdiction }) }}</template>
                                <template v-else>{{ t('c_civic_courts.av_no_court') }}</template>
                            </span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip :tone="prerequisites.judiciary.met ? 'ok' : 'warn'" :icon="prerequisites.judiciary.met ? 'check' : 'clock'">
                                {{ prerequisites.judiciary.met ? t('c_institutions.advocate_console.met', 'Met') : t('c_institutions.advocate_console.not_yet', 'Not yet') }}
                            </CivicChip>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <FormCard
                v-if="registrationForm && registerTargetId"
                :form="registrationForm"
                :inertia-form="regForm"
                :submit-label="t('c_institutions.advocate_console.register_submit', 'Register as an advocate')"
                @submit="submitRegistration"
            >
                <p class="cj-measure">{{ t('c_civic_courts.av_register_body') }}</p>
                <!-- The court of practice, only when more than one court is open to the reader. -->
                <Field
                    v-if="practiceOptions.length > 1"
                    :label="t('c_institutions.advocate_console.court_of_practice_label', 'Court of practice')"
                    :hint="t('c_civic_courts.av_practice_hint')"
                >
                    <template #control="{ id, describedBy }">
                        <select :id="id" v-model="regForm.judiciary_id" class="select" :aria-describedby="describedBy">
                            <option v-for="opt in practiceOptions" :key="opt.id" :value="opt.id" :disabled="!opt.operating">
                                {{ opt.court_name }} · {{ opt.jurisdiction }}<template v-if="!opt.operating"> · {{ t('c_civic_courts.av_not_seated') }}</template>
                            </option>
                        </select>
                    </template>
                </Field>
                <Field
                    :label="t('c_institutions.advocate_console.qualifications_label', 'Qualifications note (optional)')"
                    :hint="t('c_civic_courts.av_qualifications_hint')"
                    :error="regForm.errors.qualifications_note"
                >
                    <template #control="{ id, describedBy }">
                        <textarea :id="id" v-model="regForm.qualifications_note" class="field-input" rows="2" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <p class="cj-reason">{{ t('c_institutions.advocate_console.self_rep_note', 'Representing yourself never requires registration. This role exists so others can be competently represented, never as a gate on your own right to be heard.') }}</p>
            </FormCard>

            <FrameCard v-else :title="t('c_institutions.advocate_console.registration_status', 'Registration status')">
                <EmptyState icon="scale" :title="t('c_civic_courts.av_no_court_title')" :body="t('c_civic_courts.av_no_court_body')" />
            </FrameCard>
        </template>

        <!-- ================================================= your cases ==== -->
        <FrameCard :title="t('c_institutions.advocate_console.your_cases_title', 'Your cases')">
            <p class="civ-note">{{ t('c_institutions.advocate_console.your_cases_gloss', 'Cases you filed on behalf of clients, including completed cases. Browse by title or docket number.') }}</p>
            <form v-if="can.file" class="cj-search frame-card-foot" @submit.prevent="browseCases('roster')">
                <label>{{ t('c_institutions.advocate_console.search_by', 'Search by') }}<select v-model="directories.roster.by" class="select"><option value="title">{{ t('c_institutions.advocate_console.opt_title', 'Title') }}</option><option value="docket">{{ t('c_institutions.advocate_console.opt_docket', 'Docket number') }}</option></select></label>
                <label>{{ t('c_institutions.advocate_console.starts_with', 'Starts with') }}<input v-model="directories.roster.query" type="search" class="field-input" maxlength="160" /></label>
                <button type="submit" class="btn btn--ghost" :disabled="directories.roster.busy">{{ t('c_institutions.advocate_console.search_cases', 'Search cases') }}</button>
                <button v-if="case_pages.query" type="button" class="btn btn--ghost" :disabled="directories.roster.busy" @click="directories.roster.query = ''; browseCases('roster')">{{ t('c_institutions.advocate_console.all_my_cases', 'All my cases') }}</button>
            </form>
            <p v-if="directories.roster.error" role="alert">{{ directories.roster.error }}</p>
            <p role="status" class="civ-note">{{ directories.roster.busy ? t('c_institutions.advocate_console.loading_cases', 'Loading cases…') : '' }}</p>

            <ul v-if="myCases.length" class="frame-list" :aria-busy="directories.roster.busy">
                <li v-for="c in myCases" :key="c.id">
                    <Link :href="c.href" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ c.title }}</span>
                            <span class="frame-row-s"><span data-no-i18n>{{ c.docket_no }}</span> · {{ c.kind }} · {{ c.court }} · {{ c.panel }}</span>
                            <span v-if="c.next_action" class="frame-row-s">{{ c.next_action }}</span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip :tone="STATE_TONE[c.state_tone] ?? 'muted'" icon="file-text">{{ c.state }}</CivicChip>
                        </span>
                        <span class="civ-row-chev" aria-hidden="true">›</span>
                    </Link>
                </li>
            </ul>
            <EmptyState
                v-else
                icon="briefcase"
                :title="case_pages.query ? t('c_institutions.advocate_console.no_cases_match', 'No cases match this beginning. Try another title or docket number.') : t('c_civic_courts.av_no_cases')"
                :body="case_pages.query ? '' : t('c_institutions.advocate_console.no_cases', 'Cases you file on behalf of clients appear here.')"
            >
                <a v-if="can.file && !case_pages.query" href="#new-filing" class="btn btn--primary">{{ t('c_institutions.advocate_console.new_filing_title', 'New filing') }}</a>
            </EmptyState>
            <nav class="civ-actions frame-card-foot" :aria-label="t('c_institutions.advocate_console.case_pages_aria', 'Your case pages')">
                <button v-if="case_pages.previous" type="button" class="btn btn--ghost btn--sm" :disabled="directories.roster.busy" @click="browseCases('roster', case_pages.previous)">{{ t('c_institutions.advocate_console.previous_cases', 'Previous cases') }}</button>
                <button v-if="case_pages.next" type="button" class="btn btn--ghost btn--sm" :disabled="directories.roster.busy" @click="browseCases('roster', case_pages.next)">{{ t('c_institutions.advocate_console.more_cases', 'More cases') }}</button>
                <button v-if="case_pages.previous || directories.roster.error" type="button" class="btn btn--ghost btn--sm" :disabled="directories.roster.busy" @click="browseCases('roster', case_pages.first)">{{ t('c_institutions.advocate_console.first_page', 'First page') }}</button>
            </nav>
        </FrameCard>

        <!-- Lane GF5-B: file a first motion and evidence with a guide, or practise on a sample case. -->
        <FlowLaunchCards surface="judiciary.advocate" />

        <!-- ============================================= new filing ====== -->
        <FrameCard id="new-filing" :title="t('c_institutions.advocate_console.new_filing_title', 'New filing')">
            <form class="cj-form" novalidate @submit.prevent="submitFiling">
                <Field :label="t('c_institutions.advocate_console.filing_type_label', 'Filing type')" :error="filingForm.errors.form_id">
                    <template #control="{ id }">
                        <select :id="id" v-model="composerType" class="select">
                            <option v-for="ct in composer.types" :key="ct.id" :value="ct.id">{{ filingKind(ct.id, ct.label) }}</option>
                        </select>
                    </template>
                </Field>
                <p class="cj-reason">{{ filingKindBody(composerType) }}</p>

                <fieldset v-if="!isNewCase" class="av-picker">
                    <legend>{{ t('c_institutions.advocate_console.case_for_filing', 'Case for this filing') }}</legend>
                    <p class="cj-reason">{{ activeHint }}</p>
                    <div v-if="filingForm.case_id" class="selected-case">
                        <strong>{{ t('c_institutions.advocate_console.selected_label', 'Selected:') }} {{ selectedCaseLabel.title }}</strong>
                        <span data-no-i18n>{{ selectedCaseLabel.docket_no }}</span>
                        <Link :href="`/cases/${filingForm.case_id}`">{{ t('c_institutions.advocate_console.open_selected_case', 'Open selected case') }}</Link>
                        <button type="button" class="btn btn--ghost btn--sm" @click="clearCase">{{ t('c_institutions.advocate_console.change_case', 'Change case') }}</button>
                    </div>
                    <p v-if="filingForm.errors.case_id" role="alert">{{ filingForm.errors.case_id }}</p>
                    <div class="cj-search">
                        <label>{{ t('c_institutions.advocate_console.search_by', 'Search by') }}<select v-model="directories.composer.by" class="select"><option value="title">{{ t('c_institutions.advocate_console.opt_title', 'Title') }}</option><option value="docket">{{ t('c_institutions.advocate_console.opt_docket', 'Docket number') }}</option></select></label>
                        <label>{{ t('c_institutions.advocate_console.starts_with', 'Starts with') }}<input v-model="directories.composer.query" type="search" class="field-input" maxlength="160" @keydown.enter.prevent="browseCases('composer')" /></label>
                        <button type="button" class="btn btn--ghost" :disabled="directories.composer.busy || !can.file" @click="browseCases('composer')">{{ t('c_institutions.advocate_console.find_a_case', 'Find a case') }}</button>
                        <button v-if="composer_case_pages.query" type="button" class="btn btn--ghost" :disabled="directories.composer.busy" @click="directories.composer.query = ''; browseCases('composer')">{{ t('c_institutions.advocate_console.all_my_cases', 'All my cases') }}</button>
                    </div>
                    <p v-if="directories.composer.error" role="alert">{{ directories.composer.error }}</p>
                    <div :aria-busy="directories.composer.busy">
                        <p role="status" class="civ-note">{{ directories.composer.busy ? t('c_institutions.advocate_console.loading_filing_cases', 'Loading cases for this filing…') : (!composer_case_pages.loaded ? t('c_institutions.advocate_console.find_case_prompt', 'Find a case to select it for this filing.') : (!composer_cases.length ? t('c_institutions.advocate_console.no_matching_page', 'No matching cases on this page. Try another title or docket number.') : t('c_institutions.advocate_console.choose_case', 'Choose the case this filing belongs to.'))) }}</p>
                        <ul class="frame-list">
                            <li v-for="item in composer_cases" :key="item.id" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ item.title }}</span>
                                    <span class="frame-row-s"><span data-no-i18n>{{ item.docket_no }}</span> · {{ item.state }} · <Link :href="item.href">{{ t('c_institutions.advocate_console.open_case_short', 'Open case') }}</Link></span>
                                </span>
                                <span class="frame-row-end">
                                    <button type="button" class="btn btn--ghost btn--sm" :disabled="filingForm.case_id === item.id || directories.composer.busy" :aria-label="t('c_institutions.advocate_console.select_case_aria', { title: item.title, docket: item.docket_no, id: item.id })" @click="chooseCase(item)">{{ t('c_institutions.advocate_console.select_case', 'Select case') }}</button>
                                </span>
                            </li>
                        </ul>
                    </div>
                    <nav class="civ-actions" :aria-label="t('c_institutions.advocate_console.filing_choices_aria', 'Filing case choices')">
                        <button v-if="composer_case_pages.previous" type="button" class="btn btn--ghost btn--sm" :disabled="directories.composer.busy" @click="browseCases('composer', composer_case_pages.previous)">{{ t('c_institutions.advocate_console.previous_choices', 'Previous choices') }}</button>
                        <button v-if="composer_case_pages.next" type="button" class="btn btn--ghost btn--sm" :disabled="directories.composer.busy" @click="browseCases('composer', composer_case_pages.next)">{{ t('c_institutions.advocate_console.more_choices', 'More choices') }}</button>
                        <button v-if="composer_case_pages.previous || directories.composer.error" type="button" class="btn btn--ghost btn--sm" :disabled="directories.composer.busy" @click="browseCases('composer', composer_case_pages.first)">{{ t('c_institutions.advocate_console.first_page', 'First page') }}</button>
                    </nav>
                </fieldset>

                <Field v-if="isNewCase" :label="t('c_institutions.advocate_console.client_label', 'Client')" :hint="t('c_institutions.advocate_console.client_hint', 'Your client retains you; the retainer is recorded with the filing.')" :error="filingForm.errors.client">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="filingForm.client" class="field-input" type="text" :placeholder="t('c_institutions.advocate_console.client_placeholder', 'Who you are filing for')" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_institutions.advocate_console.title_label', 'Title')" :error="filingForm.errors.title">
                    <template #control="{ id }">
                        <input :id="id" v-model="filingForm.title" class="field-input" type="text" :placeholder="t('c_institutions.advocate_console.title_placeholder', 'A short label for this filing')" />
                    </template>
                </Field>
                <Field :label="t('c_institutions.advocate_console.summary_label', 'Summary')" :error="filingForm.errors.body">
                    <template #control="{ id }">
                        <textarea :id="id" v-model="filingForm.body" class="field-input" rows="5" :placeholder="t('c_institutions.advocate_console.summary_placeholder', 'What this filing asks the court to do')" />
                    </template>
                </Field>

                <!-- W-0936: a photo from the camera of a phone, or a file, with evidence or a brief. -->
                <fieldset v-if="takesAttachment" class="av-picker av-file">
                    <legend>{{ t('c_civic_courts.ff_legend') }}</legend>
                    <p class="cj-reason">{{ t('c_civic_courts.ff_hint', { mb: Math.floor((composer.files?.max_bytes ?? 0) / 1048576) }) }}</p>
                    <div v-if="attachment" class="selected-case" role="status">
                        <strong>{{ t('c_civic_courts.ff_chosen', { name: attachment.name }) }}</strong>
                        <span>{{ attachmentSize }}</span>
                        <button type="button" class="btn btn--ghost btn--sm" @click="removeAttachment">{{ t('c_civic_courts.ff_remove') }}</button>
                    </div>
                    <div v-else class="av-file-fields">
                        <label class="av-file-field">
                            <span>{{ t('c_civic_courts.ff_take_photo') }}</span>
                            <input type="file" class="field-input" :accept="PHOTO_ACCEPT" capture="environment" :disabled="!can.file || filingBusy" @change="pickAttachment" />
                        </label>
                        <label class="av-file-field">
                            <span>{{ t('c_civic_courts.ff_choose_file') }}</span>
                            <input type="file" class="field-input" :accept="FILE_ACCEPT" :disabled="!can.file || filingBusy" @change="pickAttachment" />
                        </label>
                    </div>
                    <p v-if="attachmentError || filingForm.errors.attachment" role="alert">{{ attachmentError || filingForm.errors.attachment }}</p>
                </fieldset>

                <div class="civ-actions">
                    <button type="submit" class="btn btn--primary" :disabled="!can.file || filingBusy">
                        {{ filingBusy ? t('c_institutions.advocate_console.submitting', 'Submitting…') : t('c_institutions.advocate_console.submit_docket', 'Submit to the docket') }}
                    </button>
                </div>
                <p v-if="!can.file" class="cj-reason" role="status">{{ t('c_civic_courts.av_who_files') }}</p>
            </form>
        </FrameCard>

        <!-- =========================================== filing history ==== -->
        <FrameCard :title="t('c_institutions.advocate_console.filing_history_title', 'Filing history')">
            <ul v-if="filings.length" class="frame-list">
                <li v-for="g in filings" :key="g.seq" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ filingKind(g.form, g.text) }}</span>
                        <span class="frame-row-s">
                            {{ g.text }}
                            <template v-if="g.case"> · <Link :href="g.case.href">{{ g.case.title }}</Link></template>
                        </span>
                        <span class="frame-row-s">{{ fmtDate(g.when) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip tone="ok" icon="check">{{ t('c_civic_courts.av_docketed') }}</CivicChip>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="file-text" :title="t('c_civic_courts.av_no_filings')" :body="t('c_civic_courts.av_no_filings_body')" />
            <HistoryPager :pages="filing_pages" :only="['filings', 'filing_pages']" :first="filing_pages.first" cursor-key="filings_cursor" :label="t('c_institutions.advocate_console.filing_history_pager', 'Advocate filing history pages')" />
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.av-picker { min-inline-size: 0; border: 0; padding: 0; margin: 0; display: flex; flex-direction: column; gap: var(--space-3); }
.av-picker > legend { font-weight: 600; padding: 0; margin-block-end: var(--space-2); }
.selected-case { display: flex; flex-direction: column; gap: var(--space-1); padding: var(--space-3); border-radius: var(--radius-md); background: var(--gov-surface); overflow-wrap: anywhere; }
.selected-case .btn { align-self: flex-start; }
.av-file-fields { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); }
.av-file-field { display: flex; flex-direction: column; gap: var(--space-1); min-inline-size: 0; }
.av-file-field input { min-block-size: var(--target-min, 2.75rem); max-inline-size: 100%; }
</style>
