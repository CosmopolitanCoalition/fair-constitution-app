<script setup>
/**
 * Economy/Stipend — the civic stipend as a page in the one frame (CivicPage + FrameCards).
 *
 * A DIFFERENTIAL, NOT A SALARY. Everyone associated by residency receives the
 * same floor; on top of it, those carrying certain duties receive a small,
 * capped recognition bump. Pay can never become a qualification for office —
 * the differential grants no seat, no vote, no advantage.
 *
 * READ-ONLY. Every number here is set by law: the change path is the
 * dual door (chamber supermajority AND constituent consent), and the
 * "propose a change" control goes to the settings register — it never
 * saves a value from this page.
 *
 * The worked examples are computed server-side by the REAL formula
 * (StipendService::bumpFor) on synthetic role sets — no real person's
 * receipt is derivable from this page (public aggregate, private line).
 */
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { formatMoney, formatCount, formatWhen as formatWhenRaw } from '@/lib/money.js';
import { tail } from '@/lib/joinText.js';

defineOptions({ layout: AppShellV2 });
const { t, locale } = useI18n();
const formatWhen = (iso) => formatWhenRaw(iso, locale.value);

const props = defineProps({
    surface: { type: Object, default: null },
    currency: { type: Object, default: null },
    stipend: { type: Object, required: true },
    clock: { type: Object, required: true },
    k_anon_floor: { type: Number, required: true },
    /** Synthetic personas through the real formula — never real receipts. */
    examples: { type: Array, default: () => [] },
});

const classLabels = computed(() => ({
    node_operator: {
        label: t('c_economy.stipend.node_operator_label', 'Node operator'),
        basis: t('c_economy.stipend.node_operator_basis', 'Keeps a node of this world running: the infrastructure duty.'),
        who: t('c_economy.stipend.node_operator_who', 'Every node operator, no subset.'),
    },
    social_moderator: {
        label: t('c_economy.stipend.social_moderator_label', 'Social moderator'),
        basis: t('c_economy.stipend.social_moderator_basis', 'Carries the commons moderation duty.'),
        who: t('c_economy.stipend.social_moderator_who', 'Every social moderator, no subset.'),
    },
    office_holder: {
        label: t('c_economy.stipend.office_holder_label', 'Office holder'),
        basis: t('c_economy.stipend.office_holder_basis', 'Holds a civic office now: legislator, member of the executive, judge or board member.'),
        who: t('c_economy.stipend.office_holder_who', 'Every civic role-holder, no subset. A bump ends the day the duty ends.'),
    },
}));

const roleLabel = (role) => classLabels.value[role]?.label ?? t('c_civic_frame.stage_unknown');

/* The cadence setting is a code word (SetupController allows monthly, quarterly, per_cycle). */
const CADENCE = {
    monthly: () => t('c_civic_frame.rd_cadence_monthly'),
    quarterly: () => t('c_civic_frame.rd_cadence_quarterly'),
    per_cycle: () => t('c_civic_frame.rd_cadence_per_cycle'),
};
const cadenceWord = computed(() => (CADENCE[props.stipend.interval] ? CADENCE[props.stipend.interval]() : t('c_civic_frame.stage_unknown')));
</script>

