<script setup>
/**
 * Jurisdictions/Restoration — "Rebuilding a lost government" (design
 * contract: mockups/v3/jurisdictions/restoration.html).
 *
 * Art. VI §2–3: when a fair government is countermanded, captured, or
 * destroyed, restoration activates — evidence-based and judicially
 * reviewable, never a unilateral switch — and rebuilding elections cascade
 * down three tiers: constituent jurisdictions first, then the encompassing
 * jurisdiction, then individuals organizing themselves. This page is the
 * standing drill (teaching structure) plus a real read of restoration
 * events; a world with none says so plainly.
 */
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import HistoryPager from '@/Components/Ui/HistoryPager.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { plainState } from '@/lib/plain.js';
import { tail } from '@/lib/joinText.js';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    events: { type: Array, default: () => [] },
    conditions: { type: Array, default: () => [] },
    viewer: { type: Object, default: () => null },
    pagination: { type: Object, default: () => ({ previous: null, next: null, first: '/jurisdictions/restoration' }) },
});

// Reactive: HistoryPager reloads the events prop with preserveState, so setup
// never re-runs — a plain const would leave the banner, condition badges and
// tier cascade showing the first page's events after paging.
const active = computed(() => props.events.filter((e) => ['declared', 'confirmed', 'restoring'].includes(e.status)));

const declareJurisdiction = ref('');
const declareCondition = ref('countermanded');
const declareReviewCase = ref('');
const busyId = ref('');
const error = ref('');
const notice = ref('');

function act(id, url, data) {
    if (busyId.value) return;
    router.post(url, data || {}, {
        preserveScroll: true,
        onStart: () => { busyId.value = id; error.value = ''; notice.value = ''; },
        onFinish: () => { busyId.value = ''; },
        onError: (errors) => { error.value = Object.values(errors)[0] || t('c_jurisdictions.restoration.act_error', 'That action could not be completed. Please retry.'); },
        onSuccess: () => { notice.value = t('c_jurisdictions.restoration.act_done', 'Done. The event list below reflects the change.'); },
    });
}
function declare() {
    act('declare', '/jurisdictions/restoration/declare', {
        jurisdiction_id: declareJurisdiction.value.trim(),
        condition: declareCondition.value,
        review_case_id: declareReviewCase.value.trim() || null,
    });
}
const confirm = (e) => act(e.id, `/jurisdictions/restoration/${e.id}/confirm`);
const enterTier = (e) => act(e.id, `/jurisdictions/restoration/${e.id}/tier`, { tier: (e.tier || 0) + 1 });
const complete = (e) => act(e.id, `/jurisdictions/restoration/${e.id}/complete`);
const abandon = (e) => act(e.id, `/jurisdictions/restoration/${e.id}/abandon`);
const isTerminal = (e) => ['restored', 'abandoned'].includes(e.status);

const conditionCopy = {
    countermanded: {
        icon: 'alert-triangle',
        title: t('c_jurisdictions.restoration.cond_countermanded_title', 'Countermanded'),
        body: t('c_jurisdictions.restoration.cond_countermanded_body', 'Lawful acts are blocked or replaced by an authority with no constitutional basis. The government is overridden contrary to the constitution.'),
    },
    captured: {
        icon: 'shield',
        title: t('c_jurisdictions.restoration.cond_captured_title', 'Captured or disabled'),
        body: t('c_jurisdictions.restoration.cond_captured_body', 'The institutions exist but no longer answer to their constituents: seized, coerced, or procedurally locked.'),
    },
    destroyed: {
        icon: 'x',
        title: t('c_jurisdictions.restoration.cond_destroyed_title', 'Destroyed'),
        body: t('c_jurisdictions.restoration.cond_destroyed_body', 'The institutions no longer exist: disaster, war, or collapse.'),
    },
};

const conditionMet = (condition) => active.value.some((e) => e.condition === condition);

const tiers = [
    { n: 1, label: t('c_jurisdictions.restoration.tier1_label', 'Constituent jurisdictions elect'), actor: t('c_jurisdictions.restoration.tier1_actor', 'Constituent legislatures and populations') },
    { n: 2, label: t('c_jurisdictions.restoration.tier2_label', 'The encompassing jurisdiction calls elections'), actor: t('c_jurisdictions.restoration.tier2_actor', 'Encompassing legislature and election board') },
    { n: 3, label: t('c_jurisdictions.restoration.tier3_label', 'Individuals self-organize'), actor: t('c_jurisdictions.restoration.tier3_actor', 'Individuals, re-entering bootstrap from a dormant boundary') },
];

