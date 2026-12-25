<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Organizations/OrgDetail — FE-D6 (PHASE_D_DESIGN_frontend.md §B.7; surface
 * organizations/org-detail). The organization profile.
 *
 * Composes: the profile card (F-ORG-001 edit when R-23) · the endorsements
 * handshake (F-CAN-002 request → F-ORG-002 grant → R-07) · the join cards
 * (F-IND-013 membership → R-24; F-IND-014 worker → R-25, THE headcount
 * feed) · document packages · contracts with the two-signature co-sign gate ·
 * OwnershipPanel · the current board summary and compact roster
 * when a board exists · the ESM-18 StateStrip.
 *
 * Public read; actions gate by `can.*` + engine 422 (the bootstrap
 * ConstitutionalViolation handler renders the citation). worker_seats /
 * composition_valid / nextStepAt are ENGINE SNAPSHOTS from rows — nothing
 * here recomputes the co-determination scale.
 */
import { computed, ref, watch } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import ThisItemInFront from '@/Components/Assistant/ThisItemInFront.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import SignatureSection from '@/Components/Signing/SignatureSection.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import StateStrip from '@/Components/Ui/StateStrip.vue';
import BoardStrip from '@/Components/Organizations/BoardStrip.vue';
import OwnershipPanel from '@/Components/Organizations/OwnershipPanel.vue';
import JoinLevels from '@/Components/Organizations/JoinLevels.vue'; // Wave W (W-1099): the levels and their cost, beside the button to join
import OrganizationNav from '@/Components/Organizations/OrganizationNav.vue';
import OrgAssetsSection from '@/Components/Organizations/OrgAssetsSection.vue'; // lane org-assets (W-0603)
import ReachSection from '@/Components/Followers/ReachSection.vue'; // lane follower-counts
import OrgAccountsSection from '@/Components/Organizations/OrgAccountsSection.vue'; // lane org-accounts (W-0641)
import OrgSignupCodes from '@/Components/Organizations/OrgSignupCodes.vue'; // W-1120
import OrgCredentialGrantsSection from '@/Components/Organizations/OrgCredentialGrantsSection.vue'; // household-rules lane (W-0720)
import OrgMembers from '@/Components/Bodies/OrgMembers.vue'; // lane body-homes (W-0624)
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue'; // lane GF12: guided flows inside an organization
import SupportHandles from '@/Components/Payments/SupportHandles.vue'; // lane pay-connections (W-0750)
import GroupContactLink from '@/Components/Personal/GroupContactLink.vue'; // lane place-links: the organization's contact list
import HistoryPager from '@/Components/Ui/HistoryPager.vue';
import SelectionIdentity from '@/Components/Ui/SelectionIdentity.vue';
import CivicEndorsementsGiven from '@/Components/Civic/CivicEndorsementsGiven.vue'; // lane civic-endorse (W-0700)
import QrCode from '@/Components/Sharing/QrCode.vue'; // lane people (S9.7): the member link
import { csrfFetch } from '@/lib/csrf';
import OrgFinishCard from '@/Components/Setup/OrgFinishCard.vue'; // lane personal (S2.7, S8.4a): the organization's Finish card
import { formatMoney } from '@/lib/money.js';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });
const { t, te } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    organization: { type: Object, required: true },
    machine: { type: Array, default: () => [] },
    ownership: { type: Object, required: true },
    board: { type: Object, default: null },
    endorsements: { type: Object, default: () => ({ incoming: [], granted: [], total: 0 }) },
    documents: { type: Array, default: () => [] },
    contracts: { type: Array, default: () => [] },
    /* W-1115: a signing program serves this person here, or a document of the organization went out before. */
    signing: { type: Boolean, default: false },
    myMembership: { type: Object, default: null },
    myWorker: { type: Object, default: null },
    /** The org's own open work postings — [{id,title,terms,rate,currency,applications}]. */
    jobs: { type: Array, default: () => [] },
    /** IO-4 — agent-only. Bounded pending-application queue {rows, pages}; null for non-agents. */
    pendingMembers: { type: Object, default: null },
    /** IO-4 — agent-only. Agent-transfer person search {query, by, searched, candidates, previous, next}; null for non-agents. */
    agentSearch: { type: Object, default: null },
    /** IO-5 — agent-only. Bounded active staff-delegation list {rows, pages}; null for non-agents. */
    delegations: { type: Object, default: null },
    can: { type: Object, default: () => ({ manage: false, join: false, registerWorker: false, cosign: false, steerEconomy: false }) },
});

/* Plain labels for the org type + ownership structure — titleize() prints
   "common good corp" / "equal partnership" as bare snake_case; the player chrome
   speaks plainly (S8). Friendly, so lane 5 can translate (no data-no-i18n). */
const TYPE_LABELS = {
    political_party: t('c_institutions.org_detail.type_political_party', 'Political party'),
    business: t('c_institutions.org_detail.type_business', 'Business'),
    nonprofit: t('c_institutions.org_detail.type_nonprofit', 'Nonprofit'),
    common_good_corp: t('c_institutions.org_detail.type_common_good_corp', 'Common-good corporation'),
    informal: t('c_institutions.org_detail.type_informal', 'Informal group'),
};
const STRUCTURE_LABELS = {
    sole: t('c_institutions.org_detail.struct_sole', 'Sole: one owner'),
    equal_partnership: t('c_institutions.org_detail.struct_equal_partnership', 'Equal partnership'),
    unequal_partnership: t('c_institutions.org_detail.struct_unequal_partnership', 'Unequal partnership'),
    stock: t('c_institutions.org_detail.struct_stock', 'Stock / shareholders'),
    member_owned: t('c_institutions.org_detail.struct_member_owned', 'Member-owned'),
    nonprofit: t('c_institutions.org_detail.struct_nonprofit', 'Nonprofit: no owners'),
};
const typeLabel = (v) => TYPE_LABELS[v] ?? titleize(v);
const structureLabel = (v) => STRUCTURE_LABELS[v] ?? titleize(v);

/* Display-only rate tidy: strip trailing zeros off the numeric(24,6) STRING
   ("18.000000" → "18", "18.500000" → "18.5"). Pure string surgery — never
   parseFloat, per ECONOMY_PROP_CONTRACT (money is a string, format never
   compute; a float round-trip corrupts a ledger). This is a wage rate for
   display, not a balance, but the rule holds either way. */

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

/* Lane R3: the organization home has four sections in the one row of OrganizationNav.
   The section is in the address (?section=members), so a link, a reload and Back keep it. */
const SECTIONS = ['overview', 'members', 'work', 'accounts'];
const section = computed(() => {
    const q = new URL(String(page.url || '/'), 'http://page.invalid').searchParams.get('section');
    return SECTIONS.includes(q) ? q : 'overview';
});
const mayReview = computed(() => Boolean(props.can.manage || props.can.membership));
const waiting = computed(() => (props.pendingMembers?.rows?.length ?? 0) > 0);
/* The membership review shows in Members, and on the overview while an application waits. */
const showReview = computed(() => mayReview.value && (section.value === 'members' || (section.value === 'overview' && waiting.value)));
const sectionHref = (key) => '/organizations/' + encodeURIComponent(props.organization.id) + (key === 'overview' ? '' : '?section=' + key);

/* Plain words for a state. A state with no words of its own reads with spaces. */
const stateWord = (prefix, v) => (v && te('c_orgspace.' + prefix + '_' + v) ? t('c_orgspace.' + prefix + '_' + v) : titleize(v));

