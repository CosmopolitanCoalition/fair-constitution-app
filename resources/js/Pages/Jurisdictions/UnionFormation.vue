<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Jurisdictions/UnionFormation — "check differences, agree one rulebook,
 * then vote" (design contract: mockups/v3/jurisdictions/union-formation.html).
 *
 * Art. V §7: two or more independent jurisdictions form a union by checking
 * where their settings differ, agreeing one shared value per difference, and
 * ratifying by supermajority of the applicant population AND of the union's
 * constituent jurisdictions. Exit mirrors entry. The list renders real
 * union_processes with both ratification meters; the chamber-proposal door files a
 * real proposal (a seat is required — the service re-checks
 * everything, this page only reads capability).
 */
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import HistoryPager from '@/Components/Ui/HistoryPager.vue';
// Work row W-0888: the guide of a chamber that votes to join a union.
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import ThresholdMeter from '@/Components/Ui/ThresholdMeter.vue';
import { plainState } from '@/lib/plain.js';
import { tail } from '@/lib/joinText.js';
import { listText } from '@/lib/listText.js';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    processes: { type: Array, default: () => [] },
    door: { type: Object, default: () => ({ seat: null, siblings: [] }) },
    pagination: { type: Object, default: () => ({ previous: null, next: null, first: '/jurisdictions/union-formation' }) },
});

const chosenSiblings = ref([]);
const submitting = ref(false);
const busyId = ref('');
const referendumVotes = ref({});
const error = ref('');
const notice = ref('');

function propose() {
    if (!props.door.seat || chosenSiblings.value.length === 0) return;
    submitting.value = true;
    router.post('/jurisdictions/union-formation/propose', {
        kind: 'formation',
        applicant_ids: [props.door.seat.jurisdiction_id, ...chosenSiblings.value],
    }, {
        preserveScroll: true,
        onFinish: () => { submitting.value = false; },
    });
}

function act(id, url, data) {
    if (busyId.value) return;
    router.post(url, data || {}, {
        preserveScroll: true,
        onStart: () => { busyId.value = id; error.value = ''; notice.value = ''; },
        onFinish: () => { busyId.value = ''; },
        onError: (errors) => { error.value = Object.values(errors)[0] || t('c_jurisdictions.union_formation.act_error', 'That action could not be completed. Please retry.'); },
        onSuccess: () => { notice.value = t('c_jurisdictions.union_formation.act_done', 'Done. The process meters below reflect the change.'); },
    });
}
const applicantReferendum = (p) => act(p.id, `/jurisdictions/union-formation/${p.id}/applicant-referendum`, { yes_votes: Number(referendumVotes.value[p.id] ?? 0) });
const consent = (p) => act(p.id, `/jurisdictions/union-formation/${p.id}/consent`);
const finalize = (p) => act(p.id, `/jurisdictions/union-formation/${p.id}/finalize`);

/* The four stages of a union, in order. A passed process has finished them all;
   a failed or expired one stopped at the stage it had reached. */
const steps = [
    { key: 'differences', label: t('c_civic_frame.rd_un_step_differences') },
    { key: 'referendum', label: t('c_civic_frame.rd_un_step_referendum') },
    { key: 'consent', label: t('c_civic_frame.rd_un_step_consent') },
    { key: 'finalize', label: t('c_civic_frame.rd_un_step_finalize') },
];
const stepOf = (p) => {
    if (!p.applicant_supermajority_met) return 'referendum';
    if (!p.constituent_vote || p.constituent_vote.status !== 'passed') return 'consent';
    return 'finalize';
};
const statusChip = (s) =>
    s === 'passed' ? { tone: 'ok', icon: 'check' }
        : s === 'failed' ? { tone: 'bad', icon: 'x' }
            : s === 'expired' ? { tone: 'muted', icon: 'clock' }
                : { tone: 'info', icon: 'clock' };
