<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Economy/Units — the currency and its levers, in the one frame (CivicPage + FrameCards).
 *
 * Monetary rules remain read-only: each lever moves through the existing
 * legislative process. The report control collects account observations in
 * bounded background chunks; it does not change balances or monetary rules.
 *
 * The same posture as System/Amendments: show what can change, and by what
 * route, without pretending a screen can do it.
 */
import { computed, onMounted, onBeforeUnmount, ref } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Stat from '@/Components/Ui/Stat.vue';
import { formatMoney, formatWhen as formatWhenRaw } from '@/lib/money.js';
import { listText } from '@/lib/listText.js';
import { percentText } from '@/lib/numberText.js';

defineOptions({ layout: AppShellV2 });
const { t, locale } = useI18n();
const formatWhen = (iso) => formatWhenRaw(iso, locale.value);

const props = defineProps({
    surface: { type: Object, default: null },
    currency: { type: Object, default: null },
    levers: { type: Array, default: () => [] },
    supply: { type: String, default: null },
    report: { type: Object, default: null },
    issuance_rate_bps: { type: Number, default: null },
    inflation_target_bps: { type: Number, default: null },
    /** The issuing authority (root jurisdiction, by name); null pre-currency. */
    issuer: { type: String, default: null },
    /** The economic clock — the stipend cycle, derived; next_run null pre-first-run. */
    clock: { type: Object, default: () => ({}) },
    /** Account-clean distribution telemetry (Design Round 2 ④); null pre-currency. */
    telemetry: { type: Object, default: null },
});

const requesting = ref(false);
let poll;
let polling = false;
const phases = computed(() => ({ issuance: t('c_economy.units.phase_issuance', 'Counting issued money'), wallets: t('c_economy.units.phase_wallets', 'Collecting account balances'), treasuries: t('c_economy.units.phase_treasuries', 'Collecting treasury balances'), transactions: t('c_economy.units.phase_transactions', 'Counting recorded transfers'), concentration: t('c_economy.units.phase_concentration', 'Calculating distribution'), cleanup: t('c_economy.units.phase_cleanup', 'Finishing the report') }));
const reportStatus = computed(() => props.report?.status ?? 'not_started');
function refreshReport() {
    router.post('/economy/units/report', {}, { preserveScroll: true, onStart: () => { requesting.value = true; }, onFinish: () => { requesting.value = false; } });
}
onMounted(() => {
    poll = setInterval(() => {
        if (reportStatus.value !== 'running' || polling || document.hidden) return;
        polling = true;
        router.reload({ only: ['report', 'telemetry', 'supply'], async: true, showProgress: false, onFinish: () => { polling = false; } });
    }, 5000);
});
onBeforeUnmount(() => clearInterval(poll));

/* An enacting act, as a short label: "Act 12" when numbered, else the title. */
const actLabel = (a) => (!a ? null : a.act_number ? t('c_economy.units.act_label', { number: a.act_number }) : a.title);

/* Basis points are a specialist unit; nobody outside finance reads "120 bps".
   The mockup's v3 copy pass made the same call — show a percentage. */
const asPercent = (bps) => (bps === null || bps === undefined ? noneWord() : percentText(bps / 100, 2));

/* Values arrive as string | number | boolean | null. Render each honestly
   rather than stringifying a boolean into "true". */
const showValue = (v) => {
    if (v === null || v === undefined) return t('c_economy.units.value_not_set', 'not set');
    if (typeof v === 'boolean') return v ? t('c_economy.units.value_on', 'on') : t('c_economy.units.value_off', 'off');
    return String(v);
};

/* Citations arrive as "Art. II §9 · [POLICY]". The bracketed token is an
   internal classification, not something a reader can use — and the v3 pass
   moved codes out of player chrome into the Learn layer on purpose. Keep the
   article reference, drop the token. Flagged to lane 13 in case it is meant
   to mean something on screen, in which case it needs words, not brackets. */
const citation = (c) => (c ? String(c).replace(/\s*·?\s*\[[^\]]*\]\s*$/, '').trim() : '');

const bounds = (b) => {
    if (!b) return null;
    if (Array.isArray(b.allowed) && b.allowed.length) return t('c_economy.units.bounds_one_of', { list: listText(b.allowed) });
    const parts = [];
    if (b.min !== undefined && b.min !== null) parts.push(t('c_economy.units.bounds_at_least', { min: b.min }));
    if (b.max !== undefined && b.max !== null) parts.push(t('c_economy.units.bounds_at_most', { max: b.max }));
    return parts.length ? listText(parts) : null;
};

const page = usePage();
const signedIn = computed(() => !!page.props.auth?.user);

/* The report state as a chip: an icon and a word, never colour alone. */
const reportChip = computed(() => ({
    not_started: { tone: 'muted', word: t('c_civic_frame.rd_report_none') },
    running: { tone: 'info', word: t('c_civic_frame.rd_report_running') },
    failed: { tone: 'warn', word: t('c_civic_frame.rd_report_failed') },
    complete: { tone: 'ok', word: t('c_civic_frame.rd_report_done') },
    completed: { tone: 'ok', word: t('c_civic_frame.rd_report_done') },
}[reportStatus.value] ?? { tone: 'muted', word: t('c_civic_frame.stage_unknown') }));