const titleize = (s) => (s ? String(s).replaceAll('_', ' ') : noneWord());
function fmtDate(iso) {
    if (!iso) return noneWord();
    try {
        return localeFmt.date(new Date(iso));
    } catch {
        return iso;
    }
}

const statusLook = computed(() => {
    const st = props.organization.status;
    if (st === 'active') return { tone: 'ok', icon: 'check' };
    if (st === 'registered' || st === 'transfer_pending') return { tone: 'info', icon: 'clock' };
    return { tone: 'muted', icon: 'info' };
});

/* ---------------------------------------------- profile edit (F-ORG-001) */
const profileForm = useForm({
    name: props.organization.name,
    purpose: props.organization.purpose ?? '',
    description: '',
    website_url: '',
});
function submitProfile() {
    profileForm.patch(`/organizations/${props.organization.id}`, { preserveScroll: true });
}

/* ---------------------------------------------- endorsement grant (F-ORG-002) */
const grantForm = useForm({ decision: 'grant', statement: '' });

function decide(requestId, decision) {
    grantForm.transform((d) => ({ ...d, decision })).post(
        `/organizations/${props.organization.id}/endorsements/${requestId}/grant`,
        { preserveScroll: true, onSuccess: () => grantForm.reset('statement') },
    );
}

/* F-ORG-002 withdraw / re-endorse (operator ruling 2026-09-13 — an
 * organization may withdraw and re-endorse at any time while the candidacy
 * stands). Per-row busy tracking, with error/success feedback. */
const accountChanges = ref(0); // lane follower-counts: the reach is read again after a change of the accounts
const accountsReady = ref(false); // the list of accounts is on the page, so the blocks below it can come
const reachReady = ref(false); // the same for the numbers of followers, which stand above the pay buttons
watch([section, () => props.organization.id], () => { accountsReady.value = false; reachReady.value = false; });
const endorseBusyId = ref(null);
const endorseNotice = ref('');
const endorseError = ref('');

function withdrawEndorsement(requestId) {
    if (endorseBusyId.value) return;
    router.post(`/organizations/${props.organization.id}/endorsements/${requestId}/withdraw`, {}, {
        preserveScroll: true,
        onStart: () => { endorseBusyId.value = requestId; endorseError.value = ''; endorseNotice.value = ''; },
        onFinish: () => { endorseBusyId.value = null; },
        onError: (errs) => { endorseError.value = Object.values(errs)[0] || t('c_institutions.org_detail.err_withdraw', 'The withdrawal could not be filed. Please retry.'); },
        onSuccess: () => { endorseNotice.value = t('c_institutions.org_detail.note_withdrawn', 'Endorsement withdrawn.'); },
    });
}

function reEndorse(requestId) {
    if (endorseBusyId.value) return;
    router.post(`/organizations/${props.organization.id}/endorsements/${requestId}/re-endorse`, {}, {
        preserveScroll: true,
        onStart: () => { endorseBusyId.value = requestId; endorseError.value = ''; endorseNotice.value = ''; },
        onFinish: () => { endorseBusyId.value = null; },
        onError: (errs) => { endorseError.value = Object.values(errs)[0] || t('c_institutions.org_detail.err_reendorse', 'The re-endorsement could not be filed. Please retry.'); },
        onSuccess: () => { endorseNotice.value = t('c_institutions.org_detail.note_reendorsed', 'Endorsement re-made.'); },
    });
}

/* ============================================ IO-4 — membership review +
 * agent reassignment (F-ORG-001, agent only). Accept/decline a pending
 * application; transfer agency to any registered user. The transfer is
 * immediate and unilateral (operator ruling 2026-09-13). Per-row busy state
 * with role=status / role=alert feedback; the engine 422 renders into the
 * constitutionError banner. */
const decideBusyId = ref(null);

/* S9.7 (lane people): an officer makes a member link. A person who opens it asks to join. */
const memberLink = ref(null);
const memberLinkBusy = ref(false);
const memberLinkError = ref('');
const memberLinkNoteKey = (n) => (n === 'lan' ? 'c_boxaddress.note_lan' : n === 'localhost_only' ? 'c_boxaddress.note_localhost_only' : '');
async function makeMemberLink() {
    memberLinkBusy.value = true;
    memberLinkError.value = '';
    try {
        const r = await csrfFetch(`/organizations/${props.organization.id}/member-link`, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({}),
        });
        const body = await r.json().catch(() => ({}));
        if (!r.ok) {
            memberLinkError.value = body.message || t('c_setuppeople.org_link_failed');
            return;
        }
        memberLink.value = body;
    } finally {
        memberLinkBusy.value = false;
    }
}
const decideNotice = ref('');
const decideError = ref('');

function decideMember(membershipId, decision) {
    if (decideBusyId.value) return;
    router.post(`/organizations/${props.organization.id}/memberships/${membershipId}/decision`, { decision }, {
        preserveScroll: true,
        only: ['pendingMembers', 'ownership', 'organization'],
        onStart: () => { decideBusyId.value = membershipId; decideError.value = ''; decideNotice.value = ''; },
        onFinish: () => { decideBusyId.value = null; },
        onError: (errs) => { decideError.value = Object.values(errs)[0] || t('c_institutions.org_detail.err_decision', 'The decision could not be filed. Please retry.'); },
        onSuccess: () => { decideNotice.value = decision === 'accept' ? t('c_institutions.org_detail.note_accepted', 'Application accepted.') : t('c_institutions.org_detail.note_declined', 'Application declined.'); },
    });
}

/* Agent transfer — pick a person by public name or profile reference, then
 * reassign. Search partial-reloads only its own prop. */
const agentQuery = ref(props.agentSearch?.query || '');
const agentBy = ref(props.agentSearch?.by || 'name');
const agentPick = ref(null);
const agentSearching = ref(false);
const agentSearchError = ref('');
const reassignBusy = ref(false);
const reassignError = ref('');
const reassignNotice = ref('');

function searchAgent() {
    if (agentSearching.value) return;
    const url = new URL(page.url || `/organizations/${props.organization.id}`, 'http://fixture.invalid');
    url.searchParams.set('agent_q', agentQuery.value.trim());
    url.searchParams.set('agent_by', agentBy.value);
    url.searchParams.delete('agent_cursor');
    router.get(url.pathname + url.search, {}, {
        only: ['agentSearch'], preserveState: true, preserveScroll: true,
        onStart: () => { agentSearching.value = true; agentSearchError.value = ''; },
        onFinish: () => { agentSearching.value = false; },
        onError: (errs) => { agentSearchError.value = Object.values(errs)[0] || t('c_institutions.org_detail.err_search', 'Search could not be loaded. Please retry.'); },
    });
}

function reassignAgent() {
    if (reassignBusy.value || !agentPick.value) return;
    router.post(`/organizations/${props.organization.id}/agent`, { agent_user_id: agentPick.value.id }, {
        preserveScroll: true,
        onStart: () => { reassignBusy.value = true; reassignError.value = ''; reassignNotice.value = ''; },
        onFinish: () => { reassignBusy.value = false; },
        onError: (errs) => { reassignError.value = Object.values(errs)[0] || t('c_institutions.org_detail.err_transfer', 'The transfer could not be filed. Please retry.'); },
        onSuccess: () => { reassignNotice.value = t('c_institutions.org_detail.note_transferred', 'Agency transferred.'); agentPick.value = null; },
    });
}

