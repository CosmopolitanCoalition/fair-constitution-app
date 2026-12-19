<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Legislature/Chamber — FE-C2 (PHASE_C_DESIGN_frontend.md §B.1; surface
 * legislature/legislature-home).
 *
 * Stat row (peg-quorum glosses) · the circular SeatMap (real members,
 * vacancy dots, Speaker gold; bicameral kind legend) · roster DataTable ·
 * term-lockstep + vacancy cards · the WF-LEG-01 first-sessions checklist
 * driven by REAL rows. Mode is data-driven: bicameral (San Marino) /
 * unicameral (Montegiardino) / forming empty state (Earth).
 *
 * Every number on this page is server-resolved — quorum/supermajority
 * stats come from the controller's PROTECTED-function resolution; vote
 * meters live on other surfaces and render engine snapshots there.
 */
import { computed, ref } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import LegislatureWorkspaceNav from '@/Components/Legislature/LegislatureWorkspaceNav.vue';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { civicWords } from '@/Components/Community/civicWords.js';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import OrgChip from '@/Components/Ui/OrgChip.vue';
import SeatMap from '@/Components/Legislature/SeatMap.vue';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    workspace: { type: Object, default: null },
    /** §B.1 legislature block; null = resolver empty state. */
    legislature: { type: Object, default: null },
    members: { type: Array, default: () => [] },
    vacancies: { type: Array, default: () => [] },
    firstSessions: { type: Array, default: () => [] },
    mapperHref: { type: String, default: '/legislatures' },
    can: { type: Object, default: () => ({ takeOath: false, oathMemberId: null, isMember: false }) },
    empty: { type: Object, default: null },
});

const page = usePage();
const { t } = useI18n();
const text = key => t('c_legislature_workspace.' + key);
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const forming = computed(() => props.legislature !== null && props.legislature.status !== 'active');
const bicameral = computed(() => props.legislature?.mode === 'bicameral');
const highlightId = ref(null);
const words = civicWords(t);
/* A member's state in words; the server's own note (already in words) goes beside it. */
const MEMBER = {
    seated: () => t('c_civic_frame.mem_seated'),
    elected: () => t('c_civic_frame.mem_elected'),
    vacant: () => t('c_civic_frame.mem_vacant'),
};
const memberWord = (s) => (Object.prototype.hasOwnProperty.call(MEMBER, s) ? MEMBER[s]() : t('c_civic_frame.stage_unknown'));

const serving = computed(() => props.members.filter((m) => !m.vacant));

function fmtDate(iso) {
    if (!iso) return noneWord();
    try {
        return localeFmt.date(new Date(iso));
    } catch {
        return iso;
    }
}

/* ----------------------------------------------------------- oath ------ */
const swearing = ref(false);
function takeOath() {
    if (!props.can.oathMemberId) return;
    swearing.value = true;
    router.post(`/members/${props.can.oathMemberId}/oath`, {}, {
        preserveScroll: true,
        onFinish: () => {
            swearing.value = false;
        },
    });
}

/* ------------------------------------------- first-sessions actions ---- */
function stepBadge(step) {
    if (step.done_at) return { tone: 'ok', icon: 'check', text: t('c_legislature_workspace.chamber_page.step_done', 'Done') };
    return { tone: 'muted', icon: 'clock', text: t('c_legislature_workspace.chamber_page.step_pending', 'Pending') };
}
</script>

