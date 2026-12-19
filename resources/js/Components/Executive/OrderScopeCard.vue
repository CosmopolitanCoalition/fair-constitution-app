<script setup>
/**
 * Executive/OrderScopeCard — one executive order on the order register, as a
 * frame row (lane R4c). An issued order and a rejected one sit on the same
 * register: a rejected order shows the engine's reason VERBATIM and the link to
 * its public record entry. The order never took effect; the attempt is recorded.
 *
 * Court review (lane court-paths): `review` carries the order's review facts
 * (case link, struck date, whether it is in force) and, for an issued order of a
 * place with a court, where a resident files a challenge. The engine decides who
 * may file.
 */
import { computed, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import CivicChip from '@/Components/Community/CivicChip.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';

const { t } = useI18n();

const props = defineProps({
    /**
     * executive_orders row:
     * { id_display:'EO-2031-14', title, department:{name}|null,
     *   issued_at_display, status:'drafted'|'scope_validated'|'issued'|
     *   'rejected_pre_issuance'|'reviewed'|'struck',
     *   enabling:{ type:'law'|'emergency_power', label, href },
     *   rejection_citation: string|null ← engine verbatim,
     *   note, body?, public_record:{ seq, href }|null, review:{status}|null }
     */
    order: { type: Object, required: true },
    /** Adds the order body and its step line. */
    detailed: { type: Boolean, default: false },
    /** The order machine (detailed mode); kept for callers that pass it. */
    machine: { type: Array, default: () => [] },
});

const rejected = computed(() => props.order.status === 'rejected_pre_issuance');

const STATUS = {
    drafted: ['muted', 'file-text'],
    scope_validated: ['info', 'check'],
    issued: ['ok', 'check'],
    rejected_pre_issuance: ['bad', 'x'],
    reviewed: ['info', 'scale'],
    under_review: ['info', 'scale'],
    struck: ['bad', 'x'],
    revoked: ['muted', 'minus'],
};
const STATUS_LABELS = () => ({
    drafted: t('c_institution_components.order_scope_card.status_drafted', 'Drafted'),
    scope_validated: t('c_institution_components.order_scope_card.status_scope_validated', 'Scope validated'),
    issued: t('c_institution_components.order_scope_card.status_issued', 'Issued'),
    rejected_pre_issuance: t('c_civic_courts.os_rejected'),
    reviewed: t('c_institution_components.order_scope_card.status_reviewed', 'Judicially reviewed'),
    under_review: t('c_institution_components.order_scope_card.status_under_review', 'Under judicial review'),
    struck: t('c_institution_components.order_scope_card.status_struck', 'Struck'),
    revoked: t('c_institution_components.order_scope_card.status_revoked', 'Revoked'),
});
const badge = computed(() => {
    const entry = STATUS[props.order.status] ?? ['muted', 'minus'];
    return { tone: entry[0], icon: entry[1], text: STATUS_LABELS()[props.order.status] ?? t('c_civic_frame.stage_unknown') };
});

/* The path of an order in words: drafted, scope checked, issued (or refused at the check). */
const orderSteps = computed(() => [
    { key: 'drafted', label: t('c_civic_courts.os_step_draft') },
    { key: 'scope_validated', label: t('c_civic_courts.os_step_check') },
    { key: 'issued', label: rejected.value ? t('c_civic_courts.os_step_refused') : t('c_civic_courts.os_step_issued') },
]);
const stepCurrent = computed(() => (rejected.value ? 'scope_validated' : props.order.status === 'drafted' ? 'drafted' : props.order.status === 'scope_validated' ? 'issued' : null));
const stepFinished = computed(() => !rejected.value && !['drafted', 'scope_validated'].includes(props.order.status));

// Lane court-paths: the challenge form, opened on request.
const challengeOpen = ref(false);
const challengeBusy = ref(false);
const challengeError = ref('');
const challenge = reactive({ title: '', statement_of_claim: '' });
function fileChallenge() {
    const file = props.order.review?.file;
    if (!file || challengeBusy.value) return;
    router.post(file.url, {
        kind: file.kind,
        executive_order_id: file.executive_order_id,
        title: challenge.title,
        statement_of_claim: challenge.statement_of_claim,
    }, {
        preserveScroll: true,
        onStart: () => { challengeBusy.value = true; challengeError.value = ''; },
        onError: (errors) => { challengeError.value = Object.values(errors).flat().join(' '); },
        onSuccess: () => { challengeOpen.value = false; challenge.title = ''; challenge.statement_of_claim = ''; },
        onFinish: () => { challengeBusy.value = false; },
    });
}

// Ruling 2026-12-19 (`legislature-answers-order`): a member of the legislature moves to strike the order.
const strikeOpen = ref(false);
const strikeBusy = ref(false);
const strikeError = ref('');
const strikeReason = ref('');
function moveStrike() {
    const url = props.order.strike?.url;
    if (!url || strikeBusy.value) return;
    router.post(url, { reason: strikeReason.value }, {
        preserveScroll: true,
        onStart: () => { strikeBusy.value = true; strikeError.value = ''; },
        onError: (errors) => { strikeError.value = Object.values(errors).flat().join(' '); },
        onSuccess: () => { strikeOpen.value = false; strikeReason.value = ''; },
        onFinish: () => { strikeBusy.value = false; },
    });
}
</script>

<template>
    <div class="os-order" :class="{ 'os-order--rejected': rejected }">
        <div class="frame-row os-head">
            <span class="frame-row-main">
                <span class="frame-row-t">{{ order.title }}</span>
                <span class="frame-row-s">
                    <span data-no-i18n>{{ order.id_display }}</span>
                    <template v-if="order.department"> · {{ order.department.name }}</template>
                    <template v-if="order.issued_at_display"> · {{ order.issued_at_display }}</template>
                </span>
            </span>
            <span class="frame-row-end">
                <CivicChip :tone="badge.tone" :icon="badge.icon">{{ badge.text }}</CivicChip>
                <CivicChip v-if="order.review && ['issued', 'under_review', 'struck'].includes(order.status)" :tone="order.review.in_force ? 'ok' : 'muted'" :icon="order.review.in_force ? 'check' : 'minus'">
                    {{ order.review.in_force ? t('c_personal.cpa_in_force', 'In force') : t('c_personal.cpa_not_in_force', 'Not in force') }}
                </CivicChip>
            </span>
        </div>

        <p v-if="order.enabling" class="os-line">
            {{ order.enabling.type === 'emergency_power' ? t('c_civic_courts.os_basis_power') : t('c_civic_courts.os_basis_act') }}
            <a :href="order.enabling.href">{{ order.enabling.label }}</a>
            <template v-if="order.enabling.type === 'emergency_power'"> {{ t('c_civic_courts.os_power_note') }}</template>
        </p>

        <!-- rejection: the engine's reason VERBATIM + the record link -->
        <template v-if="rejected">
            <p class="os-line os-reason">{{ t('c_civic_courts.os_rejected_reason', { reason: order.rejection_citation ?? '' }) }}</p>
            <p class="os-line">
                {{ t('c_institution_components.order_scope_card.rejected_never_took_effect', 'The order never took effect; the rejected attempt is on the public record.') }}
                <a v-if="order.public_record" :href="order.public_record.href">{{ t('c_civic_courts.os_record_entry', { seq: order.public_record.seq }) }}</a>
            </p>
        </template>
        <p v-else-if="order.note" class="os-line">{{ order.note }}</p>
        <p v-if="order.status === 'issued' && !order.review?.case" class="os-line">{{ t('c_civic_courts.os_reviewable') }}</p>
        <p v-if="order.review?.case" class="os-line">
            <a :href="order.review.case.href">{{ t('c_personal.cpa_review_case', 'Court case {docket}', { named: { docket: order.review.case.docket_no } }) }}</a>
        </p>

        <template v-if="detailed">
            <CivicSteps :steps="orderSteps" :current="stepCurrent" :finished="stepFinished" :stopped="rejected" :label="t('c_civic_courts.os_steps_label')" />
            <p v-if="order.body" class="os-body">{{ order.body }}</p>
        </template>

        <div v-if="order.strike && (order.strike.struck_by === 'legislature' || order.strike.vote_open || order.strike.url)" class="os-review">
            <p v-if="order.strike.struck_by === 'legislature'" class="os-line">
                {{ order.review?.struck_at ? t('c_civic_courts.os_struck_leg_on', { date: order.review.struck_at }) : t('c_civic_courts.os_struck_leg') }}
                <a v-if="order.strike.votes_href" :href="order.strike.votes_href">{{ t('c_civic_courts.os_strike_votes') }}</a>
            </p>
            <p v-else-if="order.strike.vote_open" class="os-line">
                {{ t('c_civic_courts.os_strike_vote_open') }}
                <a v-if="order.strike.votes_href" :href="order.strike.votes_href">{{ t('c_civic_courts.os_strike_votes') }}</a>
            </p>
            <template v-if="order.strike.url">
                <button v-if="!strikeOpen" type="button" class="btn btn--ghost btn--sm" @click="strikeOpen = true">{{ t('c_civic_courts.os_strike_open') }}</button>
                <form v-else class="os-form" @submit.prevent="moveStrike">
                    <p class="os-line">{{ t('c_civic_courts.os_strike_gloss') }}</p>
                    <label :for="'os-strike-' + order.id_display">{{ t('c_civic_courts.os_strike_reason') }}</label>
                    <textarea :id="'os-strike-' + order.id_display" v-model="strikeReason" class="field-input" rows="3" required maxlength="2000"></textarea>
                    <p v-if="strikeError" role="alert" class="os-line">{{ strikeError }}</p>
                    <span class="os-buttons">
                        <button type="submit" class="btn btn--primary btn--sm" :disabled="strikeBusy">{{ t('c_civic_courts.os_strike_submit') }}</button>
                        <button type="button" class="btn btn--ghost btn--sm" @click="strikeOpen = false">{{ t('c_personal.cpa_cancel', 'Cancel') }}</button>
                    </span>
                </form>
            </template>
        </div>

        <div v-if="order.review && ((order.review.struck_at && order.strike?.struck_by !== 'legislature') || order.review.suspended || order.review.outcome === 'upheld' || order.review.file)" class="os-review">
            <p v-if="order.review.struck_at && order.strike?.struck_by !== 'legislature'" class="os-line">
                {{ t('c_personal.cpa_struck_on', 'The court struck this order on {date}. It has no effect from that day. Its text and history stay on the record.', { named: { date: order.review.struck_at } }) }}
            </p>
            <p v-else-if="order.review.suspended" class="os-line">
                {{ t('c_personal.cpa_suspended', 'The court suspended this order while it reviews it.') }}
            </p>
            <p v-else-if="order.review.outcome === 'upheld'" class="os-line">
                {{ t('c_personal.cpa_upheld', 'The court reviewed this order and left it in force.') }}
            </p>
            <template v-if="order.review.file">
                <button v-if="!challengeOpen" type="button" class="btn btn--ghost btn--sm" @click="challengeOpen = true">
                    {{ t('c_personal.cpa_challenge_open', 'Ask the court to review this order') }}
                </button>
                <form v-else class="os-form" @submit.prevent="fileChallenge">
                    <p class="os-line">{{ t('c_personal.cpa_challenge_gloss', 'Your challenge goes to {court}. The order stays in force while the court reviews it, unless the court decides otherwise.', { named: { court: order.review.file.court_name } }) }}</p>
                    <label :for="'cpa-title-' + order.review.file.executive_order_id">{{ t('c_personal.cpa_challenge_title', 'Title of your challenge') }}</label>
                    <input :id="'cpa-title-' + order.review.file.executive_order_id" v-model="challenge.title" class="field-input" type="text" required maxlength="255" />
                    <label :for="'cpa-claim-' + order.review.file.executive_order_id">{{ t('c_personal.cpa_challenge_claim', 'Why the order is wrong') }}</label>
                    <textarea :id="'cpa-claim-' + order.review.file.executive_order_id" v-model="challenge.statement_of_claim" class="field-input" rows="3"></textarea>
                    <p v-if="challengeError" role="alert" class="os-line">{{ challengeError }}</p>
                    <span class="os-buttons">
                        <button type="submit" class="btn btn--primary btn--sm" :disabled="challengeBusy">{{ t('c_personal.cpa_challenge_submit', 'File the challenge') }}</button>
                        <button type="button" class="btn btn--ghost btn--sm" @click="challengeOpen = false">{{ t('c_personal.cpa_cancel', 'Cancel') }}</button>
                    </span>
                </form>
            </template>
        </div>
    </div>
</template>

<style scoped>
.os-order { display: flex; flex-direction: column; gap: var(--space-2); padding-block: var(--space-3); border-block-start: 1px solid var(--gov-border); min-inline-size: 0; }
.os-order:first-child { border-block-start: 0; padding-block-start: 0; }
.os-order--rejected { border-inline-start: 4px solid var(--status-danger, var(--gov-border-strong)); padding-inline-start: var(--space-3); }
.os-head { padding: 0; border: 0; }
.os-line { margin: 0; color: var(--gov-fg-muted); font-size: var(--text-sm); max-inline-size: 65ch; overflow-wrap: anywhere; }
.os-reason { color: var(--gov-fg); }
.os-body { margin: 0; white-space: pre-wrap; max-inline-size: 65ch; overflow-wrap: anywhere; }
.os-review { display: flex; flex-direction: column; gap: var(--space-2); }
.os-form { display: flex; flex-direction: column; gap: var(--space-2); max-inline-size: 40rem; }
.os-buttons { display: flex; flex-wrap: wrap; gap: var(--space-2); }
</style>
