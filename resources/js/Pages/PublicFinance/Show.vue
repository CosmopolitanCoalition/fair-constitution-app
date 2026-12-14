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
 */
import { computed, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import { csrfFetch } from '@/lib/csrf';
import { formatMoney, shortId } from '@/lib/money.js';

const props = defineProps({ finance: { type: Object, required: true } });
const { t } = useI18n();
const state = ref(props.finance);
const busy = ref(false), error = ref(''), notice = ref('');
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

async function send(path, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/public-finance${path}`, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.pfi_failed'));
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

const lineName = id => (f.value.lines.find(l => l.id === id) || {}).line || '';
const kindLabel = k => t(`c_personal.pfi_kind_${k}`);
const statusLabel = s => t(`c_personal.pfi_status_${s}`);
const levyMeasure = l => (l.amount ? t('c_personal.pfi_levy_fixed', { amount: money(l.amount) }) : t('c_personal.pfi_levy_rate', { rate: l.rate_percent, base: t(`c_personal.pfi_base_${l.base}`) }));
const periodHint = k => t(`c_personal.pfi_period_hint_${k}`);
</script>

<template>
    <main class="pfi-page">
        <header>
            <h1>{{ t('c_personal.pfi_title', { place: f.place.name }) }}</h1>
            <p class="pfi-lead">{{ t('c_personal.pfi_lead') }}</p>
            <p><Link :href="`/economy/treasury?jurisdiction=${f.place.id}`">{{ t('c_personal.pfi_treasury_link') }}</Link></p>
        </header>

        <p v-if="error" class="pfi-error" role="alert">{{ error }}</p>
        <p v-if="notice" class="pfi-notice" role="status">{{ notice }}</p>

        <section class="pfi-totals" :aria-label="t('c_personal.pfi_totals')">
            <div><span>{{ t('c_personal.pfi_total_collected') }}</span><strong>{{ money(f.totals.collected) }}</strong></div>
            <div><span>{{ t('c_personal.pfi_total_budgeted') }}</span><strong>{{ money(f.totals.budgeted) }}</strong></div>
            <div><span>{{ t('c_personal.pfi_total_remaining') }}</span><strong>{{ money(f.totals.remaining) }}</strong></div>
            <div><span>{{ t('c_personal.pfi_total_borrowed') }}</span><strong>{{ money(f.totals.drawn) }} / {{ money(f.totals.authorised) }}</strong></div>
            <div><span>{{ t('c_personal.pfi_total_repaid') }}</span><strong>{{ money(f.totals.repaid) }}</strong></div>
            <div><span>{{ t('c_personal.pfi_total_awarded') }}</span><strong>{{ money(f.totals.awarded) }}</strong></div>
            <div><span>{{ t('c_personal.pfi_total_paid') }}</span><strong>{{ money(f.totals.paid) }}</strong></div>
        </section>

        <!-- Revenue streams and levies -->
        <section>
            <h2>{{ t('c_personal.pfi_streams') }}</h2>
            <p v-if="!f.streams.length" class="pfi-empty">{{ t('c_personal.pfi_streams_none') }}</p>
            <article v-for="s in f.streams" :key="s.id" class="pfi-card">
                <h3>{{ s.name }} <small>{{ statusLabel(s.status) }}</small></h3>
                <p v-if="s.act">{{ t('c_personal.pfi_by_act', { act: s.act.act_number }) }} <Link v-if="s.act.bill_id" :href="`/bills/${s.act.bill_id}`">{{ s.act.title }}</Link></p>
                <p>{{ t('c_personal.pfi_collected', { amount: money(s.collected) }) }}</p>
                <div v-for="l in s.levies" :key="l.id" class="pfi-levy">
                    <p>{{ levyMeasure(l) }}. {{ t(`c_personal.pfi_payer_${l.payer_kind || 'residents'}`) }}. {{ t(`c_personal.pfi_each_${l.period_kind}`) }}. {{ t('c_personal.pfi_from', { date: l.starts_on }) }}</p>
                    <form v-if="f.viewer.signed_in && s.status === 'active'" class="pfi-form" @submit.prevent="fileReturn(l)">
                        <h4>{{ t('c_personal.pfi_file_return') }}</h4>
                        <label>{{ t('c_personal.pfi_period') }}
                            <input v-model="returnForm[l.id].period" type="text" :placeholder="periodHint(l.period_kind)" required>
                        </label>
                        <label v-if="!l.amount">{{ t(`c_personal.pfi_declared_${l.base}`) }}
                            <input v-model="returnForm[l.id].declared" type="text" inputmode="decimal" required>
                        </label>
                        <label v-if="l.payer_kind !== 'residents' && f.viewer.organizations.length">{{ t('c_personal.pfi_file_for') }}
                            <select v-model="returnForm[l.id].organization_id">
                                <option v-if="l.payer_kind !== 'organizations'" value="">{{ t('c_personal.pfi_myself') }}</option>
                                <option v-for="o in f.viewer.organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                            </select>
                        </label>
                        <label class="pfi-check"><input v-model="returnForm[l.id].amend" type="checkbox"> {{ t('c_personal.pfi_amend') }}</label>
                        <p class="pfi-hint">{{ t('c_personal.pfi_return_private') }}</p>
                        <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.pfi_file_return_button') }}</Btn>
                    </form>
                </div>
            </article>
        </section>

        <!-- My returns: private -->
        <section v-if="f.my_returns.length">
            <h2>{{ t('c_personal.pfi_my_returns') }}</h2>
            <p class="pfi-hint">{{ t('c_personal.pfi_return_private') }}</p>
            <table class="pfi-table">
                <thead><tr><th>{{ t('c_personal.pfi_col_levy') }}</th><th>{{ t('c_personal.pfi_col_period') }}</th><th>{{ t('c_personal.pfi_col_owed') }}</th><th>{{ t('c_personal.pfi_col_paid') }}</th><th>{{ t('c_personal.pfi_col_status') }}</th><th>{{ t('c_personal.pfi_col_ledger') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="r in f.my_returns" :key="r.id">
                        <td>{{ r.levy }}</td><td>{{ r.period }}</td><td>{{ money(r.assessed) }}</td><td>{{ money(r.paid) }}</td>
                        <td>{{ statusLabel(r.status) }}<span v-if="r.amendments"> · {{ t('c_personal.pfi_amended_times', { n: r.amendments }) }}</span></td>
                        <td><span v-for="m in r.movements" :key="m.entry_group" class="pfi-mono">{{ shortId(m.entry_group) }}<template v-if="m.audit_seq"> · {{ t('c_personal.pfi_audit_short', { seq: m.audit_seq }) }}</template> </span></td>
                        <td><Btn v-if="r.status !== 'settled'" size="sm" :disabled="busy" @click="settle(r.id)">{{ t('c_personal.pfi_settle') }}</Btn></td>
                    </tr>
                </tbody>
            </table>
        </section>

        <!-- Acts waiting for the legislature -->
        <section v-if="f.pending.length">
            <h2>{{ t('c_personal.pfi_pending') }}</h2>
            <ul>
                <li v-for="p in f.pending" :key="p.id">
                    {{ kindLabel(p.kind) }}: {{ p.schedule.name || p.schedule.purpose }} · {{ statusLabel(p.status) }}
                    <Link :href="`/bills/${p.bill_id}`">{{ t('c_personal.pfi_see_bill') }}</Link>
                </li>
            </ul>
        </section>

        <!-- Propose a finance act: serving members only -->
        <section v-if="f.viewer.legislature_id">
            <h2>{{ t('c_personal.pfi_propose') }}</h2>
            <p class="pfi-hint">{{ t('c_personal.pfi_propose_hint') }}</p>
            <form class="pfi-form" @submit.prevent="proposeAct">
                <label>{{ t('c_personal.pfi_act_kind') }}
                    <select v-model="act.kind">
                        <option value="revenue">{{ t('c_personal.pfi_kind_revenue') }}</option>
                        <option value="borrowing">{{ t('c_personal.pfi_kind_borrowing') }}</option>
                    </select>
                </label>
                <template v-if="act.kind === 'revenue'">
                    <label>{{ t('c_personal.pfi_stream_name') }} <input v-model="act.name" type="text" maxlength="160" required></label>
                    <label>{{ t('c_personal.pfi_base') }}
                        <select v-model="act.base"><option v-for="b in BASES" :key="b" :value="b">{{ t(`c_personal.pfi_base_${b}`) }}</option></select>
                    </label>
                    <label v-if="act.base !== 'per_capita'">{{ t('c_personal.pfi_measure') }}
                        <select v-model="act.measure">
                            <option value="rate">{{ t('c_personal.pfi_measure_rate') }}</option>
                            <option value="amount">{{ t('c_personal.pfi_measure_amount') }}</option>
                        </select>
                    </label>
                    <label v-if="act.measure === 'rate' && act.base !== 'per_capita'">{{ t('c_personal.pfi_rate_percent') }} <input v-model="act.rate_percent" type="text" inputmode="decimal" required></label>
                    <label v-else>{{ t('c_personal.pfi_fixed_amount') }} <input v-model="act.amount" type="text" inputmode="decimal" required></label>
                    <label>{{ t('c_personal.pfi_who_owes') }}
                        <select v-model="act.payer_kind">
                            <option value="residents">{{ t('c_personal.pfi_payer_residents') }}</option>
                            <option value="organizations">{{ t('c_personal.pfi_payer_organizations') }}</option>
                        </select>
                    </label>
                    <label>{{ t('c_personal.pfi_how_often') }}
                        <select v-model="act.period_kind"><option v-for="p in PERIODS" :key="p" :value="p">{{ t(`c_personal.pfi_each_${p}`) }}</option></select>
                    </label>
                    <label>{{ t('c_personal.pfi_starts_on') }} <input v-model="act.starts_on" type="date"></label>
                </template>
                <template v-else>
                    <label>{{ t('c_personal.pfi_borrow_amount') }} <input v-model="act.amount" type="text" inputmode="decimal" required></label>
                    <label>{{ t('c_personal.pfi_term_months') }} <input v-model="act.term_months" type="number" min="1" max="600" required></label>
                    <label>{{ t('c_personal.pfi_purpose') }} <input v-model="act.purpose" type="text" maxlength="240" required></label>
                </template>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.pfi_propose_button') }}</Btn>
            </form>
        </section>

        <!-- Budget lines and grant programmes -->
        <section>
            <h2>{{ t('c_personal.pfi_lines') }}</h2>
            <p v-if="!f.lines.length" class="pfi-empty">{{ t('c_personal.pfi_lines_none') }}</p>
            <article v-for="line in f.lines" :key="line.id" class="pfi-card">
                <h3>{{ line.line }}</h3>
                <p>{{ t('c_personal.pfi_line_amounts', { amount: money(line.amount), remaining: money(line.remaining) }) }}<span v-if="line.act"> · {{ t('c_personal.pfi_by_act', { act: line.act.act_number }) }}</span></p>
                <form v-if="f.viewer.is_officer && line.status === 'active'" class="pfi-form" @submit.prevent="openProgramme(line)">
                    <h4>{{ t('c_personal.pfi_open_programme') }}</h4>
                    <label>{{ t('c_personal.pfi_programme_name') }} <input v-model="programmeForm[line.id].name" type="text" maxlength="160" required></label>
                    <label>{{ t('c_personal.pfi_programme_description') }} <textarea v-model="programmeForm[line.id].description" rows="2"></textarea></label>
                    <Btn type="submit" :disabled="busy">{{ t('c_personal.pfi_open_programme') }}</Btn>
                </form>
            </article>
        </section>

        <section>
            <h2>{{ t('c_personal.pfi_programmes') }}</h2>
            <p v-if="!f.programmes.length" class="pfi-empty">{{ t('c_personal.pfi_programmes_none') }}</p>
            <article v-for="p in f.programmes" :key="p.id" class="pfi-card">
                <h3>{{ p.name }} <small>{{ statusLabel(p.status) }}</small></h3>
                <p v-if="p.description">{{ p.description }}</p>
                <p>{{ t('c_personal.pfi_in_line', { line: p.line || lineName(p.appropriation_id) }) }}</p>
                <form v-if="f.viewer.signed_in && p.status === 'open'" class="pfi-form" @submit.prevent="apply(p)">
                    <h4>{{ t('c_personal.pfi_apply') }}</h4>
                    <label>{{ t('c_personal.pfi_amount') }} <input v-model="applyForm[p.id].amount" type="text" inputmode="decimal" required></label>
                    <label>{{ t('c_personal.pfi_what_for') }} <textarea v-model="applyForm[p.id].purpose" rows="2" required></textarea></label>
                    <label v-if="f.viewer.organizations.length">{{ t('c_personal.pfi_apply_for') }}
                        <select v-model="applyForm[p.id].organization_id">
                            <option value="">{{ t('c_personal.pfi_myself') }}</option>
                            <option v-for="o in f.viewer.organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                        </select>
                    </label>
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.pfi_apply_button') }}</Btn>
                </form>
                <Btn v-if="f.viewer.is_officer && p.status === 'open'" size="sm" :disabled="busy" @click="closeProgramme(p)">{{ t('c_personal.pfi_close_programme') }}</Btn>
            </article>
        </section>

        <!-- Borrowings -->
        <section>
            <h2>{{ t('c_personal.pfi_borrowings') }}</h2>
            <p v-if="!f.borrowings.length" class="pfi-empty">{{ t('c_personal.pfi_borrowings_none') }}</p>
            <article v-for="b in f.borrowings" :key="b.id" class="pfi-card">
                <h3>{{ b.purpose }} <small>{{ statusLabel(b.status) }}</small></h3>
                <p>{{ t('c_personal.pfi_borrowing_amounts', { authorised: money(b.principal), committed: money(b.committed), drawn: money(b.drawn), repaid: money(b.repaid) }) }}</p>
                <p v-if="b.term_months">{{ t('c_personal.pfi_term', { months: b.term_months }) }}<span v-if="b.act"> · {{ t('c_personal.pfi_by_act', { act: b.act.act_number }) }}</span></p>
                <form v-if="f.viewer.signed_in && b.status !== 'repaid'" class="pfi-form" @submit.prevent="lend(b)">
                    <h4>{{ t('c_personal.pfi_lend') }}</h4>
                    <p class="pfi-hint">{{ t('c_personal.pfi_lend_hint') }}</p>
                    <label>{{ t('c_personal.pfi_amount') }} <input v-model="lendForm[b.id].amount" type="text" inputmode="decimal" required></label>
                    <label v-if="f.viewer.organizations.length">{{ t('c_personal.pfi_lend_from') }}
                        <select v-model="lendForm[b.id].organization_id">
                            <option value="">{{ t('c_personal.pfi_myself') }}</option>
                            <option v-for="o in f.viewer.organizations" :key="o.id" :value="o.id">{{ o.name }}</option>
                        </select>
                    </label>
                    <Btn type="submit" :disabled="busy">{{ t('c_personal.pfi_lend_button') }}</Btn>
                </form>
                <div v-if="f.viewer.is_officer" class="pfi-form">
                    <h4>{{ t('c_personal.pfi_treasury_actions') }}</h4>
                    <label>{{ t('c_personal.pfi_amount') }} <input v-model="officerForm[b.id].amount" type="text" inputmode="decimal"></label>
                    <Btn size="sm" :disabled="busy" @click="borrowAct(b, 'draw')">{{ t('c_personal.pfi_draw') }}</Btn>
                    <Btn size="sm" :disabled="busy" @click="borrowAct(b, 'repay')">{{ t('c_personal.pfi_repay') }}</Btn>
                </div>
            </article>
        </section>

        <!-- Awarded grants: public -->
        <section>
            <h2>{{ t('c_personal.pfi_grants') }}</h2>
            <p v-if="!f.grants.length" class="pfi-empty">{{ t('c_personal.pfi_grants_none') }}</p>
            <table v-else class="pfi-table">
                <thead><tr><th>{{ t('c_personal.pfi_col_to') }}</th><th>{{ t('c_personal.pfi_col_line') }}</th><th>{{ t('c_personal.pfi_col_for') }}</th><th>{{ t('c_personal.pfi_col_awarded') }}</th><th>{{ t('c_personal.pfi_col_paid') }}</th></tr></thead>
                <tbody>
                    <tr v-for="g in f.grants" :key="g.id">
                        <td>{{ g.applicant.kind === 'organization' ? g.applicant.name : t('c_personal.pfi_a_resident') }}</td>
                        <td>{{ lineName(g.appropriation_id) }}</td><td>{{ g.purpose }}</td><td>{{ money(g.amount) }}</td><td>{{ money(g.paid) }}</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <!-- Public money movements -->
        <section>
            <h2>{{ t('c_personal.pfi_movements') }}</h2>
            <p class="pfi-hint">{{ t('c_personal.pfi_movements_hint') }}</p>
            <p v-if="!f.events.length" class="pfi-empty">{{ t('c_personal.pfi_movements_none') }}</p>
            <table v-else class="pfi-table">
                <thead><tr><th>{{ t('c_personal.pfi_col_what') }}</th><th>{{ t('c_personal.pfi_col_amount') }}</th><th>{{ t('c_personal.pfi_col_ledger') }}</th><th>{{ t('c_personal.pfi_col_audit') }}</th></tr></thead>
                <tbody>
                    <tr v-for="e in f.events" :key="e.id">
                        <td>{{ t(`c_personal.pfi_event_${e.kind}`) }}</td><td>{{ money(e.amount) }}</td>
                        <td class="pfi-mono">{{ shortId(e.entry_group) }}</td><td>{{ e.audit_seq ?? '' }}</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <!-- Treasury officers only -->
        <section v-if="f.office" class="pfi-office">
            <h2>{{ t('c_personal.pfi_office') }}</h2>
            <h3>{{ t('c_personal.pfi_applications') }}</h3>
            <p v-if="!f.office.applications.length" class="pfi-empty">{{ t('c_personal.pfi_applications_none') }}</p>
            <article v-for="g in f.office.applications" :key="g.id" class="pfi-card">
                <p><strong>{{ money(g.amount) }}</strong> · {{ g.programme }} · {{ g.applicant || t('c_personal.pfi_a_resident') }} · {{ statusLabel(g.status) }}</p>
                <p>{{ g.purpose }}</p>
                <div class="pfi-form">
                    <template v-if="g.status === 'submitted'">
                        <Btn size="sm" variant="primary" :disabled="busy" @click="decide(g, 'award')">{{ t('c_personal.pfi_award') }}</Btn>
                        <label>{{ t('c_personal.pfi_reason') }} <input v-model="decision[g.id].reason" type="text"></label>
                        <Btn size="sm" :disabled="busy" @click="decide(g, 'decline')">{{ t('c_personal.pfi_decline') }}</Btn>
                    </template>
                    <template v-else>
                        <label>{{ t('c_personal.pfi_amount') }} <input v-model="decision[g.id].amount" type="text" inputmode="decimal"></label>
                        <Btn size="sm" :disabled="busy" @click="decide(g, 'disburse')">{{ t('c_personal.pfi_pay') }}</Btn>
                    </template>
                </div>
            </article>

            <h3>{{ t('c_personal.pfi_returns_of_place') }}</h3>
            <p class="pfi-hint">{{ t('c_personal.pfi_return_private') }}</p>
            <p v-if="!f.office.returns.length" class="pfi-empty">{{ t('c_personal.pfi_returns_none') }}</p>
            <table v-else class="pfi-table">
                <thead><tr><th>{{ t('c_personal.pfi_col_levy') }}</th><th>{{ t('c_personal.pfi_col_period') }}</th><th>{{ t('c_personal.pfi_col_filer') }}</th><th>{{ t('c_personal.pfi_col_owed') }}</th><th>{{ t('c_personal.pfi_col_paid') }}</th><th>{{ t('c_personal.pfi_col_status') }}</th></tr></thead>
                <tbody>
                    <tr v-for="r in f.office.returns" :key="r.id">
                        <td>{{ r.levy }}</td><td>{{ r.period }}</td><td>{{ t(`c_personal.pfi_filer_${r.filer_kind}`) }}</td>
                        <td>{{ money(r.assessed) }}</td><td>{{ money(r.paid) }}</td><td>{{ statusLabel(r.status) }}</td>
                    </tr>
                </tbody>
            </table>

            <h3>{{ t('c_personal.pfi_tax_payments') }}</h3>
            <table v-if="f.office.payments.length" class="pfi-table">
                <thead><tr><th>{{ t('c_personal.pfi_col_what') }}</th><th>{{ t('c_personal.pfi_col_amount') }}</th><th>{{ t('c_personal.pfi_col_ledger') }}</th><th>{{ t('c_personal.pfi_col_audit') }}</th></tr></thead>
                <tbody>
                    <tr v-for="e in f.office.payments" :key="e.id">
                        <td>{{ t(`c_personal.pfi_event_${e.kind}`) }}</td><td>{{ money(e.amount) }}</td>
                        <td class="pfi-mono">{{ shortId(e.entry_group) }}</td><td>{{ e.audit_seq ?? '' }}</td>
                    </tr>
                </tbody>
            </table>
        </section>
    </main>
</template>

<style scoped>
.pfi-page { max-width: 64rem; margin: 0 auto; padding: 1rem; display: grid; gap: 1.5rem; }
.pfi-lead, .pfi-hint, .pfi-empty { color: var(--ink-2, inherit); }
.pfi-totals { display: grid; grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr)); gap: .75rem; }
.pfi-totals div { display: grid; gap: .25rem; padding: .75rem; border: 1px solid var(--rule, currentColor); border-radius: .5rem; }
.pfi-card { padding: .75rem 1rem; border: 1px solid var(--rule, currentColor); border-radius: .5rem; margin-bottom: .75rem; }
.pfi-form { display: grid; gap: .5rem; margin-top: .5rem; max-width: 32rem; }
.pfi-form label { display: grid; gap: .25rem; }
.pfi-check { display: flex !important; align-items: center; gap: .5rem; }
.pfi-table { width: 100%; border-collapse: collapse; }
.pfi-table th, .pfi-table td { text-align: left; padding: .35rem .5rem; border-bottom: 1px solid var(--rule, currentColor); }
.pfi-mono { font-family: var(--font-mono, monospace); }
.pfi-error { color: var(--danger, #b00020); }
.pfi-notice { color: var(--ok, inherit); }
</style>
