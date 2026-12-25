<script setup>
/**
 * Organizations/TransfersConversions — FE-D9 (PHASE_D_DESIGN_frontend.md
 * §B.11; surface organizations/transfers-conversions).
 *
 * Four constitutional ownership paths, each its own card:
 *   1. Mutual transfer — F-ORG-005, BOTH consents on record (no hostile path).
 *   2. Monopoly acquisition — F-LEG-026, a legislative act at ORDINARY
 *      majority of all serving (the ONLY path overriding owner consent),
 *      compensation ≥ the recorded fair-market floor (hardened · Art. III
 *      §5). LifecycleTracker over the 5 stages; the vote stage renders a
 *      MAJORITY VoteTally; compensation renders the HardenedChip floor.
 *   3. Public↔private conversion — F-ORG-006 request → F-LEG-027 bill.
 *   4. Internal restructuring (owner consent per the structure's own rules)
 *      + voluntary dissolution (F-ORG-007) and court-ordered dissolution.
 *
 * CONSTITUTIONAL POSTURE — pure renderer: the acquisition vote numbers are
 * engine snapshots; the floor + compensation are recorded facts. Every POST
 * runs through the engine; a ConstitutionalViolation renders verbatim in
 * the emergency Banner with its citation.
 */
import { computed } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import OrganizationNav from '@/Components/Organizations/OrganizationNav.vue';
import Icon from '@/Components/Ui/Icon.vue';
import LifecycleTracker from '@/Components/Ui/LifecycleTracker.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import VoteTally from '@/Components/Legislature/VoteTally.vue';
import { formatMoney } from '@/lib/money.js';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });
const { t, te } = useI18n();
/* A stored word in plain words: a catalogue word when one exists, else the word with spaces. Never a raw code. */
const plain = (group, v) => {
    if (v === null || v === undefined || v === '') return noneWord();
    const key = 'c_orgspace_gov.' + group + '_' + v;
    if (typeof te === 'function' && te(key)) return t(key);
    const s = String(v).replaceAll('_', ' ');
    return s.charAt(0).toUpperCase() + s.slice(1);
};
/* The form each act files under. The page used to set it through the shared form card; it rides every post here. */
const withForm = (id) => (data) => ({ ...data, form_id: id });