/* The path of one restoration event: declared, confirmed by a court, then the three tiers.
   Restored = every stage done; abandoned = stopped at the stage it had reached. */
const eventSteps = [
    { key: 'declared', label: t('c_civic_frame.rd_rs_step_declared') },
    { key: 'confirmed', label: t('c_civic_frame.rd_rs_step_confirmed') },
    ...tiers.map((tier) => ({ key: 'tier' + tier.n, label: t('c_jurisdictions.restoration.tier_heading', { n: tier.n, label: tier.label }) })),
];
const eventStep = (e) => {
    if (!e.judicially_confirmed) return e.status === 'declared' ? 'confirmed' : 'declared';
    return e.tier > 0 ? 'tier' + Math.min(e.tier, 3) : 'tier1';
};
const eventTone = (s) => (s === 'restored' ? 'ok' : ['declared', 'confirmed', 'restoring'].includes(s) ? 'bad' : 'muted');
const eventIcon = (s) => (s === 'restored' ? 'check' : ['declared', 'confirmed', 'restoring'].includes(s) ? 'alert-triangle' : 'minus');

const tierState = (n) => {
    const activeTiers = active.value.map((e) => e.tier).filter((t) => t > 0);
    if (activeTiers.length === 0) return 'standby';
    const current = Math.max(...activeTiers);
    return n === current ? 'active' : n < current ? 'bypassed' : 'standby';
};
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_jurisdictions.restoration.title', 'Rebuilding a lost government')" :area="t('c_civic_frame.area_places')">
        <template #intro>
            {{ t('c_jurisdictions.restoration.intro', 'When a fair government is countermanded, captured, or destroyed, restoration activates, and rebuilding elections cascade down three tiers, each activating only when the one above cannot act. Detection triggers a cascade of rebuilding elections. This page is the standing drill.') }}
        </template>

        <p v-if="active.length === 0" class="civ-note" role="status">
            <CivicChip tone="muted" icon="minus"><strong>{{ t('c_jurisdictions.restoration.dormant_strong', 'Restoration mode dormant: no activation condition detected.') }}</strong></CivicChip>
            {{ t('c_jurisdictions.restoration.dormant_rest', 'The walkthrough below is the standing drill; a declared and judicially confirmed event arms it.') }}
        </p>
        <p v-else class="civ-note" role="alert">
            <CivicChip tone="bad" icon="alert-triangle"><strong>{{ t('c_jurisdictions.restoration.active_strong', 'Restoration active.') }}</strong></CivicChip>
            {{ t('c_jurisdictions.restoration.active_body', { count: active.length }) }}
        </p>

        <FrameCard :title="t('c_jurisdictions.restoration.conditions_title', 'Activation conditions')">
            <p>{{ t('c_jurisdictions.restoration.conditions_body', 'Detection is evidence-based and judicially reviewable, never a unilateral switch. A declared condition activates nothing until a court confirms it.') }}</p>
            <ul class="frame-list">
                <li v-for="c in conditions" :key="c" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t"><Icon :name="conditionCopy[c]?.icon || 'alert-triangle'" size="sm" /> {{ conditionCopy[c]?.title || plainState(c) }}</span>
                        <span class="frame-row-s">{{ conditionCopy[c]?.body }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip v-if="conditionMet(c)" tone="bad" icon="alert-triangle">{{ t('c_jurisdictions.restoration.condition_met', 'Condition met') }}</CivicChip>
                        <CivicChip v-else tone="muted" icon="minus">{{ t('c_jurisdictions.restoration.not_detected', 'Not detected') }}</CivicChip>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <FrameCard :title="t('c_jurisdictions.restoration.cascade_title', 'The restoration cascade')">
            <ol class="frame-list">
                <li v-for="tier in tiers" :key="tier.n" class="frame-row" :aria-current="tierState(tier.n) === 'active' ? 'step' : undefined">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_jurisdictions.restoration.tier_heading', { n: tier.n, label: tier.label }) }}</span>
                        <span class="frame-row-s">{{ tier.actor }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip v-if="tierState(tier.n) === 'active'" tone="bad" icon="alert-triangle">{{ t('c_jurisdictions.restoration.tier_active', 'Active') }}</CivicChip>
                        <CivicChip v-else-if="tierState(tier.n) === 'bypassed'" tone="muted" icon="minus">{{ t('c_jurisdictions.restoration.tier_bypassed', 'Bypassed') }}</CivicChip>
                        <CivicChip v-else tone="muted" icon="clock">{{ t('c_jurisdictions.restoration.tier_standby', 'Standby') }}</CivicChip>
                    </span>
                </li>
            </ol>
            <p class="frame-card-foot">
                {{ t('c_jurisdictions.restoration.cascade_reuse', 'Rebuilding elections reuse the first-election machinery: ') }}<a href="/jurisdictions/bootstrap" class="prose-link">{{ t('c_jurisdictions.restoration.cascade_link', 'how a place wakes up') }}</a>.
            </p>
        </FrameCard>

        <FrameCard v-if="events.length" :title="t('c_jurisdictions.restoration.events_title', 'Restoration events')">
            <p v-if="error && !busyId" class="civ-note" role="alert">{{ error }}</p>
            <p v-if="notice && !busyId" class="civ-note" role="status">{{ notice }}</p>
            <p v-if="busyId" class="civ-note" role="status">{{ t('c_jurisdictions.restoration.working', 'Working…') }}</p>
            <ul class="frame-list">
                <li v-for="e in events" :key="e.id" class="frame-row rs-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ e.jurisdiction }} · {{ conditionCopy[e.condition]?.title || plainState(e.condition) }}</span>
                        <span class="frame-row-s">
                            <CivicChip v-if="e.judicially_confirmed" tone="ok" icon="check">{{ t('c_jurisdictions.restoration.ev_confirmed', 'Confirmed') }}</CivicChip>
                            <CivicChip v-else tone="muted" icon="clock">{{ t('c_jurisdictions.restoration.ev_awaiting', 'Awaiting review') }}</CivicChip>
                            <template v-if="e.tier > 0"> {{ t('c_jurisdictions.restoration.col_tier', 'Tier') }} {{ e.tier }}</template>
                        </span>
                        <CivicSteps :steps="eventSteps" :current="eventStep(e)" :finished="e.status === 'restored'" :stopped="e.status === 'abandoned'" :label="t('c_civic_frame.rd_rs_steps_label')" />

                        <div v-if="viewer" class="civ-actions">
                            <template v-if="!isTerminal(e)">
                                <button v-if="e.status === 'declared'" type="button" class="btn btn--primary btn--sm" :disabled="busyId === e.id" @click="confirm(e)">{{ t('c_jurisdictions.restoration.btn_confirm', 'Confirm on the judicial finding') }}</button>
                                <button v-if="e.judicially_confirmed && e.tier < 3" type="button" class="btn btn--primary btn--sm" :disabled="busyId === e.id" @click="enterTier(e)">{{ t('c_jurisdictions.restoration.enter_tier', { n: (e.tier || 0) + 1 }) }}</button>
                                <button v-if="e.tier === 3" type="button" class="btn btn--primary btn--sm" :disabled="busyId === e.id" @click="complete(e)">{{ t('c_jurisdictions.restoration.mark_restored', 'Mark restored') }}</button>
                                <button type="button" class="btn btn--ghost btn--sm" :disabled="busyId === e.id" @click="abandon(e)">{{ t('c_jurisdictions.restoration.abandon', 'Abandon') }}</button>
                            </template>
                            <span v-else class="civ-note" role="status">{{ t('c_jurisdictions.restoration.event_terminal', { state: plainState(e.status) }) }}</span>
                        </div>
                        <p v-if="viewer && !isTerminal(e) && e.status === 'declared' && !e.judicial_finding" class="civ-note" role="status">{{ t('c_jurisdictions.restoration.no_finding', 'The tied review case has no constitutional finding yet. Confirmation will be refused until it does.') }}</p>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="eventTone(e.status)" :icon="eventIcon(e.status)">{{ plainState(e.status) }}</CivicChip>
                    </span>
                </li>
            </ul>

            <HistoryPager
                v-if="events.length"
                :pages="pagination"
                :first="pagination.first"
                :only="['events', 'pagination']"
                cursor-key="restoration_cursor"
                :label="t('c_jurisdictions.restoration.history_label', 'Restoration event history pages')"
            />
        </FrameCard>

        <FrameCard v-if="viewer" :title="t('c_jurisdictions.restoration.declare_title', 'Declare a restoration condition')">
            <p>{{ t('c_jurisdictions.restoration.declare_body', 'Declaration arms nothing on its own. A court must confirm the condition on the tied review case before the cascade runs (Art. VI §2).') }}</p>
            <form class="civ-form rs-form" @submit.prevent="declare">
                <label class="field" for="restore-jurisdiction">
                    <span class="field-label">{{ t('c_jurisdictions.restoration.lbl_jurisdiction', 'Jurisdiction') }}</span>
                    <input id="restore-jurisdiction" v-model="declareJurisdiction" class="field-input" :placeholder="t('c_jurisdictions.restoration.uuid_ph', 'UUID')" />
                </label>
                <label class="field" for="restore-condition">
                    <span class="field-label">{{ t('c_jurisdictions.restoration.lbl_condition', 'Condition') }}</span>
                    <select id="restore-condition" v-model="declareCondition" class="field-input">
                        <option v-for="c in conditions" :key="c" :value="c">{{ conditionCopy[c]?.title || plainState(c) }}</option>
                    </select>
                </label>
                <label class="field" for="restore-case">
                    <span class="field-label">{{ t('c_jurisdictions.restoration.lbl_case', 'Tied review case (optional)') }}</span>
                    <input id="restore-case" v-model="declareReviewCase" class="field-input" :placeholder="t('c_jurisdictions.restoration.case_ph', 'Review case UUID')" />
                </label>
                <div class="civ-actions">
                    <button type="submit" class="btn btn--primary btn--sm" :disabled="busyId === 'declare' || !declareJurisdiction.trim()">{{ t('c_jurisdictions.restoration.declare_btn', 'Declare the condition') }}</button>
                </div>
            </form>
        </FrameCard>
        <p v-else class="civ-note">{{ t('c_jurisdictions.restoration.signin_hint', 'Sign in with a current legislative seat to declare a condition or move an event forward.') }}</p>

        <div class="civ-split">
            <FrameCard :title="t('c_jurisdictions.restoration.legit_title', 'Legitimacy scoring')">
                <p>{{ t('c_jurisdictions.restoration.legit_body', 'When more than one body claims to be the government, three criteria decide: minimize consent violations, balance interests uniformly, govern effectively.') }}</p>
                <p class="civ-note">{{ t('c_jurisdictions.restoration.legit_citation', 'Legitimacy criteria: authority by consent.') }}</p>
            </FrameCard>
            <FrameCard :title="t('c_jurisdictions.restoration.def_title', 'Defensive forces')">
                <p>{{ t('c_jurisdictions.restoration.def_body_1', 'Forces are bound to protect the ') }}<strong>{{ t('c_jurisdictions.restoration.def_most_legit', 'most legitimate') }}</strong>{{ tail(t('c_jurisdictions.restoration.def_body_2', ' government, not the incumbent, not the strongest, not their own chain of command\'s preference. During restoration, elections, sessions, and courts that still function cannot be disrupted.')) }}</p>
                <p class="civ-note">{{ t('c_jurisdictions.restoration.def_citation', 'Defensive forces protect the most legitimate government.') }}</p>
            </FrameCard>
        </div>

        <template #about>
            <p>
                {{ t('c_jurisdictions.restoration.about', 'Restoration is also a founding path. Standing a world up from existing records is the same act as rebuilding one. Tier elections hand off to the bootstrap first election; tier 3 re-enters the jurisdiction bootstrap. Rebuilding is a branch, not an end state: the place returns to self-governing the moment a restored government is seated and certified.') }}
            </p>
        </template>
    </CivicPage>
</template>

<style scoped>
.rs-row { flex-wrap: wrap; align-items: flex-start; }
.rs-form { max-inline-size: 30rem; }
</style>
