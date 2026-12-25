<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * System/Clocks — mockups-v3-wiring Phase 2 (design contract:
 * mockups/v3/shared/clocks.html).
 *
 * READ-ONLY BY DESIGN — the full clocks registry (the scheduler spec:
 * 21 canonical records, one row, one trigger source), grouped into the
 * mockup's four families, with a LIVE column straight off clock_timers
 * (armed count + the soonest real fires_at, never a recomputed date).
 */
import { computed, nextTick, onMounted } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import CivicPage from '@/Components/Community/CivicPage.vue';
import CivicChip from '@/Components/Community/CivicChip.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import DevClockControls from '@/Components/ShellV2/DevClockControls.vue';
import { referenceLabel } from '@/lib/referenceLabels.js';

/* Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN). */
defineOptions({ layout: AppShellV2 });

const { t } = useI18n();

// Work row W-0919: a deadline notice whose act has no page of its own opens this page on its clock
// (/system/clocks?clock=CLK-04). That clock row is marked and scrolled into view.
const clockInFront = (() => {
    const url = String(usePage().url || '');
    const id = url.includes('?') ? new URLSearchParams(url.slice(url.indexOf('?') + 1).split('#')[0]).get('clock') : null;
    return id && /^CLK-\d{2}$/.test(id) ? id : null;
})();
onMounted(() => { if (clockInFront) nextTick(() => document.getElementById('clock-' + clockInFront)?.scrollIntoView?.({ block: 'center' })); });

const props = defineProps({
    surface: { type: Object, required: true },
    clocks: { type: Array, default: () => [] },
    /** Per clock id: { count, next_fires_at } for ARMED timers. */
    armed: { type: Object, default: () => ({}) },
    /**
     * Per clock id: how many ARMED timers are already past their deadline.
     * Normally absent or zero — the minute sweep fires them. A number that
     * persists here means the sweep is not running or a handler keeps
     * refusing, which is worth seeing on the page rather than discovering
     * later.
     */
    dueNow: { type: Object, default: () => ({}) },
    stats: { type: Object, default: () => ({ total: 0, amendable: 0, hardened: 0 }) },
    /**
     * P3 (DEV_TIME_AND_ROLE_CONTROLS.md): non-null ONLY when the playtest
     * gate allows time controls on this world (DevTimeControlsEnabled said
     * yes server-side). The controller sent this prop for two days while
     * nothing rendered it — the exact "server sends it, the screen does not
     * show it" defect the fleet catalogued. Now it gates the advance panel
     * below; the page stays read-only for everyone else.
     */
    playtest: { type: Object, default: null },
});

/*
 * The mockup's four families as a simple type→family map. `derived`
 * splits on the registry's own unit: CLK-10 (derived_schedule) is a
 * schedule; derived formulas (CLK-21) sit with the flags.
 */
const FAMILY_INTERVALS = 'Intervals & schedules';
const FAMILY_DEADLINES = 'Deadlines & windows';
const FAMILY_THRESHOLDS = 'Thresholds & floors';
const FAMILY_FORMULAS = 'Formulas & flags';

const FAMILIES = computed(() => [
    { name: FAMILY_INTERVALS, label: t('c_system.clocks.family_intervals', 'Intervals & schedules'), desc: t('c_system.clocks.family_intervals_desc', 'Recurring and derived schedules: the clocks that re-arm themselves.') },
    { name: FAMILY_DEADLINES, label: t('c_system.clocks.family_deadlines', 'Deadlines & windows'), desc: t('c_system.clocks.family_deadlines_desc', 'Countdowns, rolling deadlines, and bounded or continuous windows.') },
    { name: FAMILY_THRESHOLDS, label: t('c_system.clocks.family_thresholds', 'Thresholds & floors'), desc: t('c_system.clocks.family_thresholds_desc', 'Quantity watchers: population, headcount, signatures, seats.') },
    { name: FAMILY_FORMULAS, label: t('c_system.clocks.family_formulas', 'Formulas & flags'), desc: t('c_system.clocks.family_formulas_desc', 'Derived values and term-scoped protections.') },
]);

function familyOf(clock) {
    switch (clock.type) {
        case 'recurring':
            return FAMILY_INTERVALS;
        case 'derived':
            return clock.default_value?.unit === 'derived_schedule' ? FAMILY_INTERVALS : FAMILY_FORMULAS;
        case 'countdown':
        case 'window':
            return FAMILY_DEADLINES;
        case 'threshold':
            return FAMILY_THRESHOLDS;
        case 'flag':
        default:
            return FAMILY_FORMULAS;
    }
}

const families = computed(() =>
    FAMILIES.value.map((fam) => ({
        ...fam,
        rows: props.clocks.filter((clock) => familyOf(clock) === fam.name),
    })).filter((fam) => fam.rows.length > 0),
);

