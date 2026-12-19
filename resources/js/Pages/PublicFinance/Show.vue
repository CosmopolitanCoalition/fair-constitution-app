<script setup>
/**
 * Lane public-finance (W-0703): the public money of one place.
 *
 * Everyone can read this page: the revenue streams and their levies, the budget lines, the
 * borrowings, the grant programmes and the awarded grants, with totals, and each public money
 * movement with its ledger entry and audit number. Tax returns are private: a person sees their
 * own, and the treasury officers of the place see all returns of the place.
 *
 * Each button files a form through the server. A role decides who may act, never who may read.
 * Shown in the one frame (CivicPage + FrameCards); every endpoint and form body is unchanged.
 *
 * Lane xf-gaps: the budgets of the place. Everyone reads them with their state. A serving member
 * of the place's legislature drafts one (lines and a total) and moves it to a vote. Both acts post
 * to the budget doors the guided flow `budget-act` also files through (F-LEG-039): one write path.
 */
import { computed, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Btn from '@/Components/Ui/Btn.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { csrfFetch } from '@/lib/csrf';
import { formatMoney, shortId } from '@/lib/money.js';
import { draftBody, draftReady, mayMove, newDraft, newLine, sumAmounts } from '@/lib/budgetDraft.js';

defineOptions({ layout: AppShellV2 });
const props = defineProps({ finance: { type: Object, required: true } });
const { t, te } = useI18n();
const state = ref(props.finance);
const busy = ref(false), error = ref(''), notice = ref(''), lesson = ref('');
const f = computed(() => state.value);
const money = v => formatMoney(v, f.value.currency);

// Form state, kept per row id.
const act = ref({ kind: 'revenue', name: '', base: 'income', measure: 'rate', rate_percent: '', amount: '', payer_kind: 'residents', period_kind: 'year', starts_on: '', term_months: '12', purpose: '' });
const returnForm = ref({});
const lendForm = ref({});
const officerForm = ref({});
const programmeForm = ref({});
const applyForm = ref({});
const decision = ref({});
const of = (bag, id, init) => (bag.value[id] ??= { ...init });
const RETURN = { period: '', declared: '', organization_id: '', amend: false };
const LEND = { amount: '', organization_id: '' };
const OFFICER = { amount: '' };
const PROGRAMME = { name: '', description: '' };
const APPLY = { amount: '', purpose: '', organization_id: '' };
const DECISION = { amount: '', reason: '' };
// Every row gets its own form state before the template reads it.
watch(state, (v) => {
    v.streams.forEach(s => s.levies.forEach(l => of(returnForm, l.id, RETURN)));
    v.borrowings.forEach(b => { of(lendForm, b.id, LEND); of(officerForm, b.id, OFFICER); });
    v.lines.forEach(l => of(programmeForm, l.id, PROGRAMME));
    v.programmes.forEach(p => of(applyForm, p.id, APPLY));
    (v.office?.applications || []).forEach(g => of(decision, g.id, DECISION));
}, { immediate: true });

const BASES = ['income', 'transaction', 'property', 'per_capita', 'custom'];
const PERIODS = ['year', 'quarter', 'month'];

async function send(path, body, done, base = '/public-finance') {
    busy.value = true; error.value = ''; notice.value = ''; lesson.value = '';
    try {
        const r = await csrfFetch(`${base}${path}`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) }, t);
        const j = await r.json().catch(() => ({}));
        // A role's first act asks for the role's training: the refusal names the lesson.
        if (!r.ok) { lesson.value = j.training_required?.lesson_href || ''; throw new Error(j.message || t('c_personal.pfi_failed')); }
        if (j.finance) state.value = j.finance;
        notice.value = j.audit_seq ? `${done} ${t('c_personal.pfi_audit_no', { seq: j.audit_seq })}` : done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}

