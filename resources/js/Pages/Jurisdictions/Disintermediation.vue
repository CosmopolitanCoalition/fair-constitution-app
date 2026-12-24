<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Jurisdictions/Disintermediation — "Removing a middle layer" (design
 * contract: mockups/v3/jurisdictions/disintermediation.html).
 *
 * Art. V §8: an intermediary jurisdiction dissolves only when EVERY
 * constituent agrees (unanimity — one holdout stops it) AND the encompassing
 * jurisdiction consents. The dissolved layer's acts do not vanish — each
 * former CONSTITUENT inherits its own copy, full history preserved (the
 * ruled direction, 2026-07-28). The chamber-proposal door files a real
 * proposal; the parties are DERIVED from the proposing chamber's own place
 * in the hierarchy, never picked.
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
import { plainState } from '@/lib/plain.js';
import { tail } from '@/lib/joinText.js';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    processes: { type: Array, default: () => [] },
    door: { type: Object, default: () => ({ seat: null, proposable: false }) },
    pagination: { type: Object, default: () => ({ previous: null, next: null, first: '/jurisdictions/disintermediation' }) },
});

const submitting = ref(false);
const busyId = ref('');
const error = ref('');
const notice = ref('');

function propose() {
    submitting.value = true;
    router.post('/jurisdictions/disintermediation/propose', {}, {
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
        onError: (errors) => { error.value = Object.values(errors)[0] || t('c_jurisdictions.disintermediation.act_error', 'That action could not be completed. Please retry.'); },
        onSuccess: () => { notice.value = t('c_jurisdictions.disintermediation.act_done', 'Done. The consent meters below reflect the change.'); },
    });
}
const encompassingConsent = (p, consented) => act(p.id, `/jurisdictions/disintermediation/${p.id}/encompassing-consent`, { consented });
const consent = (p) => act(p.id, `/jurisdictions/disintermediation/${p.id}/consent`);
const finalize = (p) => act(p.id, `/jurisdictions/disintermediation/${p.id}/finalize`);

/* The stages of a dissolution, in order. Merged = every stage done; failed or
   expired = stopped at the stage it had reached. */