const props = defineProps({
    surface: { type: Object, required: true },
    focus: { type: Object, default: null },
    transfers: { type: Array, default: () => [] },
    acquisitions: { type: Array, default: () => [] },
    conversions: { type: Array, default: () => [] },
    restructurings: { type: Array, default: () => [] },
    dissolutions: { type: Array, default: () => [] },
    deepLinks: { type: Object, default: () => ({}) },
    can: { type: Object, default: () => ({}) },
    urls: { type: Object, default: null },
    /* Lane court-paths: { url, court_name, kind, organization_id } | null. */
    judicialDissolution: { type: Object, default: null },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

/* Forms — all target the focused org (?org=); the engine binds the agent. */
const transferForm = useForm({ to_party_type: 'organizations', to_party_id: '', terms: '' });
const conversionForm = useForm({ direction: 'private_to_cgc', rationale: '' });
const dissolutionForm = useForm({ reason: '' });

function submitTransfer() {
    if (!props.urls?.transfer) return;
    transferForm.transform(withForm('F-ORG-005')).post(props.urls.transfer, { preserveScroll: true, onSuccess: () => transferForm.reset() });
}
function consentTransfer(consentUrl) {
    router.post(consentUrl, {}, { preserveScroll: true });
}
function submitConversion() {
    if (!props.urls?.conversionRequest) return;
    conversionForm.transform(withForm('F-ORG-006')).post(props.urls.conversionRequest, { preserveScroll: true, onSuccess: () => conversionForm.reset() });
}
function submitDissolution() {
    if (!props.urls?.dissolution) return;
    dissolutionForm.transform(withForm('F-ORG-007')).post(props.urls.dissolution, { preserveScroll: true, onSuccess: () => dissolutionForm.reset() });
}

/* Lane court-paths: a resident asks the court to dissolve this organization (F-IND-017, kind org_dissolution). */
const courtForm = useForm({ title: '', statement_of_claim: '' });
function submitCourtDissolution() {
    const file = props.judicialDissolution;
    if (!file) return;
    courtForm.transform((data) => ({ ...data, kind: file.kind, organization_id: file.organization_id }))
        .post(file.url, { preserveScroll: true, onSuccess: () => courtForm.reset() });
}

/* F-ORG-009 — the owners' act. Proposing consents; the consent that meets
   the current structure's own rule adopts, in the same act. */
const restructureForm = useForm({ to_structure: 'partnership' });

function submitRestructure() {
    if (!props.urls?.restructure) return;
    restructureForm.transform(withForm('F-ORG-009')).post(props.urls.restructure, { preserveScroll: true, onSuccess: () => restructureForm.reset() });
}
function consentRestructure(consentUrl) {
    router.post(consentUrl, {}, { preserveScroll: true });
}

/* The 5 monopoly-acquisition stages (mockup order). stage_index is a server
   snapshot read off the conversion status — never computed as policy here. */
const acquisitionStages = [
    t('c_institutions.transfers_conversions.stage_finding', 'Legislative finding'),
    t('c_orgspace_gov.stage_vote'),
    t('c_institutions.transfers_conversions.stage_compensation', 'Compensation ≥ fair market'),
    t('c_institutions.transfers_conversions.stage_conversion', 'Conversion to CGC'),
    t('c_institutions.transfers_conversions.stage_governors', 'Founding governor seats offered'),
];

function transferStatusTone(status) {
    return { proposed: 'info', consented: 'warn', completed: 'ok', abandoned: 'muted' }[status] ?? 'muted';
}
function consentBadge(at) {
    return at
        ? { tone: 'ok', icon: 'check', text: t('c_institutions.transfers_conversions.consented_at', { at }) }
        : { tone: 'muted', icon: 'clock', text: t('c_institutions.transfers_conversions.awaiting_consent', 'awaiting consent') };
}
</script>

<template>
    <div class="frame-page">
        <OrganizationNav v-if="focus" :organization="focus" current="ownership" :intro="t('c_orgspace_gov.own_intro')" />
        <SpaceHead v-else space="organizations" :title="t('c_institutions.transfers_conversions.page_title', 'Transfers and conversions')" :intro="t('c_orgspace_gov.own_intro')" />

        <p v-if="flashStatus" class="og-note og-note--ok" role="status"><Icon name="check" size="sm" />{{ flashStatus }}</p>
        <p v-if="constitutionError" class="og-note og-note--warn" role="alert"><Icon name="alert-triangle" size="sm" />{{ constitutionError }}</p>

        <EmptyState v-if="!focus" icon="building" :title="t('c_institutions.transfers_conversions.choose_org_title', 'Choose an organization to manage ownership changes.')" :body="t('c_orgspace_gov.choose_org_body')">
            <Link href="/organizations" class="btn btn--primary btn--sm">{{ t('c_institutions.transfers_conversions.find_org_link', 'Find an organization') }}</Link>
        </EmptyState>

        <!-- ============================ 1. mutual transfer ============== -->
        <FrameCard :title="t('c_institutions.transfers_conversions.transfer_title', 'Mutual transfer: both consents required')">
            <p class="og-text">{{ t('c_orgspace_gov.transfer_body') }}</p>
            <ul v-if="transfers.length" class="frame-list">
                <li v-for="row in transfers" :key="row.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">
                            <Link v-if="row.from" :href="row.from.href">{{ row.from.name }}</Link><template v-else>{{ noneWord() }}</template>
                            <Icon name="arrow-right" size="sm" />
                            {{ row.to.name }} <span class="og-soft">({{ plain('party', row.to.type) }})</span>
                        </span>
                        <span class="og-chips">
                            <span class="frame-chip" :class="'frame-chip--' + consentBadge(row.consent_a_at).tone"><Icon :name="consentBadge(row.consent_a_at).icon" size="sm" />{{ t('c_institutions.transfers_conversions.consent_from', 'from:') }} {{ consentBadge(row.consent_a_at).text }}</span>
                            <span class="frame-chip" :class="'frame-chip--' + consentBadge(row.consent_b_at).tone"><Icon :name="consentBadge(row.consent_b_at).icon" size="sm" />{{ t('c_institutions.transfers_conversions.consent_to', 'to:') }} {{ consentBadge(row.consent_b_at).text }}</span>
                        </span>
                        <span v-if="row.ffc_synced_at" class="frame-row-s">{{ t('c_orgspace_gov.shared_with_boxes', { at: row.ffc_synced_at }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="'frame-chip--' + transferStatusTone(row.status)"><Icon name="file-text" size="sm" />{{ plain('status', row.status) }}</span>
                        <button v-if="can.initiateTransfer && row.status === 'proposed' && !row.consent_b_at" type="button" class="btn btn--primary btn--sm" @click="consentTransfer(row.consent_url)">
                            {{ t('c_orgspace_gov.consent_transferee') }}
                        </button>
                    </span>
                </li>
            </ul>
            <p v-else class="og-muted">{{ t('c_institutions.transfers_conversions.no_transfers', 'No transfers on record.') }}</p>

            <form v-if="urls?.transfer" class="og-form" @submit.prevent="submitTransfer">
                <h3>{{ t('c_institutions.transfers_conversions.transfer_submit', 'Initiate transfer') }}</h3>
                <input type="hidden" name="form_id" value="F-ORG-005" />
                <label for="tc-to-type">{{ t('c_institutions.transfers_conversions.f_transferee_type', 'Transferee type') }}</label>
                <select id="tc-to-type" v-model="transferForm.to_party_type" class="select" required>
                    <option value="organizations">{{ t('c_institutions.transfers_conversions.opt_organization', 'Organization') }}</option>
                    <option value="users">{{ t('c_institutions.transfers_conversions.opt_individual', 'Individual') }}</option>
                </select>
                <p v-if="transferForm.errors.to_party_type" class="og-err" role="alert">{{ transferForm.errors.to_party_type }}</p>
                <label for="tc-to-id">{{ t('c_orgspace_gov.transferee_ref') }}</label>
                <input id="tc-to-id" v-model="transferForm.to_party_id" class="input" type="text" required aria-describedby="tc-to-id-hint" :aria-invalid="transferForm.errors.to_party_id ? 'true' : undefined" />
                <p id="tc-to-id-hint" class="og-muted">{{ t('c_orgspace_gov.transferee_ref_hint') }}</p>
                <p v-if="transferForm.errors.to_party_id" class="og-err" role="alert">{{ transferForm.errors.to_party_id }}</p>
                <label for="tc-terms">{{ t('c_institutions.transfers_conversions.f_terms', 'Terms') }}</label>
                <textarea id="tc-terms" v-model="transferForm.terms" class="input" rows="2"></textarea>
                <p v-if="transferForm.errors.terms" class="og-err" role="alert">{{ transferForm.errors.terms }}</p>
                <div><button type="submit" class="btn btn--primary" :disabled="transferForm.processing">{{ transferForm.processing ? t('c_institutions.transfers_conversions.transfer_processing', 'Initiating…') : t('c_institutions.transfers_conversions.transfer_submit', 'Initiate transfer') }}</button></div>
            </form>
        </FrameCard>

        <!-- ====================== 2. monopoly acquisition =============== -->
        <FrameCard :title="t('c_institutions.transfers_conversions.acquisition_title', 'Monopoly acquisition: the one path that overrides owner consent')">
            <p class="og-text">{{ t('c_orgspace_gov.acquisition_body') }}</p>
            <div v-if="deepLinks.monopolyAcquisition" class="frame-card-foot">
                <Link :href="deepLinks.monopolyAcquisition" class="btn btn--ghost btn--sm">{{ t('c_orgspace_gov.intro_monopoly_bill') }}</Link>
            </div>

            <template v-if="acquisitions.length">
                <section v-for="(acq, i) in acquisitions" :key="i" class="og-inset">
                    <h3>{{ acq.org ? acq.org.name : t('c_institutions.transfers_conversions.unknown_org', 'unknown organization') }}</h3>
                    <div class="og-scroll"><LifecycleTracker :stages="acquisitionStages" :current="acquisitionStages[acq.stage_index] ?? acquisitionStages[0]" /></div>
                    <div v-if="acq.vote">
                        <p class="og-muted">{{ t('c_orgspace_gov.acquisition_vote_note') }}</p>
                        <div class="og-scroll"><VoteTally v-bind="acq.vote.tally" :basis="t('c_institutions.transfers_conversions.acquisition_vote_basis', 'Art. III §5 · ordinary majority')" /></div>
                    </div>
                    <p v-if="acq.compensation?.fair_market_floor" class="og-chips">
                        <span class="frame-chip frame-chip--info"><Icon name="shield" size="sm" />{{ t('c_orgspace_gov.floor_protected') }}</span>
                        <span class="og-muted">{{ t('c_orgspace_gov.compensation_line', { amount: acq.compensation.amount ? formatMoney(acq.compensation.amount) : noneWord(), floor: formatMoney(acq.compensation.fair_market_floor) }) }}</span>
                    </p>
                    <div v-if="acq.governor_offers?.length">
                        <p class="og-muted">{{ t('c_institutions.transfers_conversions.governor_offers_note', 'Founding governor seats offered to the prior board') }}</p>
                        <ul class="frame-list">
                            <li v-for="(offer, oi) in acq.governor_offers" :key="offer.user_id ?? oi" class="frame-row">
                                <span class="frame-row-main"><span class="frame-row-t">{{ t('c_orgspace_gov.prior_member_n', { n: oi + 1 }) }}</span></span>
                                <span class="frame-row-end"><span class="frame-chip" :class="{ accepted: 'frame-chip--ok', declined: 'frame-chip--muted' }[offer.status] ?? 'frame-chip--info'"><Icon :name="offer.status === 'accepted' ? 'check' : offer.status === 'declined' ? 'x' : 'clock'" size="sm" />{{ plain('offer', offer.status) }}</span></span>
                            </li>
                        </ul>
                    </div>
                </section>
            </template>
            <p v-else class="og-muted">{{ t('c_institutions.transfers_conversions.no_acquisitions', 'No monopoly acquisitions on record.') }}</p>
        </FrameCard>

        <!-- ==================== 3. public ↔ private conversion ========== -->
        <FrameCard :title="t('c_institutions.transfers_conversions.conversion_title', 'Public ↔ private conversion')">
            <p class="og-text">{{ t('c_orgspace_gov.conversion_body') }}</p>
            <div v-if="deepLinks.cgcReorgSale" class="frame-card-foot">
                <Link :href="deepLinks.cgcReorgSale" class="btn btn--ghost btn--sm">{{ t('c_orgspace_gov.intro_cgc_bill') }}</Link>
            </div>
            <ul v-if="conversions.length" class="frame-list">
                <li v-for="(row, i) in conversions" :key="row.id ?? i" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t"><Link v-if="row.org" :href="row.org.href">{{ row.org.name }}</Link><template v-else>{{ noneWord() }}</template></span>
                        <span class="frame-row-s">{{ plain('direction', row.direction) }} · {{ plain('via', row.via) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip frame-chip--info"><Icon name="file-text" size="sm" />{{ plain('status', row.status) }}</span>
                        <Link v-if="row.authorizing_act" :href="row.authorizing_act.href" class="btn btn--ghost btn--sm">{{ t('c_orgspace_gov.see_act') }}</Link>
                    </span>
                </li>
            </ul>
            <p v-else class="og-muted">{{ t('c_institutions.transfers_conversions.no_conversions', 'No conversions on record.') }}</p>

            <form v-if="urls?.conversionRequest" class="og-form" @submit.prevent="submitConversion">
                <h3>{{ t('c_institutions.transfers_conversions.conversion_submit', 'File conversion request') }}</h3>
                <input type="hidden" name="form_id" value="F-ORG-006" />
                <label for="tc-direction">{{ t('c_institutions.transfers_conversions.f_direction', 'Direction') }}</label>
                <select id="tc-direction" v-model="conversionForm.direction" class="select" required>
                    <option value="private_to_cgc">{{ t('c_institutions.transfers_conversions.opt_private_to_cgc', 'Private → Common Good Corporation') }}</option>
                    <option value="cgc_to_private">{{ t('c_institutions.transfers_conversions.opt_cgc_to_private', 'Common Good Corporation → private (sale)') }}</option>
                </select>
                <p v-if="conversionForm.errors.direction" class="og-err" role="alert">{{ conversionForm.errors.direction }}</p>
                <label for="tc-rationale">{{ t('c_institutions.transfers_conversions.f_rationale', 'Rationale') }}</label>
                <textarea id="tc-rationale" v-model="conversionForm.rationale" class="input" rows="3"></textarea>
                <p v-if="conversionForm.errors.rationale" class="og-err" role="alert">{{ conversionForm.errors.rationale }}</p>
                <div><button type="submit" class="btn btn--primary" :disabled="conversionForm.processing">{{ conversionForm.processing ? t('c_institutions.transfers_conversions.conversion_processing', 'Filing…') : t('c_institutions.transfers_conversions.conversion_submit', 'File conversion request') }}</button></div>
            </form>
        </FrameCard>

        <!-- ============ 4. internal restructuring + dissolution ========= -->
        <FrameCard :title="t('c_institutions.transfers_conversions.restructuring_title', 'Internal restructuring and dissolution')">
            <p class="og-text">{{ t('c_institutions.transfers_conversions.restructuring_body', 'Internal restructuring needs no legislature: owner consent per the current structure\'s own rules (a partnership change, for instance, requires unanimity of partners). Structure history is preserved on the public record.') }}</p>
            <ul v-if="restructurings.length" class="frame-list">
                <li v-for="(row, i) in restructurings" :key="row.id ?? i" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t"><Link v-if="row.org" :href="row.org.href">{{ row.org.name }}</Link><template v-else>{{ noneWord() }}</template></span>
                        <span class="frame-row-s">{{ plain('structure', row.from_structure) }} <Icon name="arrow-right" size="sm" /> {{ plain('structure', row.to_structure) }}<template v-if="row.at"> · {{ row.at }}</template></span>
                        <span v-if="row.rule_applied" class="frame-row-s">{{ t('c_orgspace_gov.rule_applied', { rule: plain('rule', row.rule_applied) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="row.status === 'adopted'" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_institutions.transfers_conversions.adopted', 'adopted') }}</span>
                        <template v-else>
                            <span class="frame-chip frame-chip--info"><Icon name="users" size="sm" />{{ t('c_institutions.transfers_conversions.holders_consent', { consented: row.consented, holders: row.holders, count: row.holders }) }}</span>
                            <button v-if="!row.i_consented && row.status === 'proposed'" type="button" class="btn btn--primary btn--sm" @click="consentRestructure(row.consent_url)">{{ t('c_institutions.transfers_conversions.consent_btn', 'Consent') }}</button>
                            <span v-else-if="row.i_consented" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_orgspace_gov.you_consented') }}</span>
                        </template>
                    </span>
                </li>
            </ul>
            <p v-else class="og-muted">{{ t('c_institutions.transfers_conversions.no_restructurings', 'No internal restructurings recorded here. Structure history renders on each organization\'s ownership panel.') }}</p>

            <form v-if="urls?.restructure" class="og-form" @submit.prevent="submitRestructure">
                <h3>{{ t('c_orgspace_gov.restructure_heading') }}</h3>
                <input type="hidden" name="form_id" value="F-ORG-009" />
                <label for="tc-structure">{{ t('c_institutions.transfers_conversions.f_target_structure', 'Target structure') }}</label>
                <select id="tc-structure" v-model="restructureForm.to_structure" class="select" aria-describedby="tc-structure-hint">
                    <option value="stock">{{ t('c_institutions.transfers_conversions.opt_stock', 'Stock') }}</option>
                    <option value="partnership">{{ t('c_institutions.transfers_conversions.opt_partnership', 'Partnership') }}</option>
                    <option value="equal_partnership">{{ t('c_institutions.transfers_conversions.opt_equal_partnership', 'Equal partnership') }}</option>
                    <option value="member_owned">{{ t('c_institutions.transfers_conversions.opt_member_owned', 'Member-owned') }}</option>
                    <option value="worker_owned">{{ t('c_institutions.transfers_conversions.opt_worker_owned', 'Worker-owned') }}</option>
                    <option value="nonprofit">{{ t('c_institutions.transfers_conversions.opt_nonprofit', 'Nonprofit') }}</option>
                    <option value="employee_owned">{{ t('c_institutions.transfers_conversions.opt_employee_owned', 'Employee-owned') }}</option>
                </select>
                <p id="tc-structure-hint" class="og-muted">{{ t('c_orgspace_gov.restructure_gloss') }}</p>
                <p v-if="restructureForm.errors.to_structure" class="og-err" role="alert">{{ restructureForm.errors.to_structure }}</p>
                <div><button type="submit" class="btn btn--primary" :disabled="restructureForm.processing">{{ t('c_orgspace_gov.restructure_submit') }}</button></div>
            </form>

            <section class="og-inset">
                <h3>{{ t('c_institutions.transfers_conversions.dissolution_strong', 'Dissolution') }}</h3>
                <p class="og-text">{{ t('c_orgspace_gov.dissolution_body') }} {{ t('c_personal.cpa_org_paths', 'An organization ends in one of two ways. Its agent dissolves it, or a court orders it after a case.') }}</p>
                <ul v-if="dissolutions.length" class="frame-list">
                    <li v-for="(row, i) in dissolutions" :key="row.org?.href ?? i" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t"><Link :href="row.org.href">{{ row.org.name }}</Link></span>
                            <span class="frame-row-s">
                                <template v-if="row.kind === 'judicial'">{{ t('c_personal.cpa_kind_judicial', 'By court order') }}<template v-if="row.case"> · <Link :href="row.case.href">{{ t('c_personal.cpa_case_link', 'case {docket}', { named: { docket: row.case.docket_no } }) }}</Link></template></template>
                                <template v-else>{{ t('c_personal.cpa_kind_voluntary', 'Voluntary') }}</template>
                            </span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip frame-chip--muted"><Icon name="file-text" size="sm" />{{ plain('status', row.status) }}</span>
                            <Link v-if="row.archived_record_href" :href="row.archived_record_href" class="btn btn--ghost btn--sm">{{ t('c_orgspace_gov.see_archive') }}</Link>
                        </span>
                    </li>
                </ul>
                <p v-else class="og-muted">{{ t('c_institutions.transfers_conversions.no_dissolutions', 'No dissolutions on record.') }}</p>

                <form v-if="judicialDissolution" class="og-form" @submit.prevent="submitCourtDissolution">
                    <h3>{{ t('c_personal.cpa_org_court_heading', 'Ask the court to dissolve this organization') }}</h3>
                    <p class="og-muted">{{ t('c_personal.cpa_org_court_gloss', 'Your case goes to {court}. Only the panel that hears it can order a dissolution.', { named: { court: judicialDissolution.court_name } }) }}</p>
                    <label for="cpa-org-title">{{ t('c_personal.cpa_challenge_title', 'Title of your challenge') }}</label>
                    <input id="cpa-org-title" v-model="courtForm.title" class="input" type="text" required maxlength="255" />
                    <label for="cpa-org-claim">{{ t('c_personal.cpa_org_court_claim', 'Why the court should dissolve it') }}</label>
                    <textarea id="cpa-org-claim" v-model="courtForm.statement_of_claim" class="input" rows="3"></textarea>
                    <div><button type="submit" class="btn btn--primary" :disabled="courtForm.processing">{{ t('c_personal.cpa_org_court_submit', 'File the case') }}</button></div>
                </form>

                <form v-if="urls?.dissolution" class="og-form" @submit.prevent="submitDissolution">
                    <h3>{{ t('c_institutions.transfers_conversions.dissolution_submit', 'Dissolve voluntarily') }}</h3>
                    <input type="hidden" name="form_id" value="F-ORG-007" />
                    <label for="tc-reason">{{ t('c_institutions.transfers_conversions.f_reason', 'Reason') }}</label>
                    <textarea id="tc-reason" v-model="dissolutionForm.reason" class="input" rows="2"></textarea>
                    <p v-if="dissolutionForm.errors.reason" class="og-err" role="alert">{{ dissolutionForm.errors.reason }}</p>
                    <div><button type="submit" class="btn btn--primary" :disabled="dissolutionForm.processing">{{ dissolutionForm.processing ? t('c_institutions.transfers_conversions.dissolution_processing', 'Dissolving…') : t('c_institutions.transfers_conversions.dissolution_submit', 'Dissolve voluntarily') }}</button></div>
                </form>
            </section>
        </FrameCard>

        <p class="og-muted og-about">{{ t('c_institutions.transfers_conversions.about', 'Four paths, one principle: ownership never moves against its owner\'s will except where the constitution names a public interest (monopoly), and even then at fair-market compensation. Public↔private conversion runs through the legislature; public-domain IP stays public irreversibly (Art. III §5).') }}</p>
    </div>
</template>

<style scoped>
.og-text { margin: 0 0 var(--space-2); max-inline-size: 60rem; }
.og-muted { margin: var(--space-2) 0 0; color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.og-soft { color: var(--gov-fg-muted); font-weight: 400; }
.og-about { max-inline-size: 46rem; }
.og-err { margin: var(--space-1) 0 0; color: var(--status-danger-fg, var(--gov-fg)); font-weight: 600; }
.og-note { display: flex; align-items: flex-start; gap: var(--space-2); margin: 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius-lg); border: 1px solid var(--gov-border-strong); overflow-wrap: anywhere; }
.og-note--ok { border-color: var(--status-success); background: color-mix(in oklch, var(--status-success) 14%, var(--gov-surface)); color: var(--status-success-fg, var(--gov-fg)); }
.og-note--warn { border-color: var(--status-warning); background: color-mix(in oklch, var(--status-warning) 14%, var(--gov-surface)); color: var(--status-warning-fg, var(--gov-fg)); }
.og-chips { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); margin-block: var(--space-1); }
.og-scroll { overflow-x: auto; max-inline-size: 100%; }
.og-inset { margin-block-start: var(--space-3); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface-2, var(--gov-surface)); display: grid; gap: var(--space-2); min-inline-size: 0; }
.og-inset h3, .og-form h3 { margin: 0; font-size: var(--text-base); overflow-wrap: anywhere; }
.og-form { display: grid; gap: var(--space-2); margin-block-start: var(--space-3); padding-block-start: var(--space-3); border-block-start: 1px solid var(--gov-border); max-inline-size: 36rem; }
.og-form .input, .og-form .select { min-block-size: var(--frame-target, 2.75rem); inline-size: 100%; }
.btn { min-block-size: var(--frame-target, 2.75rem); }
.btn:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.frame-row-t { display: inline-flex; flex-wrap: wrap; align-items: center; gap: var(--space-1); }
.frame-chip { white-space: normal; }
</style>