function proposeAct() {
    const a = act.value;
    const schedule = a.kind === 'revenue'
        ? { name: a.name, base: a.base, payer_kind: a.payer_kind, period_kind: a.period_kind, starts_on: a.starts_on,
            ...(a.measure === 'rate' && a.base !== 'per_capita' ? { rate_percent: a.rate_percent } : { amount: a.amount }) }
        : { amount: a.amount, term_months: a.term_months, purpose: a.purpose };
    send(`/${f.value.place.id}/acts`, { legislature_id: f.value.viewer.legislature_id, kind: a.kind, schedule }, t('c_personal.pfi_act_sent'));
}
const fileReturn = (levy) => {
    const r = of(returnForm, levy.id, RETURN);
    send(`/${f.value.place.id}/returns`, { levy_id: levy.id, period: r.period, declared: levy.amount ? '0' : r.declared, organization_id: r.organization_id || null, amend: r.amend }, t('c_personal.pfi_return_sent'));
};
const settle = id => send(`/returns/${id}/settle`, {}, t('c_personal.pfi_settled'));
const lend = b => { const l = of(lendForm, b.id, LEND); send(`/borrowings/${b.id}/lend`, { amount: l.amount, organization_id: l.organization_id || null }, t('c_personal.pfi_lent')); };
const borrowAct = (b, action) => send(`/borrowings/${b.id}/${action}`, { amount: of(officerForm, b.id, OFFICER).amount }, action === 'draw' ? t('c_personal.pfi_drawn') : t('c_personal.pfi_repaid'));
const openProgramme = line => { const p = of(programmeForm, line.id, PROGRAMME); send(`/budget-lines/${line.id}/programmes`, p, t('c_personal.pfi_programme_opened')); };
const closeProgramme = p => send(`/programmes/${p.id}/close`, {}, t('c_personal.pfi_programme_closed'));
const apply = p => { const a = of(applyForm, p.id, APPLY); send(`/programmes/${p.id}/applications`, { ...a, organization_id: a.organization_id || null }, t('c_personal.pfi_applied')); };
const decide = (g, action) => { const d = of(decision, g.id, DECISION); send(`/applications/${g.id}/${action}`, d, t(`c_personal.pfi_decided_${action}`)); };

// The draft of a budget: a period and its lines. The total is the sum of the lines.
const budget = ref(newDraft());
const budgetTotal = computed(() => sumAmounts(budget.value.lines));
const budgetReady = computed(() => draftReady(budget.value));
const addLine = () => budget.value.lines.push(newLine());
const removeLine = i => budget.value.lines.splice(i, 1);
async function saveBudget() {
    const ok = await send(`/${f.value.viewer.legislature_id}/budgets`, draftBody(budget.value, f.value.currency?.id), t('c_personal.pfi_budget_saved'), '/legislatures');
    if (ok) budget.value = newDraft();
}
const moveBudget = b => send(`/${b.legislature_id}/budgets/${b.id}/enact`, {}, t('c_personal.pfi_budget_moved'), '/legislatures');
const canMove = b => mayMove(b, f.value.viewer.legislature_id, f.value.budget.has_executive);

const lineName = id => (f.value.lines.find(l => l.id === id) || {}).line || '';
const kindLabel = k => t(`c_personal.pfi_kind_${k}`);
const statusLabel = s => (te(`c_personal.pfi_status_${s}`) ? t(`c_personal.pfi_status_${s}`) : t('c_civic_frame.stage_unknown'));
/* Every state shows as a chip: an icon and a word, never colour alone. */
const TONE = {
    active: 'ok', in_force: 'ok', authorised: 'ok', awarded: 'ok', settled: 'ok', repaid: 'ok', open: 'info',
    proposed: 'info', pending: 'info', filed: 'info', assessed: 'info', submitted: 'info', drawn: 'info',
    disputed: 'warn', defaulted: 'bad', declined: 'bad', repealed: 'muted', lapsed: 'muted', closed: 'muted',
    withdrawn: 'muted', exhausted: 'muted',
    draft: 'muted', in_vote: 'info', vote_failed: 'warn', enacted: 'ok',
};
const statusTone = s => TONE[s] ?? 'muted';
const levyMeasure = l => (l.amount ? t('c_personal.pfi_levy_fixed', { amount: money(l.amount) }) : t('c_personal.pfi_levy_rate', { rate: l.rate_percent, base: t(`c_personal.pfi_base_${l.base}`) }));
const periodHint = k => t(`c_personal.pfi_period_hint_${k}`);
</script>

