<script setup>
/**
 * Judiciary/CaseDocket — the public docket of one court, in the one frame (lane R4c).
 *
 * Open cases by kind, a kind filter and a search over the case rows (each row
 * opens the case, or the challenge page for a constitutional case), the path
 * every case takes as one step line, and the filing form (a claimed scale and
 * a claimed severity: the court reclassifies severity when it accepts the
 * case, so the panel size follows the court, not the filer).
 *
 * In the chain view (/judiciary/docket) the rows span every court in the
 * reader's places; that view is read-only and links to each court to file.
 *
 * Everyone reads the docket. Filing is open to a resident of a place this court
 * serves (`can.fileCase`), and the engine has the last word. Every panel summary
 * and severity is a server row snapshot; this page computes nothing.
 */
import { computed, ref } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Field from '@/Components/Ui/Field.vue';
import { caseWords } from '@/Components/Judiciary/caseWords.js';
import '../../../css/cga/community-courts.css';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const words = caseWords(t);

const props = defineProps({
    surface: { type: Object, required: true },
    /** { id, name, jurisdiction, home_href, challenges_href }. */
    judiciary: { type: Object, required: true },
    /** { open, by_kind:{ constitutional, civil, criminal, administrative } }. */
    stats: { type: Object, default: () => ({ open: 0, by_kind: {} }) },
    /** Docket rows (server-shaped) — see DocketController::caseRows. */
    cases: { type: Array, default: () => [] },
    /** Case lifecycle legend (PHP-owned). */
    machine: { type: Array, default: () => [] },
    /** { kinds:[…4] } — the filter chip labels. */
    filters: { type: Object, default: () => ({ kinds: [] }) },
    /** { kinds:[{value,label}], scales:[{value,label}], severities:[{value,label}] }. */
    filingForm: { type: Object, default: () => ({ kinds: [], scales: [], severities: [] }) },
    isAssociated: { type: Boolean, default: false },
    can: { type: Object, default: () => ({ fileCase: false }) },
    /* Lane court-paths: the plain sentence a dissolved court shows, or null. */
    closedNotice: { type: String, default: null },
    /** Whole-chain view (/judiciary/docket): read-only; filing happens on one court. */
    aggregate: { type: Boolean, default: false },
    /** The courts in the chain, for drill-in in the chain view: [{ id, name, href }]. */
    courts: { type: Array, default: () => [] },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);
const surfaceForm = (id) => props.surface.forms.find((f) => f.id === id) ?? null;

/* ------------------------------------------------------- filters ------- */
const activeKinds = ref(new Set());
const search = ref('');

function toggleKind(kind) {
    const next = new Set(activeKinds.value);
    if (next.has(kind)) next.delete(kind);
    else next.add(kind);
    activeKinds.value = next;
}
function clearFilters() {
    activeKinds.value = new Set();
    search.value = '';
}
const filtering = computed(() => activeKinds.value.size > 0 || search.value !== '');

const shownCases = computed(() =>
    props.cases.filter((c) => {
        if (activeKinds.value.size && !activeKinds.value.has(c.kind)) return false;
        if (search.value) {
            const q = search.value.toLowerCase();
            if (!`${c.title} ${c.docket_no}`.toLowerCase().includes(q)) return false;
        }
        return true;
    }),
);

const statRows = computed(() => [
    { key: 'open', n: props.stats.open ?? 0, label: t('c_institutions.case_docket.stat_open', 'open') },
    { key: 'constitutional', n: props.stats.by_kind?.constitutional ?? 0, label: t('c_institutions.case_docket.stat_constitutional', 'constitutional') },
    { key: 'civil', n: props.stats.by_kind?.civil ?? 0, label: t('c_institutions.case_docket.stat_civil', 'civil') },
    { key: 'criminal', n: props.stats.by_kind?.criminal ?? 0, label: t('c_institutions.case_docket.stat_criminal', 'criminal') },
    { key: 'administrative', n: props.stats.by_kind?.administrative ?? 0, label: t('c_institutions.case_docket.stat_administrative', 'administrative') },
]);

/* The general path of a case, filing to appeal. */
const pathSteps = computed(() => words.path());

/* -------------------------------------------------------- filing ------- */
const filing = useForm({
    kind: props.filingForm.kinds?.[0]?.value ?? 'civil',
    jurisdiction_id: props.filingForm.scales?.[0]?.value ?? '',
    claimed_severity: props.filingForm.severities?.[0]?.value ?? 'minor',
    title: '',
    statement_of_claim: '',
});

function submitFiling() {
    filing.post(`/judiciaries/${props.judiciary.id}/cases`, {
        preserveScroll: true,
        onSuccess: () => filing.reset('title', 'statement_of_claim'),
    });
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_institutions.case_docket.page_title', { name: judiciary.name })">
        <template #intro>
            <template v-if="aggregate">{{ t('c_civic_courts.dk_intro_chain') }}</template>
            <template v-else>{{ t('c_civic_courts.dk_intro') }}</template>
        </template>
        <template #actions>
            <a v-if="!aggregate && surfaceForm('F-IND-017') && isAssociated" href="#file-case" class="btn btn--primary">{{ t('c_civic_courts.dk_file') }}</a>
            <Link v-if="!aggregate" :href="judiciary.home_href" class="btn btn--ghost">{{ t('c_civic_courts.dk_court_home') }}</Link>
            <Link :href="judiciary.challenges_href" class="btn btn--ghost">{{ t('c_civic_courts.dk_challenges') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_courts.dk_about') }}</p>
        </template>

        <Banner v-if="constitutionError" tone="emergency" role="alert" :title="t('c_institutions.case_docket.not_accepted_title', 'The filing was not accepted.')">
            {{ constitutionError }}
        </Banner>
        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <!-- Lane court-paths: a dissolved court takes no new cases. -->
        <Banner v-if="closedNotice" tone="warning" role="status">{{ closedNotice }}</Banner>

        <!-- ==================================== the chain's courts ======= -->
        <FrameCard v-if="aggregate" :title="t('c_institutions.case_docket.your_courts_title', 'Your courts')">
            <template v-if="courts.length">
                <p class="civ-note">{{ t('c_civic_courts.dk_courts_span') }}</p>
                <ul class="frame-list frame-card-foot">
                    <li v-for="court in courts" :key="court.id">
                        <Link :href="court.href" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ court.name }}</span></span>
                            <span class="civ-row-chev" aria-hidden="true">›</span>
                        </Link>
                    </li>
                </ul>
            </template>
            <EmptyState v-else icon="scale" :title="t('c_civic_courts.dk_no_courts')" :body="t('c_civic_courts.dk_no_courts_body')" />
        </FrameCard>

        <!-- ============================================ open cases ======= -->
        <FrameCard :title="t('c_institutions.case_docket.open_cases_title', 'Open cases')">
            <dl class="civ-stats">
                <div v-for="s in statRows" :key="s.key">
                    <dt>{{ s.label }}</dt>
                    <dd>{{ s.n }}</dd>
                </div>
            </dl>
            <p class="civ-note frame-card-foot">{{ t('c_civic_courts.cd_panel_rule') }}</p>
        </FrameCard>

        <!-- ============================================ the docket ======= -->
        <FrameCard :title="t('c_institutions.case_docket.docket_title', 'Cases on this docket')">
            <div class="cj-search" role="search" :aria-label="t('c_institutions.case_docket.filter_cases', 'Filter cases')">
                <div class="cj-chips" role="group" :aria-label="t('c_institutions.case_docket.kind_eyebrow', 'Kind')">
                    <button
                        v-for="kind in filters.kinds"
                        :key="kind"
                        type="button"
                        class="frame-chip"
                        :aria-pressed="activeKinds.has(kind) ? 'true' : 'false'"
                        @click="toggleKind(kind)"
                    >
                        <span v-if="activeKinds.has(kind)" aria-hidden="true">✓ </span>{{ kind }}
                    </button>
                </div>
                <label class="cj-search-field">
                    <span class="visually-hidden">{{ t('c_institutions.case_docket.search_cases', 'Search cases') }}</span>
                    <input v-model="search" type="search" class="field-input" :placeholder="t('c_institutions.case_docket.search_cases', 'Search cases')" />
                </label>
                <button v-if="filtering" type="button" class="btn btn--ghost btn--sm" @click="clearFilters">{{ t('c_institutions.case_docket.clear_filters', 'Clear filters') }}</button>
            </div>
            <p class="civ-note" role="status">{{ t('c_institutions.case_docket.cases_shown', { shown: shownCases.length, total: cases.length }) }}</p>

            <ul v-if="shownCases.length" class="frame-list frame-card-foot" :aria-label="t('c_institutions.case_docket.docket_caption', 'Open cases with kind, court, panel, severity, and state')">
                <li v-for="row in shownCases" :key="row.id">
                    <Link :href="row.href" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.title }}</span>
                            <span class="frame-row-s"><span data-no-i18n>{{ row.docket_no }}</span> · {{ row.kind }} · {{ row.court.name }}</span>
                            <span class="frame-row-s">{{ row.panel.summary }} · {{ row.severity }}</span>
                            <span v-if="row.double_jeopardy_note" class="frame-row-s">{{ row.double_jeopardy_note }}</span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip :tone="words.state(row.state).tone" :icon="words.state(row.state).icon">{{ words.state(row.state).text }}</CivicChip>
                        </span>
                        <span class="civ-row-chev" aria-hidden="true">›</span>
                    </Link>
                </li>
            </ul>
            <EmptyState v-else-if="cases.length" icon="search" :title="t('c_institutions.case_docket.no_match', 'No cases match the current filters.')">
                <button type="button" class="btn btn--ghost" @click="clearFilters">{{ t('c_institutions.case_docket.clear_filters', 'Clear filters') }}</button>
            </EmptyState>
            <EmptyState v-else icon="scale" :title="t('c_civic_courts.dk_no_cases')" :body="aggregate ? t('c_civic_courts.dk_no_cases_chain') : t('c_civic_courts.dk_no_cases_body')">
                <a v-if="!aggregate && surfaceForm('F-IND-017') && isAssociated" href="#file-case" class="btn btn--primary">{{ t('c_civic_courts.dk_file') }}</a>
            </EmptyState>
        </FrameCard>

        <!-- ============================================ the path ========= -->
        <FrameCard :title="t('c_civic_courts.dk_path_title')">
            <CivicSteps :steps="pathSteps" :current="null" :label="t('c_civic_courts.dk_path_title')" />
            <p class="civ-note frame-card-foot cj-measure">{{ t('c_civic_courts.dk_path_note') }}</p>
        </FrameCard>

        <!-- ============================================ file a case ====== -->
        <div v-if="!aggregate && surfaceForm('F-IND-017') && isAssociated" id="file-case">
            <FormCard
                :form="surfaceForm('F-IND-017')"
                :inertia-form="filing"
                :disabled="!can.fileCase"
                :submit-label="t('c_institutions.case_docket.submit_filing', 'Submit filing')"
                @submit="submitFiling"
            >
                <p class="cj-measure">{{ t('c_civic_courts.dk_filing_intro') }}</p>
                <p v-if="!can.fileCase" class="cj-reason" role="status">{{ t('c_civic_courts.dk_who_files') }}</p>
                <div class="cj-form-row">
                    <Field :label="t('c_institutions.case_docket.case_kind_label', 'Case kind')" :error="filing.errors.kind">
                        <template #control="{ id, describedBy }">
                            <select :id="id" v-model="filing.kind" class="select" :aria-describedby="describedBy">
                                <option v-for="k in filingForm.kinds" :key="k.value" :value="k.value">{{ k.label }}</option>
                            </select>
                        </template>
                    </Field>
                    <Field :label="t('c_civic_courts.dk_scale_label')" :hint="t('c_institutions.case_docket.claimed_scale_hint', 'The jurisdiction whose law the case arises under.')" :error="filing.errors.jurisdiction_id">
                        <template #control="{ id, describedBy }">
                            <select :id="id" v-model="filing.jurisdiction_id" class="select" :aria-describedby="describedBy">
                                <option v-for="s in filingForm.scales" :key="s.value" :value="s.value">{{ s.label }}</option>
                            </select>
                        </template>
                    </Field>
                    <Field :label="t('c_civic_courts.dk_severity_label')" :hint="t('c_civic_courts.dk_severity_hint')" :error="filing.errors.claimed_severity">
                        <template #control="{ id, describedBy }">
                            <select :id="id" v-model="filing.claimed_severity" class="select" :aria-describedby="describedBy">
                                <option v-for="s in filingForm.severities" :key="s.value" :value="s.value">{{ s.label }}</option>
                            </select>
                        </template>
                    </Field>
                </div>
                <Field :label="t('c_institutions.case_docket.case_title_label', 'Case title')" :error="filing.errors.title">
                    <template #control="{ id, invalid, describedBy }">
                        <input :id="id" v-model="filing.title" class="field-input" :placeholder="t('c_institutions.case_docket.case_title_placeholder', 'e.g. Okafor v. Crown Ridge LLC')" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_institutions.case_docket.claim_label', 'Statement of claim')" :error="filing.errors.statement_of_claim">
                    <template #control="{ id, describedBy }">
                        <textarea :id="id" v-model="filing.statement_of_claim" class="field-input" rows="5" :placeholder="t('c_institutions.case_docket.claim_placeholder', 'What happened, and what remedy you seek')" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <p class="cj-reason">{{ t('c_civic_courts.dk_after_filing') }}</p>
            </FormCard>
            <FlowLaunchCards surface="judiciary.docket.file" :subject="'judiciary:' + judiciary.id" :level="3" />
        </div>

        <!-- A reader who does not live here: read the docket, confirm residency to file. -->
        <FrameCard v-else-if="!aggregate && !isAssociated" :title="t('c_institutions.case_docket.file_case_title', 'File a case')">
            <EmptyState icon="map-pin" :title="t('c_institutions.case_docket.confirm_residency_title', 'Confirm residency to file.')" :body="t('c_civic_courts.dk_residency_body')">
                <Link href="/civic/residency" class="btn btn--primary">{{ t('c_civic_courts.dk_residency_link') }}</Link>
            </EmptyState>
        </FrameCard>

        <!-- ============================================ other doors ====== -->
        <FrameCard :title="t('c_institutions.case_docket.other_ways_title', 'Other ways cases arrive')">
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_civic_courts.dk_door_challenge') }}</span>
                        <span class="frame-row-s">{{ t('c_civic_courts.dk_door_challenge_body') }}</span>
                    </span>
                    <span class="frame-row-end"><Link :href="judiciary.challenges_href" class="btn btn--ghost btn--sm">{{ t('c_civic_courts.dk_challenges') }}</Link></span>
                </li>
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_civic_courts.dk_door_advocate') }}</span>
                        <span class="frame-row-s">{{ t('c_civic_courts.dk_door_advocate_body') }}</span>
                    </span>
                    <span class="frame-row-end"><Link href="/judiciary/advocate" class="btn btn--ghost btn--sm">{{ t('c_civic_courts.dk_advocates') }}</Link></span>
                </li>
            </ul>
            <p class="civ-note frame-card-foot cj-measure">{{ t('c_civic_courts.dk_conflict') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.cj-search-field { flex: 1 1 12rem; min-inline-size: 0; }
.cj-search-field .field-input { inline-size: 100%; }
</style>
