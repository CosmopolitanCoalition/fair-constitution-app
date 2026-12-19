<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Support/Ticket — one report's detail + operator triage (design contract:
 * mockups/v3/support/ticket.html; lifecycle ruling §10 item 7).
 *
 * Visible to the report's own reporter (track your report) or any operator.
 * The header shows where it stands and where it routed; a route note links the
 * off-queue paths (abuse → moderation & legal, translation → the review queue).
 * Operators get a small triage form (status + severity) — an attributed model
 * write, NOT an engine filing, and it removes nothing.
 */
import { computed } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Banner from '@/Components/Ui/Banner.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

defineOptions({ layout: AppShellV2 });

const props = defineProps({
    surface: { type: Object, required: true },
    isOperator: { type: Boolean, default: false },
    statuses: { type: Array, default: () => [] },
    severities: { type: Array, default: () => [] },
    report: { type: Object, required: true },
});

const { t } = useI18n();

const page = usePage();
const flashStatus = computed(() => page.props.flash?.status ?? null);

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
function statusWord(s) {
    const row = STATUS[s];
    return row ? { tone: row.tone, icon: row.icon, label: t(row.key) } : { tone: 'muted', icon: 'minus', label: t('c_civic_frame.stage_unknown') };
}
const severityWord = (s) => (SEVERITY[s] ? t(SEVERITY[s]) : t('c_civic_frame.stage_unknown'));

const routeNote = computed(() => {
    if (props.report.route_target === 'moderation') {
        return { text: t('c_civic_frame.rc_tk_route_moderation'), href: '/operator/moderation', label: t('c_front.ticket.route_moderation_label', 'Moderation & the legal floor') };
    }
    if (props.report.route_target === 'translation') {
        return { text: t('c_front.ticket.route_translation_text', 'Routed to translation support.'), href: '/system/translations', label: t('c_front.ticket.route_translation_label', 'The translation review queue') };
    }
    return null;
});

const form = useForm({
    status: props.report.status,
    severity: props.report.severity ?? '',
});

function saveTriage() {
    form.post(`/support/ticket/${props.report.public_id}`, { preserveScroll: true });
}

function dateOf(iso) {
    return iso ? localeFmt.dateTime(new Date(iso)) : noneWord();
}
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_front.ticket.page_title', { id: report.public_id })" :area="t('c_civic_frame.area_help')">
        <template #intro>
            {{ report.subject || t('c_front.ticket.default_subject', 'A support report.') }}
        </template>
        <template #actions>
            <Link href="/support/tickets" class="btn btn--ghost">{{ isOperator ? t('c_civic_frame.rc_tk_queue') : t('c_civic_frame.rc_rp_my_reports') }}</Link>
        </template>

        <Banner v-if="flashStatus" tone="info" role="status">{{ flashStatus }}</Banner>

        <FrameCard :title="t('c_civic_frame.rc_tk_where')">
            <div class="civ-actions">
                <CivicChip :tone="statusWord(report.status).tone" :icon="statusWord(report.status).icon">{{ statusWord(report.status).label }}</CivicChip>
                <CivicChip tone="muted" icon="message-square">{{ report.category_label }}</CivicChip>
                <CivicChip v-if="report.severity" tone="warn" icon="alert-triangle">{{ severityWord(report.severity) }}</CivicChip>
            </div>
            <p class="civ-note frame-card-foot">{{ t('c_front.ticket.routed_to', { target: report.route_label }) }}</p>
            <p v-if="routeNote" class="civ-note frame-card-foot">
                {{ routeNote.text }}
                <Link :href="routeNote.href" class="prose-link">{{ routeNote.label }}</Link>
            </p>
        </FrameCard>

        <FrameCard :title="t('c_front.ticket.report_card', 'The report')">
            <p class="tk-body">{{ report.body }}</p>
            <dl class="civ-facts frame-card-foot">
                <template v-if="isOperator && report.reporter">
                    <dt>{{ t('c_front.ticket.filed_by', 'Filed by:') }}</dt><dd>{{ report.reporter }}</dd>
                </template>
                <template v-if="report.ref">
                    <dt>{{ t('c_front.ticket.from_page', 'From page:') }}</dt><dd data-no-i18n>{{ report.ref }}</dd>
                </template>
                <dt>{{ t('c_front.ticket.filed', 'Filed:') }}</dt><dd data-no-i18n>{{ dateOf(report.created_at) }}</dd>
                <dt>{{ t('c_front.ticket.last_update', 'Last update:') }}</dt><dd data-no-i18n>{{ dateOf(report.updated_at) }}</dd>
            </dl>
        </FrameCard>

        <FrameCard :title="t('c_front.ticket.triage', 'Triage')">
            <form v-if="isOperator" class="civ-form" @submit.prevent="saveTriage">
                <div class="tk-filters">
                    <Field :label="t('c_front.ticket.status_label', 'Status')" :error="form.errors.status">
                        <template #control="{ id }">
                            <select :id="id" v-model="form.status" class="select">
                                <option v-for="s in statuses" :key="s" :value="s">{{ statusWord(s).label }}</option>
                            </select>
                        </template>
                    </Field>
                    <Field :label="t('c_front.ticket.severity_label', 'Severity')" :error="form.errors.severity">
                        <template #control="{ id }">
                            <select :id="id" v-model="form.severity" class="select">
                                <option value="">{{ t('c_front.ticket.severity_none', '(none)') }}</option>
                                <option v-for="s in severities" :key="s" :value="s">{{ severityWord(s) }}</option>
                            </select>
                        </template>
                    </Field>
                </div>
                <div class="civ-actions">
                    <Btn type="submit" variant="primary" :disabled="form.processing">{{ t('c_front.ticket.save', 'Save') }}</Btn>
                </div>
                <p class="civ-note">{{ t('c_front.ticket.triage_note', 'Triage is an attributed record change. It routes and tracks, it never removes content.') }}</p>
            </form>
            <p v-else class="civ-note">{{ t('c_civic_frame.rc_tk_triage_who') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.tk-body { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.tk-filters { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); }
</style>
