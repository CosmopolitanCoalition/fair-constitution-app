<script setup>
/**
 * Economy/Treasury — public money of a place, in the one frame (CivicPage + FrameCards).
 * Read-only. Every link, partial reload (:only) and pager cursor is unchanged.
 */
import { computed } from 'vue';
import { noneWord } from '@/lib/emptyValue.js';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Stat from '@/Components/Ui/Stat.vue';
import DataTable from '@/Components/Ui/DataTable.vue';
import HistoryPager from '@/Components/Ui/HistoryPager.vue';
import { formatMoney, formatWhen as formatWhenRaw, shortId } from '@/lib/money.js';

defineOptions({ layout: AppShellV2 });
const { t, locale } = useI18n();
const formatWhen = (iso) => formatWhenRaw(iso, locale.value);
const props = defineProps({
    surface: { type: Object, default: null },
    currency: { type: Object, default: null },
    jurisdictionContext: { type: Object, default: null },
    finance_scope: { type: Object, default: () => ({}) },
    accounts: { type: Array, default: () => [] }, accounts_pages: { type: Object, default: () => ({}) },
    ledger: { type: Array, default: () => [] }, ledger_pages: { type: Object, default: () => ({}) },
    issuance: { type: Array, default: () => [] }, issuance_pages: { type: Object, default: () => ({}) },
    budgets: { type: Array, default: () => [] }, budgets_pages: { type: Object, default: () => ({}) },
    budget_lines: { type: Array, default: () => [] }, budget_lines_pages: { type: Object, default: () => ({}) },
    revenue: { type: Array, default: () => [] }, revenue_pages: { type: Object, default: () => ({}) },
    levies: { type: Array, default: () => [] }, levies_pages: { type: Object, default: () => ({}) },
    borrowings: { type: Array, default: () => [] }, borrowings_pages: { type: Object, default: () => ({}) },
    places: { type: Array, default: () => [] }, places_pages: { type: Object, default: () => ({}) },
    clock: { type: Object, default: () => ({}) },
    totals: { type: Object, default: () => ({}) },
    report: { type: Object, default: () => ({}) },
});
const page = usePage();
const placeUrl = id => `/economy/treasury?jurisdiction=${encodeURIComponent(id)}`;
function selectionUrl(changes) {
    const params = new URLSearchParams((page.url ?? '').split('?')[1] ?? '');
    if (props.finance_scope.place?.id) params.set('jurisdiction', props.finance_scope.place.id);
    for (const [key, value] of Object.entries(changes)) {
        if (value === null) params.delete(key);
        else params.set(key, value);
    }
    return `/economy/treasury?${params}`;
}
const accountUrl = id => selectionUrl({ account: id, ledger_scope: 'account', ledger_cursor: null });
const budgetUrl = id => selectionUrl({ budget: id, lines_cursor: null });
const revenueUrl = id => selectionUrl({ revenue_source: id, levies_cursor: null });
const ledgerColumns = [
    { key: 'seq', label: t('c_economy.treasury.col_seq', '#') }, { key: 'when', label: t('c_economy.treasury.col_when', 'When') }, { key: 'direction', label: t('c_economy.treasury.col_debit_credit', 'Debit / credit') },
    { key: 'amount', label: t('c_economy.treasury.col_amount', 'Amount') }, { key: 'kind', label: t('c_economy.treasury.col_kind', 'Kind') },
    { key: 'account', label: t('c_economy.treasury.col_account', 'Account'), mono: true }, { key: 'hash', label: t('c_economy.treasury.col_hash', 'Hash'), mono: true },
];
const ledgerRows = () => props.ledger.map(e => ({ id: e.seq, seq: e.seq, when: formatWhen(e.at),
    direction: e.direction === 'debit' ? t('c_economy.treasury.row_debit', 'Debit') : t('c_economy.treasury.row_credit', 'Credit'), amount: formatMoney(e.amount, props.currency),
    kind: e.kind?.replaceAll('_', ' ') ?? noneWord(), account: shortId(e.account_id), hash: shortId(e.hash) }));