/** Render default_value as "{value} {unit}"; null value = derived/per-case. */
function defaultOf(clock) {
    const dv = clock.default_value ?? {};
    // The unit is a code of the clock registry. Number and unit are one text (c_system.clocks.unit_<code>).
    const unit = String(dv.unit ?? '');
    const withUnit = (n) => (unit ? t('c_system.clocks.unit_' + unit, { n }, `${n} ${unit.replaceAll('_', ' ')}`) : String(n));
    if (dv.value === null || dv.value === undefined) return null;
    if (typeof dv.value === 'object') {
        // CLK-04 carries a {min_days, max_days} window.
        if (dv.value.min_days !== undefined && dv.value.max_days !== undefined) {
            return withUnit(t('c_system.clocks.value_range', { min: dv.value.min_days, max: dv.value.max_days }));
        }
        return JSON.stringify(dv.value);
    }
    return withUnit(dv.value);
}

function liveOf(clock) {
    return props.armed?.[clock.id] ?? null;
}

/**
 * Overdue armed timers for a clock, or 0.
 *
 * Rendered ONLY when non-zero, deliberately: a column of zeros is noise, and
 * the one number that matters is the one that should not be there. It is
 * called "overdue" rather than "due" on screen because "3 due" reads as
 * scheduled work, while "3 overdue" reads as something that should already
 * have happened — which is exactly what it is.
 */
function overdueOf(clock) {
    return Number(props.dueNow?.[clock.id] ?? 0);
}

function dateOf(iso) {
    return iso ? localeFmt.date(new Date(iso)) : null;
}