const kindLabel = (k) =>
    k === 'formation' ? t('c_jurisdictions.union_formation.kind_formation', 'Founding union')
        : k === 'join' ? t('c_jurisdictions.union_formation.kind_join', 'Joining a union')
            : t('c_jurisdictions.union_formation.kind_leave', 'Leaving a union');

const diffRows = (diff) =>
    Object.entries(diff || {}).map(([setting, d]) => ({
        setting,
        values: Object.values(d?.values ?? {}).join(' vs '),
        aligned: Boolean(d?.aligned),
    }));
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_jurisdictions.union_formation.title', 'Union formation')" :area="t('c_civic_frame.area_places')">
        <template #intro>
            {{ t('c_jurisdictions.union_formation.intro', 'Two or more independent places form a union by checking where their settings and institutions differ, agreeing one shared value for each difference, and ratifying by supermajority, of the applicant population and of the union\'s constituent jurisdictions. Exit mirrors entry: no one-way doors.') }}
        </template>

        <FrameCard :title="t('c_jurisdictions.union_formation.ratification_meters', 'Ratification meters')">
            <CivicSteps :steps="steps" :current="null" :label="t('c_civic_frame.rd_un_steps_label')" />
            <p class="civ-note">{{ t('c_jurisdictions.union_formation.denominators', 'Denominators are whole populations, never just those voting.') }}</p>
            <EmptyState v-if="processes.length === 0" icon="globe" :title="t('c_jurisdictions.union_formation.none_strong', 'No live case.')"
                        :body="t('c_civic_frame.rd_un_none_body')" />
        </FrameCard>

        <FlowLaunchCards surface="jurisdictions.union.learn" :level="3" />

        <p v-if="error && busyId === ''" class="civ-note" role="alert">{{ error }}</p>
        <p v-if="notice && busyId === ''" class="civ-note" role="status">{{ notice }}</p>

        <FrameCard v-for="p in processes" :key="p.id" :title="kindLabel(p.kind) + ' · ' + listText(p.applicants.map(a => a.name)) + (p.union_name ? ' · ' + p.union_name : '')">
            <div class="civ-actions">
                <CivicChip :tone="statusChip(p.status).tone" :icon="statusChip(p.status).icon">{{ plainState(p.status) }}</CivicChip>
                <span class="civ-note">{{ t('c_civic_frame.rd_opened_on', { date: localeFmt.date(new Date(p.opened_at)) }) }}</span>
            </div>
            <CivicSteps :steps="steps" :current="stepOf(p)" :finished="p.status === 'passed'" :stopped="['failed', 'expired'].includes(p.status)" :label="t('c_civic_frame.rd_un_steps_label')" />
            <FlowLaunchCards v-if="p.union_id && p.status === 'open'" surface="jurisdictions.union.join" :subject="'jurisdiction:' + p.union_id" :level="3" />

            <template v-if="diffRows(p.compatibility_diff).length">
                <h3 class="civ-section-title">{{ t('c_jurisdictions.union_formation.col_setting', 'Setting') }}</h3>
                <ul class="frame-list">
                    <li v-for="row in diffRows(p.compatibility_diff)" :key="row.setting" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t" data-no-i18n>{{ plainState(row.setting) }}</span>
                            <span class="frame-row-s">{{ row.values }}</span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip v-if="row.aligned" tone="ok" icon="check">{{ t('c_jurisdictions.union_formation.aligned', 'Aligned') }}</CivicChip>
                            <CivicChip v-else tone="warn">{{ t('c_jurisdictions.union_formation.needs_value', 'Needs one shared value') }}</CivicChip>
                        </span>
                    </li>
                </ul>
            </template>

            <dl class="civ-facts">
                <dt>{{ t('c_jurisdictions.union_formation.applicant_label', 'Applicant population referendum') }}</dt>
                <dd>
                    <CivicChip v-if="p.applicant_supermajority_met" tone="ok" icon="check">{{ t('c_jurisdictions.union_formation.supermajority_met', 'supermajority met') }}</CivicChip>
                    <CivicChip v-else tone="muted" icon="clock">{{ t('c_jurisdictions.union_formation.not_yet_met', 'not yet met') }}</CivicChip>
                </dd>
                <template v-if="p.constituent_vote">
                    <dt>{{ t('c_jurisdictions.union_formation.constituent_label', 'Constituent jurisdictions') }}</dt>
                    <dd>
                        {{ t('c_jurisdictions.union_formation.constituent_body', { yes: p.constituent_vote.yes, required: p.constituent_vote.required, total: p.constituent_vote.total, count: p.constituent_vote.total }) }}
                        <CivicChip :tone="statusChip(p.constituent_vote.status).tone">{{ plainState(p.constituent_vote.status) }}</CivicChip>
                    </dd>
                </template>
            </dl>

            <ul v-if="p.constituent_vote && p.constituent_vote.consents.length" class="frame-list">
                <li v-for="row in p.constituent_vote.consents" :key="row.jurisdiction" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ row.jurisdiction }}</span></span>
                    <span class="frame-row-end">
                        <CivicChip v-if="row.result === 'yes'" tone="ok" icon="check">{{ t('c_jurisdictions.union_formation.res_consented', 'Consented') }}</CivicChip>
                        <CivicChip v-else-if="row.result === 'no'" tone="bad" icon="x">{{ t('c_jurisdictions.union_formation.res_declined', 'Declined') }}</CivicChip>
                        <CivicChip v-else tone="muted" icon="clock">{{ t('c_jurisdictions.union_formation.res_pending', 'Pending') }}</CivicChip>
                    </span>
                </li>
            </ul>

            <!-- Row W-0710: a passed union holds a copy of each member's records, with history. -->
            <template v-if="p.record_copies">
                <h3 class="civ-section-title">{{ t('c_personal.mdl_union_copies_title') }}</h3>
                <p class="civ-note">{{ t('c_personal.mdl_union_copies_body', { place: p.record_copies.union }) }}</p>
                <ul class="frame-list">
                    <li v-for="m in p.record_copies.members" :key="m.id" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.mdl_union_copies_row', { place: m.name, committees: m.committees, count: m.committees, orders: m.orders, court: m.court_records }) }}</span></span>
                    </li>
                </ul>
            </template>

            <div v-if="door.seat" class="civ-form frame-card-foot">
                <h3 class="civ-section-title">{{ t('c_jurisdictions.union_formation.move_forward', 'Move this process forward') }}</h3>
                <form class="civ-form" @submit.prevent="applicantReferendum(p)">
                    <label class="field" :for="`ar-${p.id}`">
                        <span class="field-label">{{ t('c_jurisdictions.union_formation.ar_label', 'Applicant population: yes votes recorded') }}</span>
                        <input :id="`ar-${p.id}`" v-model="referendumVotes[p.id]" class="field-input un-num" type="number" min="0" inputmode="numeric" />
                    </label>
                    <div class="civ-actions">
                        <button type="submit" class="btn btn--secondary btn--sm" :disabled="busyId === p.id || p.status !== 'open'">{{ t('c_jurisdictions.union_formation.record_referendum', 'Record applicant referendum') }}</button>
                    </div>
                </form>
                <div class="civ-actions">
                    <button v-if="p.consentable_by_viewer" type="button" class="btn btn--secondary btn--sm" :disabled="busyId === p.id" @click="consent(p)">{{ t('c_jurisdictions.union_formation.open_consent', 'Open my chamber\'s consent vote') }}</button>
                    <button type="button" class="btn btn--primary btn--sm" :disabled="busyId === p.id || p.status !== 'open'" @click="finalize(p)">{{ t('c_jurisdictions.union_formation.finalize', 'Finalize the union') }}</button>
                </div>
                <p v-if="p.status !== 'open'" class="civ-note" role="status">{{ t('c_jurisdictions.union_formation.process_closed', { state: plainState(p.status) }) }}</p>
                <p v-if="busyId === p.id" class="civ-note" role="status">{{ t('c_jurisdictions.union_formation.working', 'Working…') }}</p>
            </div>
            <p v-else class="civ-note frame-card-foot">{{ t('c_jurisdictions.union_formation.signin_hint', 'Sign in with a current legislative seat to record the referendum, open your chamber\'s consent vote, or finalize.') }}</p>
        </FrameCard>

        <HistoryPager
            v-if="processes.length"
            :pages="pagination"
            :first="pagination.first"
            :only="['processes', 'pagination']"
            cursor-key="union_cursor"
            :label="t('c_jurisdictions.union_formation.history_label', 'Union process history pages')"
        />

        <FrameCard :title="t('c_jurisdictions.union_formation.founding_title', 'The founding act')">
            <p class="civ-note">{{ t('c_jurisdictions.union_formation.founding_note', 'This world is already unioned under Earth, so no union is forming now. This door is lawful and stands ready for future worlds and sub-unions.') }}</p>
            <p>{{ t('c_jurisdictions.union_formation.founding_body', 'A legislative representative proposes the union in their own chamber; the chamber\'s supermajority opens the ratification vote tracked above.') }}</p>

            <template v-if="door.seat">
                <p>{{ t('c_jurisdictions.union_formation.proposing_1', 'Proposing as a member of the ') }}<strong>{{ door.seat.jurisdiction_name }}</strong>{{ tail(t('c_jurisdictions.union_formation.proposing_2', ' legislature. Pick one or more partner places:')) }}</p>
                <fieldset v-if="door.siblings.length" class="civ-form un-fieldset">
                    <legend class="visually-hidden">{{ t('c_jurisdictions.union_formation.proposing_2', ' legislature. Pick one or more partner places:') }}</legend>
                    <label v-for="s in door.siblings" :key="s.id" class="civ-actions">
                        <input v-model="chosenSiblings" type="checkbox" :value="s.id" />
                        {{ s.name }}
                    </label>
                    <div class="civ-actions">
                        <button type="button" class="btn btn--primary btn--sm" :disabled="submitting || chosenSiblings.length === 0" @click="propose">{{ t('c_jurisdictions.union_formation.open_proposal', 'Open the chamber proposal') }}</button>
                    </div>
                </fieldset>
                <p v-else class="civ-note">{{ t('c_jurisdictions.union_formation.no_siblings', 'No neighbouring places share a parent with yours. A founding union needs at least two independent partners.') }}</p>
            </template>
            <p v-else class="civ-note">{{ t('c_jurisdictions.union_formation.proposing_requires', 'Proposing requires a current legislative seat. Anyone may watch the process; only a seated representative may open it.') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_jurisdictions.union_formation.mirror_title', 'Join and exit mirror each other')">
            <p>{{ t('c_jurisdictions.union_formation.mirror_body', 'Joining an existing union runs the same entrance-clause process, and departure requires the same supermajorities. The entrance process and the exit process mirror each other. No one-way doors.') }}</p>
        </FrameCard>

        <template #about>
            <p>
                {{ t('c_jurisdictions.union_formation.about_1', 'Once ratified, the new encompassing jurisdiction is born self-governing, with the applicants as its constituents. Boundary questions between neighbours live on ') }}<a href="/federation" class="prose-link">{{ t('c_jurisdictions.union_formation.about_link_fed', 'Between governments') }}</a>{{ t('c_jurisdictions.union_formation.about_2', '; removing a middle layer is the mirror-image path: ') }}<a href="/jurisdictions/disintermediation" class="prose-link">{{ t('c_jurisdictions.union_formation.about_link_disinter', 'disintermediation') }}</a>.
            </p>
        </template>
    </CivicPage>
</template>

<style scoped>
.un-num { max-inline-size: 20rem; }
.un-fieldset { border: 0; margin: 0; padding: 0; }
</style>