/* ============================================ IO-5 — scoped staff delegation
 * (F-ORG-011, agent only; operator ruling 2026-09-13). The agent grants one
 * person one coarse task bucket (profile · membership · contracts · documents ·
 * hiring · shares) and can revoke it at any time. A delegate acts only within
 * that bucket and holds no constitutional office. The grantee search reuses the
 * IO-4 person search (agentSearch). Agency and delegation are never delegable. */
const DELEGATION_BUCKETS = [
    { k: 'profile', t: t('c_institutions.org_detail.bucket_profile', 'Profile and settings') },
    { k: 'membership', t: t('c_institutions.org_detail.bucket_membership', 'Membership review') },
    { k: 'contracts', t: t('c_institutions.org_detail.bucket_contracts', 'Contracts') },
    { k: 'documents', t: t('c_institutions.org_detail.bucket_documents', 'Document packages') },
    { k: 'hiring', t: t('c_institutions.org_detail.bucket_hiring', 'Hiring') },
    { k: 'shares', t: t('c_institutions.org_detail.bucket_shares', 'Share issuance') },
    { k: 'credentials', t: t('c_personal.oac_bucket_credentials') }, // lane org-accounts (W-0641)
    { k: 'publishing', t: t('c_personal.poj_bucket_publishing') }, // lane post-org-join
    { k: 'endorsements', t: t('c_personal.cen_bucket_endorsements') }, // lane civic-endorse
    { k: 'assistants', t: t('c_personal.jarvis_bucket_assistants') }, // W-1113
];
const bucketLabel = (k) => DELEGATION_BUCKETS.find((b) => b.k === k)?.t ?? titleize(k);
const delegateBucket = ref('membership');
const delegatePick = ref(null);
const grantBusy = ref(false);
const grantError = ref('');
const grantNotice = ref('');
const revokeBusyId = ref(null);
const revokeError = ref('');
const revokeNotice = ref('');

function grantTask() {
    if (grantBusy.value || !delegatePick.value) return;
    router.post(`/organizations/${props.organization.id}/delegations`, {
        grantee_user_id: delegatePick.value.id, bucket: delegateBucket.value,
    }, {
        preserveScroll: true,
        onStart: () => { grantBusy.value = true; grantError.value = ''; grantNotice.value = ''; },
        onFinish: () => { grantBusy.value = false; },
        onError: (errs) => { grantError.value = Object.values(errs)[0] || t('c_institutions.org_detail.err_delegation', 'The delegation could not be filed. Please retry.'); },
        onSuccess: () => { grantNotice.value = t('c_institutions.org_detail.note_delegated', 'Task delegated.'); delegatePick.value = null; },
    });
}

function revokeGrant(grantId) {
    if (revokeBusyId.value) return;
    router.delete(`/organizations/${props.organization.id}/delegations/${grantId}`, {
        preserveScroll: true,
        only: ['delegations'],
        onStart: () => { revokeBusyId.value = grantId; revokeError.value = ''; revokeNotice.value = ''; },
        onFinish: () => { revokeBusyId.value = null; },
        onError: (errs) => { revokeError.value = Object.values(errs)[0] || t('c_institutions.org_detail.err_revoke', 'The revocation could not be filed. Please retry.'); },
        onSuccess: () => { revokeNotice.value = t('c_institutions.org_detail.note_revoked', 'Delegation revoked.'); },
    });
}

/* ---------------------------------------------- join (F-IND-013 / F-IND-014) */
const membershipForm = useForm({ kind: null, level_id: '' }); // W-1104: the level the person asks for
function submitMembership() {
    membershipForm.transform((d) => ({ ...d, level_id: d.level_id || null })).post(`/organizations/${props.organization.id}/memberships`, { preserveScroll: true });
}

const workerForm = useForm({ contract_terms: '' });
function submitWorker() {
    workerForm.post(`/organizations/${props.organization.id}/workers`, { preserveScroll: true });
}

/* ---------------------------------------------- documents (F-ORG-001) --- */
const documentForm = useForm({ key: '', name: '', kind: 'bylaws', content: '' });
function submitDocument() {
    documentForm.post(`/organizations/${props.organization.id}/documents`, {
        preserveScroll: true,
        onSuccess: () => documentForm.reset('content'),
    });
}

/* ---------------------------------------------- contract co-sign (F-ORG-001) */
const cosignForm = useForm({});
function cosign(contractId) {
    cosignForm.post(`/contracts/${contractId}/cosign`, { preserveScroll: true });
}

function contractStatusBadge(contract) {
    if (contract.status === 'active') return { tone: 'ok', icon: 'check', text: t('c_orgspace.contract_active') };
    if (contract.status === 'voided' || contract.status === 'ended') return { tone: 'muted', icon: 'x', text: stateWord('contract', contract.status) };
    if (contract.signed_a && contract.signed_b) return { tone: 'ok', icon: 'check', text: t('c_institutions.org_detail.contract_both', 'Both signatures on record') };
    return { tone: 'warn', icon: 'clock', text: t('c_orgspace.contract_pending') };
}

</script>

