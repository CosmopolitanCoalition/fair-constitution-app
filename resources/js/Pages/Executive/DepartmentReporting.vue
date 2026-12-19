<script setup>
/**
 * Executive/DepartmentReporting — a department's rules and reports, in the one frame (lane R4c).
 *
 *   • Rules: each rule shows the act (or active emergency power) that allows it;
 *     a rule made under an emergency power ends with that power.
 *   • Reports: filed to the executive and the legislature, each linked to its
 *     public record entry.
 *
 * Everyone reads both lists. Filing belongs to the seated governors of THIS board
 * (`viewerIsGovernor`); the engine is the boundary, and a closed form says who may
 * use it. Every status and version shown is an engine snapshot off the row.
 */
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import FormCard from '@/Components/Surface/FormCard.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Field from '@/Components/Ui/Field.vue';
import '../../../css/cga/community-courts.css';

defineOptions({ layout: AppShellV2 });
const { t } = useI18n();
const localeFmt = useLocaleFormat();

const props = defineProps({
    surface: { type: Object, required: true },
    /** The department header. */
    department: { type: Object, required: true },
    /** The department's lifecycle (PHP-owned). */
    machine: { type: Array, default: () => [] },
    viewerIsGovernor: { type: Boolean, default: false },
    /** { seat_class, seat_no, is_chair, term_start, term_end, term_years } — the viewer's own seat; null otherwise. */
    appointment: { type: Object, default: null },
    /** [{ id, rule_code, name, status, version_no, enabling:{type,label,href,expires_with_power}, note }] */
    rules: { type: Array, default: () => [] },
    /** [{ id, kind, label, recipients, due_on, filed_at, status, record_href }] */
    reports: { type: Array, default: () => [] },
    /** { enablingOptions: [{ type, id, label }] } — charter, acts and ACTIVE powers, server-filtered. */
    ruleForm: { type: Object, default: () => ({ enablingOptions: [] }) },
    can: { type: Object, default: () => ({ fileRule: false, fileReport: false }) },
});

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);
const constitutionError = computed(() => page.props.errors?.constitution ?? null);
const formMeta = (id) => props.surface.forms?.find((f) => f.id === id) ?? null;

const RULE = {
    draft: ['muted', 'file-text', () => t('c_institutions.department_reporting.rule_draft', 'Draft')],
    in_force: ['ok', 'check', () => t('c_institutions.department_reporting.rule_in_force', 'In force')],
    superseded: ['muted', 'minus', () => t('c_institutions.department_reporting.rule_superseded', 'Superseded')],
    expired: ['bad', 'x', () => t('c_institutions.department_reporting.rule_expired', 'Expired')],
};
const REPORT = {
    due: ['info', 'clock', () => t('c_institutions.department_reporting.report_due', 'Due')],
    due_soon: ['warn', 'clock', () => t('c_institutions.department_reporting.report_due_soon', 'Due soon')],
    filed: ['ok', 'check', () => t('c_institutions.department_reporting.report_filed', 'Filed')],
    overdue: ['bad', 'alert-triangle', () => t('c_institutions.department_reporting.report_overdue', 'Overdue')],
};
function chip(map, status) {
    const e = map[status];
    return e ? { tone: e[0], icon: e[1], text: e[2]() } : { tone: 'muted', icon: 'minus', text: t('c_civic_frame.stage_unknown') };
}
const REPORT_KIND = {
    periodic: () => t('c_civic_courts.dr_kind_periodic'),
    special: () => t('c_civic_courts.dr_kind_special'),
};
const reportKind = (k) => (REPORT_KIND[k] ? REPORT_KIND[k]() : '');

