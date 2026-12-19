<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Support/Tickets — the lifecycle queue (design contract:
 * mockups/v3/support/tickets.html; lifecycle ruling §10 item 7).
 *
 * The missing read/triage door. A person sees the reports THEY filed (track
 * your report); an operator sees every report (the triage queue). Filter by
 * status (open = still needs attention, or a specific state) and by subject.
 * Rows link to the detail page. Abuse rides the moderation & legal floor —
 * flagged off-queue here, never silently hidden.
 */
import { ref } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';

defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    isOperator: { type: Boolean, default: false },
    filters: { type: Object, default: () => ({ status: 'open', category: 'all' }) },
    statuses: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    openCount: { type: Number, default: 0 },
    totalCount: { type: Number, default: 0 },
    reports: { type: Array, default: () => [] },
});

const status = ref(props.filters.status ?? 'open');
const category = ref(props.filters.category ?? 'all');

function applyFilters() {
    router.get('/support/tickets', { status: status.value, category: category.value }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

/* Each lifecycle state in words with an icon, so colour never carries meaning alone. */
const STATUS = {
    open: { tone: 'info', icon: 'info', key: 'c_civic_frame.rc_tk_st_open' },
    triaged: { tone: 'info', icon: 'search', key: 'c_civic_frame.rc_tk_st_triaged' },
    in_progress: { tone: 'warn', icon: 'clock', key: 'c_civic_frame.rc_tk_st_in_progress' },
    resolved: { tone: 'ok', icon: 'check', key: 'c_civic_frame.rc_tk_st_resolved' },
    closed: { tone: 'muted', icon: 'minus', key: 'c_civic_frame.rc_tk_st_closed' },
    wont_fix: { tone: 'muted', icon: 'x', key: 'c_civic_frame.rc_tk_st_wont_fix' },
};
const SEVERITY = { low: 'c_civic_frame.rc_tk_sev_low', normal: 'c_civic_frame.rc_tk_sev_normal', high: 'c_civic_frame.rc_tk_sev_high', critical: 'c_civic_frame.rc_tk_sev_critical' };
const words = {
    status: (s) => {
        const row = STATUS[s];
        return row ? { tone: row.tone, icon: row.icon, label: t(row.key) } : { tone: 'muted', icon: 'minus', label: t('c_civic_frame.stage_unknown') };
    },
    severity: (s) => (SEVERITY[s] ? t(SEVERITY[s]) : t('c_civic_frame.stage_unknown')),
};

function dateOf(iso) {
    return iso ? localeFmt.date(new Date(iso)) : noneWord();
}
</script>

<template>
    <CivicPage :surface="surface" :title="isOperator ? t('c_front.tickets.title_operator', 'Support queue') : t('c_front.tickets.title_self', 'Your reports')" :area="t('c_civic_frame.area_help')">
        <template #intro>
            <template v-if="isOperator">
                {{ t('c_front.tickets.intro_operator', 'Every report filed on this instance, newest activity first: the triage queue. Abuse and illegal-content reports route to the moderation & legal floor and are flagged off-queue here.') }}
            </template>
            <template v-else>
                {{ t('c_front.tickets.intro_self', 'The reports you have filed and where each one stands. You only ever see your own. Filing is attributed, reading is private to you.') }}
            </template>
        </template>
        <template #actions>
            <Link href="/support/report" class="btn btn--primary">{{ t('c_civic_frame.rc_tk_new') }}</Link>
        </template>

        <FrameCard :title="t('c_front.tickets.filter', 'Filter')">
            <dl class="civ-stats">
                <div><dt>{{ t('c_civic_frame.rc_tk_open_label') }}</dt><dd>{{ localeFmt.number(openCount) }}</dd></div>
                <div><dt>{{ t('c_civic_frame.rc_tk_total_label') }}</dt><dd>{{ localeFmt.number(totalCount) }}</dd></div>
            </dl>
            <div class="tk-filters frame-card-foot">
                <Field :label="t('c_front.tickets.status_label', 'Status')">
                    <template #control="{ id }">
                        <select :id="id" v-model="status" class="select" @change="applyFilters">
                            <option value="open">{{ t('c_front.tickets.status_open', 'Open (needs attention)') }}</option>
                            <option value="all">{{ t('c_front.tickets.status_all', 'All') }}</option>
                            <option v-for="s in statuses" :key="s" :value="s">{{ words.status(s).label }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_front.tickets.kind_label', 'Kind')">
                    <template #control="{ id }">
                        <select :id="id" v-model="category" class="select" @change="applyFilters">
                            <option value="all">{{ t('c_front.tickets.kind_all', 'All kinds') }}</option>
                            <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.label }}</option>
                        </select>
                    </template>
                </Field>
            </div>
        </FrameCard>

        <FrameCard :title="t('c_front.tickets.table_caption', 'Support reports, newest activity first')">
            <ul v-if="reports.length" class="frame-list">
                <li v-for="row in reports" :key="row.public_id">
                    <div class="frame-row tk-row">
                        <span class="frame-row-main">
                            <Link :href="`/support/ticket/${row.public_id}`" class="frame-row-t">{{ row.subject || t('c_front.tickets.no_subject', '(no subject)') }}</Link>
                            <span class="frame-row-s">
                                <span data-no-i18n>{{ row.public_id }}</span> · {{ row.category_label }} · {{ t('c_front.ticket.routed_to', { target: row.route_label }) }} · <span data-no-i18n>{{ dateOf(row.updated_at) }}</span>
                            </span>
                            <span v-if="isOperator && row.reporter" class="frame-row-s">{{ t('c_civic_frame.rc_tk_filed_by', { name: row.reporter }) }}</span>
                        </span>
                        <span class="frame-row-end civ-actions">
                            <CivicChip :tone="words.status(row.status).tone" :icon="words.status(row.status).icon">{{ words.status(row.status).label }}</CivicChip>
                            <CivicChip v-if="row.severity" tone="warn" icon="alert-triangle">{{ words.severity(row.severity) }}</CivicChip>
                            <CivicChip v-if="row.off_queue" tone="info" icon="shield">{{ t('c_front.tickets.off_queue', 'off-queue') }}</CivicChip>
                            <Icon name="chevron-right" size="sm" class="civ-row-chev" />
                        </span>
                    </div>
                </li>
            </ul>
            <EmptyState v-else icon="message-square" :title="t('c_front.tickets.no_match', 'No reports match this filter.')">
                <Link href="/support/report" class="btn btn--secondary btn--sm">{{ t('c_civic_frame.rc_tk_new') }}</Link>
            </EmptyState>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.tk-filters { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); }
.tk-row { flex-wrap: wrap; align-items: flex-start; }
.tk-row .frame-row-main { flex: 1 1 16rem; min-inline-size: 0; overflow-wrap: anywhere; }
.tk-row .frame-row-end { flex-wrap: wrap; }
</style>
