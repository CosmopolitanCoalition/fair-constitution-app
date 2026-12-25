<script setup>
/**
 * Economy/AgreementDetail — one instrument, in full (design contract:
 * mockups/v3/economy/agreement-detail.html).
 *
 * PARTIES ONLY. The controller 404s this page to anyone who is not a party
 * — a non-party is not told the instrument exists, let alone its terms.
 *
 * NEGOTIATION (Wave 4): the base terms stay authoritative; a clause is a
 * negotiated AMENDMENT and a redline a pending change, both through the
 * F-IND-020 engine door (RedlineService). Accepting a change VOIDS the
 * signatures — a signature is on a specific text — so the parties re-sign the
 * changed instrument. A clause can never waive a right (Art. I floor); a
 * redline that declares a waiver is refused with a citation.
 */
import { computed } from 'vue';
import { Link, useForm, usePage, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import TradeTabs from '@/Components/Economy/TradeTabs.vue';
import SignatureSection from '@/Components/Signing/SignatureSection.vue';
import { formatWhen as formatWhenRaw } from '@/lib/money.js';
import { tail } from '@/lib/joinText.js';

defineOptions({ layout: AppShellV2 });
const { t, locale } = useI18n();
const formatWhen = (iso) => formatWhenRaw(iso, locale.value);

const props = defineProps({
    agreement: { type: Object, required: true },
    /** Negotiated amendments to the base terms (overlay); [] until proposed. */
    clauses: { type: Array, default: () => [] },
    /** Pending redlines awaiting accept / reject / withdraw. */
    redlines: { type: Array, default: () => [] },
    /** True for a live instrument (draft/offered/active); false once history. */
    can_negotiate: { type: Boolean, default: false },
    can_cosign: { type: Boolean, default: false },
    cosign_url: { type: String, default: null },
    my_id: { type: String, default: null },
});
const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const cosign = useForm({});
function countersign() {
    if (!props.can_cosign || !props.cosign_url || cosign.processing) return;
    cosign.post(props.cosign_url, { preserveScroll: true });
}

const resolve = (redlineId, how) =>
    router.post(`/economy/redlines/${redlineId}/${how}`, {}, { preserveScroll: true });

// One redline composer, subject_type fixed to this agreement's contract.
const redline = useForm({
    subject_type: 'org_contract',
    subject_id: props.agreement.id,
    clause_id: '',
    kind: 'add',
    body: '',
    rationale: '',
});
const propose = (clauseId, kind) => {
    redline.clause_id = clauseId ?? '';
    redline.kind = kind;
    redline.post('/economy/redlines', {
        preserveScroll: true,
        onSuccess: () => { redline.body = ''; redline.rationale = ''; },
    });
};

const KIND_LABEL = computed(() => ({
    labor_recurring: t('c_economy.agreement_detail.kind_labor_recurring', 'Labor: recurring'),
    labor_single: t('c_economy.agreement_detail.kind_labor_single', 'Labor: one-off'),
    commercial: t('c_economy.agreement_detail.kind_commercial', 'Commercial'),
    other: t('c_economy.agreement_detail.kind_other', 'Free-form'),
}));

const STATUS_LABEL = computed(() => ({
    draft: t('c_economy.agreement_detail.status_draft', 'Draft, not yet offered'),
    offered: t('c_economy.agreement_detail.status_offered', 'Offered, awaiting a signature'),
    active: t('c_economy.agreement_detail.status_active', 'Active, signed by both parties'),
    ended: t('c_economy.agreement_detail.status_ended', 'Ended'),
    voided: t('c_economy.agreement_detail.status_voided', 'Voided'),
}));
const STATUS_TONE = { draft: ['warn', 'clock'], offered: ['warn', 'clock'], active: ['ok', 'check'], ended: ['muted', 'minus'], voided: ['muted', 'x'] };
const statusTone = computed(() => STATUS_TONE[props.agreement.status] ?? ['muted', 'minus']);
/* A proposed change names its kind in plain words, never the stored code. */
const REDLINE_KIND = computed(() => ({
    add: t('c_orgspace_trade.redline_add'),
    edit: t('c_orgspace_trade.redline_edit'),
    strike: t('c_orgspace_trade.redline_strike'),
}));
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_economy.agreement_detail.title', 'Agreement')" :intro="t('c_economy.agreement_detail.intro', 'One instrument, on the record: the parties, the terms, and both signatures. The floor beneath it cannot be lowered by any clause.')">
            <Link href="/economy/agreements" class="btn btn--ghost btn--sm">{{ t('c_economy.agreement_detail.back_label', 'My agreements') }}</Link>
        </SpaceHead>
        <TradeTabs active="agreements" />

        <p class="econ-note"><Icon name="lock" size="sm" aria-hidden="true" /> {{ t('c_economy.agreement_detail.parties_only', 'This agreement is visible to its parties only.') }}</p>
        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-for="(error, key) in cosign.errors" :key="key" tone="warning" role="alert">{{ error }}</Banner>

        <div class="frame-grid">
            <section class="frame-card">
                <p class="agr-kind">{{ KIND_LABEL[agreement.kind] ?? t('c_economy.agreements.kind_fallback', 'Agreement') }}</p>
                <h2 class="agr-title">{{ agreement.org_name }} ↔ {{ agreement.counterparty }}</h2>
                <span class="frame-chip" :class="'frame-chip--' + statusTone[0]"><Icon :name="statusTone[1]" size="sm" aria-hidden="true" />{{ STATUS_LABEL[agreement.status] ?? t('c_economy.agreements.kind_fallback', 'Agreement') }}</span>
                <dl class="agr-dates">
                    <div v-if="agreement.created_at"><dt>{{ t('c_economy.agreement_detail.drafted', 'Drafted') }}</dt><dd>{{ formatWhen(agreement.created_at) }}</dd></div>
                    <div v-if="agreement.effective_at"><dt>{{ t('c_economy.agreement_detail.in_force_since', 'In force since') }}</dt><dd>{{ formatWhen(agreement.effective_at) }}</dd></div>
                    <div v-if="agreement.ended_at"><dt>{{ t('c_economy.agreement_detail.date_ended', 'Ended') }}</dt><dd>{{ formatWhen(agreement.ended_at) }}</dd></div>
                </dl>
            </section>

            <FrameCard :title="t('c_economy.agreement_detail.signatures_title', 'The signatures')">
                <ul class="frame-list">
                    <li class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ agreement.org_name }}</span>
                            <span v-if="agreement.signed_by_org" class="frame-row-s">{{ t('c_economy.agreement_detail.signed_when', { when: formatWhen(agreement.signed_by_org_at) }) }}<template v-if="agreement.org_signer"> {{ t('c_economy.agreement_detail.signed_by', { who: agreement.org_signer }) }}</template></span>
                        </span>
                        <span class="frame-chip" :class="agreement.signed_by_org ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="agreement.signed_by_org ? 'check' : 'clock'" size="sm" aria-hidden="true" />{{ agreement.signed_by_org ? t('c_economy.agreements.signed', 'signed') : t('c_economy.agreements.awaiting_signature', 'awaiting signature') }}</span>
                    </li>
                    <li class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ agreement.counterparty }}</span>
                            <span v-if="agreement.signed_by_counterparty" class="frame-row-s">{{ t('c_economy.agreement_detail.signed_when', { when: formatWhen(agreement.signed_by_counterparty_at) }) }}</span>
                        </span>
                        <span class="frame-chip" :class="agreement.signed_by_counterparty ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="agreement.signed_by_counterparty ? 'check' : 'clock'" size="sm" aria-hidden="true" />{{ agreement.signed_by_counterparty ? t('c_economy.agreements.signed', 'signed') : t('c_economy.agreements.awaiting_signature', 'awaiting signature') }}</span>
                    </li>
                </ul>
                <p class="econ-note">{{ t('c_economy.agreement_detail.both_sign_note', 'Both parties sign, or the agreement never takes effect. The record itself refuses an active contract with a missing signature.') }}</p>
            </FrameCard>

            <FrameCard v-if="can_cosign" :title="t('c_economy.agreement_detail.org_signature_title', 'Organization’s signature')">
                <p class="econ-note">{{ t('c_economy.agreement_detail.review_before_sign', { name: agreement.org_name }) }}</p>
                <p class="econ-note">{{ agreement.signed_by_counterparty ? t('c_economy.agreement_detail.cosign_note_signed', 'The other party has signed. Your countersignature puts this agreement into effect.') : t('c_economy.agreement_detail.cosign_note_unsigned', 'Your signature will be recorded. The agreement takes effect only after both parties sign.') }}</p>
                <form class="frame-card-foot" @submit.prevent="countersign">
                    <Btn type="submit" :disabled="cosign.processing || redline.processing">{{ cosign.processing ? t('c_economy.agreement_detail.countersigning', 'Countersigning…') : t('c_economy.agreement_detail.countersign', 'Countersign for the organization') }}</Btn>
                </form>
            </FrameCard>
        </div>

        <FrameCard :title="t('c_economy.agreement_detail.terms_title', 'The terms')">
            <p class="agr-terms-full">{{ agreement.terms_full }}</p>
        </FrameCard>

        <!-- W-1115: signatures by phone. Shows nothing with no signing program -->
        <SignatureSection type="org_contract" :id="agreement.id" />

        <!-- ----------------------------------------------- negotiation -->
        <FrameCard :title="t('c_economy.agreement_detail.negotiation_title', 'Negotiation')">
            <p class="econ-note">
                {{ t('c_economy.agreement_detail.negotiation_note_before', 'The terms above are the agreed base. A change is proposed as a redline; when the other party accepts, it amends the instrument and') }}
                <strong>{{ t('c_economy.agreement_detail.negotiation_note_strong', 'both signatures clear') }}</strong>{{ tail(t('c_economy.agreement_detail.negotiation_note_after', 'The parties re-sign the changed text. No clause may waive a constitutional right.'), '.') }}
            </p>

            <div v-if="clauses.length" class="agr-block">
                <h3>{{ t('c_economy.agreement_detail.amendments_heading', 'Amendments') }}</h3>
                <ul class="frame-list">
                    <li v-for="c in clauses" :key="c.id" class="frame-row">
                        <span class="frame-row-main"><span class="agr-body"><strong v-if="c.heading">{{ c.heading }}: </strong>{{ c.body }}</span></span>
                        <span v-if="can_negotiate" class="frame-row-end">
                            <button type="button" class="btn btn--ghost btn--sm" @click="propose(c.id, 'edit')">{{ t('c_economy.agreement_detail.propose_edit', 'Propose an edit') }}</button>
                            <button type="button" class="btn btn--ghost btn--sm" @click="propose(c.id, 'strike')">{{ t('c_economy.agreement_detail.propose_strike', 'Propose to strike') }}</button>
                        </span>
                    </li>
                </ul>
            </div>

            <div v-if="redlines.length" class="agr-block">
                <h3>{{ t('c_economy.agreement_detail.proposed_changes_heading', 'Proposed changes') }}</h3>
                <ul class="frame-list">
                    <li v-for="r in redlines" :key="r.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="agr-body"><strong>{{ REDLINE_KIND[r.kind] ?? t('c_orgspace_trade.redline_add') }}</strong>: {{ r.body }}</span>
                            <span v-if="r.rationale" class="frame-row-s">{{ t('c_economy.agreement_detail.redline_why', { rationale: r.rationale }) }}</span>
                        </span>
                        <span v-if="can_negotiate" class="frame-row-end">
                            <button v-if="r.is_mine" type="button" class="btn btn--ghost btn--sm" @click="resolve(r.id, 'withdraw')">{{ t('c_economy.agreement_detail.withdraw', 'Withdraw') }}</button>
                            <template v-else>
                                <button type="button" class="btn btn--primary btn--sm" @click="resolve(r.id, 'accept')">{{ t('c_economy.agreement_detail.accept_voids', 'Accept (voids signatures)') }}</button>
                                <button type="button" class="btn btn--ghost btn--sm" @click="resolve(r.id, 'reject')">{{ t('c_economy.agreement_detail.reject', 'Reject') }}</button>
                            </template>
                        </span>
                    </li>
                </ul>
            </div>

            <details v-if="can_negotiate" class="agr-propose">
                <summary>{{ t('c_economy.agreement_detail.propose_change_summary', 'Propose a change') }}</summary>
                <div class="agr-propose-body">
                    <textarea v-model="redline.body" class="field-input" rows="2" maxlength="10000" :aria-label="t('c_economy.agreement_detail.aria_proposed_amendment', 'Proposed amendment')" :placeholder="t('c_economy.agreement_detail.placeholder_amendment', 'The amendment you propose (added as a new clause)')"></textarea>
                    <input v-model="redline.rationale" class="field-input" type="text" maxlength="500" :aria-label="t('c_economy.agreement_detail.aria_reason', 'Reason for the amendment')" :placeholder="t('c_economy.agreement_detail.placeholder_why', 'Why (optional)')" />
                    <div class="frame-card-foot"><button type="button" class="btn btn--primary btn--sm" :disabled="redline.processing || !redline.body" @click="propose(null, 'add')">{{ t('c_economy.agreement_detail.propose_amendment_btn', 'Propose amendment') }}</button></div>
                    <p v-if="redline.errors.constitution" class="agr-err" role="alert">{{ redline.errors.constitution }}</p>
                </div>
            </details>
            <p v-else-if="!clauses.length && !redlines.length" class="econ-note">
                {{ t('c_orgspace_trade.history_note', { status: STATUS_LABEL[agreement.status] ?? '' }) }}
            </p>
        </FrameCard>

        <details class="frame-card agr-propose">
            <summary>{{ t('c_economy.agreement_detail.rights_summary', 'Rights protected in every agreement') }}</summary>
            <p class="agr-body">{{ t('c_economy.agreement_detail.rights_body', 'No clause in this or any agreement can waive, sell, or sign away a constitutional right: voting, candidacy, residency, petitioning, due process. A clause that tries is void in that part; the rest stands. No agreement may attach a fee or cost to exercising a civic right.') }}</p>
        </details>
    </div>