const SEAT_CLASS_LABELS = {
    governor: t('c_institutions.department_reporting.seat_governor', 'Governor'),
    worker_elected: t('c_institutions.department_reporting.seat_worker_elected', 'Worker-elected'),
    owner_elected: t('c_institutions.department_reporting.seat_owner_elected', 'Owner-elected'),
};
function seatClassLabel(cls) {
    return SEAT_CLASS_LABELS[cls] ?? t('c_civic_frame.stage_unknown');
}
const KIND = {
    chief_executive: () => t('c_references.department.kind_chief_executive', 'Chief Executive'),
    treasury: () => t('c_references.department.kind_treasury', 'Treasury'),
    defense: () => t('c_references.department.kind_defense', 'Defense'),
    state: () => t('c_references.department.kind_state', 'State'),
    justice: () => t('c_references.department.kind_justice', 'Justice'),
    other: () => t('c_references.department.kind_other', 'Custom'),
};
const kindLabel = computed(() => (KIND[props.department.kind] ? KIND[props.department.kind]() : props.department.kind));

function longDate(value) {
    if (!value) return '';
    try { return localeFmt.date(new Date(value), { dateStyle: 'long' }); } catch { return value; }
}

/* ------------------------------------------------------------ rules ----- */
const hasEnablingOptions = computed(() => (props.ruleForm.enablingOptions?.length ?? 0) > 0);

const ruleFiling = useForm({
    name: '',
    text: '',
    // One select feeds both engine fields; the submit transform splits it.
    enabling_basis: '',
    enabling_type: '',
    enabling_id: '',
});

function submitRule() {
    ruleFiling
        .transform((data) => {
            const [type, ...idParts] = (data.enabling_basis ?? '').split(':');
            return {
                form_id: 'F-BOG-001',
                name: data.name,
                text: data.text,
                enabling_type: type ?? '',
                enabling_id: idParts.join(':'),
            };
        })
        .post(`/departments/${props.department.id}/rules`, {
            preserveScroll: true,
            onSuccess: () => ruleFiling.reset(),
        });
}

/* ---------------------------------------------------------- reports ----- */
const reportFiling = useForm({
    kind: 'periodic',
    period_label: '',
    body: '',
});

function submitReport() {
    reportFiling.post(`/departments/${props.department.id}/reports`, {
        preserveScroll: true,
        onSuccess: () => reportFiling.reset('body', 'period_label'),
    });
}

/* The basis select binds to a single string the transform splits apart. */
const ruleBasis = computed({
    get: () => ruleFiling.enabling_basis ?? '',
    set: (v) => {
        ruleFiling.enabling_basis = v;
    },
});