<template>
    <CivicPage
        :surface="surface"
        :title="legislature ? t('c_legislature_workspace.chamber_page.title', { name: legislature.name }, 'Chamber: {name}') : t('c_legislature_workspace.chamber_page.title_empty', 'Chamber')"
    >
        <template #intro>{{ t('c_civic_frame.ch_intro') }}</template>
        <template v-if="legislature" #actions>
            <Link :href="'/rooms/chamber/' + legislature.id" class="btn btn--primary">{{ t('c_rooms.open_chamber', 'Enter live chamber') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_legislature_workspace.chamber_page.about', 'The chamber is circular. There is no head of the room; the Speaker presides from among equals and votes only to break ties (Art. II §3). Seat-map seniority and the roster\'s normalized vote share are display of certified records.') }}</p>
            <p>{{ t('c_civic_frame.ch_share_note') }}</p>
        </template>

        <LegislatureWorkspaceNav v-if="workspace" :workspace="workspace" active="chamber" />

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency">{{ constitutionError }}</Banner>

        <!-- ================================== resolver empty state ====== -->
        <EmptyState v-if="!legislature" icon="landmark"
                    :title="t('c_legislature_workspace.chamber_page.no_active', 'No active legislature')"
                    :body="t('c_civic_frame.ch_none_body')">
            <Link href="/legislatures" class="btn btn--ghost btn--sm">{{ t('c_civic_frame.ch_browse') }}</Link>
        </EmptyState>

        <template v-else>
            <!-- ========================================== numbers ======= -->
            <FrameCard :title="text('thresholds')">
                <dl class="civ-stats">
                    <div><dt>{{ t('c_legislature_workspace.chamber_page.seats', 'seats') }}</dt><dd>{{ legislature.seats }}</dd></div>
                    <div><dt>{{ t('c_legislature_workspace.chamber_page.serving', 'serving') }}</dt><dd>{{ legislature.serving }}</dd></div>
                    <div><dt>{{ text('quorum') }}</dt><dd>{{ legislature.quorum ?? noneWord() }}</dd></div>
                    <div><dt>{{ text('supermajority') }}</dt><dd>{{ legislature.supermajority ?? noneWord() }}</dd></div>
                    <template v-if="bicameral && legislature.by_kind">
                        <div><dt>{{ t('c_civic_frame.ch_district_seats') }}</dt><dd>{{ legislature.by_kind.type_a.serving }}/{{ legislature.by_kind.type_a.seats }}</dd></div>
                        <div><dt>{{ t('c_civic_frame.ch_panel_seats') }}</dt><dd>{{ legislature.by_kind.type_b.serving }}/{{ legislature.by_kind.type_b.seats }}</dd></div>
                    </template>
                </dl>
                <p class="civ-note frame-card-foot">{{ text('threshold_note') }}</p>
            </FrameCard>

            <!-- ===================================== forming state ====== -->
            <EmptyState v-if="forming && !members.length" icon="users"
                        :title="t('c_civic_frame.ch_forming_title')"
                        :body="t('c_legislature_workspace.chamber_page.forming_body', 'This legislature has no seated members yet. The seat map appears when the first general election certifies; the first-sessions checklist below is the constituting to-do list.')" />

            <!-- ========================================== seat map ====== -->
            <FrameCard v-if="members.length" :title="text('chamber_title')">
                <div class="civ-scroll">
                    <SeatMap :members="members" :highlight-id="highlightId" :max-width="members.length > 12 ? '30rem' : '22rem'" />
                </div>
                <p class="civ-note frame-card-foot">{{ t('c_civic_frame.ch_seat_note') }}</p>
                <p v-if="bicameral" class="civ-note">{{ text('bicameral_note') }}</p>
            </FrameCard>

            <!-- ============================================ roster ====== -->
            <FrameCard v-if="serving.length" id="members" :title="t('c_legislature_workspace.chamber_page.members', 'Members')">
                <ul class="frame-list" :aria-label="t('c_legislature_workspace.chamber_page.serving_members', 'Serving members')">
                    <li v-for="row in serving" :key="row.id" class="frame-row ch-member" @mouseenter="highlightId = row.id" @mouseleave="highlightId = null" @focusin="highlightId = row.id" @focusout="highlightId = null">
                        <span class="civ-row-mark" aria-hidden="true">{{ row.seat_no }}</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.name }}</span>
                            <span class="frame-row-s">
                                {{ t('c_civic_frame.ch_seat', { n: row.seat_no ?? noneWord() }) }}
                                <template v-if="bicameral"> · {{ row.seat_kind === 'type_b' ? t('c_civic_frame.ch_panel_seat') : t('c_civic_frame.ch_district_seat') }}</template>
                                <template v-if="row.district_label"> · {{ row.district_label }}</template>
                                · {{ t('c_civic_frame.ch_term', { from: fmtDate(row.seated_on), to: fmtDate(row.term_ends_on) }) }}
                            </span>
                            <span v-if="row.endorsements.length" class="ch-orgs">
                                <OrgChip v-for="org in row.endorsements" :key="org.name" :name="org.name" :org-type="org.org_type" />
                            </span>
                            <span v-if="row.note" class="frame-row-s">{{ row.note }}</span>
                        </span>
                        <span class="frame-row-end ch-end">
                            <CivicChip v-if="row.speaker" tone="info" icon="landmark">{{ t('c_legislature_workspace.chamber_page.speaker_neutral', 'Speaker · neutral') }}</CivicChip>
                            <CivicChip :tone="row.status === 'seated' ? 'ok' : 'info'" :icon="row.status === 'seated' ? 'check' : 'clock'">{{ memberWord(row.status) }}</CivicChip>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <!-- =========================== term + vacancies ============== -->
            <div class="frame-grid">
                <FrameCard :title="t('c_legislature_workspace.chamber_page.term_title', 'Term: one clock for every elected office')">
                    <dl class="civ-stats">
                        <div><dt>{{ t('c_civic_frame.ch_days_left') }}</dt><dd>{{ legislature.term.days_remaining ?? noneWord() }}</dd></div>
                    </dl>
                    <p class="civ-note frame-card-foot">
                        {{ legislature.term.ends_on ? t('c_civic_frame.ch_term_ends', { date: legislature.term.ends_on }) : t('c_civic_frame.ch_term_unset') }}
                        {{ t('c_civic_frame.ch_lockstep') }}
                    </p>
                    <p v-if="legislature.next_session_due" class="civ-note">{{ t('c_civic_frame.ch_next_session', { date: legislature.next_session_due }) }}</p>
                    <div v-if="legislature.term.election_id" class="civ-actions frame-card-foot">
                        <Link :href="`/elections/${legislature.term.election_id}`" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.ch_next_election') }}</Link>
                    </div>
                </FrameCard>

                <FrameCard :title="t('c_legislature_workspace.chamber_page.vacancies', 'Vacancies')">
                    <ul v-if="vacancies.length" class="frame-list">
                        <li v-for="vacancy in vacancies" :key="vacancy.id">
                            <Link :href="vacancy.href" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ t('c_legislature_workspace.chamber_page.vac_seat', { n: vacancy.seat_no ?? noneWord() }, 'Seat {n}') }} · {{ vacancy.member_name }}</span>
                                    <span class="frame-row-s">{{ words.vacancy(vacancy.status) }}</span>
                                </span>
                                <span class="civ-row-chev" aria-hidden="true">›</span>
                            </Link>
                        </li>
                    </ul>
                    <EmptyState v-else icon="check" :title="t('c_legislature_workspace.chamber_page.no_vacancies', 'No open vacancies. Every seat is either serving or filled.')" />
                    <p v-if="vacancies.length" class="civ-note frame-card-foot">{{ t('c_civic_frame.bc_vac_note') }}</p>
                </FrameCard>
            </div>

            <!-- ========================== first-sessions checklist ======= -->
            <FrameCard id="first-sessions" :title="t('c_civic_frame.ch_first_title')">
                <ol class="frame-list">
                    <li v-for="(step, i) in firstSessions" :key="step.form_id" class="frame-row ch-step">
                        <span class="civ-row-mark" aria-hidden="true">{{ i + 1 }}</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ step.name }}</span>
                            <span class="frame-row-s">{{ step.desc }}</span>
                            <span v-if="step.note" class="frame-row-s">{{ step.note }}</span>
                            <span class="civ-actions ch-step-actions">
                                <Btn v-if="!step.done_at && step.form_id === 'F-LEG-001' && can.takeOath" variant="primary" size="sm" :disabled="swearing" @click="takeOath">{{ t('c_legislature_workspace.chamber_page.take_oath', 'Take the oath') }}</Btn>
                                <Link v-else-if="!step.done_at && step.form_id === 'F-LEG-008' && can.isMember" :href="`/legislatures/${legislature.id}/session`" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.ch_open_session') }}</Link>
                                <Link v-if="step.act_href" :href="step.act_href" class="btn btn--ghost btn--sm">{{ t('c_civic_frame.ch_record') }}</Link>
                            </span>
                        </span>
                        <CivicChip :tone="stepBadge(step).tone" :icon="stepBadge(step).icon">{{ stepBadge(step).text }}</CivicChip>
                    </li>
                </ol>
            </FrameCard>
        </template>
    </CivicPage>
</template>

<style scoped>
.ch-member, .ch-step { align-items: flex-start; }
.ch-orgs { display: flex; flex-wrap: wrap; gap: var(--space-1); margin-block-start: var(--space-1); }
.ch-end { display: flex; flex-wrap: wrap; gap: var(--space-1); }
.ch-step-actions:empty { display: none; }
.ch-step-actions { margin-block-start: var(--space-1); }
</style>