</template>

<style scoped>
.agr-kind { margin: 0; font-size: var(--text-sm); color: var(--gov-fg-muted); text-transform: uppercase; letter-spacing: .04em; }
.agr-title { margin: var(--space-1) 0 var(--space-2); font-size: var(--text-lg); overflow-wrap: anywhere; }
.agr-dates { display: flex; flex-wrap: wrap; gap: var(--space-3); margin: var(--space-3) 0 0; }
.agr-dates dt { font-size: var(--text-sm); color: var(--gov-fg-muted); }
.agr-dates dd { margin: 0; }
.agr-terms-full { white-space: pre-wrap; overflow-wrap: anywhere; margin: 0; }
.agr-body { overflow-wrap: anywhere; }
.agr-block { margin-block-start: var(--space-3); border-block-start: 1px solid var(--gov-border); padding-block-start: var(--space-3); }
.agr-block h3 { margin: 0 0 var(--space-2); font-size: var(--text-base); }
.agr-propose { margin-block-start: var(--space-3); }
.agr-propose > summary { cursor: pointer; display: flex; align-items: center; min-block-size: var(--frame-target, 2.75rem); font-weight: 600; }
.agr-propose-body { display: flex; flex-direction: column; gap: var(--space-2); max-inline-size: 40rem; margin-block-start: var(--space-2); }
.agr-err { margin: 0; color: var(--status-danger-fg, var(--gov-danger)); font-size: var(--text-sm); }
.econ-note { margin: var(--space-2) 0 0; font-size: var(--text-sm); color: var(--gov-fg-muted); overflow-wrap: anywhere; }
summary:focus-visible, a:focus-visible, button:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
</style>
