<script setup>
/**
 * Executive/OrderScopeCard — executive order scope-citation card (FE-D1;
 * PHASE_D_DESIGN_frontend.md §A.6). One .log-row per executive_orders
 * row; .log-row--rejected for rejections — append-only means the
 * rejection itself is appended.
 *
 * Rejected orders render the engine's `rejection_citation` VERBATIM
 * (executive-actions.html line 208 grammar: "Rejected pre-issuance:
 * {citation}") plus the load-bearing public-record chip
 * ("on the public record · #{seq}" → /system/public-records?seq=…) —
 * the order never took effect; the rejected attempt is on the record.
 *
 * Court review (lane court-paths): `review` carries the order's review facts
 * (case link, struck date, whether it is in force) and, for an issued order of a
 * place with a court, where a resident files a challenge (F-IND-017, kind
 * order_review). The engine decides who may file.
 */
import { computed, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import StateStrip from '@/Components/Ui/StateStrip.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';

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
    /** Adds the order body + the order-lifecycle StateStrip. */
    detailed: { type: Boolean, default: false },
    /** PHP-owned order machine (detailed mode); pages feed it as a prop. */
    machine: { type: Array, default: () => [] },
});

const rejected = computed(() => props.order.status === 'rejected_pre_issuance');

const STATUS_BADGES = {
    drafted: ['neutral', 'file-text', 'Drafted'],
    scope_validated: ['info', 'check', 'Scope validated'],
    issued: ['success', 'check', 'Issued'],
    rejected_pre_issuance: ['danger', 'x', 'Rejected pre-issuance'],
    reviewed: ['info', 'scale', 'Judicially reviewed'],
    under_review: ['info', 'scale', 'Under judicial review'],
    struck: ['danger', 'x', 'Struck'],
    revoked: ['neutral', 'minus', 'Revoked'],
};
const STATUS_LABELS = () => ({
    drafted: t('c_institution_components.order_scope_card.status_drafted', 'Drafted'),
    scope_validated: t('c_institution_components.order_scope_card.status_scope_validated', 'Scope validated'),
    issued: t('c_institution_components.order_scope_card.status_issued', 'Issued'),
    rejected_pre_issuance: t('c_institution_components.order_scope_card.status_rejected_pre_issuance', 'Rejected pre-issuance'),
    reviewed: t('c_institution_components.order_scope_card.status_reviewed', 'Judicially reviewed'),
    under_review: t('c_institution_components.order_scope_card.status_under_review', 'Under judicial review'),
    struck: t('c_institution_components.order_scope_card.status_struck', 'Struck'),
    revoked: t('c_institution_components.order_scope_card.status_revoked', 'Revoked'),
});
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

const badge = computed(() => {
    const entry = STATUS_BADGES[props.order.status];
    if (!entry) return { tone: 'neutral', icon: null, text: props.order.status };
    return { tone: entry[0], icon: entry[1], text: STATUS_LABELS()[props.order.status] ?? props.order.status };
});
</script>