<template>
    <CivicPage :surface="surface" :title="t('c_economy.stipend.title', 'Civic stipend')" :area="t('c_civic_frame.area_money')">
        <template #intro>
            {{ t('c_economy.stipend.intro', 'A differential, not a salary. Everyone associated by residency receives the same floor; on top of it, those carrying certain duties receive a small recognition bump. Because pay can never become a qualification for office, the differential is add-only, capped, and writes nothing but the private ledger. It grants no seat, no vote, no advantage.') }}
        </template>
        <template #actions>
            <CivicChip v-if="stipend.enabled === false" tone="muted" icon="minus">{{ t('c_civic_frame.rd_stipend_off') }}</CivicChip>
            <CivicChip v-else tone="ok" icon="check">{{ t('c_civic_frame.rd_stipend_on') }}</CivicChip>
            <Link href="/economy/wallet" class="btn btn--ghost btn--sm">{{ t('c_civic_frame.rd_my_wallet') }}</Link>
        </template>

        <FrameCard v-if="stipend.enabled === false" :title="t('c_economy.stipend.switched_off_title', 'Switched off in this world')">
            <p class="civ-note">{{ t('c_economy.stipend.switched_off_body', 'A legislature turned the stipend off by act. The formula below is what would apply if it were switched back on. The switch itself is a legislative decision, not a setting anyone edits.') }}</p>
        </FrameCard>

        <div class="civ-split">
            <!-- formula -->
            <FrameCard :title="t('c_economy.stipend.how_computed', 'How an amount is computed')">
                <p class="st-formula">
                    {{ t('c_economy.stipend.formula_line1', 'amount = floor + min( Σ eligible-role bumps, cap )') }}<br />
                    {{ t('c_economy.stipend.formula_line2', { floor: formatMoney(stipend.floor, currency), cap: formatMoney(stipend.cap, currency) }) }}
                </p>
                <p class="civ-note frame-card-foot">
                    <strong>{{ t('c_economy.stipend.who_receives_strong', 'Who receives it: residency, and nothing else.') }}</strong>{{ t('c_economy.stipend.who_receives_body', ' It is the same gate that unlocks voting and candidacy: an absolute right, no means test, no application, no qualification of any kind.') }}
                </p>
            </FrameCard>

            <!-- clock -->
            <FrameCard :title="t('c_economy.stipend.when_runs', 'When it runs')">
                <dl class="civ-facts">
                    <dt>{{ t('c_economy.stipend.cadence', 'Cadence') }}</dt>
                    <dd>{{ cadenceWord }}<template v-if="stipend.period_days">{{ t('c_economy.stipend.period_days', { count: formatCount(stipend.period_days) }) }}</template></dd>
                    <dt>{{ t('c_economy.stipend.funded_by', 'Funded by') }}</dt>
                    <dd>{{ stipend.funding_source === 'treasury_draw' ? t('c_economy.stipend.funding_treasury', 'the treasury') : t('c_economy.stipend.funding_issuance', 'new issuance') }}</dd>
                    <dt>{{ t('c_economy.stipend.last_run', 'Last run') }}</dt>
                    <dd>{{ clock.last_run ? formatWhen(clock.last_run.ran_at) : t('c_economy.stipend.not_yet_run', 'not yet run in this world') }}</dd>
                    <template v-if="clock.next_run_estimate">
                        <dt>{{ t('c_economy.stipend.next_run_estimated', 'Next run (estimated)') }}</dt>
                        <dd>{{ formatWhen(clock.next_run_estimate) }}</dd>
                    </template>
                </dl>
            </FrameCard>
        </div>

        <!-- classes -->
        <FrameCard :title="t('c_economy.stipend.classes_title', 'The three differential classes')">
            <p class="civ-note">{{ t('c_economy.stipend.classes_desc', { cap: formatMoney(stipend.cap, currency) }) }}</p>
            <ul class="frame-list">
                <li v-for="(meta, key) in classLabels" :key="key" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ meta.label }}</span>
                        <span class="frame-row-s">{{ meta.basis }} {{ t('c_economy.stipend.who_prefix', { who: meta.who }) }}</span>
                    </span>
                    <span class="frame-row-end"><strong>+{{ formatMoney(stipend.bumps[key], currency) }}</strong></span>
                </li>
            </ul>
        </FrameCard>

        <!-- values + the change path -->
        <FrameCard :title="t('c_economy.stipend.numbers_title', 'The numbers, and how they change')">
            <p class="civ-note">
                {{ t('c_economy.stipend.numbers_desc_before', 'The current values, on the record. Nobody edits these on a settings screen: each one moves only when') }} <strong>{{ t('c_economy.stipend.numbers_desc_strong', 'two doors open') }}</strong>{{ tail(t('c_economy.stipend.numbers_desc_after', 'a supermajority of the chamber AND the consent of the people it governs. Because the constituents\' own money is spent, they must agree.'), ':') }}
            </p>
            <dl class="civ-stats frame-card-foot">
                <div><dt>{{ t('c_economy.stipend.residency_floor', 'Residency floor') }}</dt><dd>{{ formatMoney(stipend.floor, currency) }}</dd></div>
                <div><dt>{{ t('c_economy.stipend.bump_cap', 'Bump cap (max stacked)') }}</dt><dd>{{ formatMoney(stipend.cap, currency) }}</dd></div>
            </dl>
            <div class="civ-actions frame-card-foot">
                <Link href="/legislature/settings" class="btn btn--secondary">{{ t('c_economy.stipend.propose_change', 'Propose a change: the settings register') }}</Link>
            </div>
            <p class="civ-note">{{ t('c_civic_frame.rd_stipend_propose_note') }}</p>
        </FrameCard>

        <!-- examples -->
        <FrameCard :title="t('c_economy.stipend.examples_title', 'Worked examples')">
            <p class="civ-note">
                {{ t('c_economy.stipend.examples_desc', 'Same floor for all; the spread is only the duty differential. These are computed by the live formula on example role sets. They are illustrations, not anyone\'s receipt.') }}
            </p>
            <EmptyState v-if="!examples.length" icon="info" :title="t('c_civic_frame.rd_no_examples')" />
            <ul v-else class="frame-list">
                <li v-for="ex in examples" :key="ex.label" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ ex.label }}</span>
                        <span class="frame-row-s">
                            {{ t('c_economy.stipend.th_duties', 'Duties') }}:
                            <template v-if="ex.roles.length">{{ ex.roles.map(roleLabel).join(' · ') }}</template>
                            <template v-else>{{ t('c_economy.stipend.none', 'none') }}</template>
                            · {{ t('c_economy.stipend.th_base_bump', 'Base + bump') }}: {{ formatMoney(ex.base, currency) }} + {{ formatMoney(ex.bump, currency) }}<template v-if="ex.capped">{{ t('c_economy.stipend.cap_bites', ' (the cap bites)') }}</template>
                        </span>
                    </span>
                    <span class="frame-row-end">
                        <CivicChip v-if="ex.capped" tone="warn" icon="alert-triangle">{{ t('c_civic_frame.rd_capped') }}</CivicChip>
                        <strong>{{ formatMoney(ex.amount, currency) }}</strong>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <!-- public vs private -->
        <FrameCard :title="t('c_economy.stipend.public_private_title', 'Public aggregate vs private receipt')">
            <div class="civ-split">
                <div>
                    <h3 class="st-sub">{{ t('c_economy.stipend.public_aggregate', 'Public: the aggregate') }}</h3>
                    <template v-if="clock.last_run">
                        <p>
                            <strong>{{ formatMoney(clock.last_run.total, currency) }}</strong>
                            {{ t('c_economy.stipend.across_recipients', { count: formatCount(clock.last_run.recipients) }) }}
                        </p>
                        <p v-if="clock.last_run.short_paid">
                            <CivicChip tone="warn" icon="alert-triangle">{{ t('c_civic_frame.rd_short_paid') }}</CivicChip>
                        </p>
                        <p v-if="clock.last_run.short_paid" class="civ-note">
                            {{ t('c_economy.stipend.short_paid', 'That run was short-paid: the treasury could not cover it in full, so everyone received the same fraction, never the first N in line.') }}
                        </p>
                    </template>
                    <p v-else class="civ-note">{{ t('c_economy.stipend.no_run_yet', 'No run has happened yet. The aggregate appears with the first one.') }}</p>
                    <p class="civ-note">{{ t('c_economy.stipend.k_anon_note', { floor: formatCount(k_anon_floor) }) }}</p>
                </div>
                <div>
                    <h3 class="st-sub">{{ t('c_economy.stipend.private_receipt', 'Private: your receipt') }}</h3>
                    <p>
                        {{ t('c_economy.stipend.private_receipt_body', 'Each person\'s own amount writes only to their own private wallet.') }}
                        <Link href="/economy/wallet" class="econ-back prose-link">{{ t('c_economy.stipend.my_wallet_line', 'My wallet: see your own line') }}</Link>
                    </p>
                </div>
            </div>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.st-formula {
    font-family: var(--font-mono, monospace);
    background: var(--gov-surface-2, var(--gov-surface));
    padding: var(--space-3);
    border-radius: var(--radius-md);
    margin: 0;
    overflow-wrap: anywhere;
}
.st-sub { margin: 0 0 var(--space-2); font-size: var(--text-base); color: var(--gov-fg-muted); }
</style>
