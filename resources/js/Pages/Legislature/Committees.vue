<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Legislature/Committees — the committees of one legislature, in the one frame (lane R4b).
 *
 * The committees as rows (state, seats, members, chair) with the chair ballot in each ·
 * the creation act and its open votes · how many places each member gets · the member's
 * own ranked preferences · the Speaker's assignment run and the seats it had to break
 * ties on, with both vote shares shown. Every number on a meter is a server snapshot;
 * the page never computes a threshold.
 */
import { computed, ref, watch } from 'vue';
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
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import RankList from '@/Components/Electoral/RankList.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import VoteCastList from '@/Components/Legislature/VoteCastList.vue';
import { legWords } from '@/Components/Community/legWords.js';
import { jointText, listText } from '@/lib/listText.js';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const lw = legWords(t);

const props = defineProps({
    surface: { type: Object, required: true },
    legislature: { type: Object, required: true },
    committees: { type: Array, default: () => [] },
    pendingProposals: { type: Array, default: () => [] },
    allocation: { type: Object, required: true },
    myPreferences: { type: Object, default: null },
    preferencesState: { type: Object, required: true },
    assignment: { type: Object, default: null },
    seatMachine: { type: Array, default: () => [] },
    can: { type: Object, default: () => ({}) },
    urls: { type: Object, required: true },
    bicameral: { type: Boolean, default: false },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const formMeta = (id) => props.surface.forms.find((f) => f.id === id);

function fmt(iso) {
    return iso ? localeFmt.dateTime(new Date(iso)) : noneWord();
}

const CM_CHIP = { created: ['info', 'clock'], seated: ['ok', 'check'], dissolved: ['muted', 'minus'] };
const cmChip = (s) => CM_CHIP[s] ?? ['muted', 'minus'];

/* How many places each member gets, in words, from the server's numbers. */
const shareLine = computed(() => {
    const a = props.allocation;
    if (!a?.total_reps) return t('c_civic_leg.cm_share_none');
    return a.extras > 0
        ? t('c_civic_leg.cm_share_extra', { seats: a.total_seats, count: a.total_seats, reps: a.total_reps, base: a.base, extras: a.extras })
        : t('c_civic_leg.cm_share', { seats: a.total_seats, count: a.total_seats, reps: a.total_reps, base: a.base });
});

/* ------------------------------------------------ creation -------------- */
const createOpen = ref(false);
const createForm = useForm({ name: '', purpose: '', seats: 3 });
function submitCreate() {
    createForm.post(props.urls.store, {
        preserveScroll: true,
        onSuccess: () => { createForm.reset(); createOpen.value = false; },
    });
}

/* ------------------------------------- creation vote casting ------------ */
const castingProposal = ref(null);
function castProposal(proposal, { value, explanation }) {
    if (!proposal.cast_url) return;
    castingProposal.value = proposal.proposal_id;
    router.post(proposal.cast_url, { value, explanation }, {
        preserveScroll: true,
        onFinish: () => {
            castingProposal.value = null;
        },
    });
}

/* --------------------------------------------- preferences ------------- */
const prefsSubmitted = computed(() => props.myPreferences?.submitted_at != null);

function defaultRankItems() {
    const byId = new Map(props.committees.map((c) => [c.id, c]));
    const order = props.myPreferences?.rankings?.length
        ? props.myPreferences.rankings.filter((id) => byId.has(id))
        : props.committees.map((c) => c.id);
    // Committees missing from a stale ranking append in creation order.
    for (const c of props.committees) {
        if (!order.includes(c.id)) order.push(c.id);
    }
    return order.map((id) => ({
        id,
        name: byId.get(id)?.name ?? id,
        chips: byId.get(id)?.status === 'created' ? [t('c_legislature_pages.committees.chip_awaiting', 'awaiting assignment')] : [],
    }));
}

const prefItems = ref(defaultRankItems());
watch(() => props.committees, () => {
    prefItems.value = defaultRankItems();
});

const prefsForm = useForm({ rankings: [] });
function submitPreferences() {
    prefsForm.rankings = prefItems.value.map((item) => item.id);
    prefsForm.post(props.urls.preferences, { preserveScroll: true });
}

/* ---------------------------------------------- assignment ------------- */
const assignForm = useForm({});
function runAssignment() {
    assignForm.post(props.urls.assign, { preserveScroll: true });
}
const seatKindWord = (k) => (k === 'type_b' ? t('c_civic_frame.ch_panel_seat') : k === 'type_a' ? t('c_civic_frame.ch_district_seat') : '');
const contests = computed(() => props.assignment?.tie_breaks ?? []);

/* ------------------------------------------------ chair ballot ---------- */
const chairRankings = ref({}); // committee id → [{id,name,chips}]
function chairItems(committee) {
    if (!chairRankings.value[committee.id]) {
        chairRankings.value[committee.id] = (committee.chair_ballot?.candidates ?? []).map((c) => ({ id: c.id, name: c.name, chips: [] }));
    }
    return chairRankings.value[committee.id];
}

const castingChair = ref(null);
function castChair(committee) {
    castingChair.value = committee.id;
    router.post(committee.chair_ballot.cast_url, { rankings: chairItems(committee).map((i) => i.id) }, {
        preserveScroll: true,
        onFinish: () => {
            castingChair.value = null;
        },
    });
}

const launchingChair = ref(null);
function launchChairBallot(committee) {
    launchingChair.value = committee.id;
    router.post(committee.open_ballot_url, {}, {
        preserveScroll: true,
        onFinish: () => {
            launchingChair.value = null;
        },
    });
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_legislature_pages.committees.title', { name: legislature.name })">
        <template #intro>{{ t('c_civic_leg.cm_intro') }}</template>
        <template v-if="can.create" #actions>
            <Btn variant="primary" :aria-expanded="createOpen ? 'true' : 'false'" aria-controls="committee-create" @click="createOpen = !createOpen">{{ t('c_civic_leg.cm_new') }}</Btn>
        </template>
        <template #about>
            <p>{{ t('c_civic_leg.cm_about') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" :title="t('c_civic_frame.refused_title')">{{ constitutionError }}</Banner>

        <!-- ================================== creation ================== -->
        <div v-if="can.create && createOpen && formMeta('F-LEG-009')" id="committee-create">
            <FormCard
                :form="formMeta('F-LEG-009')"
                :inertia-form="createForm"
                :submit-label="t('c_civic_leg.cm_create_submit')"
                :processing-label="t('c_legislature_pages.committees.processing_create', 'Filing…')"
                @submit="submitCreate"
            >
                <p class="civ-note">{{ t('c_civic_leg.cm_create_note') }}</p>
                <Field :label="t('c_legislature_pages.committees.field_name', 'Committee name')" :error="createForm.errors.name" required>
                    <template #control="{ id, invalid, describedBy }">
                        <input :id="id" v-model="createForm.name" class="field-input" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_legislature_pages.committees.field_purpose', 'Purpose')" :error="createForm.errors.purpose">
                    <template #control="{ id, invalid, describedBy }">
                        <textarea :id="id" v-model="createForm.purpose" class="field-input" rows="2" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                    </template>
                </Field>
                <Field
                    :label="t('c_legislature_pages.committees.field_seats', 'Seats')"
                    :hint="bicameral ? t('c_personal.cmr_hint_seats') : t('c_civic_leg.cm_hint_seats')"
                    :error="createForm.errors.seats"
                    required
                >
                    <template #control="{ id, invalid, describedBy }">
                        <input :id="id" v-model.number="createForm.seats" class="field-input cm-seats" type="number" min="1" max="99" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                    </template>
                </Field>
            </FormCard>
        </div>

        <!-- ================================== open creation votes ======= -->
        <FrameCard
            v-for="proposal in pendingProposals"
            :key="proposal.proposal_id"
            :title="t('c_legislature_pages.committees.creation_vote_title', { name: proposal.name, seats: proposal.seats, count: proposal.seats })"
        >
            <p v-if="proposal.purpose" class="civ-note">{{ proposal.purpose }}</p>
            <VoteTally
                v-if="proposal.tally"
                v-bind="proposal.tally"
                :can-cast="can.create && !proposal.my_cast"
                :casting="castingProposal === proposal.proposal_id"
                @cast="castProposal(proposal, $event)"
            />
            <p v-if="proposal.my_cast" class="frame-card-foot"><CivicChip tone="ok" icon="check">{{ t('c_civic_leg.cm_cast_recorded') }}</CivicChip></p>
            <p v-else-if="!can.create" class="civ-note frame-card-foot">{{ t('c_civic_leg.cm_who_votes') }}</p>
            <details v-if="proposal.casts.length" class="frame-card-foot">
                <summary class="cm-summary">{{ t('c_legislature_pages.committees.published_casts', { count: proposal.casts.length }) }}</summary>
                <div class="civ-scroll"><VoteCastList :casts="proposal.casts" :group-by-kind="bicameral" /></div>
            </details>
        </FrameCard>

        <!-- ================================== the committees ============ -->
        <FrameCard :title="t('c_legislature_pages.committees.register_title', 'Committees')">
            <EmptyState v-if="!committees.length" icon="users"
                        :title="t('c_civic_leg.cm_empty_title')"
                        :body="can.create ? t('c_civic_leg.cm_empty_member') : t('c_civic_leg.cm_empty_reader')">
                <Btn v-if="can.create" variant="secondary" size="sm" @click="createOpen = true">{{ t('c_civic_leg.cm_new') }}</Btn>
            </EmptyState>

            <ul v-else class="frame-list" :aria-label="t('c_legislature_pages.committees.register_title', 'Committees')">
                <li v-for="committee in committees" :key="committee.id" class="frame-row cm-row">
                    <span class="frame-row-main">
                        <a :href="committee.href" class="frame-row-t">{{ committee.name }}</a>
                        <span class="frame-row-s">
                            {{ t('c_legislature_pages.committees.reg_seats', { n: committee.seats }) }}
                            <template v-if="committee.by_kind"> · {{ t('c_civic_leg.cm_by_kind', { a: committee.by_kind.type_a, b: committee.by_kind.type_b }) }}</template>
                            · {{ t('c_legislature_pages.committees.reg_bills', { n: committee.bills_count }) }}
                        </span>
                        <span v-if="committee.by_kind" class="frame-row-s">
                            {{ committee.split_basis
                                ? t('c_personal.cmr_split_line', { a: committee.by_kind.type_a, count: committee.by_kind.type_a, b: committee.by_kind.type_b, ca: committee.split_basis.type_a, cb: committee.split_basis.type_b })
                                : t('c_personal.cmr_split_line_unrecorded', { a: committee.by_kind.type_a, count: committee.by_kind.type_a, b: committee.by_kind.type_b }) }}
                        </span>
                        <span v-if="committee.purpose" class="frame-row-s">{{ committee.purpose }}</span>
                        <span v-if="committee.created_by" class="frame-row-s">{{ t('c_civic_leg.cm_created_by', { summary: committee.created_by.summary }) }}</span>
                        <span class="frame-row-s">
                            <template v-if="committee.members.length">
                                {{ t('c_civic_leg.cm_members') }}
                                <template v-for="(member, mi) in committee.members" :key="mi"><template v-if="mi > 0">{{ jointText(mi, committee.members.length) }}</template>{{ member.name }}<template v-if="member.seat_kind"> ({{ seatKindWord(member.seat_kind) }})</template></template>
                            </template>
                            <template v-else>{{ t('c_civic_leg.cm_not_seated') }}</template>
                        </span>
                        <span v-for="(note, ni) in committee.notes" :key="ni" class="frame-row-s">
                            <CivicChip tone="warn">{{ note }}</CivicChip> {{ t('c_civic_leg.cm_note_recheck') }}
                        </span>

                        <span class="cm-chips">
                            <CivicChip :tone="cmChip(committee.status)[0]" :icon="cmChip(committee.status)[1]">{{ lw.committee(committee.status) }}</CivicChip>
                            <template v-if="committee.chair">
                                <CivicChip tone="ok" icon="landmark">{{ t('c_legislature_pages.committees.chair_badge', { name: committee.chair.name }) }}</CivicChip>
                                <CivicChip v-if="committee.alternate" tone="info" icon="user">{{ t('c_legislature_pages.committees.alternate_badge', { name: committee.alternate.name }) }}</CivicChip>
                            </template>
                            <CivicChip v-else-if="committee.chair_ballot && committee.chair_ballot.status === 'open'" tone="warn" icon="clock">
                                {{ t('c_legislature_pages.committees.chair_ballot_open', { cast: committee.chair_ballot.cast_count, expected: committee.chair_ballot.expected }) }}
                            </CivicChip>
                        </span>

                        <!-- The chair ballot: every serving member ranks the committee's seated members. -->
                        <span v-if="committee.chair_ballot && committee.chair_ballot.status === 'open' && can.voteChair && !committee.chair_ballot.my_cast" class="cm-ballot">
                            <span class="civ-note">{{ t('c_civic_leg.cm_chair_rank') }}</span>
                            <RankList :model-value="chairItems(committee)" :seats="1" :removable="false" @update:model-value="chairRankings[committee.id] = $event" />
                            <span class="civ-actions">
                                <Btn variant="primary" size="sm" :disabled="castingChair === committee.id" @click="castChair(committee)">{{ t('c_civic_leg.cm_chair_cast') }}</Btn>
                            </span>
                        </span>
                        <span v-else-if="committee.chair_ballot && committee.chair_ballot.status === 'open' && committee.chair_ballot.my_cast" class="frame-row-s">
                            {{ t('c_civic_leg.cm_chair_recorded') }}
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <Btn
                            v-if="!committee.chair && committee.status === 'seated' && !(committee.chair_ballot && committee.chair_ballot.status === 'open') && (can.runAssignment || can.voteChair)"
                            variant="secondary"
                            size="sm"
                            :disabled="launchingChair === committee.id"
                            @click="launchChairBallot(committee)"
                        >{{ t('c_civic_leg.cm_open_chair') }}</Btn>
                        <a :href="committee.href" class="btn btn--ghost btn--sm" :aria-label="t('c_civic_leg.cm_open_aria', { name: committee.name })">{{ t('c_civic_leg.cm_open') }}</a>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <!-- Lane GF9: rank committees with a guide, or practise it on a sample first. -->
        <FlowLaunchCards surface="legislature.committees.preferences" :subject="'legislature:' + legislature.id" :level="3" />

        <div class="civ-split">
            <!-- ============================== preferences ================ -->
            <FrameCard :title="t('c_legislature_pages.committees.prefs_h2', 'Your committee preferences')">
                <p v-if="prefsSubmitted"><CivicChip tone="ok" icon="check">{{ t('c_legislature_pages.committees.prefs_submitted', { when: fmt(myPreferences.submitted_at) }) }}</CivicChip></p>
                <template v-if="committees.length && can.submitPreferences">
                    <p class="civ-note">{{ t('c_civic_leg.cm_prefs_note') }}</p>
                    <div class="frame-card-foot cm-rank">
                        <RankList v-model="prefItems" :seats="committees.length" :removable="false" :disabled="prefsForm.processing" />
                    </div>
                    <div class="civ-actions frame-card-foot">
                        <Btn variant="primary" size="sm" :disabled="prefsForm.processing" @click="submitPreferences">{{ prefsSubmitted ? t('c_legislature_pages.committees.prefs_update', 'Update preferences') : t('c_legislature_pages.committees.prefs_submit', 'Submit preferences') }}</Btn>
                        <span class="civ-note">{{ t('c_legislature_pages.committees.prefs_revise', 'You can revise your preferences. Changes apply to future assignments; recorded assignments stay unchanged.') }}</span>
                    </div>
                </template>
                <EmptyState v-else-if="!committees.length" icon="list-checks" :title="t('c_civic_leg.cm_prefs_none_title')" :body="t('c_civic_leg.cm_prefs_none')" />
                <p v-else class="civ-note">{{ t('c_civic_leg.cm_prefs_who') }}</p>
            </FrameCard>

            <!-- ============================== assignment ================= -->
            <FrameCard :title="t('c_legislature_pages.committees.assign_h2', 'Assignment run')">
                <dl class="civ-stats">
                    <div><dt>{{ t('c_civic_leg.cm_prefs_in') }}</dt><dd>{{ preferencesState.submitted }}/{{ preferencesState.serving }}</dd></div>
                    <div><dt>{{ t('c_civic_leg.cm_seats_total') }}</dt><dd>{{ allocation.total_seats }}</dd></div>
                    <div><dt>{{ t('c_civic_leg.cm_committees_total') }}</dt><dd>{{ allocation.committee_count }}</dd></div>
                </dl>
                <p class="civ-note frame-card-foot">{{ shareLine }}</p>
                <div v-if="can.runAssignment" class="civ-actions frame-card-foot">
                    <Btn variant="primary" size="sm" :disabled="assignForm.processing" @click="runAssignment">{{ t('c_legislature_pages.committees.run_assignment', 'Run assignment') }}</Btn>
                    <span v-if="preferencesState.pending.length" class="civ-note">{{ t('c_legislature_pages.committees.assign_pending', 'Members who have not submitted preferences use committee creation order.') }}</span>
                </div>
                <p v-else class="civ-note frame-card-foot">{{ t('c_civic_leg.cm_assign_who') }}</p>

                <template v-if="assignment">
                    <p class="civ-note frame-card-foot">{{ t('c_civic_leg.cm_last_run', { when: fmt(assignment.run_at), n: assignment.placements }) }}</p>
                    <template v-if="contests.length">
                        <h3 class="civ-section-title frame-card-foot">{{ t('c_civic_leg.cm_contested') }}</h3>
                        <ul class="frame-list" :aria-label="t('c_civic_leg.cm_contested')">
                            <li v-for="(contest, i) in contests" :key="i" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ contest.committee }}<template v-if="contest.kind && contest.kind !== 'all'"> · {{ seatKindWord(contest.kind) || contest.kind }}</template></span>
                                    <span class="frame-row-s">{{ t('c_civic_leg.cm_won', { list: listText(contest.winners.map((w) => `${w.name} (${w.share})`)) }) }}</span>
                                    <span class="frame-row-s">{{ t('c_civic_leg.cm_lost', { list: listText(contest.losers.map((l) => `${l.name} (${l.share})`)) }) }}</span>
                                </span>
                            </li>
                        </ul>
                        <p class="civ-note frame-card-foot">{{ t('c_civic_leg.cm_contested_note') }}</p>
                    </template>
                    <p v-else class="civ-note frame-card-foot">{{ t('c_legislature_pages.committees.no_contested', 'No contested seats. Every placement honored a preference without a tie-break.') }}</p>
                </template>
            </FrameCard>
        </div>

        <!-- ================================== a seat's path ============= -->
        <FrameCard :title="t('c_civic_leg.cm_seat_path')">
            <CivicSteps :steps="lw.seatSteps()" :current="null" :label="t('c_civic_leg.cm_seat_path')" />
            <p class="civ-note frame-card-foot">{{ t('c_civic_leg.cm_seat_note') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.cm-row { align-items: flex-start; }
.cm-chips { display: flex; flex-wrap: wrap; gap: var(--space-1); align-items: center; margin-block-start: var(--space-1); }
.cm-ballot { display: flex; flex-direction: column; gap: var(--space-2); margin-block-start: var(--space-2); }
.cm-rank { display: block; }
.cm-summary { cursor: pointer; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; }
.cm-seats { inline-size: min(100%, 8rem); }
</style>
