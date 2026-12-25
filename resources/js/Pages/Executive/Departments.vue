<script setup>
/**
 * Executive/Departments — the departments of one executive, in the one frame (lane R4c).
 *
 * The department list (DepartmentCard), the way to create one (an ordinary
 * legislative act: the button opens the pre-targeted bill), the governor
 * nominations in progress (a step line each: nominated, consent vote, seated,
 * with the chamber's consent tally on demand), how a governor is removed,
 * and the civil officers with the end date of each 10-year term.
 *
 * Pure renderer: every consent number is an engine snapshot off the
 * chamber_votes row (ChamberVotePresenter); nothing here recomputes a
 * threshold. Everyone reads this page; filing happens in the legislature
 * and on a department's own page.
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Banner from '@/Components/Ui/Banner.vue';
import DepartmentCard from '@/Components/Executive/DepartmentCard.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import { listText } from '@/lib/listText.js';
import '../../../css/cga/community-courts.css';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const localeFmt = useLocaleFormat();

const props = defineProps({
    surface: { type: Object, required: true },
    /** { id, type, status, jurisdiction:{name}, ... } */
    executive: { type: Object, required: true },
    departments: { type: Array, default: () => [] },
    /** The department lifecycle legend (read on each department's own page). */
    machine: { type: Array, default: () => [] },
    /** [{ nominee:{name}, department:{name,href}, stepper:[{state}], consent:{scheduled,outcome,vote,chamber_href}|null }] */
    pipeline: { type: Array, default: () => [] },
    /** [{ name, department, role_label, term:{ends_on} }] */
    civilOfficers: { type: Array, default: () => [] },
    createDeepLink: { type: String, required: true },
    can: { type: Object, default: () => ({ nominate: false }) },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

/** The kinds the constitution names, the honest starting menu for the empty state. */
const CONSTITUTIONAL_KINDS = ['Chief Executive', 'Treasury', 'Defense', 'State', 'Justice'];

/* A governor's path: nominated, the chamber's consent vote, seated. The server
   sends each step's state; the words are the page's own. */
const govSteps = computed(() => [
    { key: '0', label: t('c_civic_courts.dp_step_nominated') },
    { key: '1', label: t('c_civic_courts.dp_step_consent') },
    { key: '2', label: t('c_civic_courts.dp_step_seated') },
]);
function stepNow(stepper) {
    const list = stepper ?? [];
    const active = list.findIndex((s) => s.state === 'active');
    if (active >= 0) return String(active);
    const pending = list.findIndex((s) => s.state === 'pending');
    return pending >= 0 ? String(pending) : null;
}
const allDone = (stepper) => (stepper ?? []).length > 0 && stepper.every((s) => s.state === 'done');

function consentSummary(consent) {
    const tally = consent?.vote;
    if (!tally) return '';
    return t('c_institutions.departments.consent_summary', { yes: tally.tallies?.yes ?? 0, serving: tally.serving });
}
function consentChip(consent) {
    if (consent.scheduled) return { tone: 'info', icon: 'clock', text: t('c_civic_courts.dp_consent_open') };
    if (consent.outcome === 'adopted') return { tone: 'ok', icon: 'check', text: t('c_civic_courts.dp_consent_given') };
    if (consent.outcome) return { tone: 'bad', icon: 'x', text: t('c_civic_courts.dp_consent_refused') };
    return { tone: 'muted', icon: 'minus', text: t('c_civic_courts.dp_consent_waiting') };
}

