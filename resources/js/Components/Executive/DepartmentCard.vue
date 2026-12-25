<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Executive/DepartmentCard — department org-chart card (FE-D1;
 * PHASE_D_DESIGN_frontend.md §A.5). The Departments page grid cell and
 * the Executive/Home departments summary.
 *
 * Co-determination cell — the registry logic verbatim
 * (org-registry/departments contract; departments.html coDetCell()):
 * parity → success / scaling → "{n} worker seat(s) · scaling" info +
 * CLK-13 citation / else "below threshold" neutral. The STATE derives
 * from ENGINE OUTPUTS ONLY (boards.worker_seats vs owner_seats — parity
 * means worker seats equal owner seats); the CLK-13/14 threshold values
 * are amendable and never hardcoded client-side, so no headcount
 * comparison happens here.
 */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import BoardStrip from '@/Components/Organizations/BoardStrip.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import TagChip from '@/Components/Ui/TagChip.vue';
import ReferenceText from '@/Components/Ui/ReferenceText.vue';
import { plainState } from '@/lib/plain.js';
import { referenceLabel } from '@/lib/referenceLabels.js';
import { tail } from '@/lib/joinText.js';

const { t } = useI18n();

const props = defineProps({
    /**
     * { id, name, kind:'chief_executive'|'treasury'|'defense'|'state'|
     *   'justice'|'other', status (ESM-17), worker_count,
     *   board:{ owner_seats, worker_seats, composition_valid, seats:[compact] },
     *   charter:{ act_number, href, reporting_interval_months },
     *   oversees_cgcs:[{name,href}], next_report:{ due_on, status }|null, href }
     */
    department: { type: Object, required: true },
});

/* The department kind in plain words (c_references.department.kind_*); an unknown kind reads "Custom". */
const KINDS = ['chief_executive', 'treasury', 'defense', 'state', 'justice', 'other'];
const kindLabel = computed(() => {
    const kind = KINDS.includes(props.department.kind) ? props.department.kind : 'other';
    return t('c_references.department.kind_' + kind);
});

/* ESM-17 status badge: tone and icon per status; the words come from the catalogue. */
const STATUS_TONES = {
    operating: ['success', 'check'],
    chartered: ['info', 'file-text'],
    oversight_assigned: ['info', 'shield'],
    governors_nominated: ['info', 'clock'],
    consented: ['info', 'check'],
    reporting: ['info', 'bar-chart'],
    rechartered: ['neutral', 'refresh-cw'],
    dissolved: ['neutral', 'minus'],
};
const STATUS_LABELS = () => ({
    operating: t('c_institution_components.department_card.status_operating', 'Operating'),
    chartered: t('c_institution_components.department_card.status_chartered', 'Chartered'),
    oversight_assigned: t('c_institution_components.department_card.status_oversight_assigned', 'Oversight assigned'),
    governors_nominated: t('c_institution_components.department_card.status_governors_nominated', 'Governors nominated'),
    consented: t('c_institution_components.department_card.status_consented', 'Consented'),
    reporting: t('c_institution_components.department_card.status_reporting', 'Reporting'),
    rechartered: t('c_institution_components.department_card.status_rechartered', 'Re-chartered'),
    dissolved: t('c_institution_components.department_card.status_dissolved', 'Dissolved'),
});
const statusBadge = computed(() => {
    const entry = STATUS_TONES[props.department.status];
    if (!entry) return { tone: 'neutral', icon: null, text: plainState(props.department.status ?? '') };
    return { tone: entry[0], icon: entry[1], text: STATUS_LABELS()[props.department.status] };
});

