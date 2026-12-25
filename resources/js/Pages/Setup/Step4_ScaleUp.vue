<script setup>import { noneWord } from '@/lib/emptyValue.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import SetupStepper from '@/Components/SetupStepper.vue'
import StageBars from '@/Components/Progress/StageBars.vue'
import { csrfFetch } from '@/lib/csrf'
import { levelName } from '@/lib/levelNames.js'
import { DIAL_DEFAULT, SLIDER_STEPS, clampPct, oneIn, pctFromSlider, sliderFromPct } from '@/lib/simDial'
import { listText } from '@/lib/listText.js';

const { t } = useI18n()

// STEP 4 — SCALE UP INSTITUTIONS (Wave 6, Step-3 parity 2026-09-06). The page
// triggers the engine; the pump owns liveness; halt / resume / rollback are
// the operator's controls. The display follows the Step 3 idiom: overall stage
// bars, segmented per-layer bars, a lane strip that breadcrumbs each lane's
// legislature with warn colours, a measured rate and honest ETA, a review
// drilldown. No fabricated numbers.
defineOptions({
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const props = defineProps({
    step:     { type: Number, required: true },
    settings: { type: Object, required: true },
    summary:  { type: Object, required: true },
    progress: { type: Object, default: null },
})

const POLL_MS = 3000
const data    = ref(props.progress)
const busy    = ref('')
const error   = ref('')
const notice  = ref('')
let timer = null
let clock = null

// A local 1s tick drives the lane elapsed clocks between the 3s polls.
const nowTick = ref(Date.now())

const run     = computed(() => data.value?.run ?? null)
const ledger  = computed(() => data.value?.ledger ?? {})
const stages  = computed(() => data.value?.stages ?? [])
const layers  = computed(() => data.value?.layers ?? [])
const lanes   = computed(() => data.value?.lanes ?? [])
const review  = computed(() => data.value?.review ?? [])
const timings = computed(() => data.value?.timings ?? [])
const totalLeg = computed(() => data.value?.total_legislatures ?? 0)
const seeded   = computed(() => data.value?.seeded ?? 0)

// ── Timing panel: where the time goes, and the gap between claims ────────────
// HIDDEN on the surface (operator order 2026-09-06): an internal dev / perf
// instrument, not something a setup operator needs. Backend still serves
// `timings`; flip this flag to true to restore the panel.
const SHOW_TIMINGS = false
const timingMax = computed(() => Math.max(1, ...timings.value.map(t => t.total_s || 0)))
const TIMING_LABELS = {
    'lane.between_claims': t('c_setup.step4_scale_up.timing_between_claims', 'Between claims (idle + acquire)'),
    'lane.claim_next': t('c_setup.step4_scale_up.timing_claim_next', 'Claim acquisition'),
    'claim.unit': t('c_setup.step4_scale_up.timing_claim_unit', 'Whole unit claim'),
    'claim.shell_batch': t('c_setup.step4_scale_up.timing_claim_shell_batch', 'Whole shell batch'),
    'unit.seat': t('c_setup.step4_scale_up.timing_unit_seat', '· Seat (election + races)'),
    'unit.committees': t('c_setup.step4_scale_up.timing_unit_committees', '· Committees'),
    'unit.departments': t('c_setup.step4_scale_up.timing_unit_departments', '· Departments'),
    'unit.commit': t('c_setup.step4_scale_up.timing_unit_commit', '· Audit commit'),
    'shell.executives': t('c_setup.step4_scale_up.timing_shell_executives', '· Executives'),
    'shell.judiciaries': t('c_setup.step4_scale_up.timing_shell_judiciaries', '· Courts'),
    'shell.election_boards': t('c_setup.step4_scale_up.timing_shell_election_boards', '· Election boards'),
    'shell.board_members': t('c_setup.step4_scale_up.timing_shell_board_members', '· Board members'),
    'shell.social_spaces': t('c_setup.step4_scale_up.timing_shell_social_spaces', '· Civic spaces'),
    'shell.treasuries': t('c_setup.step4_scale_up.timing_shell_treasuries', '· Treasuries'),
    'shell.advance': t('c_setup.step4_scale_up.timing_shell_advance', '· Advance to units'),
}
function timingLabel(p) { return TIMING_LABELS[p] ?? p }
function timingTone(p) {
    if (p === 'lane.between_claims') return 'text-status-warning'
    if (p.startsWith('claim.')) return 'text-gov-fg-strong font-medium'
    return 'text-gov-fg-muted'
}
function timingBar(p) { return p === 'lane.between_claims' ? 'bg-amber-500/70' : 'bg-blue-500/70' }

const runLive   = computed(() => run.value && ['queued', 'running'].includes(run.value.status))
const runHalted = computed(() => run.value && run.value.status === 'halted')
const runDone   = computed(() => run.value && run.value.status === 'done')
const canStart  = computed(() => !run.value || run.value.status === 'failed')
const locked    = computed(() => (props.settings.setup_step_completed ?? 0) >= 5)

function fmtSecs(s) {
    if (s == null) return noneWord()
    const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60
    return h > 0 ? `${h}h ${m}m` : m > 0 ? `${m}m ${sec}s` : `${sec}s`
}
function n(v) { return localeFmt.number((v ?? 0)) }
function pct(a, b) { return b > 0 ? Math.min(100, Math.max(0, (a / b) * 100)) : 0 }

// ── Per-layer bars ──────────────────────────────────────────────────────────
function layerHeadline(l) {
    return l.skipped
        ? t('c_setup.step4_scale_up.layer_headline_with_skipped', { seated: n(l.seated), work: n(l.work), skipped: n(l.skipped) })
        : t('c_setup.step4_scale_up.layer_headline', { seated: n(l.seated), work: n(l.work) })
}
function layerTitle(l) {
    return t('c_setup.step4_scale_up.layer_title', {
        seated: n(l.seated), shelled: n(l.shelled), review: n(l.review),
        pending: n(l.pending), skipped: n(l.skipped),
    })
}

// ── Lane strip (Step 3 idiom) ────────────────────────────────────────────────
const warn = computed(() => run.value?.lane_warn_seconds ?? [30, 120])
function laneSecs(w) {
    // Server anchors claim_secs at poll time; the local tick advances it.
    if (w.claim_secs == null) return null
    return w.claim_secs + Math.floor((nowTick.value - pollStamp.value) / 1000)
}
const pollStamp = ref(Date.now())
function laneLevel(w) {
    const s = laneSecs(w)
    if (s == null || !w.claim_type) return 'normal'
    if (s >= warn.value[1]) return 'red'
    if (s >= warn.value[0]) return 'amber'
    return 'normal'
}
const laneTone = {
    normal: { dot: 'bg-blue-400', label: 'text-gov-fg-strong', clock: 'text-gov-fg-muted', bar: 'bg-blue-500', pulse: 'bg-blue-500/60' },
    amber:  { dot: 'bg-amber-400', label: 'text-[var(--status-warning-fg)]', clock: 'text-status-warning', bar: 'bg-amber-500', pulse: 'bg-amber-500/60' },
    red:    { dot: 'bg-red-400',   label: 'text-[var(--status-danger-fg)]',   clock: 'text-status-danger',   bar: 'bg-red-500',   pulse: 'bg-red-500/60' },
}
function admLabel(a) {
    const labels = [
        t('c_setup.step4_scale_up.adm_0', 'Planet'), t('c_setup.step4_scale_up.adm_1', 'Countries'),
        t('c_setup.step4_scale_up.adm_2', 'States / Provinces'), t('c_setup.step4_scale_up.adm_3', 'Counties'),
        t('c_setup.step4_scale_up.adm_4', 'Municipalities'), t('c_setup.step4_scale_up.adm_5', 'Townships'),
        t('c_setup.step4_scale_up.adm_6', 'Neighborhoods'),
    ]
    return labels[a] ?? (a != null ? t('c_setup.step4_scale_up.adm_level', { level: a }) : '')
}
const laneGroups = computed(() => {
    const g = { units: [], shells: [], idle: [] }
    for (const w of lanes.value) {
        if (w.claim_type === 'unit') g.units.push(w)
        else if (w.claim_type === 'shell_batch') g.shells.push(w)
        else g.idle.push(w)
    }
    return g
})
const laneSections = computed(() => [
    { key: 'units',  title: t('c_setup.step4_scale_up.lane_section_units', 'Founding legislatures'), list: laneGroups.value.units },
    { key: 'shells', title: t('c_setup.step4_scale_up.lane_section_shells', 'Building shells'),        list: laneGroups.value.shells },
    { key: 'idle',   title: t('c_setup.step4_scale_up.lane_section_idle', 'Between claims'),         list: laneGroups.value.idle },
].filter(s => s.list.length))
function shellCount(w) {
    const m = (w.claim_label || '').match(/(\d[\d,]*)/)
    return m ? m[1] : ''
}

async function poll() {
    try {
        const res = await fetch('/api/setup/wizard/step4/progress', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        if (res.ok) { data.value = await res.json(); pollStamp.value = Date.now() }
    } catch (e) { /* the next tick retries */ }
}

async function post(url, body = {}, label = '') {
    busy.value = label
    error.value = ''
    notice.value = ''
    try {
        const res = await csrfFetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify(body),
        })
        const json = await res.json().catch(() => ({}))
        if (!res.ok || json.ok === false) {
            error.value = json.error || t('c_setup.step4_scale_up.err_refused', { status: res.status })
            return null
        }
        return json
    } catch (e) {
        error.value = String(e)
        return null
    } finally {
        busy.value = ''
        await poll()
    }
}

async function start() {
    const r = await post('/api/setup/wizard/step4/start', {}, 'start')
    if (r) notice.value = r.created ? t('c_setup.step4_scale_up.notice_started', 'Run started. The work-list seeds first; lanes follow.') : t('c_setup.step4_scale_up.notice_adopted', 'Adopted the live run.')
}
async function halt() {
    const r = await post('/api/setup/wizard/step4/halt', {}, 'halt')
    if (r) notice.value = t('c_setup.step4_scale_up.notice_halt', 'Halt requested. Lanes stop at their next claim boundary; the pump reaps the rest within two minutes.')
}
async function resume(requeueReview = false) {
    const r = await post('/api/setup/wizard/step4/resume', { requeue_review: requeueReview }, 'resume')
    if (r) notice.value = requeueReview ? t('c_setup.step4_scale_up.notice_resumed_requeue', 'Resumed with the review rows requeued.') : t('c_setup.step4_scale_up.notice_resumed', 'Resumed.')
}
async function rollback(shells) {
    const what = shells
        ? t('c_setup.step4_scale_up.rollback_confirm_shells', 'Roll back the INSTITUTIONS this run built: seats, acts, treasuries and the institution shells. Maps, districts, panels and geodata are untouched. The work-list returns to the start.')
        : t('c_setup.step4_scale_up.rollback_confirm_acts', 'Roll back the seats and the acts (elections, committees, departments, zero-balance treasuries). The shells stay.')
    if (!confirm(what + t('c_setup.step4_scale_up.rollback_confirm_suffix', '\n\nThe run must be halted or done. Continue?'))) return
    const r = await post('/api/setup/wizard/step4/rollback', { shells }, 'rollback')
    if (r) notice.value = t('c_setup.step4_scale_up.notice_rolled_back', { list: listText(Object.entries(r.deleted || {}).filter(([, v]) => v > 0).map(([k, v]) => `${k} ${localeFmt.number(v)}`)) })
}
// ── THE SIMULATE CHOICE (operator order 2026-09-19) ─────────────────────────
// Moved here from the end of Step 2: nothing in Step 3 or Step 4 reads it, so
// it is chosen at the lock. Sandbox worlds only. Three controls, stored by the
// lock and read by the Step 5 start:
//   simulate     does Step 5 (Simulate) open at all
//   dial         percent of each leaf population minted as people (default 0.1)
//   rosterFloor  where the dial leaves a place with too few people to contest
//                its election, mint the shortfall there; off = that place
//                goes to review
const isDevWorld  = computed(() => props.settings.game_mode === 'sandbox')
const simulate    = ref(!!props.settings.simulate_at_scale)
const dial        = ref(clampPct(props.settings.sim_sample_pct ?? DIAL_DEFAULT))
const rosterFloor = ref(props.settings.sim_roster_floor !== false)
const sliderPos   = computed(() => sliderFromPct(dial.value))
const dialOneIn   = computed(() => oneIn(dial.value))
function commitDial(e) {
    dial.value = clampPct(e.target.value)
    e.target.value = String(dial.value)   // the box shows the value that will be stored
}
function onSlide(e) { dial.value = pctFromSlider(e.target.value) }

async function lockAndContinue() {
    const body = isDevWorld.value
        ? { simulate_at_scale: simulate.value, sim_sample_pct: dial.value, sim_roster_floor: rosterFloor.value }
        : {}
    const r = await post('/api/setup/wizard/step4/complete', body, 'continue')
    if (r?.next) router.visit(r.next)
}

onMounted(() => {
    poll(); timer = setInterval(poll, POLL_MS)
    clock = setInterval(() => { nowTick.value = Date.now() }, 1000)
})
onBeforeUnmount(() => { if (timer) clearInterval(timer); if (clock) clearInterval(clock) })
</script>

<template>
    <div class="max-w-5xl mx-auto px-6 py-8 w-full">
        <Head :title="t('c_setup.step4_scale_up.heading', 'Scale Up Institutions')" />
        <SetupStepper :current="4" :completed="settings.setup_step_completed" :steps="settings.ladder" />

        <header class="mt-8 mb-6">
            <h1 class="text-3xl font-bold text-gov-fg mb-2">{{ t('c_setup.step4_scale_up.heading', 'Scale Up Institutions') }}</h1>
            <p class="text-gov-fg-strong leading-relaxed">
                {{ t('c_setup.step4_scale_up.intro', 'Every legislature receives its institutions. The shell set lands first in set-based batches: executive, court, election board, public square and halls, public treasury. Then one lane per legislature schedules its founding election and its races, and files the committees and departments as system acts. Halt, resume and roll back at any time. Continue locks the result.') }}
            </p>
        </header>

        <!-- Summary tiles -->
        <section class="grid grid-cols-2 md:grid-cols-5 gap-3 mb-6">
            <div class="bg-gov-surface border border-gov-border rounded-lg p-4">
                <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step4_scale_up.tile_legislatures', 'Legislatures') }}</div>
                <div class="text-gov-fg text-2xl font-semibold mt-1 tabular-nums">{{ n(summary.legislatures) }}</div>
            </div>
            <div class="bg-gov-surface border border-gov-border rounded-lg p-4">
                <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step4_scale_up.tile_founded', 'Founded') }}</div>
                <div class="text-gov-fg text-2xl font-semibold mt-1 tabular-nums">{{ n(ledger.units_done) }}</div>
                <div class="text-gov-fg-muted text-xs mt-1">{{ t('c_setup.step4_scale_up.in_review', { n: n(ledger.review) }) }}</div>
            </div>
            <div class="bg-gov-surface border border-gov-border rounded-lg p-4">
                <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step4_scale_up.tile_rate', 'Rate') }}</div>
                <div class="text-gov-fg text-2xl font-semibold mt-1 tabular-nums">{{ run?.rate_per_h != null ? n(run.rate_per_h) : noneWord() }}</div>
                <div class="text-gov-fg-muted text-xs mt-1">{{ run?.rate_per_h != null ? run.rate_label : t('c_setup.step4_scale_up.measuring', 'measuring') }}</div>
            </div>
            <div class="bg-gov-surface border border-gov-border rounded-lg p-4">
                <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step4_scale_up.tile_elapsed', 'Elapsed') }}</div>
                <div class="text-gov-fg text-2xl font-semibold mt-1 tabular-nums">{{ fmtSecs(run?.elapsed_s) }}</div>
                <div class="text-gov-fg-muted text-xs mt-1">{{ t('c_setup.step4_scale_up.eta', { eta: run?.eta_s != null ? fmtSecs(run.eta_s) : t('c_setup.step4_scale_up.eta_measuring', '— (measuring)') }) }}</div>
            </div>
            <div class="bg-gov-surface border border-gov-border rounded-lg p-4">
                <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step4_scale_up.tile_lanes', 'Lanes') }}</div>
                <div class="text-gov-fg text-2xl font-semibold mt-1 tabular-nums">{{ run ? `${run.lanes} / ${run.pool}` : noneWord() }}</div>
                <div class="text-gov-fg-muted text-xs mt-1">{{ t('c_setup.step4_scale_up.derived_from_host', 'derived from this host') }}</div>
            </div>
        </section>

        <!-- Run card: status, controls, overall stage bars, per-layer bars -->
        <section
            class="rounded-lg p-5 mb-6 border"
            :class="{
                'bg-status-info/15 border-status-info/50': runLive,
                'bg-status-warning/15 border-status-warning/50': runHalted,
                'bg-status-success/15 border-status-success/50': runDone,
                'bg-gov-surface border-gov-border': !run,
            }"
        >
            <div class="flex items-start justify-between gap-4 flex-wrap">
                <div>
                    <div class="text-gov-fg font-semibold">
                        <span v-if="!run">{{ t('c_setup.step4_scale_up.no_run', 'No Step 4 run yet') }}</span>
                        <span v-else>{{ t('c_setup.step4_scale_up.run_label', 'Run') }} {{ run.id.slice(0, 8) }} · {{ run.status }}<span v-if="run.phase && run.status === 'running'"> · {{ run.phase }}</span><span v-if="run.halt_requested && run.status !== 'halted'"> · {{ t('c_setup.step4_scale_up.halting', 'halting') }}</span></span>
                    </div>
                    <div class="text-gov-fg-muted text-sm mt-1" v-if="run">
                        <span v-if="!run.ledger_seeded">{{ t('c_setup.step4_scale_up.building_worklist', { seeded: n(seeded), total: n(totalLeg) }) }}</span>
                        <span v-else>
                            {{ t('c_setup.step4_scale_up.ledger_summary', { shells: n(ledger.shells_done), units: n(ledger.units_done), running: n((ledger.shells_running ?? 0) + (ledger.units_running ?? 0)), review: n(ledger.review) }) }}
                        </span>
                    </div>
                    <div class="text-gov-fg-muted text-xs mt-1" v-if="run?.baseline?.elapsed_seconds != null">
                        {{ t('c_setup.step4_scale_up.baseline', { elapsed: fmtSecs(run.baseline.elapsed_seconds), units: n(run.baseline.units_done), count: n(run.baseline.units_done), lanes: run.baseline.lanes }) }}
                    </div>
                    <div class="text-status-warning text-xs mt-1" v-if="data?.maps_running">{{ t('c_setup.step4_scale_up.maps_running', 'The district maps are still being drawn. Step 4 starts when the map run is done.') }}</div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button v-if="canStart" type="button" :disabled="busy !== '' || data?.maps_running || locked" @click="start"
                        class="bg-blue-600 hover:bg-blue-500 disabled:bg-gray-700 text-white px-4 py-2 rounded-md font-semibold text-sm">
                        {{ busy === 'start' ? t('c_setup.step4_scale_up.btn_starting', 'Starting…') : t('c_setup.step4_scale_up.btn_start', 'Start Scale Up') }}
                    </button>
                    <button v-if="runLive" type="button" :disabled="busy !== '' || run.halt_requested" @click="halt"
                        class="bg-amber-700 hover:bg-amber-600 disabled:bg-gray-700 text-white px-4 py-2 rounded-md font-semibold text-sm">
                        {{ busy === 'halt' ? t('c_setup.step4_scale_up.btn_halting', 'Halting…') : t('c_setup.step4_scale_up.btn_halt', 'Halt') }}
                    </button>
                    <button v-if="runHalted" type="button" :disabled="busy !== ''" @click="resume(false)"
                        class="bg-emerald-700 hover:bg-emerald-800 disabled:bg-gray-700 text-white px-4 py-2 rounded-md font-semibold text-sm">
                        {{ busy === 'resume' ? t('c_setup.step4_scale_up.btn_resuming', 'Resuming…') : t('c_setup.step4_scale_up.btn_resume', 'Resume') }}
                    </button>
                    <button v-if="(runHalted || runDone) && (ledger.review ?? 0) > 0" type="button" :disabled="busy !== ''" @click="resume(true)"
                        class="bg-emerald-800 hover:bg-emerald-700 disabled:bg-gray-700 text-white px-4 py-2 rounded-md font-semibold text-sm">
                        {{ t('c_setup.step4_scale_up.btn_requeue', 'Requeue review rows') }}
                    </button>
                    <button v-if="runHalted || runDone" type="button" :disabled="busy !== '' || locked" @click="rollback(false)"
                        class="bg-red-800 hover:bg-red-700 disabled:bg-gray-700 text-white px-4 py-2 rounded-md font-semibold text-sm">
                        {{ busy === 'rollback' ? t('c_setup.step4_scale_up.btn_rolling_back', 'Rolling back…') : t('c_setup.step4_scale_up.btn_rollback_acts', 'Roll back seats and acts') }}
                    </button>
                    <button v-if="runHalted || runDone" type="button" :disabled="busy !== '' || locked" @click="rollback(true)"
                        class="bg-red-900 hover:bg-red-800 disabled:bg-gray-700 text-white px-4 py-2 rounded-md font-semibold text-sm">
                        {{ t('c_setup.step4_scale_up.btn_rollback_institutions', 'Roll back institutions') }}
                    </button>
                </div>
            </div>

            <!-- Overall stage bars -->
            <div v-if="run" class="mt-5">
                <StageBars :stages="stages" :poll-ms="POLL_MS" />
            </div>

            <!-- Segmented per-layer bars (the Step 3 idiom) -->
            <div v-if="layers.length" class="mt-4 border-t border-gov-border-strong/50 pt-3">
                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 mb-2">
                    <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step4_scale_up.by_layer', 'By layer') }}</div>
                    <div class="flex flex-wrap items-center gap-3 text-[11px] text-gov-fg-muted">
                        <span class="flex items-center gap-1"><span class="inline-block w-2 h-2 rounded-sm bg-emerald-500"></span>{{ t('c_setup.step4_scale_up.legend_founded', 'Founded') }}</span>
                        <span class="flex items-center gap-1"><span class="inline-block w-2 h-2 rounded-sm bg-sky-500"></span>{{ t('c_setup.step4_scale_up.legend_shelled', 'Shelled') }}</span>
                        <span class="flex items-center gap-1"><span class="inline-block w-2 h-2 rounded-sm bg-amber-500"></span>{{ t('c_setup.step4_scale_up.legend_review', 'To review') }}</span>
                    </div>
                </div>
                <div class="space-y-2">
                    <div v-for="l in layers" :key="l.key">
                        <div class="flex justify-between text-xs mb-0.5"
                             :class="l.status === 'done' ? 'text-gov-fg-muted' : 'text-gov-fg-muted'">
                            <span>
                                <span v-if="l.status === 'done'" class="text-emerald-500 me-1">✓</span>
                                <span v-else-if="l.status === 'running'" class="inline-block w-1.5 h-1.5 rounded-full bg-blue-400 animate-pulse me-1"></span>
                                {{ levelName(t, l.adm_level) }}
                                <span v-if="l.review" class="text-status-warning ms-1">· {{ t('c_setup.step4_scale_up.n_review', { n: n(l.review) }) }}</span>
                            </span>
                            <span class="tabular-nums">{{ layerHeadline(l) }}</span>
                        </div>
                        <div class="h-1.5 bg-gov-border rounded overflow-hidden flex" :title="layerTitle(l)">
                            <div class="h-full bg-emerald-500 transition-all duration-700" :style="{ width: pct(l.seated, l.work) + '%' }"></div>
                            <div class="h-full bg-sky-500 transition-all duration-700"     :style="{ width: pct(l.shelled, l.work) + '%' }"></div>
                            <div class="h-full bg-amber-500 transition-all duration-700"   :style="{ width: pct(l.review, l.work) + '%' }"></div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <div v-if="error" class="bg-status-danger/15 border border-status-danger rounded p-4 text-sm text-[var(--status-danger-fg)] mb-6">{{ error }}</div>
        <div v-if="notice" class="bg-gov-border/60 border border-gov-border-strong rounded p-3 text-sm text-gov-fg-strong mb-6">{{ notice }}</div>

        <!-- Lane strip: grouped, breadcrumbed, warn-coloured -->
        <section v-if="lanes.length" class="bg-gov-surface border border-gov-border rounded-lg p-5 mb-6">
            <h2 class="text-gov-fg font-semibold mb-3">{{ t('c_setup.step4_scale_up.lanes_heading', 'Lanes') }}
                <span class="text-gov-fg-muted font-normal text-sm">{{ t('c_setup.step4_scale_up.lanes_sub', { live: lanes.length, pool: run?.pool ?? noneWord() }) }}</span>
            </h2>
            <div class="space-y-3">
                <div v-for="grp in laneSections" :key="grp.key">
                    <div class="text-gov-fg-muted text-[11px] uppercase tracking-wide mb-1">{{ grp.title }} <span class="text-gov-fg-subtle">({{ grp.list.length }})</span></div>
                    <ul class="space-y-1.5">
                        <li v-for="w in grp.list" :key="w.id"
                            class="text-xs bg-gov-border/60 rounded px-2.5 py-2"
                            :class="{ 'ring-1 ring-amber-700/60': laneLevel(w) === 'amber', 'ring-1 ring-red-700/70': laneLevel(w) === 'red' }">
                            <div class="flex items-center justify-between gap-3">
                                <span class="flex items-center gap-2 min-w-0">
                                    <span class="w-1.5 h-1.5 rounded-full shrink-0"
                                          :class="w.claim_type ? [laneTone[laneLevel(w)].dot, 'animate-pulse'] : 'bg-gray-600'" aria-hidden="true"></span>
                                    <!-- Unit lane: the legislature it is founding, linked, with its layer -->
                                    <span v-if="w.claim_type === 'unit' && w.leg_name" class="truncate min-w-0" :class="laneTone[laneLevel(w)].label">
                                        <a :href="`/legislatures/${w.leg_slug || ''}`" target="_blank" class="font-medium underline-offset-2 hover:underline">{{ w.leg_name }}</a>
                                        <span v-if="w.adm_level != null" class="text-gov-fg-muted ms-1">{{ admLabel(w.adm_level) }}</span>
                                        <span class="text-gov-fg-muted"> · {{ t('c_setup.step4_scale_up.founding', 'founding') }}</span>
                                    </span>
                                    <!-- Shell lane: the batch -->
                                    <span v-else-if="w.claim_type === 'shell_batch'" class="font-medium truncate" :class="laneTone[laneLevel(w)].label">
                                        {{ t('c_setup.step4_scale_up.shell_batch', 'Shell batch') }}<span v-if="shellCount(w)" class="text-gov-fg-muted"> {{ t('c_setup.step4_scale_up.shell_places', { count: shellCount(w) }) }}</span>
                                    </span>
                                    <span v-else class="text-gov-fg-muted italic">{{ t('c_setup.step4_scale_up.between_claims', 'between claims') }}</span>
                                </span>
                                <span class="flex items-center gap-2 tabular-nums shrink-0" :class="laneTone[laneLevel(w)].clock">
                                    <span v-if="w.claim_type">{{ fmtSecs(laneSecs(w)) }} {{ t('c_setup.step4_scale_up.on_claim', 'on claim') }}<span v-if="laneLevel(w) !== 'normal'"> ({{ laneLevel(w) }})</span></span>
                                    <span class="text-gov-fg-subtle">· {{ t('c_setup.step4_scale_up.n_done', { n: n(w.claims_done) }) }}</span>
                                    <span class="font-mono text-gov-fg-subtle">{{ w.id }}</span>
                                </span>
                            </div>
                            <div class="h-1 bg-gov-surface rounded overflow-hidden mt-1.5">
                                <div v-if="w.claim_type" class="h-full w-1/4 rounded animate-pulse" :class="laneTone[laneLevel(w)].pulse"></div>
                                <div v-else class="h-full w-0"></div>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </section>

        <!-- Timing: where the time goes, across all lanes -->
        <section v-if="SHOW_TIMINGS && timings.length" class="bg-gov-surface border border-gov-border rounded-lg p-5 mb-6">
            <h2 class="text-gov-fg font-semibold mb-1">{{ t('c_setup.step4_scale_up.timing_heading', 'Timing') }}
                <span class="text-gov-fg-muted font-normal text-sm">{{ t('c_setup.step4_scale_up.timing_sub', 'where the time goes · avg per part, total across all lanes') }}</span>
            </h2>
            <p class="text-gov-fg-muted text-xs mb-3" v-html="t('c_setup.step4_scale_up.timing_note', 'The bar is each part\'s share of total lane-seconds. Watch <span class=&quot;text-status-warning&quot;>Between claims</span>: a lane that sits idle is a lane not working.')"></p>
            <div class="space-y-1 text-xs">
                <div v-for="tm in timings" :key="tm.part" class="flex items-center gap-3">
                    <span class="w-52 shrink-0 truncate" :class="timingTone(tm.part)">{{ timingLabel(tm.part) }}</span>
                    <span class="w-20 text-end tabular-nums text-gov-fg-strong">{{ t('c_setup.step4_scale_up.ms_value', '{n} ms', { named: { n: tm.avg_ms } }) }}</span>
                    <span class="w-24 text-end tabular-nums text-gov-fg-muted hidden md:inline">{{ t('c_setup.step4_scale_up.max_ms', 'max {n} ms', { named: { n: tm.max_ms } }) }}</span>
                    <span class="w-20 text-end tabular-nums text-gov-fg-muted hidden md:inline">{{ n(tm.count) }}×</span>
                    <div class="flex-1 h-2 bg-gov-border rounded overflow-hidden">
                        <div class="h-full transition-all duration-700" :class="timingBar(tm.part)" :style="{ width: pct(tm.total_s, timingMax) + '%' }"></div>
                    </div>
                    <span class="w-16 text-end tabular-nums text-gov-fg-muted">{{ n(tm.total_s) }}s</span>
                </div>
            </div>
        </section>

        <!-- Review drilldown -->
        <section v-if="review.length" class="bg-status-warning/15 border border-status-warning/40 rounded-lg p-5 mb-6">
            <h2 class="text-[var(--status-warning-fg)] font-semibold mb-3">{{ t('c_setup.step4_scale_up.review_heading', 'To review') }} <span class="text-status-warning/70 font-normal text-sm">{{ t('c_setup.step4_scale_up.review_sub', { n: n(ledger.review) }) }}</span></h2>
            <div class="space-y-1 text-xs">
                <div v-for="r in review" :key="r.legislature_id" class="flex gap-3 text-gov-fg-strong">
                    <a :href="`/legislatures/${r.slug || r.legislature_id}`" target="_blank" class="text-status-info hover:underline shrink-0">{{ r.name }} <span class="text-gov-fg-muted">{{ admLabel(r.adm_level) }}</span></a>
                    <span class="text-gov-fg-muted truncate">{{ r.reason }}</span>
                </div>
            </div>
        </section>

        <!-- The simulate choice: stored by the lock, read by the Step 5 start (sandbox worlds only) -->
        <section v-if="isDevWorld" class="bg-violet-900/10 border border-violet-900/40 rounded-lg p-5 mb-6">
            <h2 class="text-violet-200 font-semibold mb-1">{{ t('c_setup.step4_scale_up.sim_heading', 'Simulation') }}</h2>
            <p class="text-gov-fg-muted text-xs mb-3">{{ t('c_setup.step4_scale_up.sim_intro', 'Sandbox world only. The lock stores these choices. Step 5 (Simulate) opens when the box is checked.') }}</p>

            <label class="flex items-center gap-2 text-sm text-violet-200 select-none cursor-pointer">
                <input type="checkbox" v-model="simulate" class="accent-violet-500" />
                {{ t('c_setup.step2_map_data.dev_simulate', 'Dev: simulate the data at scale after the build (sandbox world only)') }}
            </label>

            <div v-if="simulate" class="mt-4 space-y-4">
                <div>
                    <label for="sim-dial" class="block text-sm text-gov-fg-strong mb-1.5">{{ t('c_setup.step4_scale_up.sim_dial_label', 'Population to simulate') }}</label>
                    <div class="flex items-center gap-3">
                        <input id="sim-dial" type="number" min="0" max="100" step="0.01" inputmode="decimal"
                               :value="dial" @change="commitDial"
                               class="w-28 bg-gov-border border border-gov-border-strong rounded px-3 py-1.5 text-sm text-gov-fg tabular-nums focus:outline-none focus:border-violet-500" />
                        <span class="text-gov-fg-strong text-sm">%</span>
                        <input type="range" min="0" :max="SLIDER_STEPS" step="1" :value="sliderPos" @input="onSlide"
                               :aria-label="t('c_setup.step4_scale_up.sim_dial_slider_aria', 'Population to simulate, sliding scale')"
                               class="flex-1 min-w-0 accent-violet-500" />
                    </div>
                    <p class="text-gov-fg-muted text-xs mt-1.5">
                        <span v-if="dialOneIn">{{ t('c_setup.step4_scale_up.sim_dial_one_in', { n: n(dialOneIn) }) }}</span>
                        <span v-else>{{ t('c_setup.step4_scale_up.sim_dial_zero', 'No sample. Each place mints only the people its elections need.') }}</span>
                        {{ t('c_setup.step4_scale_up.sim_dial_cap', { cap: n(settings.sim_leaf_cap) }) }}
                    </p>
                    <p v-if="dial >= 1" class="text-status-warning text-xs mt-1">{{ t('c_setup.step4_scale_up.sim_dial_high', 'A high dial mints many more people and rows. Check the free disk before you lock.') }}</p>
                </div>

                <label class="flex items-start gap-2 text-sm text-gov-fg-strong select-none cursor-pointer">
                    <input type="checkbox" v-model="rosterFloor" class="accent-violet-500 mt-0.5" />
                    <span>
                        {{ t('c_setup.step4_scale_up.sim_floor_label', 'Override the dial where it leaves a place with too few people to simulate') }}
                        <span class="block text-gov-fg-muted text-xs mt-0.5">{{ t('c_setup.step4_scale_up.sim_floor_help', 'Checked: that place mints the people its election needs, never more than its real population. Not checked: that place goes to review.') }}</span>
                        <span class="block text-gov-fg-muted text-xs mt-0.5">{{ t('c_setup.step4_scale_up.sim_ceiling_note', 'A place with zero population mints nobody. A place with fewer residents than its election needs closes with no election. Step 5 counts both.') }}</span>
                    </span>
                </label>
            </div>
        </section>

        <div class="flex justify-between pt-4 border-t border-gov-border mt-4">
            <a href="/setup/step/3" class="text-gov-fg-muted hover:text-gov-fg-strong text-sm px-2 py-2">{{ t('c_setup.step4_scale_up.back', '← Back') }}</a>
            <button
                type="button"
                :disabled="busy !== '' || (!runDone && !locked)"
                @click="lockAndContinue"
                class="bg-emerald-700 hover:bg-emerald-800 disabled:bg-gray-700 text-white px-5 py-2 rounded-md font-semibold transition-colors"
                :title="runDone || locked ? t('c_setup.step4_scale_up.continue_title_ready', 'Lock the scaled world and continue') : t('c_setup.step4_scale_up.continue_title_wait', 'Continue opens when the run is done')"
            >
                {{ busy === 'continue' ? t('c_setup.step4_scale_up.btn_locking', 'Locking…') : (locked ? t('c_setup.step4_scale_up.btn_continue', 'Continue →') : t('c_setup.step4_scale_up.btn_lock_continue', 'Lock and Continue →')) }}
            </button>
        </div>
    </div>
</template>