const accountLabel = a => a.label || (a.owner_type === 'departments' ? t('c_economy.treasury.department_treasury', 'Department treasury') : t('c_economy.treasury.jurisdiction_treasury', 'Jurisdiction treasury'));
const accountOwner = a => (a.owner_type === 'departments' ? t('c_economy.treasury.department', 'Department') : props.finance_scope.place?.name ?? t('c_economy.treasury.jurisdiction', 'Jurisdiction'));
const issuanceColumns = [{ key: 'when', label: t('c_economy.treasury.col_when', 'When') }, { key: 'direction', label: t('c_economy.treasury.col_issued_withdrawn', 'Issued / withdrawn') }, { key: 'amount', label: t('c_economy.treasury.col_amount', 'Amount') }, { key: 'reason', label: t('c_economy.treasury.col_reason', 'Reason') }];
const issuanceRows = () => props.issuance.map(i => ({ id: i.id, when: formatWhen(i.at), direction: i.direction === 'burn' ? t('c_economy.treasury.row_withdrawn', 'Withdrawn') : t('c_economy.treasury.row_issued', 'Issued'),
    amount: formatMoney(i.amount, props.currency), reason: i.reason }));

/* Record states are code words; each shows as a chip with a plain word. */
const STATE = {
    draft: ['muted', () => t('c_civic_frame.rd_state_draft')], pending: ['info', () => t('c_civic_frame.rd_state_pending')], proposed: ['info', () => t('c_civic_frame.rd_state_pending')],
    enacted: ['ok', () => t('c_civic_frame.rd_state_enacted')], active: ['ok', () => t('c_civic_frame.rd_state_active')], in_force: ['ok', () => t('c_civic_frame.rd_state_active')],
    authorised: ['ok', () => t('c_civic_frame.rd_state_authorised')], open: ['info', () => t('c_civic_frame.rd_state_open')], drawn: ['info', () => t('c_civic_frame.rd_state_drawn')],
    repaid: ['ok', () => t('c_civic_frame.rd_state_repaid')], assessed: ['info', () => t('c_civic_frame.rd_state_assessed')], settled: ['ok', () => t('c_civic_frame.rd_state_settled')],
    closed: ['muted', () => t('c_civic_frame.rd_state_closed')], lapsed: ['muted', () => t('c_civic_frame.rd_state_lapsed')], repealed: ['muted', () => t('c_civic_frame.rd_state_repealed')],
    cancelled: ['bad', () => t('c_civic_frame.rd_state_cancelled')], rejected: ['bad', () => t('c_civic_frame.rd_state_rejected')],
};
const stateTone = s => STATE[s]?.[0] ?? 'muted';
const stateWord = s => (STATE[s] ? STATE[s][1]() : t('c_civic_frame.stage_unknown'));
const KIND = { levy: () => t('c_civic_frame.rd_kind_levy'), fee: () => t('c_civic_frame.rd_kind_fee'), grant: () => t('c_civic_frame.rd_kind_grant') };
const kindWord = k => (KIND[k] ? KIND[k]() : t('c_civic_frame.rd_kind_other'));