const ruleReason = computed(() => {
    if (!props.can.fileRule) return t('c_civic_courts.dr_who_files_rule');
    return hasEnablingOptions.value ? '' : t('c_civic_courts.dr_no_instrument');
});
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_institutions.department_reporting.page_title', { name: department.name })">
        <template #intro>{{ t('c_civic_courts.dr_intro') }}</template>
        <template #actions>
            <Link :href="department.detail_href" class="btn btn--ghost">{{ department.name }}</Link>
        </template>
        <template #about>
            <p>{{ t('c_civic_courts.dr_about') }}</p>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>
        <Banner v-if="constitutionError" tone="emergency" role="alert">{{ constitutionError }}</Banner>

        <!-- ===================== your appointment (seated governor) ===== -->
        <FrameCard v-if="appointment" :title="t('c_institutions.department_reporting.appointment_title', 'Your appointment')">
            <dl class="civ-facts">
                <dt>{{ t('c_civic_courts.dr_seat') }}</dt>
                <dd>{{ t('c_civic_courts.dr_seat_value', { kind: seatClassLabel(appointment.seat_class), n: appointment.seat_no }) }}</dd>
                <dt>{{ t('c_civic_courts.dr_role') }}</dt>
                <dd>{{ appointment.is_chair ? t('c_institutions.department_reporting.role_chair', 'Chair') : t('c_institutions.department_reporting.role_member', 'Member') }}</dd>
                <dt>{{ t('c_civic_courts.dr_term') }}</dt>
                <dd>{{ t('c_civic_courts.dd_term_line', { from: longDate(appointment.term_start), to: longDate(appointment.term_end) }) }}</dd>
            </dl>
            <p class="cj-measure frame-card-foot">{{ t('c_civic_courts.dr_appointment_note', { years: appointment.term_years, date: longDate(appointment.term_end) }) }}</p>
        </FrameCard>

        <!-- ============================================ the department ==== -->
        <FrameCard :title="t('c_civic_courts.dr_about_dept')">
            <dl class="civ-facts">
                <dt>{{ t('c_civic_courts.dr_kind') }}</dt>
                <dd>{{ kindLabel }}</dd>
                <dt>{{ t('c_civic_courts.dr_workers') }}</dt>
                <dd>{{ department.worker_count }}</dd>
                <dt>{{ t('c_civic_courts.dr_interval') }}</dt>
                <dd>{{ department.charter.reporting_interval_months != null ? t('c_civic_courts.dr_every_months', { n: department.charter.reporting_interval_months }) : t('c_civic_courts.dd_no_interval') }}</dd>
                <template v-if="department.charter.act_number">
                    <dt>{{ t('c_civic_courts.dd_charter_act') }}</dt>
                    <dd>
                        <Link v-if="department.charter.href" :href="department.charter.href">{{ department.charter.act_number }}</Link>
                        <template v-else>{{ department.charter.act_number }}</template>
                    </dd>
                </template>
            </dl>
            <p v-if="!viewerIsGovernor" class="civ-note frame-card-foot">{{ t('c_civic_courts.dr_public_note') }}</p>
        </FrameCard>

        <!-- ============================================ rules ============ -->
        <FrameCard :title="t('c_civic_courts.dr_rules_title')">
            <p class="civ-note">{{ t('c_civic_courts.dr_rules_note') }}</p>
            <ul v-if="rules.length" class="frame-list frame-card-foot" :aria-label="t('c_civic_courts.dr_rules_title')">
                <li v-for="row in rules" :key="row.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.name }}</span>
                        <span class="frame-row-s">
                            <span data-no-i18n>{{ row.rule_code }}</span> · {{ t('c_civic_courts.dr_version', { n: row.version_no }) }}
                            <template v-if="row.enabling">
                                · {{ row.enabling.type === 'emergency_power' ? t('c_civic_courts.dr_under_power') : t('c_civic_courts.dr_under_act') }}
                                <a :href="row.enabling.href">{{ row.enabling.label }}</a>
                            </template>
                        </span>
                        <span v-if="row.enabling?.expires_with_power" class="frame-row-s">{{ t('c_civic_courts.dr_ends_with_power') }}</span>
                        <span v-if="row.note" class="frame-row-s">{{ row.note }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="chip(RULE, row.status).tone" :icon="chip(RULE, row.status).icon">{{ chip(RULE, row.status).text }}</CivicChip>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="file-text" :title="t('c_civic_courts.dr_no_rules')" :body="t('c_civic_courts.dr_no_rules_body')" />
        </FrameCard>

        <FormCard
            v-if="formMeta('F-BOG-001')"
            :form="formMeta('F-BOG-001')"
            :inertia-form="ruleFiling"
            :submit-label="t('c_institutions.department_reporting.file_rule', 'File rule')"
            :processing-label="t('c_institutions.department_reporting.filing', 'Filing…')"
            :disabled="!can.fileRule || !hasEnablingOptions"
            @submit="submitRule"
        >
            <p v-if="ruleReason" class="cj-reason" role="status">{{ ruleReason }}</p>
            <Field :label="t('c_institutions.department_reporting.rule_name_label', 'Rule name')" :error="ruleFiling.errors.name" required>
                <template #control="{ id, invalid, describedBy }">
                    <input :id="id" v-model="ruleFiling.name" class="field-input" type="text" maxlength="240" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                </template>
            </Field>
            <Field :label="t('c_institutions.department_reporting.rule_text_label', 'Rule text')" :hint="t('c_civic_courts.dr_rule_text_hint')" :error="ruleFiling.errors.text" required>
                <template #control="{ id, invalid, describedBy }">
                    <textarea :id="id" v-model="ruleFiling.text" class="field-input" rows="6" maxlength="20000" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                </template>
            </Field>
            <Field :label="t('c_civic_courts.dr_basis_label')" :hint="t('c_civic_courts.dr_basis_hint')" :error="ruleFiling.errors.enabling_id || ruleFiling.errors.enabling_type" required>
                <template #control="{ id, invalid, describedBy }">
                    <select :id="id" v-model="ruleBasis" class="select" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                        <option value="" disabled>{{ t('c_civic_courts.ac_choose') }}</option>
                        <option v-for="opt in ruleForm.enablingOptions" :key="`${opt.type}:${opt.id}`" :value="`${opt.type}:${opt.id}`">{{ opt.label }}</option>
                    </select>
                </template>
            </Field>
            <p class="cj-reason">{{ t('c_civic_courts.dr_rule_note') }}</p>
        </FormCard>

        <!-- ============================================ reports ========== -->
        <FrameCard :title="t('c_civic_courts.dr_reports_title')">
            <p class="civ-note">{{ t('c_civic_courts.dr_reports_note') }}</p>
            <ul v-if="reports.length" class="frame-list frame-card-foot" :aria-label="t('c_civic_courts.dr_reports_title')">
                <li v-for="row in reports" :key="row.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ row.label }}</span>
                        <span class="frame-row-s">
                            <template v-if="reportKind(row.kind)">{{ reportKind(row.kind) }} · </template>
                            <template v-if="row.due_on">{{ t('c_civic_courts.dr_due_on', { date: longDate(row.due_on) }) }}</template>
                            <template v-if="row.filed_at"> · {{ t('c_civic_courts.dr_filed_on', { date: longDate(row.filed_at) }) }}</template>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="chip(REPORT, row.status).tone" :icon="chip(REPORT, row.status).icon">{{ chip(REPORT, row.status).text }}</CivicChip>
                        <a v-if="row.record_href" :href="row.record_href" class="btn btn--ghost btn--sm">{{ t('c_civic_courts.dd_public_record') }}</a>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="bar-chart" :title="t('c_civic_courts.dr_no_reports')" :body="t('c_civic_courts.dr_no_reports_body')" />
        </FrameCard>

        <FlowLaunchCards surface="executive.department.report" :subject="'department:' + department.id" :level="3" />

        <FormCard
            v-if="formMeta('F-BOG-002')"
            :form="formMeta('F-BOG-002')"
            :inertia-form="reportFiling"
            :submit-label="t('c_institutions.department_reporting.file_report', 'File report')"
            :processing-label="t('c_institutions.department_reporting.filing', 'Filing…')"
            :disabled="!can.fileReport"
            @submit="submitReport"
        >
            <p v-if="!can.fileReport" class="cj-reason" role="status">{{ t('c_civic_courts.dr_who_files_report') }}</p>
            <Field :label="t('c_institutions.department_reporting.report_kind_label', 'Report kind')" :error="reportFiling.errors.kind" required>
                <template #control="{ id, invalid, describedBy }">
                    <select :id="id" v-model="reportFiling.kind" class="select" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy">
                        <option value="periodic">{{ t('c_civic_courts.dr_kind_periodic_opt') }}</option>
                        <option value="special">{{ t('c_civic_courts.dr_kind_special_opt') }}</option>
                    </select>
                </template>
            </Field>
            <Field v-if="reportFiling.kind === 'special'" :label="t('c_institutions.department_reporting.period_label', 'Period label')" :hint="t('c_institutions.department_reporting.period_hint', 'A short label for this special report.')" :error="reportFiling.errors.period_label">
                <template #control="{ id, invalid, describedBy }">
                    <input :id="id" v-model="reportFiling.period_label" class="field-input" type="text" maxlength="120" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy" />
                </template>
            </Field>
            <Field :label="t('c_institutions.department_reporting.report_body_label', 'Report body')" :error="reportFiling.errors.body" required>
                <template #control="{ id, invalid, describedBy }">
                    <textarea :id="id" v-model="reportFiling.body" class="field-input" rows="8" maxlength="50000" :aria-invalid="invalid ? 'true' : undefined" :aria-describedby="describedBy"></textarea>
                </template>
            </Field>
            <p class="cj-reason">{{ t('c_civic_courts.dr_report_note') }}</p>
        </FormCard>
    </CivicPage>
</template>