/* The stipend cadence is a code word (monthly, quarterly, per_cycle). */
const CADENCE = {
    monthly: () => t('c_civic_frame.rd_cadence_monthly'),
    quarterly: () => t('c_civic_frame.rd_cadence_quarterly'),
    per_cycle: () => t('c_civic_frame.rd_cadence_per_cycle'),
};
const cadenceWord = computed(() => (CADENCE[props.clock?.interval] ? CADENCE[props.clock.interval]() : t('c_civic_frame.stage_unknown')));
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_economy.units.title', 'Units & money')" :area="t('c_civic_frame.area_money')">
        <template #intro>
            {{ t('c_economy.units.intro', 'Review the currency, its recorded rules and the latest completed money report.') }}
        </template>
        <template #actions>
            <a href="/economy/treasury" class="btn btn--ghost btn--sm">{{ t('c_economy.treasury.title', 'Public finance') }}</a>
        </template>

        <FrameCard v-if="!currency" :title="t('c_economy.units.the_currency', 'The currency')">
            <EmptyState icon="info" :title="t('c_economy.units.no_currency_title', 'No currency yet')" :body="t('c_economy.units.no_currency_body', 'This world\'s root legislature hasn\'t defined one.')" />
        </FrameCard>

        <FrameCard v-else :title="t('c_economy.units.the_currency', 'The currency')">
            <div class="un-stats">
                <Stat :value="currency.name" :label="t('c_economy.units.stat_name', 'Name')" />
                <Stat :value="currency.code" :label="t('c_economy.units.stat_code', 'Code')" />
                <Stat :value="currency.symbol" :label="t('c_economy.units.stat_symbol', 'Symbol')" />
                <Stat :value="supply === null ? t('c_economy.units.not_reported_yet', 'Not reported yet') : formatMoney(supply, currency)" :label="t('c_economy.units.stat_issued_supply', 'Issued supply in latest report')" accent />
            </div>
            <p class="civ-note frame-card-foot">
                {{ t('c_economy.units.precision_note', { precision: currency.precision }) }}
            </p>
            <p v-if="currency.unit_kind || issuer" class="civ-note">
                <template v-if="currency.unit_kind">{{ t('c_economy.units.unit_kind', { kind: currency.unit_kind }) }}</template>
                <template v-if="issuer">{{ t('c_economy.units.issued_by', { issuer: issuer }) }}</template>
            </p>
            <p v-if="clock.next_run" class="civ-note">
                {{ t('c_economy.units.clock_note', { interval: cadenceWord, when: formatWhen(clock.next_run) }) }}
            </p>
        </FrameCard>

        <FrameCard v-if="currency" :title="t('c_economy.units.subdivisions_title', 'Subdivisions: the measurement-standards power')">
            <p class="civ-note">
                {{ t('c_economy.units.subdivisions_desc', 'How the unit divides is the legislature\'s to define, the same way weights and measures are. A named subdivision is a display convention on the same ledger, never a second currency.') }}
            </p>
            <ul v-if="currency.subdivisions?.length" class="frame-list">
                <li v-for="s in currency.subdivisions" :key="s.name ?? s" class="frame-row">
                    <span class="frame-row-main">
                        <template v-if="s.name">
                            <span class="frame-row-t">{{ s.name }}</span>
                            <span class="frame-row-s">{{ t('c_economy.units.subdivision_ratio', { ratio: s.per ?? s.ratio ?? '', unit: currency.name }) }}</span>
                        </template>
                        <span v-else class="frame-row-t">{{ s }}</span>
                    </span>
                </li>
            </ul>
            <p v-else class="civ-note">
                {{ t('c_economy.units.no_subdivisions', { unit: currency.name }) }}
            </p>
            <p v-if="currency.worth_basis" class="civ-note">
                {{ t('c_economy.units.worth_basis', { basis: currency.worth_basis }) }}
            </p>
        </FrameCard>

        <FrameCard :title="t('c_economy.units.rates_title', 'Rates')">
            <div class="un-stats">
                <Stat :value="asPercent(issuance_rate_bps)" :label="t('c_economy.units.stat_new_money', 'New money each period')" />
                <Stat :value="asPercent(inflation_target_bps)" :label="t('c_economy.units.stat_inflation', 'Inflation aimed at')" />
            </div>
            <p class="civ-note frame-card-foot">
                {{ t('c_economy.units.rates_note', 'Both are targets a legislature sets, not forces of nature. Either can be changed by an act, within bounds it cannot exceed.') }}
            </p>
        </FrameCard>

        <FrameCard v-if="currency" :title="t('c_economy.units.report_title', 'Money report')">
            <p><CivicChip :tone="reportChip.tone">{{ reportChip.word }}</CivicChip></p>
            <p v-if="reportStatus === 'not_started'" class="civ-note" role="status">{{ t('c_economy.units.report_not_started', 'No report has been collected yet.') }}</p>
            <p v-else-if="reportStatus === 'running'" role="status" aria-live="polite">{{ phases[report.phase] ?? t('c_economy.units.collecting_report', 'Collecting the report') }} · {{ t('c_economy.units.records_processed', { count: localeFmt.number(Number(report.rows ?? 0)) }) }}</p>
            <p v-else-if="reportStatus === 'failed'" role="alert">{{ t('c_economy.units.collection_stopped', 'Collection stopped. Resume to continue from the last saved step.') }}</p>
            <p v-if="report?.completed_at" class="civ-note">{{ t('c_economy.units.collected_from', { from: formatWhen(report.started_at), to: formatWhen(report.completed_at) }) }}</p>
            <div class="civ-actions frame-card-foot">
                <button type="button" class="btn btn--secondary" :disabled="!signedIn || requesting || reportStatus === 'running'" @click="refreshReport">{{ requesting ? t('c_economy.units.requesting', 'Requesting…') : reportStatus === 'running' ? t('c_economy.units.collecting', 'Collecting…') : reportStatus === 'failed' ? t('c_economy.units.resume_report', 'Resume report') : telemetry ? t('c_economy.units.refresh_report', 'Refresh report') : t('c_economy.units.collect_report', 'Collect report') }}</button>
                <span v-if="!signedIn" class="civ-note">{{ t('c_civic_frame.rd_report_who_may') }}</span>
            </div>
            <p class="civ-note">
                {{ t('c_economy.units.report_desc', 'These figures describe accounts. Balances are collected over time while transactions can continue; they are not an instant ledger reconciliation. The report does not change money or rates.') }}
            </p>
            <div v-if="telemetry" class="un-stats frame-card-foot">
                <Stat :value="formatMoney(telemetry.in_circulation, currency)" :label="t('c_economy.units.stat_in_wallets', 'In wallets')" accent />
                <Stat :value="formatMoney(telemetry.treasury_held, currency)" :label="t('c_economy.units.stat_in_treasuries', 'In treasuries')" />
                <Stat :value="String(telemetry.funded_wallets) + ' / ' + String(telemetry.wallets)" :label="t('c_economy.units.stat_wallets_funded', 'Wallets funded / total')" />
                <Stat :value="telemetry.top_decile_share_pct ? telemetry.top_decile_share_pct + '%' : noneWord()" :label="t('c_economy.units.stat_top_tenth', 'Held by the top tenth')" />
                <Stat :value="telemetry.velocity_30d ? telemetry.velocity_30d + '×' : noneWord()" :label="t('c_economy.units.stat_turned_over', 'Turned over (30 days)')" />
            </div>
            <p class="civ-note">{{ t('c_economy.units.telemetry_note', 'The top tenth uses the funded balances collected for this report. Turnover uses recorded transfers in the 30 days ending when collection began. No account holder or location is disclosed.') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_economy.units.levers_title', 'The levers')">
            <p class="civ-note">
                {{ t('c_economy.units.levers_note', 'Each of these can be changed only by a passed act, recorded publicly, and only within the bounds shown. There is no way to set one directly: not for an operator, not for an administrator, not from this page.') }}
            </p>
            <ul v-if="levers.length" class="frame-list">
                <li v-for="l in levers" :key="l.key" class="frame-row lever">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ l.label }}</span>
                        <span class="frame-row-s lever-meta">
                            <span v-if="bounds(l.bounds)">{{ bounds(l.bounds) }}</span>
                            <span v-if="citation(l.citation)" class="lever-cite">{{ citation(l.citation) }}</span>
                            <span v-if="actLabel(l.enacting_act)" class="lever-act">{{ t('c_economy.units.set_by', { act: actLabel(l.enacting_act) }) }}</span>
                            <span v-else class="lever-act lever-act--default">{{ t('c_economy.units.constitutional_default', 'at its constitutional default') }}</span>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip v-if="l.dual_door" tone="info" icon="lock">{{ t('c_economy.units.needs_act', 'Needs an act') }}</CivicChip>
                        <strong class="lever-value">{{ showValue(l.value) }}</strong>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="info" :title="t('c_economy.units.no_levers', 'No monetary levers are defined in this world.')" />
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.un-stats {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-4);
}
.lever { flex-wrap: wrap; }
.lever-value {
    font-family: var(--font-mono, ui-monospace, monospace);
    overflow-wrap: anywhere;
}
.lever-meta {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-1) var(--space-3);
}
.lever-cite {
    font-family: var(--font-mono, ui-monospace, monospace);
}
.lever-act {
    font-style: italic;
}
/* No opacity dimming: the label reads at the subtle token, which clears AA on
   every surface (W-0336); 0.7 opacity over muted text fell to about 3:1. */
.lever-act--default {
    color: var(--gov-fg-subtle);
}
</style>
