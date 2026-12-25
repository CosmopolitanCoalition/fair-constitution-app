<script setup>
/**
 * Executive/Actions — the orders and actions of one executive, in the one frame (lane R4c).
 *
 * The scope check renders whether or not any order exists. The order form posts
 * to the engine: an order outside the authority the legislature gave returns 422,
 * the engine's reason renders verbatim in the alert, and the refused order reloads
 * at the top of the register with its public record link, because the engine
 * recorded the refused attempt before it refused.
 *
 * Every number is a row snapshot: the engine owns the scope rules and the grant
 * arithmetic. Everyone reads this page; a seat on the executive gates the forms,
 * and a closed form says who may use it.
 */
import { computed, onBeforeUnmount, ref } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicSteps from '@/Components/Community/CivicSteps.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Field from '@/Components/Ui/Field.vue';
import OrderScopeCard from '@/Components/Executive/OrderScopeCard.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { listText } from '@/lib/listText.js';
import '../../../css/cga/community-courts.css';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const localeFmt = useLocaleFormat();

const props = defineProps({
    surface: { type: Object, required: true },
    /** { id, type, status, jurisdiction, delegated_scope_text }. */
    executive: { type: Object, required: true },
    /** The order lifecycle (PHP-owned). */
    orderMachine: { type: Array, default: () => [] },
    /** { delegation_act:{label,href}|null, active_powers:[{label,area,expires_at,href}] }. */
    scopeBanner: { type: Object, default: () => ({ delegation_act: null, opening: null, active_powers: [] }) },
    /** OrderScopeCard props, newest first. */
    orders: { type: Array, default: () => [] },
    /** { departmentOptions:[{id,name}], enablingOptions:[{type,id,label}] }. */
    orderForm: { type: Object, default: () => ({ departmentOptions: [], enablingOptions: [] }) },
    proposals: { type: Array, default: () => [] },
    investigations: { type: Array, default: () => [] },
    appropriations: { type: Array, default: () => [] },
    applications: { type: Array, default: () => [] },
    /** { lookupUrl, minChars } — the applicant is found by name, never from a preloaded list. */
    grantForm: { type: Object, default: () => ({ lookupUrl: null, minChars: 2 }) },
    can: { type: Object, default: () => ({}) },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
/* The engine 422: ConstitutionalViolation surfaces as errors.constitution
   carrying "{message} ({citation})" — the verbatim rejection. */
const constitutionError = computed(() => page.props.errors?.constitution ?? null);

const surfaceForm = (id) => props.surface.forms.find((f) => f.id === id) ?? null;

const forming = computed(() => !['delegated', 'elected'].includes(props.executive.status));

/* The option lists arrive on the `orderForm` PROP; alias them so the
   Inertia form below can safely take a non-colliding name. */
const departmentOptions = computed(() => props.orderForm.departmentOptions ?? []);
const enablingOptions = computed(() => props.orderForm.enablingOptions ?? []);

/* The path of every order, in words. */
const orderPath = computed(() => [
    { key: 'draft', label: t('c_civic_courts.os_step_draft') },
    { key: 'check', label: t('c_civic_courts.os_step_check') },
    { key: 'issue', label: t('c_civic_courts.os_step_issued') },
    { key: 'review', label: t('c_civic_courts.ac_step_review') },
]);

/* ----------------------------------------------------------- order ----- */
const issueForm = useForm({
    title: '',
    department_id: '',
    body: '',
    enabling: '',
    target_domain: '',
});

const DOMAINS = [
    { value: 'department_operations', label: t('c_institutions.actions.domain_department_operations', 'Department operations') },
    { value: 'public_works', label: t('c_institutions.actions.domain_public_works', 'Public works') },
    { value: 'emergency_response', label: t('c_institutions.actions.domain_emergency_response', 'Emergency response') },
    { value: 'administration', label: t('c_institutions.actions.domain_administration', 'Administration') },
    { value: 'other', label: t('c_institutions.actions.domain_other', 'Other') },
];

function submitOrder() {
    const [enabling_type, enabling_id] = (issueForm.enabling || '::').split('::');
    router.post(
        `/executives/${props.executive.id}/orders`,
        {
            form_id: 'F-EXE-005',
            title: issueForm.title,
            department_id: issueForm.department_id || null,
            body: issueForm.body,
            enabling_type,
            enabling_id,
            target_domain: issueForm.target_domain,
        },
        {
            preserveScroll: true,
            onSuccess: () => issueForm.reset('title', 'body'),
        },
    );
}

/* -------------------------------------------------------- proposal ----- */
const proposalForm = useForm({ department_id: '', title: '', text: '' });
function submitProposal() {
    proposalForm.post(`/executives/${props.executive.id}/policy-proposals`, { preserveScroll: true });
}
const PROPOSAL = {
    pending: ['info', 'clock', () => t('c_civic_courts.ac_prop_pending')],
    adopted: ['ok', 'check', () => t('c_civic_courts.ac_prop_adopted')],
    amended: ['warn', 'refresh-cw', () => t('c_civic_courts.ac_prop_amended')],
    declined: ['bad', 'x', () => t('c_civic_courts.ac_prop_declined')],
};

/* --------------------------------------------------- investigation ----- */
const investigationForm = useForm({ department_id: '', scope: '' });
function submitInvestigation() {
    investigationForm.post(`/executives/${props.executive.id}/investigations`, { preserveScroll: true });
}
const INVESTIGATION = {
    open: ['info', 'search', () => t('c_civic_courts.ac_inv_open')],
    policy_proposal: ['ok', 'check', () => t('c_civic_courts.ac_inv_policy')],
    removal_request: ['warn', 'alert-triangle', () => t('c_civic_courts.ac_inv_removal')],
    legislative_referral: ['info', 'landmark', () => t('c_civic_courts.ac_inv_referral')],
    closed_no_finding: ['muted', 'minus', () => t('c_civic_courts.ac_inv_none')],
};

/* ---------------------------------------------------------- grants ----- */
const APPLICATION = {
    submitted: ['info', 'clock', () => t('c_civic_courts.ac_app_submitted')],
    awarded: ['ok', 'check', () => t('c_civic_courts.ac_app_awarded')],
    declined: ['bad', 'x', () => t('c_civic_courts.ac_app_declined')],
    withdrawn: ['muted', 'minus', () => t('c_civic_courts.ac_app_withdrawn')],
};
function chip(map, status) {
    const entry = map[status];
    return entry ? { tone: entry[0], icon: entry[1], text: entry[2]() } : { tone: 'muted', icon: 'minus', text: t('c_civic_frame.stage_unknown') };
}

const grantApply = useForm({ appropriation_id: '', applicant_org_id: '', amount: '', purpose: '' });

/* The applicant search: a name prefix, at least minChars characters, at most
   20 answers from the server. Only the newest answer is shown. */
const orgQuery = ref('');
const orgResults = ref([]);
const orgSearching = ref(false);
const orgSearchFailed = ref(false);
const orgMinChars = computed(() => props.grantForm.minChars ?? 2);
let orgTimer = null;
let orgSeq = 0;
function searchOrganizations() {
    clearTimeout(orgTimer);
    const q = orgQuery.value.trim();
    if (q.length < orgMinChars.value || !props.grantForm.lookupUrl) {
        orgResults.value = [];
        orgSearching.value = false;
        return;
    }
    orgTimer = setTimeout(async () => {
        const seq = ++orgSeq;
        orgSearching.value = true;
        orgSearchFailed.value = false;
        try {
            const res = await fetch(`${props.grantForm.lookupUrl}?q=${encodeURIComponent(q)}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!res.ok) throw new Error(String(res.status));
            const data = await res.json();
            if (seq !== orgSeq) return;
            orgResults.value = data.organizations ?? [];
            if (!orgResults.value.some((o) => o.id === grantApply.applicant_org_id)) grantApply.applicant_org_id = '';
        } catch {
            if (seq === orgSeq) orgSearchFailed.value = true;
        } finally {
            if (seq === orgSeq) orgSearching.value = false;
        }
    }, 300);
}
onBeforeUnmount(() => clearTimeout(orgTimer));
function submitApplication() {
    if (!grantApply.appropriation_id) return;
    grantApply.post(`/appropriations/${grantApply.appropriation_id}/applications`, {
        preserveScroll: true,
        onSuccess: () => grantApply.reset('amount', 'purpose'),
    });
}

function money(n) {
    return localeFmt.number(Number(n ?? 0), { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_civic_frame.ex_orders')">
        <template #intro>{{ t('c_civic_courts.ac_intro') }}</template>
        <template #actions>
            <Link :href="`/executives/${executive.id}`" class="btn btn--ghost">{{ t('c_civic_courts.ex_home') }}</Link>
            <Link :href="`/executives/${executive.id}/departments`" class="btn btn--ghost">{{ t('c_institutions.executive_home.departments_title', 'Departments') }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_courts.ac_about') }}</p>
        </template>

        <!-- engine 422: the rejection reason, verbatim -->
        <Banner v-if="constitutionError" tone="emergency" role="alert" :title="t('c_institutions.actions.not_issued_title', 'The order was not issued.')">
            {{ constitutionError }}
            <span class="cj-reason" style="display: block; margin-block-start: var(--space-1)">{{ t('c_civic_courts.ac_not_issued_note') }}</span>
        </Banner>
        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>

        <!-- ==================================== the scope check ========== -->
        <FrameCard :title="t('c_civic_courts.ac_check_title')">
            <CivicSteps :steps="orderPath" :label="t('c_civic_courts.os_steps_label')" />
            <p class="cj-measure frame-card-foot">{{ t('c_civic_courts.ac_check_body') }}</p>
            <dl class="civ-facts frame-card-foot">
                <dt>{{ t('c_civic_courts.ac_scope') }}</dt>
                <dd>
                    <template v-if="executive.delegated_scope_text">{{ executive.delegated_scope_text }}</template>
                    <template v-else>{{ t('c_civic_courts.ac_no_scope') }}</template>
                </dd>
                <template v-if="scopeBanner.delegation_act">
                    <dt>{{ t('c_civic_courts.ac_given_by') }}</dt>
                    <dd><Link :href="scopeBanner.delegation_act.href">{{ scopeBanner.delegation_act.label }}</Link></dd>
                </template>
                <!-- Work row W-1073: an office the system opened at its breakpoint has no delegation act. -->
                <template v-else-if="scopeBanner.opening">
                    <dt>{{ t('c_civic_courts.ac_given_by') }}</dt>
                    <dd data-opening>{{ t('c_institutions.opening.given_by', { residents: scopeBanner.opening.residents, count: scopeBanner.opening.residents, setting: scopeBanner.opening.setting, breakpoint: scopeBanner.opening.breakpoint }) }}</dd>
                </template>
            </dl>
            <template v-if="scopeBanner.active_powers.length">
                <h3 class="civ-section-title frame-card-foot">{{ t('c_institutions.actions.active_powers_label', 'Active emergency powers') }}</h3>
                <p class="civ-note">{{ t('c_civic_courts.ac_powers_note') }}</p>
                <ul class="frame-list">
                    <li v-for="power in scopeBanner.active_powers" :key="power.label">
                        <Link :href="power.href" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ power.label }}</span>
                                <span class="frame-row-s">
                                    <template v-if="power.area">{{ t('c_civic_courts.ac_power_area', { area: power.area }) }}</template>
                                    <template v-if="power.area && power.expires_at"> · </template>
                                    <template v-if="power.expires_at">{{ t('c_civic_courts.ac_power_ends', { at: power.expires_at }) }}</template>
                                </span>
                            </span>
                            <span class="civ-row-chev" aria-hidden="true">›</span>
                        </Link>
                    </li>
                </ul>
            </template>
        </FrameCard>

        <!-- Lane GF6-B: the guided flow of an order, beside the form. -->
        <FlowLaunchCards surface="executive.actions.order" :subject="'executive:' + executive.id" :level="3" />

        <!-- ==================================== order form ============== -->
        <FormCard
            v-if="surfaceForm('F-EXE-005')"
            :form="surfaceForm('F-EXE-005')"
            :inertia-form="issueForm"
            :disabled="!can.issueOrder"
            :submit-label="t('c_institutions.actions.issue_order', 'Issue order')"
            :processing-label="t('c_institutions.actions.validating_scope', 'Validating scope…')"
            @submit="submitOrder"
        >
            <p v-if="forming" class="cj-reason">{{ t('c_civic_courts.ac_forming') }}</p>
            <p v-else-if="!can.issueOrder" class="cj-reason" role="status">{{ t('c_civic_courts.ac_who_orders') }}</p>

            <Field :label="t('c_institutions.actions.title_label', 'Title')" :error="issueForm.errors.title">
                <template #control="{ id, invalid, describedBy }">
                    <input :id="id" v-model="issueForm.title" class="field-input" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                </template>
            </Field>

            <div class="cj-form-row">
                <Field :label="t('c_institutions.actions.department_label', 'Department')" :hint="t('c_institutions.actions.department_hint', 'The order may name a department this executive oversees.')" :error="issueForm.errors.department_id">
                    <template #control="{ id, describedBy }">
                        <select :id="id" v-model="issueForm.department_id" class="select" :aria-describedby="describedBy">
                            <option value="">{{ t('c_civic_courts.ac_whole_place') }}</option>
                            <option v-for="d in departmentOptions" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </template>
                </Field>

                <Field :label="t('c_civic_courts.ac_domain_label')" :error="issueForm.errors.target_domain">
                    <template #control="{ id, describedBy }">
                        <select :id="id" v-model="issueForm.target_domain" class="select" :aria-describedby="describedBy">
                            <option value="">{{ t('c_civic_courts.ac_choose') }}</option>
                            <option v-for="dom in DOMAINS" :key="dom.value" :value="dom.value">{{ dom.label }}</option>
                        </select>
                    </template>
                </Field>
            </div>

            <Field :label="t('c_civic_courts.ac_basis_label')" :hint="t('c_civic_courts.ac_basis_hint')" :error="issueForm.errors.enabling_id">
                <template #control="{ id, describedBy }">
                    <select :id="id" v-model="issueForm.enabling" class="select" :aria-describedby="describedBy">
                        <option value="">{{ t('c_civic_courts.ac_choose') }}</option>
                        <option v-for="opt in enablingOptions" :key="`${opt.type}::${opt.id}`" :value="`${opt.type}::${opt.id}`">{{ opt.label }}</option>
                    </select>
                </template>
            </Field>

            <Field :label="t('c_civic_courts.ac_body_label')" :error="issueForm.errors.body">
                <template #control="{ id, invalid, describedBy }">
                    <textarea :id="id" v-model="issueForm.body" class="field-input" rows="5" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                </template>
            </Field>

            <p class="cj-reason">{{ t('c_civic_courts.ac_never_domains') }}</p>
        </FormCard>

        <!-- ==================================== order register ========== -->
        <FrameCard :title="t('c_civic_courts.ac_register_title')">
            <p class="civ-note">{{ t('c_civic_courts.ac_register_note') }}</p>
            <div v-if="orders.length" class="frame-card-foot ac-orders">
                <OrderScopeCard v-for="order in orders" :key="order.id_display" :order="order" />
            </div>
            <EmptyState v-else icon="file-text" :title="t('c_civic_courts.ac_no_orders')" :body="t('c_civic_courts.ac_no_orders_body')" />
        </FrameCard>

        <!-- ==================================== proposals ================ -->
        <FrameCard :title="t('c_institutions.actions.proposals_title', 'Policy proposals')">
            <p class="civ-note">{{ t('c_civic_courts.ac_proposals_note') }}</p>
            <ul v-if="proposals.length" class="frame-list frame-card-foot" :aria-label="t('c_institutions.actions.proposals_title', 'Policy proposals')">
                <li v-for="(row, i) in proposals" :key="row.id ?? i" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.title }}</span>
                        <span class="frame-row-s">
                            <Link v-if="row.department" :href="row.department.href">{{ row.department.name }}</Link>
                            <template v-if="row.decided_at"> · {{ t('c_civic_courts.ac_decided_on', { at: row.decided_at }) }}</template>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="chip(PROPOSAL, row.status).tone" :icon="chip(PROPOSAL, row.status).icon">{{ chip(PROPOSAL, row.status).text }}</CivicChip>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="file-text" :title="t('c_civic_courts.ac_no_proposals')" :body="t('c_civic_courts.ac_no_proposals_body')" />
        </FrameCard>

        <FormCard
            v-if="surfaceForm('F-EXE-002')"
            :form="surfaceForm('F-EXE-002')"
            :inertia-form="proposalForm"
            :disabled="!can.propose"
            :submit-label="t('c_institutions.actions.propose_submit', 'Propose to the board')"
            @submit="submitProposal"
        >
            <p v-if="!can.propose" class="cj-reason" role="status">{{ t('c_civic_courts.ac_who_proposes') }}</p>
            <Field :label="t('c_institutions.actions.department_label', 'Department')" :error="proposalForm.errors.department_id">
                <template #control="{ id, describedBy }">
                    <select :id="id" v-model="proposalForm.department_id" class="select" :aria-describedby="describedBy">
                        <option value="">{{ t('c_civic_courts.ac_choose') }}</option>
                        <option v-for="d in departmentOptions" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </template>
            </Field>
            <Field :label="t('c_institutions.actions.title_label', 'Title')" :error="proposalForm.errors.title">
                <template #control="{ id, describedBy }">
                    <input :id="id" v-model="proposalForm.title" class="field-input" :aria-describedby="describedBy" />
                </template>
            </Field>
            <Field :label="t('c_institutions.actions.proposal_text_label', 'Proposal text')" :error="proposalForm.errors.text">
                <template #control="{ id, describedBy }">
                    <textarea :id="id" v-model="proposalForm.text" class="field-input" rows="4" :aria-describedby="describedBy" />
                </template>
            </Field>
        </FormCard>

        <!-- ==================================== investigations =========== -->
        <FrameCard :title="t('c_institutions.actions.investigations_title', 'Investigations')">
            <p class="civ-note">{{ t('c_civic_courts.ac_investigations_note') }}</p>
            <ul v-if="investigations.length" class="frame-list frame-card-foot" :aria-label="t('c_institutions.actions.investigations_title', 'Investigations')">
                <li v-for="(row, i) in investigations" :key="row.id ?? i" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.title }}</span>
                        <span class="frame-row-s">{{ row.department ?? t('c_civic_courts.ac_whole_executive') }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="chip(INVESTIGATION, row.status).tone" :icon="chip(INVESTIGATION, row.status).icon">{{ chip(INVESTIGATION, row.status).text }}</CivicChip>
                        <Link v-if="row.findings_record_href" :href="row.findings_record_href" class="btn btn--ghost btn--sm">{{ t('c_civic_courts.ac_findings') }}</Link>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="search" :title="t('c_civic_courts.ac_no_investigations')" :body="t('c_civic_courts.ac_no_investigations_body')" />
        </FrameCard>

        <FormCard
            v-if="surfaceForm('F-EXE-004')"
            :form="surfaceForm('F-EXE-004')"
            :inertia-form="investigationForm"
            :disabled="!can.investigate"
            :submit-label="t('c_institutions.actions.order_investigation', 'Order investigation')"
            @submit="submitInvestigation"
        >
            <p v-if="!can.investigate" class="cj-reason" role="status">{{ t('c_civic_courts.ac_who_investigates') }}</p>
            <Field :label="t('c_institutions.actions.department_label', 'Department')" :hint="t('c_institutions.actions.investigation_dept_hint', 'Leave blank for an executive-wide investigation.')" :error="investigationForm.errors.department_id">
                <template #control="{ id, describedBy }">
                    <select :id="id" v-model="investigationForm.department_id" class="select" :aria-describedby="describedBy">
                        <option value="">{{ t('c_civic_courts.ac_whole_executive') }}</option>
                        <option v-for="d in departmentOptions" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </template>
            </Field>
            <Field :label="t('c_civic_courts.ac_inv_scope_label')" :error="investigationForm.errors.scope">
                <template #control="{ id, describedBy }">
                    <textarea :id="id" v-model="investigationForm.scope" class="field-input" rows="3" :aria-describedby="describedBy" />
                </template>
            </Field>
        </FormCard>

        <!-- ==================================== grants =================== -->
        <FrameCard :title="t('c_civic_courts.ac_grants_title')">
            <p class="civ-note">{{ t('c_civic_courts.ac_grants_note') }}</p>
            <ul v-if="appropriations.length" class="frame-list frame-card-foot" :aria-label="t('c_institutions.actions.appropriations_caption', 'Appropriation lines')">
                <li v-for="row in appropriations" :key="row.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.line }}</span>
                        <span class="frame-row-s">
                            <Link v-if="row.act" :href="row.act.href">{{ t('c_civic_courts.ac_set_by', { act: row.act.act_number }) }}</Link>
                        </span>
                    </span>
                    <span class="frame-row-end ac-money">
                        <span>{{ t('c_civic_courts.ac_remaining', { amount: money(row.remaining) }) }}</span>
                        <span class="frame-row-s">{{ t('c_civic_courts.ac_of_total', { amount: money(row.appropriated) }) }}</span>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="landmark" :title="t('c_civic_courts.ac_no_money')" :body="t('c_civic_courts.ac_no_money_body')">
                <Link href="/legislature/bills?intro=1" class="prose-link">{{ t('c_civic_courts.ac_open_bill') }}</Link>
            </EmptyState>

            <template v-if="appropriations.length">
                <h3 class="civ-section-title frame-card-foot">{{ t('c_institutions.actions.applications_heading', 'Applications') }}</h3>
                <ul v-if="applications.length" class="frame-list" :aria-label="t('c_institutions.actions.applications_caption', 'Grant applications')">
                    <li v-for="row in applications" :key="row.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">
                                <Link v-if="row.org" :href="row.org.href">{{ row.org.name }}</Link>
                                <template v-else>{{ t('c_civic_courts.ac_org_unknown') }}</template>
                            </span>
                            <span class="frame-row-s">
                                {{ row.line }} · {{ money(row.amount) }}
                                <template v-if="row.disbursements.length"> · {{ t('c_civic_courts.ac_paid', { list: listText(row.disbursements.map((d) => money(d.amount))) }) }}</template>
                            </span>
                        </span>
                        <span class="frame-row-end">
                            <CivicChip :tone="chip(APPLICATION, row.status).tone" :icon="chip(APPLICATION, row.status).icon">{{ chip(APPLICATION, row.status).text }}</CivicChip>
                        </span>
                    </li>
                </ul>
                <p v-else class="civ-note">{{ t('c_civic_courts.ac_no_applications') }}</p>

                <details class="cj-more frame-card-foot">
                    <summary>{{ t('c_institutions.actions.apply_eyebrow', 'Apply for a grant') }}</summary>
                    <form class="cj-form" novalidate @submit.prevent="submitApplication">
                        <Field :label="t('c_civic_courts.ac_line_label')" :error="grantApply.errors.appropriation_id">
                            <template #control="{ id, describedBy }">
                                <select :id="id" v-model="grantApply.appropriation_id" class="select" :aria-describedby="describedBy">
                                    <option value="">{{ t('c_civic_courts.ac_choose') }}</option>
                                    <option v-for="a in appropriations" :key="a.id" :value="a.id">
                                        {{ t('c_institutions.actions.line_remaining', { line: a.line, remaining: money(a.remaining) }) }}
                                    </option>
                                </select>
                            </template>
                        </Field>
                        <Field :label="t('c_institutions.actions.organization_search_label')" :hint="t('c_institutions.actions.organization_search_hint', { count: orgMinChars })">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="orgQuery" type="search" class="field-input" autocomplete="off" :aria-describedby="describedBy" @input="searchOrganizations" />
                            </template>
                        </Field>
                        <p v-if="orgSearching" class="cj-reason" role="status">{{ t('c_institutions.actions.organization_searching') }}</p>
                        <p v-else-if="orgSearchFailed" class="cj-reason" role="status">{{ t('c_institutions.actions.organization_search_failed') }}</p>
                        <p v-else-if="orgQuery.trim().length >= orgMinChars && orgResults.length === 0" class="cj-reason" role="status">{{ t('c_institutions.actions.organization_none_found') }}</p>
                        <Field :label="t('c_institutions.actions.organization_label', 'Organization')" :error="grantApply.errors.applicant_org_id">
                            <template #control="{ id, describedBy }">
                                <select :id="id" v-model="grantApply.applicant_org_id" class="select" :aria-describedby="describedBy" :disabled="orgResults.length === 0">
                                    <option value="">{{ t('c_civic_courts.ac_choose') }}</option>
                                    <option v-for="o in orgResults" :key="o.id" :value="o.id">{{ o.name }}</option>
                                </select>
                            </template>
                        </Field>
                        <div class="cj-form-row">
                            <Field :label="t('c_institutions.actions.amount_label', 'Amount')" :error="grantApply.errors.amount">
                                <template #control="{ id, describedBy }">
                                    <input :id="id" v-model="grantApply.amount" type="number" min="0" step="0.01" class="field-input" :aria-describedby="describedBy" />
                                </template>
                            </Field>
                        </div>
                        <Field :label="t('c_institutions.actions.purpose_label', 'Purpose')" :error="grantApply.errors.purpose">
                            <template #control="{ id, describedBy }">
                                <textarea :id="id" v-model="grantApply.purpose" class="field-input" rows="3" :aria-describedby="describedBy" />
                            </template>
                        </Field>
                        <div class="civ-actions">
                            <button type="submit" class="btn btn--primary" :disabled="grantApply.processing || !grantApply.appropriation_id">
                                {{ grantApply.processing ? t('c_institutions.actions.submitting', 'Submitting…') : t('c_institutions.actions.submit_application', 'Submit application') }}
                            </button>
                        </div>
                    </form>
                </details>
            </template>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ac-orders { flex-direction: column; flex-wrap: nowrap; gap: 0; }
.ac-money { flex-direction: column; align-items: flex-end; gap: 0; }
@media (max-width: 40rem) { .ac-money { align-items: flex-start; } }
</style>