function longDate(value) {
    if (!value) return '';
    try { return localeFmt.date(new Date(value), { dateStyle: 'long' }); } catch { return value; }
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_institutions.departments.page_title', { name: executive.jurisdiction.name })">
        <template #intro>{{ t('c_civic_courts.dp_intro') }}</template>
        <template #actions>
            <Link :href="createDeepLink" class="btn btn--primary">{{ t('c_civic_courts.dp_propose') }}</Link>
            <Link :href="`/executives/${executive.id}`" class="btn btn--ghost">{{ t('c_civic_courts.ex_home') }}</Link>
            <Link :href="`/executives/${executive.id}/actions`" class="btn btn--ghost">{{ t('c_civic_frame.ex_orders') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_institutions.departments.intro', 'Departments are created by legislative act, chartered for a specific function, and run by an appointed Board of Governors under executive oversight. Workers get board seats here exactly as they do in private organizations (co-determination): the first worker-elected seat arrives at 100 workers.') }}</p>
            <p>{{ t('c_civic_courts.dp_about_terms') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" role="alert">{{ constitutionError }}</Banner>

        <!-- ============================================ the departments == -->
        <FrameCard :title="t('c_civic_courts.dp_list_title')">
            <div v-if="departments.length" class="frame-grid">
                <DepartmentCard v-for="dep in departments" :key="dep.id" :department="dep" />
            </div>
            <EmptyState
                v-else
                icon="building"
                :title="t('c_civic_frame.ex_no_departments')"
                :body="t('c_civic_courts.dp_empty_body', { kinds: listText(CONSTITUTIONAL_KINDS) })"
            >
                <Link :href="createDeepLink" class="btn btn--secondary btn--sm">{{ t('c_civic_courts.dp_propose') }}</Link>
            </EmptyState>
        </FrameCard>

        <!-- ============================================ create =========== -->
        <FrameCard :title="t('c_institutions.departments.create_title', 'Create a department')">
            <p class="cj-measure">{{ t('c_civic_courts.dp_create_body') }}</p>
            <div class="civ-actions frame-card-foot">
                <Link :href="createDeepLink" class="btn btn--secondary btn--sm">{{ t('c_civic_courts.dp_propose') }}</Link>
            </div>
        </FrameCard>

        <!-- ============================================ governors ======== -->
        <FrameCard :title="t('c_civic_courts.dp_pipeline_title')">
            <p class="civ-note">{{ t('c_civic_courts.dp_pipeline_note') }}</p>
            <ul v-if="pipeline.length" class="frame-list frame-card-foot">
                <li v-for="(row, i) in pipeline" :key="i" class="cj-block">
                    <div class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.nominee.name }}</span>
                            <span class="frame-row-s"><Link :href="row.department.href">{{ row.department.name }}</Link></span>
                        </span>
                        <span v-if="row.consent" class="frame-row-end">
                            <CivicChip :tone="consentChip(row.consent).tone" :icon="consentChip(row.consent).icon">{{ consentChip(row.consent).text }}</CivicChip>
                        </span>
                    </div>
                    <CivicSteps :steps="govSteps" :current="stepNow(row.stepper)" :finished="allDone(row.stepper)" :label="t('c_civic_courts.dp_steps_label', { name: row.nominee.name })" />
                    <details v-if="row.consent && row.consent.vote" class="cj-more">
                        <summary>{{ t('c_civic_courts.dp_tally_open', { summary: consentSummary(row.consent) }) }}</summary>
                        <VoteTally v-bind="row.consent.vote" :basis="t('c_civic_courts.dp_tally_basis')" />
                        <p v-if="row.consent.chamber_href" class="civ-actions">
                            <Link :href="row.consent.chamber_href" class="btn btn--ghost btn--sm">{{ t('c_civic_courts.dp_vote_in_chamber') }}</Link>
                        </p>
                    </details>
                    <p v-if="row.consent && !row.consent.scheduled && row.consent.outcome && row.consent.outcome !== 'adopted'" class="civ-note">{{ t('c_civic_courts.dp_renominate') }}</p>
                </li>
            </ul>
            <EmptyState v-else icon="users" :title="t('c_civic_courts.dp_no_nominations')" :body="t('c_civic_courts.dp_no_nominations_body')" />
        </FrameCard>

        <!-- ============================================ removal ========== -->
        <FrameCard :title="t('c_institutions.departments.removal_title', 'Removing a governor')">
            <p class="cj-measure">{{ t('c_civic_courts.dp_removal_body') }}</p>
        </FrameCard>

        <!-- ============================================ civil officers === -->
        <FrameCard :title="t('c_civic_courts.dp_civil_title')">
            <p class="civ-note">{{ t('c_civic_courts.dp_civil_note') }}</p>
            <ul v-if="civilOfficers.length" class="frame-list frame-card-foot" :aria-label="t('c_civic_courts.dp_civil_title')">
                <li v-for="row in civilOfficers" :key="row.name + row.department" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.name }}</span>
                        <span class="frame-row-s">{{ row.role_label }} · {{ row.department }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip v-if="row.term?.ends_on" tone="muted" icon="clock">{{ t('c_civic_courts.term_ends_on', { date: longDate(row.term.ends_on) }) }}</CivicChip>
                        <CivicChip v-else tone="muted" icon="minus">{{ t('c_civic_courts.term_end_unset') }}</CivicChip>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="users" :title="t('c_civic_courts.dp_no_civil')" :body="t('c_civic_courts.dp_no_civil_body')" />
        </FrameCard>
    </CivicPage>
</template>