<template>
    <div class="log-row" :class="{ 'log-row--rejected': rejected }">
        <span class="log-seq" data-no-i18n>{{ order.id_display }}</span>

        <div style="flex: 1 1 16rem; min-inline-size: 0">
            <strong>{{ order.title }}</strong>
            <span class="cc-small" style="display: block; color: var(--gov-fg-muted)">
                <template v-if="order.department">{{ order.department.name }} · </template>{{ order.issued_at_display }}
            </span>

            <!-- enabling-basis chip — the cited instrument -->
            <span class="cluster" style="gap: var(--space-2); margin-block-start: var(--space-1)">
                <a v-if="order.enabling" class="form-chip" :href="order.enabling.href">
                    <span class="form-id" data-no-i18n>{{ order.enabling.type === 'emergency_power' ? 'EMERGENCY POWER' : 'ENABLING ACT' }}</span>
                    {{ order.enabling.label }}
                </a>
                <span v-if="order.enabling?.type === 'emergency_power'" class="citation">
                    {{ t('c_institution_components.order_scope_card.emergency_scope', 'emergency methods widen the delegated scope only within the declared area and duration · Art. II §7 · CLK-03') }}
                </span>
            </span>

            <!-- rejection: the engine citation VERBATIM + the record chip -->
            <template v-if="rejected">
                <span class="citation" style="display: block; margin-block-start: var(--space-1)">
                    {{ t('c_institution_components.order_scope_card.rejected_citation', 'Rejected pre-issuance: {citation}', { named: { citation: order.rejection_citation } }) }}
                </span>
                <span class="cc-small" style="display: block">
                    {{ t('c_institution_components.order_scope_card.rejected_never_took_effect', 'The order never took effect; the rejected attempt is on the public record.') }}
                    <a v-if="order.public_record" :href="order.public_record.href" class="tag-chip" data-no-i18n>
                        on the public record · #{{ order.public_record.seq }}
                    </a>
                </span>
            </template>
            <span v-else-if="order.note" class="citation" style="display: block">{{ order.note }}</span>

            <template v-if="detailed">
                <p v-if="order.body" class="cc-small" style="margin-block: var(--space-2) 0; white-space: pre-wrap">{{ order.body }}</p>
                <div v-if="machine.length" style="margin-block-start: var(--space-2)">
                    <StateStrip :states="machine" :current="order.status" />
                </div>
            </template>
        </div>

        <span class="cluster" style="gap: var(--space-2)">
            <StatusBadge :tone="badge.tone" :icon="badge.icon">{{ badge.text }}</StatusBadge>
            <span v-if="order.status === 'issued'" class="tag-chip">{{ t('c_institution_components.order_scope_card.judicially_reviewable', 'judicially reviewable · Art. IV §5') }}</span>
            <!-- Lane court-paths: the review case link and whether the order is in force. -->
            <a v-if="order.review?.case" :href="order.review.case.href" class="tag-chip">
                {{ t('c_personal.cpa_review_case', 'Court case {docket}', { named: { docket: order.review.case.docket_no } }) }}
            </a>
            <span v-if="order.review && ['issued', 'under_review', 'struck'].includes(order.status)" class="tag-chip">
                {{ order.review.in_force ? t('c_personal.cpa_in_force', 'In force') : t('c_personal.cpa_not_in_force', 'Not in force') }}
            </span>
        </span>

        <div v-if="order.review && (order.review.struck_at || order.review.suspended || order.review.outcome === 'upheld' || order.review.file)" style="flex-basis: 100%">
            <p v-if="order.review.struck_at" class="cc-small">
                {{ t('c_personal.cpa_struck_on', 'The court struck this order on {date}. It has no effect from that day. Its text and history stay on the record.', { named: { date: order.review.struck_at } }) }}
            </p>
            <p v-else-if="order.review.suspended" class="cc-small">
                {{ t('c_personal.cpa_suspended', 'The court suspended this order while it reviews it.') }}
            </p>
            <p v-else-if="order.review.outcome === 'upheld'" class="cc-small">
                {{ t('c_personal.cpa_upheld', 'The court reviewed this order and left it in force.') }}
            </p>
            <template v-if="order.review.file">
                <button v-if="!challengeOpen" type="button" class="btn btn--ghost" @click="challengeOpen = true">
                    {{ t('c_personal.cpa_challenge_open', 'Ask the court to review this order') }}
                </button>
                <form v-else @submit.prevent="fileChallenge" class="stack" style="gap: var(--space-2)">
                    <p class="cc-small">{{ t('c_personal.cpa_challenge_gloss', 'Your challenge goes to {court}. The order stays in force while the court reviews it, unless the court decides otherwise.', { named: { court: order.review.file.court_name } }) }}</p>
                    <label :for="'cpa-title-' + order.review.file.executive_order_id">{{ t('c_personal.cpa_challenge_title', 'Title of your challenge') }}</label>
                    <input :id="'cpa-title-' + order.review.file.executive_order_id" v-model="challenge.title" class="field-input" type="text" required maxlength="255" />
                    <label :for="'cpa-claim-' + order.review.file.executive_order_id">{{ t('c_personal.cpa_challenge_claim', 'Why the order is wrong') }}</label>
                    <textarea :id="'cpa-claim-' + order.review.file.executive_order_id" v-model="challenge.statement_of_claim" class="field-input" rows="3"></textarea>
                    <p v-if="challengeError" role="alert" class="cc-small">{{ challengeError }}</p>
                    <span class="cluster" style="gap: var(--space-2)">
                        <button type="submit" class="btn" :disabled="challengeBusy">{{ t('c_personal.cpa_challenge_submit', 'File the challenge') }}</button>
                        <button type="button" class="btn btn--ghost" @click="challengeOpen = false">{{ t('c_personal.cpa_cancel', 'Cancel') }}</button>
                    </span>
                </form>
            </template>
        </div>
    </div>
</template>