const reportChip = computed(() => {
    if (props.report.status === 'running') return { tone: 'info', word: t('c_civic_frame.rd_report_running') };
    if (props.report.status === 'failed') return { tone: 'warn', word: t('c_civic_frame.rd_report_failed') };
    if (props.report.completed_at) return { tone: 'ok', word: t('c_civic_frame.rd_report_done') };
    return { tone: 'muted', word: t('c_civic_frame.rd_report_none') };
});
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_economy.treasury.title', 'Public finance')" :area="t('c_civic_frame.area_money')">
        <template #intro>{{ t('c_economy.treasury.intro', 'Browse public accounts, budgets and revenue for a place. The currency ledger identifies accounts without identifying the people behind them.') }}</template>
        <template #actions>
            <Link v-if="finance_scope.place" :href="`/public-finance/${encodeURIComponent(finance_scope.place.id)}`" class="btn btn--secondary btn--sm">{{ t('c_personal.pll_public_finance', { name: finance_scope.place.name }) }}</Link>
            <Link href="/economy/units" class="btn btn--ghost btn--sm">{{ t('c_economy.treasury.open_reports', 'Open currency reports') }}</Link>
        </template>

        <FrameCard v-if="!currency" :title="t('c_economy.treasury.no_currency_title', 'No currency yet')">
            <EmptyState icon="info" :title="t('c_economy.treasury.no_currency_title', 'No currency yet')" :body="t('c_economy.treasury.no_currency_body', 'There is no public money to account for until a currency exists.')" />
        </FrameCard>

        <FrameCard :title="finance_scope.place ? t('c_economy.treasury.finance_in', { name: finance_scope.place.name }) : t('c_economy.treasury.choose_place', 'Choose a place')" more="/jurisdictions" :more-label="t('c_economy.treasury.browse_world_map', 'Browse the world map and place directory')">
            <nav v-if="jurisdictionContext?.chain?.length" :aria-label="t('c_economy.treasury.by_place_nav', 'Public finance by place')" class="civ-actions tr-chain">
                <Link v-for="place in jurisdictionContext.chain" :key="place.id" :href="placeUrl(place.id)" class="btn btn--sm" :class="place.id === finance_scope.place?.id ? 'btn--primary' : 'btn--ghost'"
                    :aria-current="place.id === finance_scope.place?.id ? 'page' : undefined">{{ place.name }}</Link>
            </nav>
            <p class="civ-note">{{ t('c_economy.treasury.choose_inside', 'Choose a place inside this jurisdiction to inspect its own public finances.') }}</p>
            <ul v-if="places.length" class="frame-list">
                <li v-for="place in places" :key="place.id" class="frame-row">
                    <span class="frame-row-main"><Link :href="placeUrl(place.id)" class="frame-row-t">{{ place.name }}</Link></span>
                </li>
            </ul>
            <p v-else class="civ-note">{{ t('c_economy.treasury.no_smaller_places', 'No smaller places on this page.') }}</p>
            <HistoryPager cursor-key="places_cursor" :pages="places_pages" :only="['places', 'places_pages']" :first="places_pages.first ?? '/economy/treasury'" :label="t('c_economy.treasury.places_label', 'Places')" />
        </FrameCard>

        <FrameCard :title="t('c_economy.treasury.currency_totals', 'Currency totals')">
            <div class="tr-stats">
                <Stat :value="formatMoney(totals.supply, currency)" :label="t('c_economy.treasury.stat_supply', 'Money issued, less withdrawals')" />
                <Stat :value="formatMoney(totals.treasury_balance, currency)" :label="t('c_economy.treasury.stat_treasury', 'Held by all treasuries')" accent />
            </div>
            <p class="frame-card-foot"><CivicChip :tone="reportChip.tone">{{ reportChip.word }}</CivicChip></p>
            <p v-if="report.completed_at" class="civ-note">{{ t('c_economy.treasury.last_report', { when: formatWhen(report.completed_at) }) }}</p>
            <p v-else class="civ-note">{{ t('c_economy.treasury.no_report', 'No completed currency report is available. Totals appear after a report completes.') }}</p>
            <p v-if="report.status === 'running'" class="civ-note" role="status">{{ t('c_economy.treasury.report_collecting', 'A newer report is being collected.') }}</p>
            <p v-if="report.status === 'failed'" class="civ-note">{{ t('c_economy.treasury.report_failed', 'The latest report did not finish; any totals shown come from the last completed report.') }}</p>
            <p v-if="clock.next_run" class="civ-note">{{ t('c_economy.treasury.next_disbursement', { when: formatWhen(clock.next_run) }) }}</p>
        </FrameCard>

        <FrameCard :title="t('c_economy.treasury.public_accounts', 'Public accounts')">
            <ul v-if="accounts.length" class="frame-list" :aria-label="t('c_economy.treasury.caption_accounts', 'Public accounts in the selected place')">
                <li v-for="a in accounts" :key="a.id" class="frame-row">
                    <span class="frame-row-main">
                        <Link :href="accountUrl(a.id)" :only="['finance_scope', 'ledger', 'ledger_pages']" preserve-scroll preserve-state class="frame-row-t"
                            :aria-current="finance_scope.account?.id === a.id && finance_scope.ledger_scope === 'account' ? 'true' : undefined">{{ accountLabel(a) }}</Link>
                        <span class="frame-row-s">{{ t('c_economy.treasury.col_belongs_to', 'Belongs to') }}: {{ accountOwner(a) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip v-if="finance_scope.account?.id === a.id && finance_scope.ledger_scope === 'account'" tone="info" icon="check">{{ t('c_civic_frame.rd_selected') }}</CivicChip>
                        <strong>{{ formatMoney(a.balance, currency) }}</strong>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="info" :title="t('c_economy.treasury.no_accounts', 'No public accounts on this page for this place.')" />
            <HistoryPager cursor-key="accounts_cursor" :pages="accounts_pages" :only="['accounts', 'accounts_pages']" :first="accounts_pages.first ?? '/economy/treasury'" :label="t('c_economy.treasury.public_accounts_label', 'Public accounts')" />
        </FrameCard>

        <FrameCard :title="t('c_economy.treasury.public_ledger', 'The public ledger')">
            <nav :aria-label="t('c_economy.treasury.ledger_scope_nav', 'Ledger scope')" class="civ-actions tr-chain">
                <Link v-if="finance_scope.account" :href="accountUrl(finance_scope.account.id)" :only="['finance_scope', 'ledger', 'ledger_pages']" preserve-scroll preserve-state class="btn btn--sm" :class="finance_scope.ledger_scope === 'account' ? 'btn--primary' : 'btn--ghost'"
                    :aria-current="finance_scope.ledger_scope === 'account' ? 'page' : undefined">{{ finance_scope.account.label || t('c_economy.treasury.selected_account', 'Selected public account') }}</Link>
                <Link :href="selectionUrl({ ledger_scope: 'currency', ledger_cursor: null })" :only="['finance_scope', 'ledger', 'ledger_pages']" preserve-scroll preserve-state class="btn btn--sm" :class="finance_scope.ledger_scope === 'currency' ? 'btn--primary' : 'btn--ghost'"
                    :aria-current="finance_scope.ledger_scope === 'currency' ? 'page' : undefined">{{ t('c_economy.treasury.all_currency_accounts', 'All currency accounts') }}</Link>
            </nav>
            <p class="civ-note">{{ finance_scope.ledger_scope === 'currency' ? t('c_economy.treasury.ledger_scope_currency', 'All account movements in this currency, including pseudonymous economic accounts.') : t('c_economy.treasury.ledger_scope_account', 'Movements for the selected public account.') }}</p>
            <div v-if="ledger.length" class="civ-scroll">
                <!-- No sort: the server gives one slice of the hash chain by a cursor, in the order of the chain (reason listed in tests/js/tableSort.test.mjs). -->
                <DataTable :sortable="false" :columns="ledgerColumns" :rows="ledgerRows()" row-key="id" :caption="t('c_economy.treasury.caption_ledger', 'Ledger entries, newest first')" />
            </div>
            <p v-else class="civ-note">{{ finance_scope.ledger_scope === 'account' && !finance_scope.account ? t('c_economy.treasury.ledger_empty_choose', 'Choose a public account, or browse all currency accounts.') : t('c_economy.treasury.ledger_empty_none', 'No entries on this page.') }}</p>
            <HistoryPager cursor-key="ledger_cursor" :pages="ledger_pages" :only="['ledger', 'ledger_pages']" :first="ledger_pages.first ?? '/economy/treasury'" :label="t('c_economy.treasury.ledger_history_label', 'Ledger history')" />
            <p class="civ-note">{{ t('c_economy.treasury.ledger_appendonly', 'Ledger entries are append-only and hash-chained. This page shows recorded movements; it does not run a chain verification.') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_economy.treasury.issued_withdrawn', 'Money issued and withdrawn')">
            <p class="civ-note">{{ t('c_economy.treasury.issuance_covers', 'Issuance history covers the whole currency.') }}</p>
            <div v-if="issuance.length" class="civ-scroll">
                <DataTable :sortable="false" :columns="issuanceColumns" :rows="issuanceRows()" row-key="id" :caption="t('c_economy.treasury.caption_issuance', 'Currency issuance history, newest first')" />
            </div>
            <p v-else class="civ-note">{{ t('c_economy.treasury.no_issuance', 'No issuance events on this page.') }}</p>
            <HistoryPager cursor-key="issuance_cursor" :pages="issuance_pages" :only="['issuance', 'issuance_pages']" :first="issuance_pages.first ?? '/economy/treasury'" :label="t('c_economy.treasury.issuance_history_label', 'Issuance history')" />
        </FrameCard>

        <FrameCard :title="t('c_economy.treasury.budgets', 'Budgets')">
            <ul v-if="budgets.length" class="frame-list">
                <li v-for="budget in budgets" :key="budget.id" class="frame-row">
                    <span class="frame-row-main">
                        <Link :href="budgetUrl(budget.id)" :only="['finance_scope', 'budget_lines', 'budget_lines_pages']" preserve-scroll preserve-state class="frame-row-t">{{ budget.fiscal_label }}</Link>
                        <span v-if="budget.enacting_act" class="frame-row-s">{{ budget.enacting_act.act_number ? t('c_economy.treasury.act_number', { number: budget.enacting_act.act_number }) : '' }}{{ budget.enacting_act.title }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip v-if="budget.is_current" tone="info" icon="check">{{ t('c_economy.treasury.current_badge', 'Current') }}</CivicChip>
                        <CivicChip :tone="stateTone(budget.status)">{{ stateWord(budget.status) }}</CivicChip>
                        <strong>{{ formatMoney(budget.total, currency) }}</strong>
                    </span>
                </li>
            </ul>
            <EmptyState v-else icon="info" :title="t('c_economy.treasury.no_budgets', 'No budgets on this page for this place.')" />
            <HistoryPager cursor-key="budgets_cursor" :pages="budgets_pages" :only="['budgets', 'budgets_pages']" :first="budgets_pages.first ?? '/economy/treasury'" :label="t('c_economy.treasury.budgets_label', 'Budgets')" />
            <section v-if="finance_scope.budget" aria-labelledby="budget-lines-title" class="frame-card-foot">
                <h3 id="budget-lines-title" class="tr-sub">{{ t('c_economy.treasury.spending_lines', { label: finance_scope.budget.fiscal_label }) }}</h3>
                <ul class="frame-list"><li v-for="line in budget_lines" :key="line.id" class="frame-row"><span class="frame-row-main">{{ line.line }}: {{ formatMoney(line.amount, currency) }}</span></li></ul>
                <p v-if="!budget_lines.length" class="civ-note">{{ t('c_economy.treasury.no_spending_lines', 'No spending lines on this page.') }}</p>
                <HistoryPager cursor-key="lines_cursor" :pages="budget_lines_pages" :only="['budget_lines', 'budget_lines_pages']" :first="budget_lines_pages.first ?? '/economy/treasury'" :label="t('c_economy.treasury.spending_lines_label', 'Budget spending lines')" />
            </section>
            <p v-else class="civ-note">{{ t('c_economy.treasury.select_budget', 'Select a budget to read its spending lines.') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_economy.treasury.borrowing', 'Borrowing')">
            <ul v-if="borrowings.length" class="frame-list">
                <li v-for="borrowing in borrowings" :key="borrowing.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ formatMoney(borrowing.principal, currency) }}</span>
                        <span class="frame-row-s">
                            <template v-if="borrowing.lender_account_id">{{ t('c_economy.treasury.lender_account', { id: shortId(borrowing.lender_account_id) }) }}</template>
                            <template v-if="borrowing.at"> · {{ formatWhen(borrowing.at) }}</template>
                        </span>
                        <span class="tr-terms">{{ borrowing.terms }}</span>
                    </span>
                    <span class="frame-row-end"><CivicChip :tone="stateTone(borrowing.status)">{{ stateWord(borrowing.status) }}</CivicChip></span>
                </li>
            </ul>
            <EmptyState v-else icon="info" :title="t('c_economy.treasury.no_borrowing', 'No borrowing records on this page for this place.')" />
            <HistoryPager cursor-key="borrowings_cursor" :pages="borrowings_pages" :only="['borrowings', 'borrowings_pages']" :first="borrowings_pages.first ?? '/economy/treasury'" :label="t('c_economy.treasury.borrowing_history_label', 'Borrowing history')" />
        </FrameCard>

        <FrameCard :title="t('c_economy.treasury.money_comes_from', 'Where the money comes from')">
            <ul v-if="revenue.length" class="frame-list">
                <li v-for="source in revenue" :key="source.id" class="frame-row">
                    <span class="frame-row-main">
                        <Link :href="revenueUrl(source.id)" :only="['finance_scope', 'levies', 'levies_pages']" preserve-scroll preserve-state class="frame-row-t">{{ source.name }}</Link>
                        <span class="frame-row-s">{{ kindWord(source.kind) }}<template v-if="source.enacting_act"> · {{ source.enacting_act.act_number ? t('c_economy.treasury.act_number', { number: source.enacting_act.act_number }) : '' }}{{ source.enacting_act.title }}</template></span>
                    </span>
                    <span class="frame-row-end"><CivicChip :tone="stateTone(source.status)">{{ stateWord(source.status) }}</CivicChip></span>
                </li>
            </ul>
            <EmptyState v-else icon="info" :title="t('c_economy.treasury.no_revenue', 'No revenue sources on this page for this place.')" />
            <HistoryPager cursor-key="revenue_cursor" :pages="revenue_pages" :only="['revenue', 'revenue_pages']" :first="revenue_pages.first ?? '/economy/treasury'" :label="t('c_economy.treasury.revenue_sources_label', 'Revenue sources')" />
            <section v-if="finance_scope.revenue_source" aria-labelledby="levies-title" class="frame-card-foot">
                <h3 id="levies-title" class="tr-sub">{{ t('c_economy.treasury.levies_for', { name: finance_scope.revenue_source.name }) }}</h3>
                <ul class="frame-list"><li v-for="levy in levies" :key="levy.id" class="frame-row"><span class="frame-row-main">{{ t('c_economy.treasury.levy_line', { rate: levy.rate, base: levy.base.replaceAll('_', ' ') }) }}<template v-if="levy.civic_exempt">{{ t('c_economy.treasury.civic_use_exempt', ' · civic use exempt') }}</template></span></li></ul>
                <p v-if="!levies.length" class="civ-note">{{ t('c_economy.treasury.no_levies', 'No levies on this page.') }}</p>
                <HistoryPager cursor-key="levies_cursor" :pages="levies_pages" :only="['levies', 'levies_pages']" :first="levies_pages.first ?? '/economy/treasury'" :label="t('c_economy.treasury.levies_label', 'Levies')" />
            </section>
            <p v-else class="civ-note">{{ t('c_economy.treasury.select_revenue', 'Select a revenue source to read its levies.') }}</p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.tr-stats { display: flex; flex-wrap: wrap; gap: var(--space-4); }
.tr-chain { margin-block-end: var(--space-3); }
.tr-sub { margin: 0 0 var(--space-2); font-size: var(--text-base); }
.tr-terms { overflow-wrap: anywhere; }
</style>