<template>
    <div class="frame-page org-home">
        <OrganizationNav :organization="organization" :current="section" />

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" role="alert">{{ constitutionError }}</Banner>

        <!-- ======================================================= OVERVIEW -->
        <template v-if="section === 'overview'">
            <OrgFinishCard v-if="can.manage" :organization="organization.id" />

            <section class="frame-card" aria-labelledby="org-profile-h">
                <div class="frame-card-head"><h2 id="org-profile-h">{{ t('c_orgspace.about_title') }}</h2></div>
                <div class="org-chips">
                    <span class="frame-chip"><Icon name="building" size="sm" />{{ typeLabel(organization.type) }}</span>
                    <span v-if="organization.structure" class="frame-chip"><Icon name="users" size="sm" />{{ structureLabel(organization.structure) }}</span>
                    <span class="frame-chip" :class="'frame-chip--' + statusLook.tone"><Icon :name="statusLook.icon" size="sm" />{{ stateWord('org', organization.status) }}</span>
                </div>

                <dl class="org-stats">
                    <div><dt>{{ t('c_institutions.org_detail.stat_open_jobs', 'Open jobs') }}</dt><dd>{{ jobs.length }}</dd></div>
                    <div><dt>{{ t('c_institutions.org_detail.stat_workers', 'Workers') }}</dt><dd>{{ organization.worker_count ?? 0 }}</dd></div>
                    <div><dt>{{ t('c_institutions.org_detail.stat_endorsements', 'Endorsements') }}</dt><dd>{{ endorsements.total ?? 0 }}</dd></div>
                    <div v-if="board?.exists"><dt>{{ t('c_institutions.org_detail.stat_board_seats', 'Board seats') }}</dt><dd>{{ board.strip?.seats?.length ?? 0 }}</dd></div>
                </dl>

                <dl class="org-facts">
                    <div><dt>{{ t('c_orgspace.home_place') }}</dt><dd>{{ organization.jurisdiction?.name ?? t('c_orgspace.none_yet') }}</dd></div>
                    <div><dt>{{ t('c_institutions.org_detail.dt_registered', 'Registered') }}</dt><dd>{{ fmtDate(organization.registered_at) }}</dd></div>
                    <div>
                        <dt>{{ t('c_institutions.org_detail.dt_representative', 'Organization representative') }}</dt>
                        <dd>{{ organization.agent?.name ?? t('c_orgspace.none_yet') }}<span v-if="organization.agent?.is_viewer" class="org-muted"> {{ t('c_institutions.org_detail.citation_you', '· you') }}</span></dd>
                    </div>
                </dl>

                <details v-if="can.manage || can.profile" class="org-disclosure">
                    <summary>{{ t('c_institutions.org_detail.summary_edit_profile', 'Edit profile') }}</summary>
                    <form class="org-form" novalidate @submit.prevent="submitProfile">
                        <input type="hidden" name="form_id" value="F-ORG-001" />
                        <Field :label="t('c_institutions.org_detail.f_name', 'Name')" :error="profileForm.errors.name">
                            <template #control="{ id }"><input :id="id" v-model="profileForm.name" class="field-input" /></template>
                        </Field>
                        <Field :label="t('c_institutions.org_detail.f_purpose', 'Purpose')" :error="profileForm.errors.purpose">
                            <template #control="{ id }"><textarea :id="id" v-model="profileForm.purpose" class="field-input" rows="2"></textarea></template>
                        </Field>
                        <Field :label="t('c_institutions.org_detail.f_website', 'Website')" :error="profileForm.errors.website_url">
                            <template #control="{ id }"><input :id="id" v-model="profileForm.website_url" class="field-input" type="url" /></template>
                        </Field>
                        <div class="frame-card-foot">
                            <Btn type="submit" variant="primary" size="sm" :disabled="profileForm.processing">{{ t('c_institutions.org_detail.save_profile', 'Save profile') }}</Btn>
                        </div>
                    </form>
                </details>

            </section>
        </template>

        <!-- ====================================== MEMBERSHIP APPLICATIONS -->
        <section v-if="showReview" class="frame-card" aria-labelledby="org-apps-h">
            <div class="frame-card-head">
                <h2 id="org-apps-h">{{ t('c_institutions.org_detail.membership_apps_title', 'Membership applications') }}</h2>
                <Link v-if="section === 'overview'" :href="sectionHref('members')" class="frame-card-more">{{ t('c_orgspace.sec_members') }}</Link>
            </div>
            <p class="org-muted">{{ t('c_institutions.org_detail.membership_apps_gloss', 'Review people who applied to join. Accepting grants membership; declining is final for that application, and the person may apply again.') }}</p>
            <template v-if="pendingMembers && pendingMembers.rows.length">
                <ul class="frame-list">
                    <li v-for="row in pendingMembers.rows" :key="row.id" class="frame-row io4-controls">
                        <span class="frame-row-main">
                            <SelectionIdentity :person="row.user" />
                            <span class="frame-row-s">{{ stateWord('kind', row.kind) }} {{ t('c_institutions.org_detail.applied_at', { at: fmtDate(row.applied_at) }) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <Btn variant="primary" size="sm" :disabled="decideBusyId === row.id" @click="decideMember(row.id, 'accept')">{{ decideBusyId === row.id ? t('c_institutions.org_detail.working', 'Working…') : t('c_institutions.org_detail.accept', 'Accept') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="decideBusyId === row.id" @click="decideMember(row.id, 'decline')">{{ t('c_institutions.org_detail.decline', 'Decline') }}</Btn>
                        </span>
                    </li>
                </ul>
                <HistoryPager
                    :pages="pendingMembers.pages"
                    :first="`/organizations/${organization.id}`"
                    :only="['pendingMembers']"
                    cursor-key="members_cursor"
                    :label="t('c_institutions.org_detail.pager_membership', 'Membership application pages')"
                />
            </template>
            <p v-else class="org-muted">{{ t('c_institutions.org_detail.no_applications', 'No applications are waiting.') }}</p>
            <p v-if="decideNotice" role="status">{{ decideNotice }}</p>
            <p v-if="decideError" role="alert">{{ decideError }}</p>
            <div v-if="section === 'members'" class="org-form">
                <div><Btn variant="secondary" size="sm" :disabled="memberLinkBusy" @click="makeMemberLink">{{ t('c_setuppeople.org_link_make') }}</Btn></div>
                <template v-if="memberLink && memberLink.url">
                    <Field :label="t('c_setuppeople.org_link_label')">
                        <template #control="{ id }"><input :id="id" :value="memberLink.url" class="field-input" readonly /></template>
                    </Field>
                    <QrCode :value="memberLink.url" :ends-at="memberLink.expires_at" :show-text="false" :label="t('c_setuppeople.org_link_qr')" />
                    <p v-if="memberLinkNoteKey(memberLink.note)" class="org-muted">{{ t(memberLinkNoteKey(memberLink.note)) }}</p>
                    <p role="status">{{ t('c_setuppeople.org_link_made') }}</p>
                </template>
                <p v-if="memberLinkError" role="alert">{{ memberLinkError }}</p>
            </div>
        </section>

        <!-- ======================================================= OVERVIEW (cont.) -->
        <template v-if="section === 'overview'">
            <FlowLaunchCards surface="organizations.detail" :subject="'organization:' + organization.id" :level="3" />
            <div class="frame-grid">
                <!-- Join: membership. -->
                <section class="frame-card" aria-labelledby="org-join-h">
                    <div class="frame-card-head"><h2 id="org-join-h">{{ t('c_institutions.org_detail.become_member_title', 'Become a member') }}</h2></div>
                    <JoinLevels v-model="membershipForm.level_id" :organization-id="organization.id" :choose="!myMembership && can.join && organization.takes_members !== false" :member="myMembership?.status === 'active'" />
                    <p v-if="myMembership" class="org-state" role="status">
                        <span v-if="myMembership.status === 'active'" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_institutions.org_detail.member_banner_title', 'You are a member.') }}</span>
                        <span>{{ t('c_orgspace.membership_line', { kind: stateWord('kind', myMembership.kind), state: stateWord('join', myMembership.status) }) }}</span>
                    </p>
                    <EmptyState v-else-if="organization.takes_members === false" icon="users" :title="t('c_orgspace.join_no_members')" :body="t('c_orgspace.join_no_members_body')" />
                    <template v-else-if="can.join">
                        <p class="org-muted">{{ t('c_institutions.org_detail.apply_join_gloss', 'Apply to join this organization. Membership begins when your request is accepted under its bylaws.') }}</p>
                        <form novalidate @submit.prevent="submitMembership">
                            <input type="hidden" name="form_id" value="F-IND-013" />
                            <Btn type="submit" variant="primary" size="sm" :disabled="membershipForm.processing">{{ t('c_institutions.org_detail.apply_membership', 'Apply for membership') }}</Btn>
                        </form>
                        <Banner v-if="membershipForm.errors.constitution" tone="warning" role="alert">{{ membershipForm.errors.constitution }}</Banner>
                    </template>
                    <EmptyState v-else icon="map-pin" :title="t('c_orgspace.join_needs_home')" :body="t('c_orgspace.join_needs_home_body')">
                        <Link href="/workspace?part=community" class="btn btn--ghost btn--sm">{{ t('c_orgspace.reg_need_home_action') }}</Link>
                    </EmptyState>
                </section>

                <!-- Join: worker registration. -->
                <section class="frame-card" aria-labelledby="org-worker-h">
                    <div class="frame-card-head"><h2 id="org-worker-h">{{ t('c_institutions.org_detail.register_worker_title', 'Register as a worker') }}</h2></div>
                    <p class="org-muted">{{ t('c_institutions.org_detail.worker_citation', 'Registered workers count toward the organization’s worker representation.') }}</p>
                    <p v-if="myWorker" class="org-state" role="status">
                        <span class="frame-chip" :class="myWorker.status === 'active' ? 'frame-chip--ok' : 'frame-chip--info'"><Icon :name="myWorker.status === 'active' ? 'check' : 'clock'" size="sm" />{{ stateWord('join', myWorker.status) }}</span>
                        <span>{{ t('c_institutions.org_detail.worker_banner_title', 'You are registered as a worker.') }}<template v-if="myWorker.since"> {{ t('c_institutions.org_detail.worker_since', { at: fmtDate(myWorker.since) }) }}</template></span>
                        <span v-if="myWorker.status !== 'active'" class="org-muted">{{ t('c_orgspace.worker_waits') }}</span>
                    </p>
                    <template v-else-if="can.registerWorker">
                        <form class="org-form" novalidate @submit.prevent="submitWorker">
                            <input type="hidden" name="form_id" value="F-IND-014" />
                            <Field :label="t('c_institutions.org_detail.f_contract_ref', 'Contract reference')" :error="workerForm.errors.contract_terms" :hint="t('c_institutions.org_detail.f_contract_ref_hint', 'A recurring labor contract backs the registration; it counts toward headcount once the organization countersigns.')">
                                <template #control="{ id, describedBy }"><input :id="id" v-model="workerForm.contract_terms" class="field-input" :aria-describedby="describedBy" /></template>
                            </Field>
                            <div><Btn type="submit" variant="primary" size="sm" :disabled="workerForm.processing">{{ t('c_institutions.org_detail.register_worker_btn', 'Register as worker') }}</Btn></div>
                        </form>
                        <Banner v-if="workerForm.errors.constitution" tone="warning" role="alert">{{ workerForm.errors.constitution }}</Banner>
                    </template>
                    <EmptyState v-else icon="map-pin" :title="t('c_orgspace.join_needs_home')" :body="t('c_orgspace.worker_needs_home_body')">
                        <Link href="/workspace?part=community" class="btn btn--ghost btn--sm">{{ t('c_orgspace.reg_need_home_action') }}</Link>
                    </EmptyState>
                </section>

                <!-- The board. -->
                <section class="frame-card" aria-labelledby="org-board-h">
                    <div class="frame-card-head">
                        <h2 id="org-board-h">{{ t('c_institutions.org_detail.board_title', 'Board') }}</h2>
                        <Link :href="`/organizations/${organization.id}/board-elections`" class="frame-card-more">{{ t('c_orgspace.open') }}</Link>
                    </div>
                    <template v-if="board && board.exists">
                        <dl v-if="board.codet" class="org-stats">
                            <div><dt>{{ t('c_institutions.org_detail.stat_owner_seats', 'Owner-side seats') }}</dt><dd>{{ board.codet.ownerSeats }}</dd></div>
                            <div><dt>{{ t('c_institutions.org_detail.stat_worker_seats', 'Worker seats required') }}</dt><dd>{{ board.codet.workerSeats }}</dd></div>
                        </dl>
                        <BoardStrip :seats="board.strip.seats" :composition-valid="board.strip.compositionValid" :required-worker-seats="board.strip.requiredWorkerSeats" compact />
                    </template>
                    <EmptyState v-else icon="users" :title="t('c_institutions.org_detail.no_board_title', 'No board constituted.')" :body="t('c_orgspace.no_board_body')">
                        <Link :href="`/organizations/${organization.id}/board-elections`" class="btn btn--ghost btn--sm">{{ t('c_orgspace.board_open') }}</Link>
                    </EmptyState>
                    <p><Link :href="`/organizations/co-determination?org=${organization.id}`">{{ t('c_orgspace.worker_rep_link') }}</Link></p>
                </section>

                <!-- Owners. -->
                <section class="frame-card" aria-labelledby="org-own-h">
                    <div class="frame-card-head">
                        <h2 id="org-own-h">{{ t('c_institutions.org_detail.ownership_title', 'Ownership') }}</h2>
                        <Link :href="`/organizations/transfers-conversions?org=${organization.id}`" class="frame-card-more">{{ t('c_orgspace.open') }}</Link>
                    </div>
                    <OwnershipPanel :structure="ownership.structure" :is-cgc="ownership.isCgc" :stakes="ownership.stakes" :member-counts="ownership.memberCounts" :structure-history="ownership.structureHistory" />
                </section>
            </div>

            <!-- Endorsements. -->
            <section class="frame-card" aria-labelledby="org-end-h">
                <div class="frame-card-head"><h2 id="org-end-h">{{ t('c_institutions.org_detail.endorsements_title', 'Endorsements') }}</h2></div>
                <p class="org-muted">{{ t('c_institutions.org_detail.endorsements_gloss', 'Candidates can ask for this organization’s endorsement. Its representative reviews requests, and granted endorsements become public.') }}</p>

                <template v-if="can.manage && endorsements.incoming.length">
                    <h3 class="org-sub">{{ t('c_institutions.org_detail.pending_requests', 'Pending requests') }}</h3>
                    <ul class="frame-list">
                        <li v-for="req in endorsements.incoming" :key="req.id" class="frame-row">
                            <span class="frame-row-main">
                                <Link v-if="req.candidate.href" :href="req.candidate.href" class="frame-row-t">{{ req.candidate.name }}</Link>
                                <span v-else class="frame-row-t">{{ req.candidate.name }}</span>
                                <span class="frame-row-s">{{ t('c_institutions.org_detail.requested_at', { at: fmtDate(req.requested_at) }) }}</span>
                            </span>
                            <span class="frame-row-end">
                                <Btn variant="primary" size="sm" :disabled="grantForm.processing" @click="decide(req.id, 'grant')">{{ t('c_institutions.org_detail.grant_btn', 'Grant') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="grantForm.processing" @click="decide(req.id, 'decline')">{{ t('c_institutions.org_detail.decline', 'Decline') }}</Btn>
                            </span>
                        </li>
                    </ul>
                </template>

                <h3 class="org-sub">{{ t('c_institutions.org_detail.granted_heading', { total: endorsements.total }) }}</h3>
                <ul v-if="endorsements.granted.length" class="frame-list">
                    <li v-for="grant in endorsements.granted" :key="grant.id ?? grant.candidate.href" class="frame-row">
                        <span class="frame-row-main">
                            <Link v-if="grant.candidate.href" :href="grant.candidate.href" class="frame-row-t">{{ grant.candidate.name }}</Link>
                            <span v-else class="frame-row-t">{{ grant.candidate.name }}</span>
                            <span class="frame-row-s">{{ t('c_institutions.org_detail.granted_at', { at: fmtDate(grant.granted_at) }) }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span v-if="grant.active === false" class="frame-chip frame-chip--muted"><Icon name="x" size="sm" />{{ t('c_orgspace.withdrawn') }}</span>
                            <!-- Withdraw / re-endorse at any time (operator ruling 2026-12-19). -->
                            <template v-if="can.manage && grant.id">
                                <Btn v-if="grant.active !== false" variant="secondary" size="sm" :disabled="endorseBusyId === grant.id" @click="withdrawEndorsement(grant.id)">{{ endorseBusyId === grant.id ? t('c_institutions.org_detail.withdrawing', 'Withdrawing…') : t('c_institutions.org_detail.withdraw', 'Withdraw') }}</Btn>
                                <Btn v-else variant="primary" size="sm" :disabled="endorseBusyId === grant.id" @click="reEndorse(grant.id)">{{ endorseBusyId === grant.id ? t('c_institutions.org_detail.reendorsing', 'Re-endorsing…') : t('c_institutions.org_detail.reendorse', 'Re-endorse') }}</Btn>
                            </template>
                        </span>
                    </li>
                </ul>
                <p v-else class="org-muted">{{ t('c_institutions.org_detail.no_endorsements', 'No endorsements granted yet.') }}</p>
                <p v-if="endorseNotice" role="status">{{ endorseNotice }}</p>
                <p v-if="endorseError" role="alert">{{ endorseError }}</p>
                <!-- Lane civic-endorse (W-0700): the bills, laws and votes this organization endorses. -->
                <CivicEndorsementsGiven endorser-type="organization" :endorser-id="organization.id" />
            </section>

            <details class="frame-card org-disclosure">
                <summary>{{ t('c_institutions.org_detail.org_status_title', 'Organization status') }}</summary>
                <StateStrip machine="organization" :states="machine" :current="organization.status" />
                <p class="org-muted">{{ t('c_orgspace.about_record') }}</p>
            </details>
        </template>

        <!-- ======================================================= MEMBERS -->
        <template v-if="section === 'members'">
            <!-- Lane body-homes (W-0624): the members, for a person who belongs to the organization. -->
            <OrgMembers v-if="page.props.auth?.user" :key="'members-' + organization.id" :organization-id="organization.id" />
            <EmptyState v-else icon="lock" :title="t('c_orgspace.members_signin')" :body="t('c_orgspace.members_signin_body')" />

            <section class="frame-card" aria-labelledby="org-tools-h">
                <div class="frame-card-head"><h2 id="org-tools-h">{{ t('c_orgspace.member_tools') }}</h2></div>
                <ul class="frame-list">
                    <li class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ t('c_orgspace.sec_proceedings') }}</span><span class="frame-row-s">{{ t('c_orgspace.proceedings_line') }}</span></span>
                        <span class="frame-row-end"><Link :href="`/organizations/${organization.id}/proceedings`" class="btn btn--ghost btn--sm">{{ t('c_orgspace.open') }}</Link></span>
                    </li>
                    <li v-if="page.props.auth?.user" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ t('c_assistants.title') }}</span><span class="frame-row-s">{{ t('c_assistants.org_line') }}</span></span>
                        <span class="frame-row-end"><Link :href="`/workspace/jarvis?owner_kind=organization&owner_id=${organization.id}`" class="btn btn--ghost btn--sm">{{ t('c_orgspace.open') }}<span class="visually-hidden">: {{ t('c_assistants.title') }}</span></Link></span>
                    </li>
                </ul>
                <!-- Lane place-links: the organization's contact list, for its members. -->
                <p><Link :href="`/institution-maps/organization/${organization.id}`">{{ t('c_institutions.maps.open_org') }}</Link></p>
                <GroupContactLink v-if="page.props.auth?.user" type="organization" :id="organization.id" />
            </section>

            <!-- The representative (agent): transfer. -->
            <section v-if="can.manage" class="frame-card" aria-labelledby="org-agent-h">
                <div class="frame-card-head"><h2 id="org-agent-h">{{ t('c_institutions.org_detail.agent_title', 'Representative (agent)') }}</h2></div>
                <p>
                    {{ t('c_institutions.org_detail.current_representative', 'Current representative:') }}
                    <strong>{{ organization.agent?.name ?? t('c_orgspace.none_yet') }}</strong>
                    <span v-if="organization.agent?.is_viewer" class="org-muted"> {{ t('c_institutions.org_detail.citation_you', '· you') }}</span>
                </p>
                <p class="org-muted">{{ t('c_institutions.org_detail.agent_gloss', 'Transfer agency to any registered person. The transfer is immediate and unilateral. The person becomes the representative at once, and you lose management of this organization.') }}</p>

                <form class="org-form io4-controls" :aria-busy="agentSearching" novalidate @submit.prevent="searchAgent">
                    <Field :label="t('c_institutions.org_detail.f_find_by', 'Find by')">
                        <template #control="{ id }">
                            <select :id="id" v-model="agentBy" class="field-input">
                                <option value="name">{{ t('c_institutions.org_detail.opt_name', 'Public name or {\'@\'}handle') }}</option>
                                <option value="reference">{{ t('c_institutions.org_detail.opt_reference', 'Profile reference') }}</option>
                            </select>
                        </template>
                    </Field>
                    <Field :label="agentBy === 'reference' ? t('c_institutions.org_detail.f_complete_reference', 'Complete profile reference') : t('c_institutions.org_detail.f_start_name', 'Start of public name or {\'@\'}handle')">
                        <template #control="{ id }"><input :id="id" v-model="agentQuery" class="field-input" maxlength="120" /></template>
                    </Field>
                    <div><Btn type="submit" variant="secondary" size="sm" :disabled="agentSearching">{{ t('c_institutions.org_detail.search_people', 'Search people') }}</Btn></div>
                    <p v-if="agentSearching" role="status">{{ t('c_institutions.org_detail.searching_people', 'Searching people…') }}</p>
                    <p v-if="agentSearchError" role="alert">{{ agentSearchError }}</p>
                </form>

                <p v-if="agentSearch && agentSearch.searched && !agentSearch.candidates.length" role="status">{{ t('c_institutions.org_detail.no_matching_people', 'No matching people.') }}</p>
                <ul v-if="agentSearch && agentSearch.candidates.length" class="frame-list">
                    <li v-for="person in agentSearch.candidates" :key="person.id" class="frame-row io4-controls">
                        <span class="frame-row-main"><SelectionIdentity :person="person" /></span>
                        <span class="frame-row-end">
                            <Btn variant="ghost" size="sm" :pressed="agentPick && agentPick.id === person.id" @click="agentPick = person">{{ agentPick && agentPick.id === person.id ? t('c_institutions.org_detail.selected', 'Selected') : t('c_institutions.org_detail.select', 'Select') }}</Btn>
                        </span>
                    </li>
                </ul>
                <HistoryPager
                    v-if="agentSearch"
                    :pages="{ previous: agentSearch.previous, next: agentSearch.next }"
                    :first="`/organizations/${organization.id}`"
                    :only="['agentSearch']"
                    cursor-key="agent_cursor"
                    :label="t('c_institutions.org_detail.pager_agent', 'Agent search pages')"
                />

                <div v-if="agentPick" class="org-confirm io4-controls">
                    <p>{{ t('c_institutions.org_detail.transfer_to_before', 'Transfer agency to') }} <strong>{{ agentPick.name }}</strong>{{ t('c_institutions.org_detail.transfer_to_after', '. This takes effect immediately and cannot be undone by you afterward.') }}</p>
                    <Btn variant="primary" size="sm" :disabled="reassignBusy" @click="reassignAgent">{{ reassignBusy ? t('c_institutions.org_detail.transferring', 'Transferring…') : t('c_institutions.org_detail.transfer_agency', 'Transfer agency') }}</Btn>
                </div>
                <p v-if="reassignNotice" role="status">{{ reassignNotice }}</p>
                <p v-if="reassignError" role="alert">{{ reassignError }}</p>
            </section>

            <!-- Staff delegation: one person, one kind of task. -->
            <section v-if="can.manage" class="frame-card" aria-labelledby="org-deleg-h">
                <div class="frame-card-head"><h2 id="org-deleg-h">{{ t('c_institutions.org_detail.delegation_title', 'Staff delegation') }}</h2></div>
                <p class="org-muted">{{ t('c_orgspace.delegation_gloss') }}</p>
                <div class="org-form io5-controls">
                    <p>{{ t('c_institutions.org_detail.delegation_search_hint', 'Search a person in the "Representative (agent)" section above, then choose them here.') }}</p>
                    <Field :label="t('c_institutions.org_detail.f_task', 'Task to delegate')">
                        <template #control="{ id }">
                            <select :id="id" v-model="delegateBucket" class="field-input">
                                <option v-for="b in DELEGATION_BUCKETS" :key="b.k" :value="b.k">{{ b.t }}</option>
                            </select>
                        </template>
                    </Field>
                    <ul v-if="agentSearch && agentSearch.candidates.length" class="frame-list">
                        <li v-for="person in agentSearch.candidates" :key="'grant-' + person.id" class="frame-row io5-controls">
                            <span class="frame-row-main"><SelectionIdentity :person="person" /></span>
                            <span class="frame-row-end">
                                <Btn variant="ghost" size="sm" :pressed="delegatePick && delegatePick.id === person.id" @click="delegatePick = person">{{ delegatePick && delegatePick.id === person.id ? t('c_institutions.org_detail.selected', 'Selected') : t('c_institutions.org_detail.select', 'Select') }}</Btn>
                            </span>
                        </li>
                    </ul>
                    <div v-if="delegatePick" class="org-confirm io5-controls">
                        <p>{{ t('c_institutions.org_detail.grant_before', 'Grant') }} <strong>{{ bucketLabel(delegateBucket) }}</strong> {{ t('c_institutions.org_detail.grant_to', 'to') }} <strong>{{ delegatePick.name }}</strong>{{ t('c_institutions.org_detail.grant_period', '.') }}</p>
                        <Btn variant="primary" size="sm" :disabled="grantBusy" @click="grantTask">{{ grantBusy ? t('c_institutions.org_detail.granting', 'Granting…') : t('c_institutions.org_detail.grant_task', 'Grant task') }}</Btn>
                    </div>
                    <p v-if="grantNotice" role="status">{{ grantNotice }}</p>
                    <p v-if="grantError" role="alert">{{ grantError }}</p>
                </div>

                <h3 class="org-sub">{{ t('c_institutions.org_detail.active_delegations', 'Active delegations') }}</h3>
                <template v-if="delegations && delegations.rows.length">
                    <ul class="frame-list">
                        <li v-for="row in delegations.rows" :key="row.id" class="frame-row io5-controls">
                            <span class="frame-row-main">
                                <SelectionIdentity :person="row.grantee" />
                                <span class="frame-row-s">{{ bucketLabel(row.bucket) }} {{ t('c_institutions.org_detail.granted_at', { at: fmtDate(row.granted_at) }) }}</span>
                            </span>
                            <span class="frame-row-end">
                                <Btn variant="ghost" size="sm" :disabled="revokeBusyId === row.id" @click="revokeGrant(row.id)">{{ revokeBusyId === row.id ? t('c_institutions.org_detail.revoking', 'Revoking…') : t('c_institutions.org_detail.revoke', 'Revoke') }}</Btn>
                            </span>
                        </li>
                    </ul>
                    <HistoryPager
                        :pages="delegations.pages"
                        :first="`/organizations/${organization.id}`"
                        :only="['delegations']"
                        cursor-key="grants_cursor"
                        :label="t('c_institutions.org_detail.pager_delegation', 'Delegation pages')"
                    />
                </template>
                <p v-else class="org-muted">{{ t('c_institutions.org_detail.no_delegations', 'No active delegations.') }}</p>
                <p v-if="revokeNotice" role="status">{{ revokeNotice }}</p>
                <p v-if="revokeError" role="alert">{{ revokeError }}</p>
            </section>
        </template>

        <!-- ======================================================= WORK -->
        <template v-if="section === 'work'">
            <section class="frame-card" aria-labelledby="org-jobs-h">
                <div class="frame-card-head">
                    <h2 id="org-jobs-h">{{ t('c_institutions.org_detail.job_board_title', 'Job board') }}</h2>
                    <Link v-if="can.manage || can.hiring" :href="`/economy/work?tab=hiring&organization=${organization.id}`" class="frame-card-more">{{ t('c_institutions.org_detail.manage_hiring', 'Manage hiring') }}</Link>
                </div>
                <ul v-if="jobs.length" class="frame-list">
                    <li v-for="job in jobs" :key="job.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ job.title }}</span>
                            <span v-if="job.terms" class="frame-row-s">{{ job.terms }}</span>
                            <span class="frame-row-s">
                                <template v-if="job.rate">{{ formatMoney(job.rate, { symbol: job.currency, precision: 0 }) }}</template>
                                <template v-else>{{ t('c_institutions.org_detail.unpaid', 'Unpaid / by agreement') }}</template>
                                {{ t('c_institutions.org_detail.job_applications_n', { count: job.applications }, job.applications) }}
                            </span>
                        </span>
                        <span class="frame-row-end"><Link :href="`/economy/requests/${job.id}`" class="btn btn--ghost btn--sm">{{ t('c_institutions.org_detail.review_apply', 'Review & apply') }}</Link></span>
                    </li>
                </ul>
                <EmptyState v-else icon="briefcase" :title="t('c_orgspace.no_jobs_title')" :body="t('c_orgspace.no_jobs_body')">
                    <Link v-if="can.manage || can.hiring" :href="`/economy/work?tab=hiring&organization=${organization.id}`" class="btn btn--primary btn--sm">{{ t('c_orgspace.post_job') }}</Link>
                </EmptyState>
            </section>

            <section class="frame-card" aria-labelledby="org-contracts-h">
                <div class="frame-card-head"><h2 id="org-contracts-h">{{ t('c_institutions.org_detail.contracts_title', 'Contracts') }}</h2></div>
                <template v-if="contracts.length">
                    <ul class="frame-list">
                        <li v-for="contract in contracts" :key="contract.id" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ contract.title }}</span>
                                <span class="frame-row-s">{{ stateWord('ckind', contract.kind) }} · {{ t('c_institutions.org_detail.counterparty_label', 'Counterparty:') }} {{ contract.counterparty }}</span>
                                <span class="frame-row-s">{{ t('c_institutions.org_detail.contract_signatures', { org: contract.signed_a ? t('c_institutions.org_detail.signed', 'signed') : t('c_institutions.org_detail.unsigned', 'unsigned'), cp: contract.signed_b ? t('c_institutions.org_detail.signed', 'signed') : t('c_institutions.org_detail.unsigned', 'unsigned') }) }}</span>
                                <span v-if="contract.feeds_headcount" class="frame-row-s">{{ t('c_orgspace.counts_headcount') }}</span>
                                <SignatureSection v-if="signing && (can.cosign || can.contracts)" fold type="org_contract" :id="contract.id" :name="contract.title" />
                            </span>
                            <span class="frame-row-end">
                                <span class="frame-chip" :class="'frame-chip--' + contractStatusBadge(contract).tone"><Icon :name="contractStatusBadge(contract).icon" size="sm" />{{ contractStatusBadge(contract).text }}</span>
                                <Btn v-if="(can.cosign || can.contracts) && !contract.signed_a && contract.status !== 'voided' && contract.status !== 'ended'" variant="primary" size="sm" :disabled="cosignForm.processing" @click="cosign(contract.id)">{{ t('c_institutions.org_detail.cosign_btn', 'Co-sign') }}</Btn>
                            </span>
                        </li>
                    </ul>
                    <p class="org-muted">{{ t('c_orgspace.contracts_note') }}</p>
                </template>
                <EmptyState v-else icon="file-text" :title="t('c_institutions.org_detail.no_contracts', 'No contracts on record.')" :body="t('c_orgspace.no_contracts_body')">
                    <Link href="/economy/agreements" class="btn btn--ghost btn--sm">{{ t('c_orgspace.open_agreements') }}</Link>
                </EmptyState>
            </section>

            <section class="frame-card" aria-labelledby="org-docs-h">
                <div class="frame-card-head"><h2 id="org-docs-h">{{ t('c_orgspace.documents_title') }}</h2></div>
                <ul v-if="documents.length" class="frame-list" :aria-label="t('c_institutions.org_detail.documents_caption', 'Internal document packages')">
                    <li v-for="row in documents" :key="row.key" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.package }}</span>
                            <span class="frame-row-s">{{ stateWord('dkind', row.kind) }} · {{ t('c_institutions.org_detail.version_prefix', { version: row.version }) }}</span>
                            <SignatureSection v-if="signing && row.version_id && (can.manage || can.documents)" :key="row.version_id" fold type="org_document" :id="row.version_id" :name="row.package" />
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="row.status === 'active' ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="row.status === 'active' ? 'check' : 'clock'" size="sm" />{{ stateWord('doc', row.status) }}</span>
                        </span>
                    </li>
                </ul>
                <EmptyState v-else icon="file-text" :title="t('c_institutions.org_detail.no_documents', 'No document packages on record.')" :body="(can.manage || can.documents) ? t('c_orgspace.no_documents_body_manage') : t('c_orgspace.no_documents_body')" />

                <details v-if="can.manage || can.documents" class="org-disclosure">
                    <summary>{{ t('c_institutions.org_detail.summary_upload', 'Upload a new version') }}</summary>
                    <form class="org-form" novalidate @submit.prevent="submitDocument">
                        <input type="hidden" name="form_id" value="F-ORG-001" />
                        <Field :label="t('c_orgspace.doc_key')" :error="documentForm.errors.key" :hint="t('c_orgspace.doc_key_hint')">
                            <template #control="{ id, describedBy }"><input :id="id" v-model="documentForm.key" class="field-input" :aria-describedby="describedBy" /></template>
                        </Field>
                        <Field :label="t('c_institutions.org_detail.f_name', 'Name')" :error="documentForm.errors.name">
                            <template #control="{ id }"><input :id="id" v-model="documentForm.name" class="field-input" /></template>
                        </Field>
                        <Field :label="t('c_institutions.org_detail.f_content', 'Content')" :error="documentForm.errors.content">
                            <template #control="{ id }"><textarea :id="id" v-model="documentForm.content" class="field-input" rows="3"></textarea></template>
                        </Field>
                        <div><Btn type="submit" variant="primary" size="sm" :disabled="documentForm.processing">{{ t('c_institutions.org_detail.record_version', 'Record version') }}</Btn></div>
                    </form>
                </details>
            </section>
        </template>

        <!-- ======================================================= ACCOUNTS AND PAYMENTS -->
        <template v-if="section === 'accounts'">
            <EmptyState v-if="!page.props.auth?.user" icon="lock" :title="t('c_orgspace.members_signin')" :body="t('c_orgspace.accounts_signin_body')" />
            <!-- The accounts stand first. The blocks below come when the list of accounts has its place, so nothing above or
                 under a button moves it while a person reaches for it. The block that grows most is the last one. -->
            <!-- Lane org-accounts (W-0641): outside accounts connected in the name of the organization. -->
            <OrgAccountsSection v-if="page.props.auth?.user" :key="'accounts-' + organization.id" :organization-id="organization.id" @changed="accountChanges++" @ready="accountsReady = true" />
            <template v-if="accountsReady || !page.props.auth?.user">
                <!-- Lane follower-counts: the number of followers of each account, and the total. -->
                <ReachSection v-if="page.props.auth?.user" :key="'reach-' + organization.id" :organization-id="organization.id" :changes="accountChanges" @ready="reachReady = true" />
            </template>
            <template v-if="reachReady || !page.props.auth?.user">
                <!-- Lane pay-connections (W-0750): the organization's payment handles and pay buttons this viewer may see. Signed-out visitors see the public ones. -->
                <SupportHandles :key="'pay-' + organization.id" owner-type="organization" :owner-id="organization.id" />
                <!-- household-rules lane (W-0720): the agent and holders of the credentials task grant use of the organization's credentials. -->
                <OrgCredentialGrantsSection v-if="page.props.auth?.user" :key="'cred-grants-' + organization.id" :organization-id="organization.id" />
                <!-- W-1120: the public sign-up codes of the organization, for an officer. -->
                <OrgSignupCodes v-if="page.props.auth?.user" :organization-id="organization.id" />
                <!-- Lane org-assets (W-0603): the calendars, task lists, notes, files and media libraries the organization owns. -->
                <OrgAssetsSection v-if="page.props.auth?.user" :key="organization.id" :organization-id="organization.id" />
            </template>
            <p class="org-muted"><Link href="/keys?owner=organization">{{ t('c_orgspace.all_keys') }}</Link></p>
        </template>

        <!-- W-0598: the item in front, so the assistant knows what "this" means on this page. It shows nothing. -->
        <ThisItemInFront item-kind="organization" :item-id="organization.id" :item-title="organization.name" />
    </div>