<template>
    <CivicPage :title="t('c_personal.pfi_title', { place: f.place.name })" :area="t('c_civic_frame.area_money')">
        <template #intro>{{ t('c_personal.pfi_lead') }}</template>
        <template #actions>
            <Link :href="`/economy/treasury?jurisdiction=${f.place.id}`" class="btn btn--ghost btn--sm">{{ t('c_personal.pfi_treasury_link') }}</Link>
        </template>

        <p v-if="error" class="field-error" role="alert">{{ error }} <a v-if="lesson" :href="lesson" class="btn btn--ghost btn--sm">{{ t('c_personal.pfi_training_link') }}</a></p>
        <p v-if="notice" class="civ-note" role="status">{{ notice }}</p>

        <FrameCard :title="t('c_personal.pfi_totals')">
            <dl class="civ-stats">
                <div><dt>{{ t('c_personal.pfi_total_collected') }}</dt><dd>{{ money(f.totals.collected) }}</dd></div>
                <div><dt>{{ t('c_personal.pfi_total_budgeted') }}</dt><dd>{{ money(f.totals.budgeted) }}</dd></div>
                <div><dt>{{ t('c_personal.pfi_total_remaining') }}</dt><dd>{{ money(f.totals.remaining) }}</dd></div>
                <div><dt>{{ t('c_personal.pfi_total_borrowed') }}</dt><dd>{{ money(f.totals.drawn) }} / {{ money(f.totals.authorised) }}</dd></div>
                <div><dt>{{ t('c_personal.pfi_total_repaid') }}</dt><dd>{{ money(f.totals.repaid) }}</dd></div>
                <div><dt>{{ t('c_personal.pfi_total_awarded') }}</dt><dd>{{ money(f.totals.awarded) }}</dd></div>
                <div><dt>{{ t('c_personal.pfi_total_paid') }}</dt><dd>{{ money(f.totals.paid) }}</dd></div>
            </dl>
        </FrameCard>

        <!-- Revenue streams and levies -->
        <FrameCard :title="t('c_personal.pfi_streams')">
            <EmptyState v-if="!f.streams.length" icon="info" :title="t('c_personal.pfi_streams_none')" />
            <p v-else-if="!f.viewer.signed_in" class="civ-note">{{ t('c_civic_frame.rd_pf_sign_in_returns') }}</p>
            <ul class="frame-list">
                <li v-for="s in f.streams" :key="s.id" class="frame-row pf-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ s.name }}</span>
                        <span v-if="s.act" class="frame-row-s">{{ t('c_personal.pfi_by_act', { act: s.act.act_number }) }} <Link v-if="s.act.bill_id" :href="`/bills/${s.act.bill_id}`">{{ s.act.title }}</Link></span>
                        <span class="frame-row-s">{{ t('c_personal.pfi_collected', { amount: money(s.collected) }) }}</span>
                        <span v-for="l in s.levies" :key="l.id" class="pf-levy">
                            <span class="pf-wrap">{{ levyMeasure(l) }}. {{ t(`c_personal.pfi_payer_${l.payer_kind || 'residents'}`) }}. {{ t(`c_personal.pfi_each_${l.period_kind}`) }}. {{ t('c_personal.pfi_from', { date: l.starts_on }) }}</span>
                            <details v-if="f.viewer.signed_in && s.status === 'active'" class="pf-details">
                                <summary>{{ t('c_personal.pfi_file_return') }}</summary>
                                <form class="civ-form pf-form" @submit.prevent="fileReturn(l)">
                                    <label class="field"><span class="field-label">{{ t('c_personal.pfi_period') }}</span>
                                        <input v-model="returnForm[l.id].period" class="field-input" type="text" :placeholder="periodHint(l.period_kind)" required>
                                    </label>
                                    <label v-if="!l.amount" class="field"><span class="field-label">{{ t(`c_personal.pfi_declared_${l.base}`) }}</span>
                                        <input v-model="returnForm[l.id].declared" class="field-input" type="text" inputmode="decimal" required>
                                    </label>
                                    <label v-if="l.payer_kind !== 'residents' && f.viewer.organizations.length" class="field"><span class="field-label">{{ t('c_personal.pfi_file_for') }}</span>
                                        <select v-model="returnForm[l.id].organization_id" class="field-input">
                                            <option v-if="l.payer_kind !== 'organizations'" value="">{{ t('c_personal.pfi_myself') }}</option>
                                            <option v-for="o in f.viewer.organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                                        </select>
                                    </label>
                                    <label class="civ-actions"><input v-model="returnForm[l.id].amend" type="checkbox"> {{ t('c_personal.pfi_amend') }}</label>
                                    <p class="civ-note">{{ t('c_personal.pfi_return_private') }}</p>
                                    <div class="civ-actions"><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.pfi_file_return_button') }}</Btn></div>
                                </form>
                            </details>
                        </span>
                    </span>
                    <span class="frame-row-end"><CivicChip :tone="statusTone(s.status)">{{ statusLabel(s.status) }}</CivicChip></span>
                </li>
            </ul>
        </FrameCard>

        <!-- My returns: private -->
        <FrameCard v-if="f.my_returns.length" :title="t('c_personal.pfi_my_returns')">
            <p class="civ-note">{{ t('c_personal.pfi_return_private') }}</p>
            <ul class="frame-list">
                <li v-for="r in f.my_returns" :key="r.id" class="frame-row pf-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ r.levy }} · {{ r.period }}</span>
                        <span class="frame-row-s">{{ t('c_personal.pfi_col_owed') }}: {{ money(r.assessed) }} · {{ t('c_personal.pfi_col_paid') }}: {{ money(r.paid) }}<template v-if="r.amendments"> · {{ t('c_personal.pfi_amended_times', { n: r.amendments }) }}</template></span>
                        <span v-if="r.movements?.length" class="frame-row-s pf-mono">{{ t('c_personal.pfi_col_ledger') }}: <template v-for="m in r.movements" :key="m.entry_group">{{ shortId(m.entry_group) }}<template v-if="m.audit_seq"> · {{ t('c_personal.pfi_audit_short', { seq: m.audit_seq }) }}</template> </template></span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="statusTone(r.status)">{{ statusLabel(r.status) }}</CivicChip>
                        <Btn v-if="r.status !== 'settled'" size="sm" :disabled="busy" @click="settle(r.id)">{{ t('c_personal.pfi_settle') }}</Btn>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <!-- Acts waiting for the legislature -->
        <FrameCard v-if="f.pending.length" :title="t('c_personal.pfi_pending')">
            <ul class="frame-list">
                <li v-for="p in f.pending" :key="p.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ p.schedule.name || p.schedule.purpose }}</span>
                        <span class="frame-row-s">{{ kindLabel(p.kind) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="statusTone(p.status)">{{ statusLabel(p.status) }}</CivicChip>
                        <Link :href="`/bills/${p.bill_id}`" class="btn btn--ghost btn--sm">{{ t('c_personal.pfi_see_bill') }}</Link>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <!-- Propose a finance act: serving members only -->
        <FrameCard :title="t('c_personal.pfi_propose')">
            <p class="civ-note">{{ t('c_personal.pfi_propose_hint') }}</p>
            <form v-if="f.viewer.legislature_id" class="civ-form pf-form frame-card-foot" @submit.prevent="proposeAct">
                <label class="field"><span class="field-label">{{ t('c_personal.pfi_act_kind') }}</span>
                    <select v-model="act.kind" class="field-input">
                        <option value="revenue">{{ t('c_personal.pfi_kind_revenue') }}</option>
                        <option value="borrowing">{{ t('c_personal.pfi_kind_borrowing') }}</option>
                    </select>
                </label>
                <template v-if="act.kind === 'revenue'">
                    <label class="field"><span class="field-label">{{ t('c_personal.pfi_stream_name') }}</span> <input v-model="act.name" class="field-input" type="text" maxlength="160" required></label>
                    <label class="field"><span class="field-label">{{ t('c_personal.pfi_base') }}</span>
                        <select v-model="act.base" class="field-input"><option v-for="b in BASES" :key="b" :value="b">{{ t(`c_personal.pfi_base_${b}`) }}</option></select>
                    </label>
                    <label v-if="act.base !== 'per_capita'" class="field"><span class="field-label">{{ t('c_personal.pfi_measure') }}</span>
                        <select v-model="act.measure" class="field-input">
                            <option value="rate">{{ t('c_personal.pfi_measure_rate') }}</option>
                            <option value="amount">{{ t('c_personal.pfi_measure_amount') }}</option>
                        </select>
                    </label>
                    <label v-if="act.measure === 'rate' && act.base !== 'per_capita'" class="field"><span class="field-label">{{ t('c_personal.pfi_rate_percent') }}</span> <input v-model="act.rate_percent" class="field-input" type="text" inputmode="decimal" required></label>
                    <label v-else class="field"><span class="field-label">{{ t('c_personal.pfi_fixed_amount') }}</span> <input v-model="act.amount" class="field-input" type="text" inputmode="decimal" required></label>
                    <label class="field"><span class="field-label">{{ t('c_personal.pfi_who_owes') }}</span>
                        <select v-model="act.payer_kind" class="field-input">
                            <option value="residents">{{ t('c_personal.pfi_payer_residents') }}</option>
                            <option value="organizations">{{ t('c_personal.pfi_payer_organizations') }}</option>
                        </select>
                    </label>
                    <label class="field"><span class="field-label">{{ t('c_personal.pfi_how_often') }}</span>
                        <select v-model="act.period_kind" class="field-input"><option v-for="p in PERIODS" :key="p" :value="p">{{ t(`c_personal.pfi_each_${p}`) }}</option></select>
                    </label>
                    <label class="field"><span class="field-label">{{ t('c_personal.pfi_starts_on') }}</span> <input v-model="act.starts_on" class="field-input" type="date"></label>
                </template>
                <template v-else>
                    <label class="field"><span class="field-label">{{ t('c_personal.pfi_borrow_amount') }}</span> <input v-model="act.amount" class="field-input" type="text" inputmode="decimal" required></label>
                    <label class="field"><span class="field-label">{{ t('c_personal.pfi_term_months') }}</span> <input v-model="act.term_months" class="field-input" type="number" min="1" max="600" required></label>
                    <label class="field"><span class="field-label">{{ t('c_personal.pfi_purpose') }}</span> <input v-model="act.purpose" class="field-input" type="text" maxlength="240" required></label>
                </template>
                <div class="civ-actions"><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.pfi_propose_button') }}</Btn></div>
            </form>
            <p v-else class="civ-note frame-card-foot">{{ t('c_civic_frame.rd_pf_propose_who') }}</p>
        </FrameCard>

        <FlowLaunchCards surface="finance.budget" :subject="'jurisdiction:' + f.place.id" :level="3" />

        <!-- Budgets: everyone reads them. A serving member drafts one and moves it to a vote. -->
        <FrameCard :title="t('c_personal.pfi_budgets')">
            <p class="civ-note">{{ t('c_personal.pfi_budgets_hint') }}</p>
            <EmptyState v-if="!f.budget.drafts.length" icon="info" :title="t('c_personal.pfi_budgets_none')" />
            <ul v-else class="frame-list">
                <li v-for="b in f.budget.drafts" :key="b.id" class="frame-row pf-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ b.fiscal_label }}</span>
                        <span class="frame-row-s">{{ t('c_personal.pfi_budget_total', { amount: money(b.total) }) }}</span>
                        <span v-for="l in b.lines" :key="l.id" class="frame-row-s pf-wrap">{{ l.department
                            ? t('c_personal.pfi_budget_line_dept', { line: l.line, amount: money(l.amount), department: l.department })
                            : t('c_personal.pfi_budget_line', { line: l.line, amount: money(l.amount) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="statusTone(b.state)">{{ statusLabel(b.state) }}</CivicChip>
                        <Btn v-if="canMove(b)" size="sm" variant="primary" :disabled="busy" @click="moveBudget(b)">{{ t('c_personal.pfi_budget_move') }}</Btn>
                        <Link v-if="b.state === 'in_vote' && b.legislature_id" :href="`/legislatures/${b.legislature_id}/chamber`" class="btn btn--ghost btn--sm">{{ t('c_personal.pfi_budget_see_vote') }}</Link>
                    </span>
                </li>
            </ul>
            <template v-if="f.viewer.legislature_id">
                <p v-if="!f.budget.has_executive" class="civ-note frame-card-foot">{{ t('c_personal.pfi_budget_need_exec') }}</p>
                <details class="pf-details frame-card-foot">
                    <summary>{{ t('c_personal.pfi_budget_draft') }}</summary>
                    <form class="civ-form pf-form" @submit.prevent="saveBudget">
                        <p class="civ-note">{{ t('c_personal.pfi_budget_draft_hint') }}</p>
                        <label class="field"><span class="field-label">{{ t('c_personal.pfi_budget_period') }}</span>
                            <input v-model="budget.fiscal_label" class="field-input" type="text" maxlength="64" :placeholder="t('c_personal.pfi_period_hint_year')" required>
                        </label>
                        <fieldset v-for="(l, i) in budget.lines" :key="i" class="me-fieldset">
                            <legend>{{ t('c_personal.pfi_budget_line_n', { n: i + 1 }) }}</legend>
                            <label class="field"><span class="field-label">{{ t('c_personal.pfi_purpose') }}</span>
                                <input v-model="l.line" class="field-input" type="text" maxlength="160" required>
                            </label>
                            <label class="field"><span class="field-label">{{ t('c_personal.pfi_amount') }}</span>
                                <input v-model="l.amount" class="field-input" type="text" inputmode="decimal" required>
                            </label>
                            <label v-if="f.budget.departments.length" class="field"><span class="field-label">{{ t('c_personal.pfi_budget_department') }}</span>
                                <select v-model="l.department_id" class="field-input">
                                    <option value="">{{ t('c_personal.pfi_budget_no_department') }}</option>
                                    <option v-for="d in f.budget.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                                </select>
                            </label>
                            <div v-if="budget.lines.length > 1" class="civ-actions">
                                <Btn size="sm" :disabled="busy" @click="removeLine(i)">{{ t('c_personal.pfi_budget_remove_line', { n: i + 1 }) }}</Btn>
                            </div>
                        </fieldset>
                        <div class="civ-actions"><Btn :disabled="busy" @click="addLine">{{ t('c_personal.pfi_budget_add_line') }}</Btn></div>
                        <p class="pf-total" role="status">{{ t('c_personal.pfi_budget_total', { amount: money(budgetTotal) }) }}</p>
                        <p v-if="!budgetReady" class="civ-note">{{ t('c_personal.pfi_budget_rule') }}</p>
                        <div class="civ-actions"><Btn type="submit" variant="primary" :disabled="busy || !budgetReady">{{ t('c_personal.pfi_budget_save') }}</Btn></div>
                    </form>
                </details>
            </template>
            <p v-else class="civ-note frame-card-foot">{{ t('c_personal.pfi_budget_who') }}</p>
        </FrameCard>

        <!-- Budget lines and grant programmes -->
        <FrameCard :title="t('c_personal.pfi_lines')">
            <EmptyState v-if="!f.lines.length" icon="info" :title="t('c_personal.pfi_lines_none')" />
            <ul v-else class="frame-list">
                <li v-for="line in f.lines" :key="line.id" class="frame-row pf-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ line.line }}</span>
                        <span class="frame-row-s">{{ t('c_personal.pfi_line_amounts', { amount: money(line.amount), remaining: money(line.remaining) }) }}<template v-if="line.act"> · {{ t('c_personal.pfi_by_act', { act: line.act.act_number }) }}</template></span>
                        <details v-if="f.viewer.is_officer && line.status === 'active'" class="pf-details">
                            <summary>{{ t('c_personal.pfi_open_programme') }}</summary>
                            <form class="civ-form pf-form" @submit.prevent="openProgramme(line)">
                                <label class="field"><span class="field-label">{{ t('c_personal.pfi_programme_name') }}</span> <input v-model="programmeForm[line.id].name" class="field-input" type="text" maxlength="160" required></label>
                                <label class="field"><span class="field-label">{{ t('c_personal.pfi_programme_description') }}</span> <textarea v-model="programmeForm[line.id].description" class="field-input" rows="2"></textarea></label>
                                <div class="civ-actions"><Btn type="submit" :disabled="busy">{{ t('c_personal.pfi_open_programme') }}</Btn></div>
                            </form>
                        </details>
                    </span>
                    <span v-if="line.status" class="frame-row-end"><CivicChip :tone="statusTone(line.status)">{{ statusLabel(line.status) }}</CivicChip></span>
                </li>
            </ul>
            <p v-if="f.lines.length && !f.viewer.is_officer" class="civ-note frame-card-foot">{{ t('c_civic_frame.rd_pf_officer_who') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_personal.pfi_programmes')">
            <EmptyState v-if="!f.programmes.length" icon="info" :title="t('c_personal.pfi_programmes_none')" />
            <ul v-else class="frame-list">
                <li v-for="p in f.programmes" :key="p.id" class="frame-row pf-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ p.name }}</span>
                        <span v-if="p.description" class="frame-row-s pf-wrap">{{ p.description }}</span>
                        <span class="frame-row-s">{{ t('c_personal.pfi_in_line', { line: p.line || lineName(p.appropriation_id) }) }}</span>
                        <details v-if="f.viewer.signed_in && p.status === 'open'" class="pf-details">
                            <summary>{{ t('c_personal.pfi_apply') }}</summary>
                            <form class="civ-form pf-form" @submit.prevent="apply(p)">
                                <label class="field"><span class="field-label">{{ t('c_personal.pfi_amount') }}</span> <input v-model="applyForm[p.id].amount" class="field-input" type="text" inputmode="decimal" required></label>
                                <label class="field"><span class="field-label">{{ t('c_personal.pfi_what_for') }}</span> <textarea v-model="applyForm[p.id].purpose" class="field-input" rows="2" required></textarea></label>
                                <label v-if="f.viewer.organizations.length" class="field"><span class="field-label">{{ t('c_personal.pfi_apply_for') }}</span>
                                    <select v-model="applyForm[p.id].organization_id" class="field-input">
                                        <option value="">{{ t('c_personal.pfi_myself') }}</option>
                                        <option v-for="o in f.viewer.organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                                    </select>
                                </label>
                                <div class="civ-actions"><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.pfi_apply_button') }}</Btn></div>
                            </form>
                        </details>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip :tone="statusTone(p.status)">{{ statusLabel(p.status) }}</CivicChip>
                        <Btn v-if="f.viewer.is_officer && p.status === 'open'" size="sm" :disabled="busy" @click="closeProgramme(p)">{{ t('c_personal.pfi_close_programme') }}</Btn>
                    </span>
                </li>
            </ul>
            <p v-if="f.programmes.length && !f.viewer.signed_in" class="civ-note frame-card-foot">{{ t('c_civic_frame.rd_pf_sign_in_apply') }}</p>
        </FrameCard>

        <!-- Borrowings -->
        <FrameCard :title="t('c_personal.pfi_borrowings')">
            <EmptyState v-if="!f.borrowings.length" icon="info" :title="t('c_personal.pfi_borrowings_none')" />
            <ul v-else class="frame-list">
                <li v-for="b in f.borrowings" :key="b.id" class="frame-row pf-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ b.purpose }}</span>
                        <span class="frame-row-s">{{ t('c_personal.pfi_borrowing_amounts', { authorised: money(b.principal), committed: money(b.committed), drawn: money(b.drawn), repaid: money(b.repaid) }) }}</span>
                        <span v-if="b.term_months" class="frame-row-s">{{ t('c_personal.pfi_term', { months: b.term_months }) }}<template v-if="b.act"> · {{ t('c_personal.pfi_by_act', { act: b.act.act_number }) }}</template></span>
                        <details v-if="f.viewer.signed_in && b.status !== 'repaid'" class="pf-details">
                            <summary>{{ t('c_personal.pfi_lend') }}</summary>
                            <form class="civ-form pf-form" @submit.prevent="lend(b)">
                                <p class="civ-note">{{ t('c_personal.pfi_lend_hint') }}</p>
                                <label class="field"><span class="field-label">{{ t('c_personal.pfi_amount') }}</span> <input v-model="lendForm[b.id].amount" class="field-input" type="text" inputmode="decimal" required></label>
                                <label v-if="f.viewer.organizations.length" class="field"><span class="field-label">{{ t('c_personal.pfi_lend_from') }}</span>
                                    <select v-model="lendForm[b.id].organization_id" class="field-input">
                                        <option value="">{{ t('c_personal.pfi_myself') }}</option>
                                        <option v-for="o in f.viewer.organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                                    </select>
                                </label>
                                <div class="civ-actions"><Btn type="submit" :disabled="busy">{{ t('c_personal.pfi_lend_button') }}</Btn></div>
                            </form>
                        </details>
                        <div v-if="f.viewer.is_officer" class="civ-form pf-form">
                            <h4 class="pf-sub">{{ t('c_personal.pfi_treasury_actions') }}</h4>
                            <label class="field"><span class="field-label">{{ t('c_personal.pfi_amount') }}</span> <input v-model="officerForm[b.id].amount" class="field-input" type="text" inputmode="decimal"></label>
                            <div class="civ-actions">
                                <Btn size="sm" :disabled="busy" @click="borrowAct(b, 'draw')">{{ t('c_personal.pfi_draw') }}</Btn>
                                <Btn size="sm" :disabled="busy" @click="borrowAct(b, 'repay')">{{ t('c_personal.pfi_repay') }}</Btn>
                            </div>
                        </div>
                    </span>
                    <span class="frame-row-end"><CivicChip :tone="statusTone(b.status)">{{ statusLabel(b.status) }}</CivicChip></span>
                </li>
            </ul>
        </FrameCard>

        <!-- Awarded grants: public -->
        <FrameCard :title="t('c_personal.pfi_grants')">
            <EmptyState v-if="!f.grants.length" icon="info" :title="t('c_personal.pfi_grants_none')" />
            <ul v-else class="frame-list">
                <li v-for="g in f.grants" :key="g.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ g.applicant.kind === 'organization' ? g.applicant.name : t('c_personal.pfi_a_resident') }}</span>
                        <span class="frame-row-s">{{ lineName(g.appropriation_id) }} · {{ g.purpose }}</span>
                    </span>
                    <span class="frame-row-end pf-amounts">
                        <span>{{ t('c_personal.pfi_col_awarded') }}: <strong>{{ money(g.amount) }}</strong></span>
                        <span>{{ t('c_personal.pfi_col_paid') }}: {{ money(g.paid) }}</span>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <!-- Public money movements -->
        <FrameCard :title="t('c_personal.pfi_movements')">
            <p class="civ-note">{{ t('c_personal.pfi_movements_hint') }}</p>
            <EmptyState v-if="!f.events.length" icon="info" :title="t('c_personal.pfi_movements_none')" />
            <ul v-else class="frame-list">
                <li v-for="e in f.events" :key="e.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t(`c_personal.pfi_event_${e.kind}`) }}</span>
                        <span class="frame-row-s pf-mono">{{ t('c_personal.pfi_col_ledger') }}: {{ shortId(e.entry_group) }}<template v-if="e.audit_seq != null"> · {{ t('c_personal.pfi_col_audit') }}: {{ e.audit_seq }}</template></span>
                    </span>
                    <span class="frame-row-end"><strong>{{ money(e.amount) }}</strong></span>
                </li>
            </ul>
        </FrameCard>

        <!-- Treasury officers only -->
        <FrameCard v-if="f.office" :title="t('c_personal.pfi_office')">
            <h3 class="civ-section-title">{{ t('c_personal.pfi_applications') }}</h3>
            <EmptyState v-if="!f.office.applications.length" icon="info" :title="t('c_personal.pfi_applications_none')" />
            <ul v-else class="frame-list">
                <li v-for="g in f.office.applications" :key="g.id" class="frame-row pf-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ money(g.amount) }} · {{ g.programme }}</span>
                        <span class="frame-row-s">{{ g.applicant || t('c_personal.pfi_a_resident') }}</span>
                        <span class="pf-wrap">{{ g.purpose }}</span>
                        <span class="civ-actions pf-decide">
                            <template v-if="g.status === 'submitted'">
                                <Btn size="sm" variant="primary" :disabled="busy" @click="decide(g, 'award')">{{ t('c_personal.pfi_award') }}</Btn>
                                <label class="field"><span class="field-label">{{ t('c_personal.pfi_reason') }}</span> <input v-model="decision[g.id].reason" class="field-input" type="text"></label>
                                <Btn size="sm" :disabled="busy" @click="decide(g, 'decline')">{{ t('c_personal.pfi_decline') }}</Btn>
                            </template>
                            <template v-else>
                                <label class="field"><span class="field-label">{{ t('c_personal.pfi_amount') }}</span> <input v-model="decision[g.id].amount" class="field-input" type="text" inputmode="decimal"></label>
                                <Btn size="sm" :disabled="busy" @click="decide(g, 'disburse')">{{ t('c_personal.pfi_pay') }}</Btn>
                            </template>
                        </span>
                    </span>
                    <span class="frame-row-end"><CivicChip :tone="statusTone(g.status)">{{ statusLabel(g.status) }}</CivicChip></span>
                </li>
            </ul>

            <h3 class="civ-section-title pf-gap">{{ t('c_personal.pfi_returns_of_place') }}</h3>
            <p class="civ-note">{{ t('c_personal.pfi_return_private') }}</p>
            <EmptyState v-if="!f.office.returns.length" icon="info" :title="t('c_personal.pfi_returns_none')" />
            <ul v-else class="frame-list">
                <li v-for="r in f.office.returns" :key="r.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ r.levy }} · {{ r.period }}</span>
                        <span class="frame-row-s">{{ t(`c_personal.pfi_filer_${r.filer_kind}`) }} · {{ t('c_personal.pfi_col_owed') }}: {{ money(r.assessed) }} · {{ t('c_personal.pfi_col_paid') }}: {{ money(r.paid) }}</span>
                    </span>
                    <span class="frame-row-end"><CivicChip :tone="statusTone(r.status)">{{ statusLabel(r.status) }}</CivicChip></span>
                </li>
            </ul>

            <h3 class="civ-section-title pf-gap">{{ t('c_personal.pfi_tax_payments') }}</h3>
            <ul v-if="f.office.payments.length" class="frame-list">
                <li v-for="e in f.office.payments" :key="e.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t(`c_personal.pfi_event_${e.kind}`) }}</span>
                        <span class="frame-row-s pf-mono">{{ t('c_personal.pfi_col_ledger') }}: {{ shortId(e.entry_group) }}<template v-if="e.audit_seq != null"> · {{ t('c_personal.pfi_col_audit') }}: {{ e.audit_seq }}</template></span>
                    </span>
                    <span class="frame-row-end"><strong>{{ money(e.amount) }}</strong></span>
                </li>
            </ul>
            <EmptyState v-else icon="info" :title="t('c_civic_frame.rd_pf_no_payments')" />
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.pf-row { flex-wrap: wrap; align-items: flex-start; }
.pf-levy { display: flex; flex-direction: column; gap: var(--space-1); margin-block-start: var(--space-2); }
.pf-wrap { overflow-wrap: anywhere; }
.pf-form { max-inline-size: 32rem; margin-block-start: var(--space-2); }
.pf-details > summary { cursor: pointer; font-weight: 600; min-block-size: var(--frame-target); display: flex; align-items: center; }
.pf-details > summary:focus-visible { outline: 3px solid var(--gov-accent); outline-offset: 3px; }
.pf-mono { font-family: var(--font-mono, monospace); overflow-wrap: anywhere; }
.pf-sub { margin: 0; font-size: var(--text-base); }
.pf-amounts { flex-direction: column; align-items: flex-end; }
.pf-decide { margin-block-start: var(--space-2); align-items: flex-end; }
.pf-gap { margin-block-start: var(--space-4); }
.pf-total { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
</style>