const steps = [
    { key: 'proposed', label: t('c_civic_frame.rd_di_step_proposed') },
    { key: 'constituents', label: t('c_civic_frame.rd_di_step_constituents') },
    { key: 'encompassing', label: t('c_civic_frame.rd_di_step_encompassing') },
    { key: 'fold', label: t('c_civic_frame.rd_di_step_fold') },
];
const stepOf = (p) => {
    if (!p.unanimity || p.unanimity.status !== 'passed') return 'constituents';
    if (p.encompassing_consent !== true) return 'encompassing';
    return 'fold';
};
const statusChip = (s) =>
    s === 'merged' || s === 'passed' ? { tone: 'ok', icon: 'check' }
        : s === 'failed' ? { tone: 'bad', icon: 'x' }
            : s === 'expired' ? { tone: 'muted', icon: 'clock' }
                : { tone: 'info', icon: 'clock' };
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_jurisdictions.disintermediation.title', 'Removing a middle layer')" :area="t('c_civic_frame.area_places')">
        <template #intro>
            {{ t('c_jurisdictions.disintermediation.intro', 'A middle layer of government dissolves, and its constituents answer directly to the level above, only when every constituent agrees and the encompassing jurisdiction consents. The dissolved layer\'s laws do not vanish: they fold into each remaining place\'s own law. Everyone inside agrees, the level above agrees, and only then do the laws fold down.') }}
        </template>

        <FrameCard :title="t('c_jurisdictions.disintermediation.consent_meters', 'Consent meters')">
            <CivicSteps :steps="steps" :current="null" :label="t('c_civic_frame.rd_di_steps_label')" />
            <p class="civ-note"><strong>{{ t('c_jurisdictions.disintermediation.unanimity_strong', 'Unanimity of constituents, not a supermajority.') }}</strong> {{ t('c_jurisdictions.disintermediation.unanimity_rest', 'One holdout stops the dissolution.') }}</p>
            <EmptyState v-if="processes.length === 0" icon="globe" :title="t('c_jurisdictions.disintermediation.none_strong', 'No live case.')"
                        :body="t('c_civic_frame.rd_di_none_body')" />
        </FrameCard>

        <p v-if="error && busyId === ''" class="civ-note" role="alert">{{ error }}</p>
        <p v-if="notice && busyId === ''" class="civ-note" role="status">{{ notice }}</p>

        <FrameCard v-for="p in processes" :key="p.id" :title="t('c_jurisdictions.disintermediation.process_title', { intermediary: p.intermediary, encompassing: p.encompassing })">
            <div class="civ-actions">
                <CivicChip :tone="statusChip(p.status).tone" :icon="statusChip(p.status).icon">{{ plainState(p.status) }}</CivicChip>
                <span class="civ-note">{{ t('c_civic_frame.rd_opened_on', { date: localeFmt.date(new Date(p.opened_at)) }) }}</span>
            </div>
            <CivicSteps :steps="steps" :current="stepOf(p)" :finished="p.status === 'merged'" :stopped="['failed', 'expired'].includes(p.status)" :label="t('c_civic_frame.rd_di_steps_label')" />

            <dl class="civ-facts">
                <template v-if="p.unanimity">
                    <dt>{{ t('c_jurisdictions.disintermediation.unanimity_label', 'Constituent unanimity') }}</dt>
                    <dd>
                        {{ t('c_jurisdictions.disintermediation.unanimity_body', { yes: p.unanimity.yes, total: p.unanimity.total, required: p.unanimity.required }) }}
                        <CivicChip :tone="statusChip(p.unanimity.status).tone">{{ plainState(p.unanimity.status) }}</CivicChip>
                    </dd>
                </template>
                <dt>{{ t('c_jurisdictions.disintermediation.encompassing_label', 'Encompassing consent') }}</dt>
                <dd>
                    {{ t('c_jurisdictions.disintermediation.encompassing_body', { name: p.encompassing }) }}
                    <CivicChip v-if="p.encompassing_consent === true" tone="ok" icon="check">{{ t('c_jurisdictions.disintermediation.encompassing_consented', 'consented') }}</CivicChip>
                    <CivicChip v-else-if="p.encompassing_consent === false" tone="bad" icon="x">{{ t('c_jurisdictions.disintermediation.encompassing_declined', 'declined') }}</CivicChip>
                    <CivicChip v-else tone="muted" icon="clock">{{ t('c_jurisdictions.disintermediation.encompassing_must_agree', 'the encompassing jurisdiction must agree') }}</CivicChip>
                </dd>
            </dl>

            <ul v-if="p.unanimity && p.unanimity.consents.length" class="frame-list">
                <li v-for="row in p.unanimity.consents" :key="row.jurisdiction" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ row.jurisdiction }}</span></span>
                    <span class="frame-row-end">
                        <CivicChip v-if="row.result === 'yes'" tone="ok" icon="check">{{ t('c_jurisdictions.disintermediation.result_passed', 'Dissolution act passed') }}</CivicChip>
                        <CivicChip v-else-if="row.result === 'no'" tone="bad" icon="x">{{ t('c_jurisdictions.disintermediation.result_declined', 'Declined: dissolution stopped') }}</CivicChip>
                        <CivicChip v-else tone="muted" icon="clock">{{ t('c_jurisdictions.disintermediation.result_pending', 'Pending') }}</CivicChip>
                    </span>
                </li>
            </ul>

            <template v-if="p.folded_acts.length">
                <h3 class="civ-section-title">{{ t('c_jurisdictions.disintermediation.folded_title', 'The folded law') }}</h3>
                <p class="civ-note">{{ t('c_jurisdictions.disintermediation.folded_body', 'Each former constituent inherited its own copy of every act, full version history preserved, so each can amend or repeal independently from now on.') }}</p>
                <ul class="frame-list">
                    <li v-for="(row, i) in p.folded_acts" :key="i" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.law }}</span>
                            <span class="frame-row-s">{{ t('c_jurisdictions.disintermediation.col_inherited', 'Inherited by') }}: {{ row.inherited_by }}</span>
                        </span>
                        <span class="frame-row-end"><CivicChip tone="ok" icon="check">{{ plainState(row.decision) }}</CivicChip></span>
                    </li>
                </ul>
                <p class="civ-note">{{ t('c_jurisdictions.disintermediation.folded_citation', 'Acts are incorporated into the former constituents, then published.') }}</p>
            </template>

            <!-- Lane middle-layer (W-0710): a merged process links to the closing of its layer. -->
            <p v-if="p.status === 'merged'"><a :href="`/jurisdictions/disintermediation/${p.id}/closing`" class="btn btn--secondary btn--sm">{{ t('c_personal.mdl_open_closing') }}</a></p>

            <div v-if="door.seat" class="civ-form frame-card-foot">
                <h3 class="civ-section-title">{{ t('c_jurisdictions.disintermediation.move_forward', 'Move this process forward') }}</h3>
                <div v-if="p.viewer_is_encompassing" class="civ-actions">
                    <span>{{ t('c_jurisdictions.disintermediation.encompassing_decision', 'Encompassing jurisdiction\'s decision') }}</span>
                    <button type="button" class="btn btn--primary btn--sm" :disabled="busyId === p.id || p.status !== 'open'" @click="encompassingConsent(p, true)">{{ t('c_jurisdictions.disintermediation.encompassing_consents', 'Encompassing consents') }}</button>
                    <button type="button" class="btn btn--secondary btn--sm" :disabled="busyId === p.id || p.status !== 'open'" @click="encompassingConsent(p, false)">{{ t('c_jurisdictions.disintermediation.encompassing_declines', 'Encompassing declines') }}</button>
                </div>
                <div class="civ-actions">
                    <button v-if="p.consentable_by_viewer" type="button" class="btn btn--secondary btn--sm" :disabled="busyId === p.id" @click="consent(p)">{{ t('c_jurisdictions.disintermediation.open_consent_vote', 'Open my chamber\'s consent vote') }}</button>
                    <button type="button" class="btn btn--primary btn--sm" :disabled="busyId === p.id || p.status !== 'open'" @click="finalize(p)">{{ t('c_jurisdictions.disintermediation.finalize', 'Finalize the dissolution') }}</button>
                </div>
                <p v-if="p.status !== 'open'" class="civ-note" role="status">{{ t('c_jurisdictions.disintermediation.process_closed', { state: plainState(p.status) }) }}</p>
                <p v-if="busyId === p.id" class="civ-note" role="status">{{ t('c_jurisdictions.disintermediation.working', 'Working…') }}</p>
            </div>
            <p v-else class="civ-note frame-card-foot">{{ t('c_jurisdictions.disintermediation.signin_hint', 'Sign in with a current legislative seat to record consent or finalize.') }}</p>
        </FrameCard>

        <HistoryPager
            v-if="processes.length"
            :pages="pagination"
            :first="pagination.first"
            :only="['processes', 'pagination']"
            cursor-key="disinter_cursor"
            :label="t('c_jurisdictions.disintermediation.history_label', 'Disintermediation process history pages')"
        />

        <FrameCard :title="t('c_jurisdictions.disintermediation.vote_title', 'The dissolution vote')">
            <p>{{ t('c_jurisdictions.disintermediation.vote_body', 'The vote is held in each constituent legislature and in the encompassing legislature. A representative proposes it in their own chamber; the parties follow from the chamber\'s place in the hierarchy.') }}</p>
            <template v-if="door.seat">
                <template v-if="door.proposable">
                    <p>{{ t('c_jurisdictions.disintermediation.proposing_1', 'Proposing as a member of the ') }}<strong>{{ door.seat.jurisdiction_name }}</strong>{{ tail(t('c_jurisdictions.disintermediation.proposing_2', ' legislature. The middle layer to dissolve is ')) }}<strong>{{ door.seat.jurisdiction_name }}</strong>{{ tail(t('c_jurisdictions.disintermediation.proposing_3', ' itself (')) }}{{ door.seat.child_count }}{{ t('c_jurisdictions.disintermediation.proposing_4', ' constituent places fold to its parent\'s level).') }}</p>
                    <div class="civ-actions">
                        <button type="button" class="btn btn--primary btn--sm" :disabled="submitting" @click="propose">{{ t('c_jurisdictions.disintermediation.open_proposal', 'Open the chamber proposal') }}</button>
                    </div>
                </template>
                <p v-else class="civ-note">{{ t('c_jurisdictions.disintermediation.not_middle', { name: door.seat.jurisdiction_name }) }}</p>
            </template>
            <p v-else class="civ-note">{{ t('c_jurisdictions.disintermediation.proposing_requires', 'Proposing requires a current legislative seat. Anyone may watch the process; only a seated representative may open it.') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_jurisdictions.disintermediation.chain_title', 'The chain after dissolution')">
            <p>{{ t('c_jurisdictions.disintermediation.chain_body', 'Each former constituent answers directly to the level above, and every resident\'s chain of places re-resolves automatically. You belong to every remaining level at once. The chain updates the moment the dissolution takes effect; nobody re-registers anything.') }}</p>
        </FrameCard>

        <template #about>
            <p>
                {{ t('c_jurisdictions.disintermediation.about_before', 'Every constituent and the encompassing jurisdiction vote; the intermediary\'s acts are inherited by each former constituent; the chain of places updates. The mirror-image growth path is ') }}<a href="/jurisdictions/union-formation" class="prose-link">{{ t('c_jurisdictions.disintermediation.about_link', 'union formation') }}</a>{{ t('c_jurisdictions.disintermediation.about_after', '. Once dissolved, the middle layer is gone; its former constituents remain self-governing throughout.') }}
            </p>
        </template>
    </CivicPage>
</template>