</template>

<style scoped>
/* IO-4 / IO-5: the review, transfer and delegation controls meet the target size of the screen class. */
.io4-controls :deep(button), .io4-controls .field-input, .io5-controls :deep(button), .io5-controls .field-input { min-block-size: var(--frame-target, 2.75rem); }
.org-home :deep(.btn), .org-home .field-input, .org-home select { min-block-size: var(--frame-target, 2.75rem); }
.org-chips { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.org-stats { display: flex; flex-wrap: wrap; gap: var(--space-3) var(--space-6, 2rem); margin: var(--space-3) 0 0; }
.org-stats div { display: flex; flex-direction: column-reverse; }
.org-stats dt { color: var(--gov-fg-muted); font-size: var(--text-sm); }
.org-stats dd { margin: 0; font-size: var(--text-2xl); font-weight: 700; line-height: 1.1; }
.org-facts { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr)); margin: var(--space-4) 0 0; }
.org-facts dt { color: var(--gov-fg-muted); font-size: var(--text-sm); }
.org-facts dd { margin: 0; overflow-wrap: anywhere; }
.org-muted { color: var(--gov-fg-muted); overflow-wrap: anywhere; }
.org-sub { margin: var(--space-3) 0 var(--space-1); font-size: var(--text-base); }
.org-state { display: flex; flex-direction: column; align-items: flex-start; gap: var(--space-2); }
.org-form { display: flex; flex-direction: column; gap: var(--space-3); margin-block-start: var(--space-3); max-inline-size: 40rem; }
.org-confirm { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); margin-block-start: var(--space-3); padding: var(--space-3); border: 1px solid var(--gov-border-strong); border-radius: var(--radius-lg); }
.org-confirm p { margin: 0; flex: 1 1 16rem; overflow-wrap: anywhere; }
.org-disclosure { margin-block-start: var(--space-3); }
.org-disclosure > summary { cursor: pointer; font-weight: 600; min-block-size: var(--frame-target, 2.75rem); display: flex; align-items: center; }
.org-disclosure > summary:focus-visible, .org-home a:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
details.frame-card.org-disclosure { margin-block-start: 0; }
</style>