/* Co-determination cell — state from engine seat counts only. */
const codet = computed(() => {
    const board = props.department.board;
    if (!board || board.worker_seats === 0) {
        return { tone: 'neutral', icon: 'minus', text: t('c_institution_components.department_card.codet_below', 'below threshold'), citation: t('c_institution_components.department_card.codet_below_cite', '{n} worker below the CLK-13 minimum | {n} workers below the CLK-13 minimum', { named: { n: fmt(props.department.worker_count) } }) };
    }
    if (board.worker_seats >= board.owner_seats) {
        return { tone: 'success', icon: 'users', text: t('c_institution_components.department_card.codet_parity', 'parity'), citation: t('c_institution_components.department_card.codet_parity_cite', '{n} worker · worker seats equal owner seats · CLK-14 | {n} workers · worker seats equal owner seats · CLK-14', { named: { n: fmt(props.department.worker_count) } }) };
    }
    const n = board.worker_seats;
    return {
        tone: 'info',
        icon: 'users',
        text: t('c_institution_components.department_card.codet_scaling_n', { n }, n),
        citation: t('c_institution_components.department_card.codet_scaling_cite', '{n} worker past the CLK-13 minimum | {n} workers past the CLK-13 minimum', { named: { n: fmt(props.department.worker_count) } }),
    };
});

/* Reporting-due chip. */
const reportChip = computed(() => {
    const report = props.department.next_report;
    if (!report) return null;
    if (report.status === 'overdue') return { tone: 'warning', icon: 'alert-triangle', text: t('c_institution_components.department_card.report_overdue', 'report overdue · was due {date}', { named: { date: report.due_on } }) };
    if (report.status === 'due_soon') return { tone: 'warning', icon: 'clock', text: t('c_institution_components.department_card.report_due_soon', 'report due {date}', { named: { date: report.due_on } }) };
    return { tone: 'neutral', icon: 'clock', text: t('c_institution_components.department_card.report_next', 'next report {date}', { named: { date: report.due_on } }) };
});

const fmt = (n) => localeFmt.number(Number(n ?? 0));
/* The charter form in plain words, shown after the act number. */
const charterForm = computed(() => referenceLabel('F-LEG-016', { translate: (key, fallback) => t(key, fallback) }));
</script>

<template>
    <div class="card">
        <div class="card-title">
            <h3 class="dc-title">
                <a :href="department.href">{{ department.name }}</a>
            </h3>
        </div>

        <p class="cluster dc-row">
            <TagChip>{{ kindLabel }}</TagChip>
            <StatusBadge :tone="statusBadge.tone" :icon="statusBadge.icon">{{ statusBadge.text }}</StatusBadge>
            <StatusBadge tone="info" icon="users">{{ t('c_institution_components.department_card.workers', '{n} worker | {n} workers', { named: { n: fmt(department.worker_count) } }) }}</StatusBadge>
        </p>

        <BoardStrip
            v-if="department.board?.seats?.length"
            :seats="department.board.seats"
            :composition-valid="department.board.composition_valid"
            :required-worker-seats="department.board.worker_seats"
            compact
        />

        <!-- co-determination cell — the registry contract -->
        <p class="cluster dc-row dc-codet">
            <StatusBadge :tone="codet.tone" :icon="codet.icon">{{ codet.text }}</StatusBadge>
            <span class="citation"><ReferenceText>{{ codet.citation }}</ReferenceText></span>
        </p>

        <p class="cluster dc-row">
            <a v-if="department.charter" class="tag-chip" :href="department.charter.href">
                {{ department.charter.act_number }} · {{ charterForm }}
            </a>
            <StatusBadge v-if="reportChip" :tone="reportChip.tone" :icon="reportChip.icon">
                {{ reportChip.text }}
            </StatusBadge>
        </p>

        <p v-if="department.oversees_cgcs?.length" class="citation dc-flush">
            {{ t('c_institution_components.department_card.oversees', 'oversees:') }}
            <template v-for="(cgc, i) in department.oversees_cgcs" :key="cgc.name">
                <template v-if="i > 0"> · </template><a :href="cgc.href">{{ cgc.name }}</a>
            </template>{{ tail(t('c_institution_components.department_card.cgc_public_domain', ', CGC IP perpetually public domain · Art. III §5')) }}
        </p>
    </div>
</template>

<style scoped>
.dc-title { font-size: var(--text-base); }
.dc-row { gap: var(--space-2); }
.dc-codet { margin-block-start: var(--space-2); }
.dc-flush { margin: 0; }
</style>