/* The clock kind in words; an unknown kind reads "not known", never its code. */
const TYPE_KEYS = { recurring: 'c_civic_frame.rc_ck_type_recurring', derived: 'c_civic_frame.rc_ck_type_derived', countdown: 'c_civic_frame.rc_ck_type_countdown', window: 'c_civic_frame.rc_ck_type_window', threshold: 'c_civic_frame.rc_ck_type_threshold', flag: 'c_civic_frame.rc_ck_type_flag' };
const typeWord = (type) => (TYPE_KEYS[type] ? t(TYPE_KEYS[type]) : t('c_civic_frame.stage_unknown'));
/* The process a clock starts, by its plain name. */
const firesWord = (wf) => (wf ? referenceLabel(wf, { translate: (key, fallback) => t(key, fallback) }) : null);
</script>
<template>
    <CivicPage :surface="surface">
        <template #intro>
            {{ t('c_system.clocks.intro', 'The scheduled sweeps that drive the world: every interval, deadline, window, and threshold that starts a process without anyone asking. Time and population do the triggering; officials never do, and nothing here needs a human to remember it.') }}
        </template>
        <template #actions>
            <Link href="/system/term-sync" class="btn btn--ghost">{{ t('c_civic_frame.rc_ck_term_sync') }}</Link>
        </template>
        <template #about>
            <p>
                {{ t('c_system.clocks.about', 'The scheduler itself is the engine behind term synchronization and 90-day meeting enforcement. This page doubles as the scheduler spec. The production scheduler implements exactly these clock records, one row, one trigger source. Amendable defaults change by legislative act; hardened and structural clocks are fixed in code. Clocks themselves hold no state. They move other things (elections, emergency powers, vacancies, residency claims) through their stages.') }}
            </p>
            <p>
                {{ t('c_system.clocks.glossary', 'Glossary: quorum here always counts all serving members, never just those present; the Droop quota is the smallest vote count that mathematically guarantees a seat; the number of ballot finalists grows with the seats in the race.') }}
            </p>
        </template>

        <FrameCard :title="t('c_civic_frame.rc_ck_counts')">
            <dl class="civ-stats">
                <div><dt>{{ t('c_system.clocks.stat_total', 'clocks in the registry') }}</dt><dd>{{ stats.total }}</dd></div>
                <div><dt>{{ t('c_system.clocks.stat_amendable', 'amendable via settings') }}</dt><dd>{{ stats.amendable }}</dd></div>
                <div><dt>{{ t('c_system.clocks.stat_hardened', 'hardened or structural') }}</dt><dd>{{ stats.hardened }}</dd></div>
            </dl>
        </FrameCard>

        <!-- ============================= playtest time controls (P2+P3) ==
             Rendered ONLY when the server said the gate allows (sandbox
             world, dev toolbox on, no non-demo peer). Everyone else sees
             the read-only registry and nothing more. The component shows
             the dry run BEFORE apply, always, and renders the gate's
             refusal sentence verbatim if the controls shut mid-session. -->
        <FrameCard v-if="playtest" :title="t('c_system.clocks.playtest_title', 'Advance the world (playtest control)')">
            <p class="civ-note">
                {{ t('c_system.clocks.playtest_body', 'Pulls every registered deadline closer instead of touching the wall clock, audit-marked as a dev action, dry run rendered before anything moves.') }}
            </p>
            <DevClockControls />
        </FrameCard>

        <!-- ==================================== the four families ======== -->
        <FrameCard v-for="fam in families" :key="fam.name" :title="`${fam.label} · ${t('c_system.clocks.family_count', '{n} clock | {n} clocks', { named: { n: fam.rows.length } })}`">
            <p class="civ-note">{{ fam.desc }}</p>
            <ul class="frame-list frame-card-foot">
                <li v-for="row in fam.rows" :key="row.id" :id="'clock-' + row.id" :data-clock-in-front="clockInFront === row.id ? '' : null" :aria-current="clockInFront === row.id ? 'true' : null">
                    <div class="frame-row ck-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ t('c_system.clocks.' + row.id, row.name) }}</span>
                            <span class="frame-row-s">
                                {{ typeWord(row.type) }} ·
                                <template v-if="defaultOf(row)"><span>{{ defaultOf(row) }}</span></template>
                                <template v-else>{{ t('c_system.clocks.default_derived', 'derived: see the workflow it fires') }}</template>
                                <template v-if="firesWord(row.fires_workflow)"> · {{ t('c_civic_frame.rc_ck_starts', { name: firesWord(row.fires_workflow) }) }}</template>
                            </span>
                            <span v-if="row.basis" class="frame-row-s" data-no-i18n>{{ row.basis }}</span>
                            <span v-if="liveOf(row)" class="frame-row-s">
                                {{ t('c_system.clocks.armed_count', '{n} armed', { named: { n: liveOf(row).count } }) }}<template v-if="liveOf(row).next_fires_at"> · {{ t('c_civic_frame.rc_ck_next', { date: dateOf(liveOf(row).next_fires_at) }) }}</template>
                            </span>
                        </span>
                        <span class="frame-row-end civ-actions">
                            <CivicChip v-if="row.amendable" tone="info" icon="sliders">{{ t('c_system.clocks.amendable_yes', 'Amendable') }}</CivicChip>
                            <CivicChip v-else tone="muted" icon="lock">{{ t('c_system.clocks.amendable_no', 'No, hardened') }}</CivicChip>
                            <!-- Only ever shown when non-zero. A timer past its deadline that is
                                 still armed means the sweep did not fire it: a fault, not a status. -->
                            <CivicChip v-if="overdueOf(row)" tone="warn" icon="alert-triangle">
                                {{ t('c_system.clocks.overdue_count', '{n} overdue', { named: { n: overdueOf(row) } }) }}
                            </CivicChip>
                        </span>
                    </div>
                </li>
            </ul>
        </FrameCard>
        <EmptyState v-if="!families.length" icon="clock" :title="t('c_civic_frame.rc_ck_empty')" />

        <!-- ==================================== reading the registry ===== -->
        <FrameCard :title="t('c_system.clocks.reading_title', 'Reading the registry')">
            <dl class="civ-facts">
                <dt>{{ t('c_system.clocks.reading_type_label', 'Type') }}</dt>
                <dd>{{ t('c_system.clocks.reading_type_body', 'is the scheduler contract: recurring intervals re-arm on fire; countdowns expire once; windows open and close; thresholds watch a quantity and fire on crossing.') }}</dd>
                <dt>{{ t('c_system.clocks.reading_amendable_label', 'Amendable') }}</dt>
                <dd>{{ t('c_system.clocks.reading_amendable_body', 'means a valid legislative act can change the default within fixed bounds. See') }} <Link href="/system/amendments" class="prose-link">{{ t('c_system.clocks.amendments_link', 'amendments') }}</Link>{{ t('c_system.clocks.reading_amendable_body2', '; hardened and structural clocks are fixed in code.') }}</dd>
                <dt>{{ t('c_system.clocks.reading_live_label', 'Live') }}</dt>
                <dd>{{ t('c_system.clocks.reading_live_body', 'is what the scheduler is actually holding right now: armed timers and the soonest real deadline, straight from the timer table.') }}</dd>
            </dl>
            <p class="civ-note frame-card-foot">
                {{ t('c_system.clocks.reading_fire_body', 'Every fire event is appended to the') }}
                <Link href="/system/audit-chain" class="prose-link">{{ t('c_system.clocks.audit_chain_link', 'audit chain') }}</Link>.
            </p>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ck-row { flex-wrap: wrap; align-items: flex-start; }
.ck-row .frame-row-main { flex: 1 1 16rem; min-inline-size: 0; overflow-wrap: anywhere; }
.ck-row .frame-row-end { flex-wrap: wrap; }
</style>
