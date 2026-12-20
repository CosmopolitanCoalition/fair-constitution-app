<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
// GeodataPullPanel — the pull-engine run dashboard (GEODATA_PULL_ENGINE_PLAN.md §5).
//
// Self-contained: polls /api/setup/wizard/step2/pull-progress every 2 s while
// mounted (the Step-3 autoscale contract — the poll is ALWAYS armed, so a run
// started or resumed elsewhere appears within a poll). Renders the phase
// pipeline, per-kind progress bars, the per-worker claim strip (one line per
// lease — what every worker holds at this instant), the review census, and
// halt/resume controls. Renders nothing until a run exists.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { csrfFetch } from '@/lib/csrf'
import LaneStrip from '@/Components/Geodata/LaneStrip.vue'

const { t } = useI18n()

// Phase display name, translated at the point of use. The English defaults
// live in the GROUPS list below.
function phaseLabel(p) {
    return t(`c_shell_components.geodata_pull_panel.phase_${p.key}`, p.label)
}
// Per-level census name. Keys 1-6 only; other levels show no name.
function levelName(n) {
    return LEVEL_NAMES[n] ? t(`c_shell_components.geodata_pull_panel.level_${n}`, LEVEL_NAMES[n]) : ''
}

// `scan-state` carries the acceptance-scan detectors to whoever renders them.
// This panel no longer does: they belong beside their findings in Review &
// Accept, not among the ingestion lanes. See ScanDetectorBars.vue.
const emit = defineEmits(['run-state', 'scan-state'])

const data       = ref(null)   // { run, layers, workers, review }
const error      = ref('')
const actionBusy = ref(false)
const nowTick    = ref(Date.now())
let pollTimer  = null
let clockTimer = null

const run     = computed(() => data.value?.run ?? null)
const layers  = computed(() => data.value?.layers ?? [])
const workers = computed(() => data.value?.workers ?? [])
const review  = computed(() => data.value?.review ?? [])
const active  = computed(() => run.value && ['running', 'halted'].includes(run.value.status))

// In-flight items enriched with their live per-feature progress (metrics.live
// — real counts from the importer's bar hooks, the legacy stacked-bar detail).
// Sorted LONGEST-RUNNING FIRST (operator ask 2026-08-02): rows keep their
// place for their whole life — new claims append at the bottom, so the list
// never reshuffles under the eye.
const inflight = computed(() => (data.value?.inflight ?? []).map(it => {
    let live = null
    try {
        const m = typeof it.metrics === 'string' ? JSON.parse(it.metrics) : it.metrics
        live = m?.live ?? null
    } catch { /* not yet written */ }
    return { ...it, live }
}).sort((a, b) => (a.started_at < b.started_at ? -1 : a.started_at > b.started_at ? 1 : (a.id < b.id ? -1 : 1))))
const idleWorkers = computed(() => Math.max(0, workers.value.length - inflight.value.length))

// Overall planet progress — loaded jurisdictions vs the metadata census.
const world = computed(() => data.value?.world ?? null)
const worldPct = computed(() => {
    if (!world.value?.expected) return 0
    return Math.min(100, Math.round(world.value.loaded / world.value.expected * 100))
})

// Per-level population census — the legacy by-level counts, reborn.
const levels = computed(() => data.value?.levels ?? [])
const LEVEL_NAMES = { 1: 'Countries', 2: 'States/Provinces', 3: 'Counties',
                      4: 'Localities', 5: 'Sub-localities', 6: 'Neighborhoods' }

// Resolve-phase live signal: parent chains built vs total ADM2+ rows —
// the unparented count drains as each set-based strategy pass commits.
const resolve = computed(() => data.value?.resolve ?? null)
// The six scan detectors run Laravel-side in Horizon, so they never appear
// in the worker strips (those are Python ETL leases). Without these chips
// the scan reads as one opaque lane when it is actually running 5-6 wide.
const scan = computed(() => data.value?.scan ?? null)
const files = computed(() => data.value?.files ?? null)
// THE WORLD BUILD (Step 2 relay, 2026-09-08): apportionment / borders /
// founding maps / legislature headers are dispatched at geodata completion
// (GeodataPumpCommand::completeRun), so they run at THIS step. Surface the
// same report the Step 3 panel shows, here where the work now happens.
const worldBuild = computed(() => data.value?.world_build ?? null)
const resolvePct = computed(() => {
    if (!resolve.value?.total) return 0
    return Math.min(100, Math.round(
        (resolve.value.total - resolve.value.unparented) / resolve.value.total * 100))
})

function itemLabel(it) {
    const iso = it.iso_code ? ` · ${it.iso_code}` : ''
    const lvl = it.adm_level !== null && it.adm_level !== undefined ? ` L${it.adm_level}` : ''
    const kind = {
        boundary_iso: t('c_shell_components.geodata_pull_panel.kind_boundaries', 'boundaries'),
        raster_iso: t('c_shell_components.geodata_pull_panel.kind_rasters', 'rasters'),
        attribution_pair: t('c_shell_components.geodata_pull_panel.kind_attribution', 'attribution'),
    }[it.kind] ?? it.kind
    return kind + iso + lvl
}

// Honest per-item ETA from the live bar: elapsed × remaining/done. Shown
// only once a real rate exists (>=2% done), so it never fabricates.
function itemEta(it) {
    if (!it.live || !it.live.total || !it.live.current) return ''
    const frac = it.live.current / it.live.total
    if (frac < 0.02 || frac >= 1) return ''
    const elapsedMs = nowTick.value - new Date(it.started_at + 'Z').getTime()
    if (elapsedMs <= 0) return ''
    const remainMs = elapsedMs * (1 - frac) / frac
    const m = Math.round(remainMs / 60000)
    if (m < 1) return t('c_shell_components.geodata_pull_panel.eta_lt1', '· <1m left')
    if (m < 90) return t('c_shell_components.geodata_pull_panel.eta_min', { m })
    return t('c_shell_components.geodata_pull_panel.eta_hr', { h: Math.round(m / 60) })
}

// The breadcrumb models the TRUE dependency shape, not the phase pointer's
// flat walk (operator, 2026-08-03; combined-bubble form same day). The two
// ingest fan-outs run overlapped and share one bubble; the two derivation
// steps share the next:
//
//   Enumerate => [Boundaries + Rasters] => [Resolve + Attribution] => Finalize => Scan
//
// Each group is ONE bubble; phases inside it carry their own check/elapsed.
const GROUPS = [
    [ { key: 'enumerating', kind: 'manifest',         label: 'Enumerate' } ],
    [ { key: 'boundaries',  kind: 'boundary_iso',     label: 'Boundaries' },
      { key: 'rasters',     kind: 'raster_iso',       label: 'Rasters' } ],
    [ { key: 'resolving',   kind: 'resolve_global',   label: 'Resolve' },
      { key: 'attribution', kind: 'attribution_pair', label: 'Attribution' } ],
    [ { key: 'finalizing',  kind: 'finalize_global',  label: 'Finalize' } ],
    [ { key: 'scanning',    kind: 'acceptance_scan',  label: 'Scan' } ],
]

// Flat phase list in pipeline order (the per-kind bars iterate this).
const ALL_PHASES = GROUPS.flat()

// WHICH BARS EARN THEIR ROW (operator, 2026-08-03 — "bring back the bars
// you took away, you took away the wrong ones"). I had dropped Boundaries
// and Rasters, which carry real counts (232/232, 229/229), and kept the
// single-item barriers that only ever read 0/1 or 1/1 and say nothing.
//
// The rule is now the count itself: a bar appears when its family holds
// more than one item. Barriers stay hidden until they fan out — Resolve is
// 0/1 as a coordinator but 232 per-country children once it does, and that
// is the bar worth showing, so each phase prefers the FAMILY MEMBER WITH
// THE MOST ITEMS.
// THE DENOMINATOR IS THE WORK UNIT KNOWN IN ADVANCE (operator, 2026-08-03:
// "this will give a definitive sense of where we are"). Not the biggest
// family member — that made attribution's denominator CLIMB as pairs
// enumerated their slices (716 -> 1,872 and rising), which reads as the
// finish line running away.
//
//   Boundaries  → ISO x ADM FILES from the manifest (714), not 232 countries
//   Rasters     → raster_iso (229)
//   Resolve     → resolve_range, the per-country children enumerated up front
//   Attribution → attribution_pair (716), fixed at enumeration
//
// Slices are progress WITHIN a unit, so they belong nested under their
// parent, never in the denominator.
const DENOM_KIND = {
    boundary_iso:     'boundary_iso',      // overridden by `files` below
    raster_iso:       'raster_iso',
    resolve_global:   'resolve_range',
    attribution_pair: 'attribution_pair',
}

// Every kind that belongs under a phase's bar, for grouping the live strips.
const FAMILY_KINDS = {
    manifest:         ['manifest'],
    boundary_iso:     ['boundary_iso', 'boundary_range'],
    raster_iso:       ['raster_iso', 'raster_range'],
    resolve_global:   ['resolve_global', 'resolve_range'],
    attribution_pair: ['attribution_pair', 'attribution_decompose', 'attribution_range'],
    finalize_global:  ['finalize_global'],
    acceptance_scan:  ['acceptance_scan'],
}

// Each phase bar carries the LANES WORKING UNDER IT, indented (operator,
// 2026-08-03: "I want the lanes grouped under their assignment"). One flat
// WORKERS list meant a boundary country and a raster tile-load sat adjacent
// with nothing tying either to the bar it was advancing.
// Lanes nest two deep: a coordinator (the pair/parent) owns the slices of
// its own (iso, level), so they render as its children rather than as ten
// sibling strips with no visible relationship (operator: "perform an indent
// with the parent/meta and slices to keep them organized").
function groupLanes(lanes) {
    const parents = new Map()
    const loose = []
    for (const it of lanes) {
        if (!it.kind.endsWith('_range') && !it.kind.endsWith('_decompose')) {
            parents.set(`${it.iso_code}|${it.adm_level}`, { lane: it, kids: [] })
        }
    }
    for (const it of lanes) {
        if (it.kind.endsWith('_range') || it.kind.endsWith('_decompose')) {
            const p = parents.get(`${it.iso_code}|${it.adm_level}`)
            if (p) p.kids.push(it)
            else loose.push({ lane: it, kids: [] })
        }
    }
    return [...parents.values(), ...loose]
}

const BAR_ROWS = computed(() => {
    const rows = []
    for (const p of ALL_PHASES) {
        // Denominator: the work unit known in advance (see DENOM_KIND).
        let layer = layerByKind.value[DENOM_KIND[p.kind] ?? p.kind] ?? null
        if (p.kind === 'boundary_iso' && files.value?.total) {
            layer = {
                total: files.value.total,
                open:  Math.max(0, files.value.total - files.value.loaded),
                review: layerByKind.value.boundary_iso?.review ?? 0,
                failed: layerByKind.value.boundary_iso?.failed ?? 0,
            }
        }
        const mine = inflight.value.filter(
            it => (FAMILY_KINDS[p.kind] ?? [p.kind]).includes(it.kind))
        // A bar earns its row when it has real counts OR when lanes are
        // visibly working it — a barrier with a live worker under it is
        // worth showing precisely because it is running.
        if ((layer && Number(layer.total) > 1) || mine.length) {
            rows.push({ phase: p, layer, lanes: groupLanes(mine) })
        }
    }
    return rows
})

// Anything the grouping missed still gets shown — never silently drop a
// working lane because its kind is not in the family map.
const UNGROUPED = computed(() => {
    const inRows = new Set(BAR_ROWS.value.flatMap(
        r => r.lanes.flatMap(g => [g.lane.id, ...g.kids.map(k => k.id)])))
    return inflight.value.filter(it => !inRows.has(it.id))
})

// Population-by-level TOTAL (operator: the "Jurisdictions loaded" bar is
// redundant with this table, which fills in as rows load — so the count
// belongs as the table's own footer, not a separate bar).
const levelTotals = computed(() => levels.value.reduce((a, l) => ({
    rows:     a.rows     + Number(l.rows || 0),
    with_pop: a.with_pop + Number(l.with_pop || 0),
    pop_sum:  a.pop_sum  + Number(l.pop_sum || 0),
}), { rows: 0, with_pop: 0, pop_sum: 0 }))

// THE ONE FIGURE THAT ROLLS UP (operator, 2026-08-04). Population is
// attributed to each ADM level INDEPENDENTLY from the raster, so every level
// already holds the whole planet — summing the column reported ~32 billion,
// i.e. humanity counted once per level. Earth is the sum of its countries, so
// the shallowest level present (L1 in a full import) IS the Earth total.
// Deriving it rather than hard-coding "level 1" keeps a scoped import that
// starts deeper than countries honest about its own root.
const rollupLevel = computed(() => (levels.value.length === 0
    ? 1
    : Math.min(...levels.value.map(l => Number(l.adm_level)))))

const earthPopulation = computed(() => {
    const root = levels.value.find(l => Number(l.adm_level) === rollupLevel.value)

    return Number(root?.pop_sum || 0)
})

// A bubble is current if any of its phases is, done only when all are.
function groupState(group) {
    // A held group outranks every other state — it is where the run is
    // WAITING on the operator, and it must never read as done (the bug that
    // let "Boundaries ✓" show while Canada was still in review).
    if (groupHeld(group)) return 'held'
    const states = group.map(p => chipState(p))
    if (states.includes('current')) return 'current'
    if (states.every(s => s === 'done')) return 'done'
    return 'pending'
}

// True when this bubble contains the phase the run is holding on for operator
// review — drives the amber "review" styling on the breadcrumb.
function groupHeld(group) {
    // review_hold.group is 'ingest' (boundaries+rasters) or 'derive'
    // (resolving+attribution) — map it to the breadcrumb bubble it belongs to.
    const held = run.value?.review_hold?.group
    if (!held) return false
    const phases = group.map(p => p.key)
    if (held === 'ingest') return phases.includes('boundaries') || phases.includes('rasters')
    if (held === 'derive') return phases.includes('resolving') || phases.includes('attribution')
    return false
}

// HONEST CLOCK under a review hold (operator, 2026-08-06: the run timer kept
// climbing through a 5-hour "awaiting operator" hold and read as progress —
// "that hides reality"). While the run waits on the operator, no work is
// happening: every ticking work-timer freezes at the hold's start, and the
// banner ticks a separate "waiting on you" clock instead.
const holdSinceMs = computed(() => {
    const s = run.value?.review_hold?.since
    return s ? new Date(s).getTime() : null
})
// The clock work-timers tick against: real time normally, frozen at the
// hold's start while the operator holds the run.
const workNow = computed(() => holdSinceMs.value ?? nowTick.value)

// ONE timer per bubble, at its end (operator, 2026-08-03): earliest member
// start → latest member finish; ticking while any member is unfinished.
function groupElapsed(group) {
    const stamps = group
        .map(p => run.value?.phase_timestamps?.[p.key])
        .filter(t => t?.started_at)
    if (!stamps.length) return ''
    const start = Math.min(...stamps.map(t => new Date(t.started_at).getTime()))
    const open = stamps.some(t => !t.finished_at)
        || stamps.length < group.length && groupState(group) !== 'done'
    const end = open ? Math.max(start, workNow.value)
        : Math.max(...stamps.map(t => new Date(t.finished_at).getTime()))
    const s = Math.max(0, Math.floor((end - start) / 1000))
    if (s < 60) return `${s}s`
    if (s < 3600) return `${Math.floor(s / 60)}m ${s % 60}s`
    return `${Math.floor(s / 3600)}h ${Math.floor((s % 3600) / 60)}m`
}

const layerByKind = computed(() => {
    const m = {}
    for (const l of layers.value) m[l.kind] = l
    return m
})

// Chip state from ITEM COUNTS first, phase timestamps second — the pointer
// alone lies under the overlap (rasters finish while the pointer still says
// boundaries; the old index-ordered chips showed them pending regardless).
// A kind with items actively RUNNING is current even before any completes —
// without that, rasters sat unbolded through the whole overlap while lanes
// were visibly loading tiles (operator-caught, twice).
function chipState(p) {
    const r = run.value
    if (!r) return 'pending'
    if (r.phase === 'done') return 'done'
    const t = r.phase_timestamps?.[p.key]
    const l = layerByKind.value[p.kind]
    if (t?.finished_at || (l && l.total > 0 && l.open === 0)) return 'done'
    if (r.phase === p.key || t?.started_at
        || (l && l.total > 0 && (Number(l.running) > 0 || l.open < l.total))) return 'current'
    return 'pending'
}

// Elapsed readouts tick locally between polls (nowTick refreshes each second).
function elapsedSince(iso) {
    if (!iso) return ''
    const s = Math.max(0, Math.floor((nowTick.value - new Date(iso).getTime()) / 1000))
    if (s < 60) return `${s}s`
    if (s < 3600) return `${Math.floor(s / 60)}m ${s % 60}s`
    return `${Math.floor(s / 3600)}h ${Math.floor((s % 3600) / 60)}m`
}

function phaseElapsed(key) {
    const t = run.value?.phase_timestamps?.[key]
    if (!t?.started_at) return ''
    if (t.finished_at) {
        const s = Math.max(0, Math.floor((new Date(t.finished_at) - new Date(t.started_at)) / 1000))
        return s < 60 ? `${s}s` : `${Math.floor(s / 60)}m`
    }
    // Open phase: tick against the honest clock (frozen during a hold).
    const s = Math.max(0, Math.floor((workNow.value - new Date(t.started_at).getTime()) / 1000))
    if (s < 60) return `${s}s`
    if (s < 3600) return `${Math.floor(s / 60)}m ${s % 60}s`
    return `${Math.floor(s / 3600)}h ${Math.floor((s % 3600) / 60)}m`
}

function pct(l) {
    if (!l || !l.total) return 0
    return Math.round(((l.total - l.open) / l.total) * 100)
}

async function fetchProgress() {
    try {
        const res = await fetch('/api/setup/wizard/step2/pull-progress', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        })
        if (!res.ok) { error.value = t('c_shell_components.geodata_pull_panel.err_progress', 'Could not load pull-engine progress (HTTP {status}).', { named: { status: res.status } }); return }
        error.value = ''
        data.value = await res.json()
        // Let the parent react (e.g. hide the legacy bars panel while a pull
        // run is live — the two surfaces would otherwise fight for attention).
        emit('run-state', data.value?.run ?? null)
        emit('scan-state', data.value?.scan ?? null)
    } catch (e) {
        error.value = String(e)
    }
}

async function setAutoScan(v) {
    try {
        const res = await csrfFetch('/api/setup/wizard/step2/pull-option', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ auto_scan: !!v }),
        })
        if (!res.ok) {
            const d = await res.json().catch(() => ({}))
            error.value = d.error || t('c_shell_components.geodata_pull_panel.err_scan_option', 'Scan option change failed (HTTP {status}).', { named: { status: res.status } })
        }
        await fetchProgress()
    } catch (e) {
        error.value = String(e)
    }
}

async function control(action, group = null) {
    actionBusy.value = true
    try {
        const res = await csrfFetch('/api/setup/wizard/step2/pull-control', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(group ? { action, group } : { action }),
        })
        if (!res.ok) {
            const d = await res.json().catch(() => ({}))
            error.value = d.error || t('c_shell_components.geodata_pull_panel.err_control', "Control '{action}' failed (HTTP {status}).", { named: { action, status: res.status } })
        }
        await fetchProgress()
    } finally {
        actionBusy.value = false
    }
}

defineExpose({ fetchProgress })

onMounted(() => {
    fetchProgress()
    pollTimer  = setInterval(fetchProgress, 2000)
    clockTimer = setInterval(() => { nowTick.value = Date.now() }, 1000)
})
onBeforeUnmount(() => {
    if (pollTimer)  clearInterval(pollTimer)
    if (clockTimer) clearInterval(clockTimer)
})
</script>

<template>
    <section v-if="run" class="bg-gray-900 border border-gray-800 rounded-lg p-6 mb-6">
        <div class="flex items-center justify-between mb-4">
            <div class="flex items-center gap-3">
                <h2 class="text-white font-semibold">{{ t('c_shell_components.geodata_pull_panel.heading', '2. GeoData Ingestion') }}</h2>
                <span
                    class="text-xs px-2 py-0.5 rounded-full font-medium"
                    :class="{
                        'bg-emerald-900/60 text-emerald-300': run.status === 'running',
                        'bg-amber-900/60 text-amber-300':     run.status === 'halted' || run.paused,
                        'bg-sky-900/60 text-sky-300':         run.status === 'done',
                        'bg-red-900/60 text-red-300':         run.status === 'failed',
                    }"
                >
                    {{ run.paused ? t('c_shell_components.geodata_pull_panel.paused_pg', 'paused (pg recovery)') : run.status }}
                </span>
            </div>
            <div class="flex gap-2 items-center">
                <!-- Optional scan (operator ruling 2026-08-29): checked = the
                     acceptance scan runs automatically after finalize;
                     unchecked = the run completes without it and the button
                     below runs it on demand. Flippable while the run lives. -->
                <label
                    v-if="active"
                    class="flex items-center gap-1.5 text-xs text-gray-300 select-none cursor-pointer"
                    :title="t('c_shell_components.geodata_pull_panel.scan_toggle_title', 'When unchecked, the run finishes at finalize and the scan becomes an on-demand button.')"
                >
                    <input
                        type="checkbox" class="accent-sky-500"
                        :checked="run.auto_scan !== false"
                        :disabled="actionBusy"
                        @change="setAutoScan($event.target.checked)"
                    >
                    {{ t('c_shell_components.geodata_pull_panel.scan_after_finalize', 'Scan after finalize') }}
                </label>
                <button
                    v-if="run.status === 'running' && !run.halt_requested"
                    type="button" :disabled="actionBusy" @click="control('halt')"
                    class="text-xs px-3 py-1.5 rounded border border-amber-700 text-amber-300 hover:bg-amber-900/40 disabled:opacity-50"
                >
                    {{ t('c_shell_components.geodata_pull_panel.halt', 'Halt (workers stop at next claim)') }}
                </button>
                <button
                    v-if="run.status === 'halted' || run.halt_requested"
                    type="button" :disabled="actionBusy" @click="control('resume')"
                    class="text-xs px-3 py-1.5 rounded border border-emerald-700 text-emerald-300 hover:bg-emerald-900/40 disabled:opacity-50"
                >
                    {{ t('c_shell_components.geodata_pull_panel.resume', 'Resume') }}
                </button>
                <!-- Re-run the acceptance scan in place (operator, 2026-08-05):
                     field-test detector fixes against the loaded planet without
                     a full ingestion. Acceptance stays available throughout. -->
                <button
                    v-if="run.status === 'done'"
                    type="button" :disabled="actionBusy" @click="control('rescan')"
                    class="text-xs px-3 py-1.5 rounded border border-sky-700 text-sky-300 hover:bg-sky-900/40 disabled:opacity-50"
                >
                    {{ run.scan_skipped ? t('c_shell_components.geodata_pull_panel.run_scan', 'Run scan') : t('c_shell_components.geodata_pull_panel.rerun_scan', 'Re-run scan') }}
                </button>
            </div>
        </div>

        <p v-if="error" class="text-red-400 text-xs mb-3">{{ error }}</p>
        <p v-if="run.last_error" class="text-amber-400/80 text-xs mb-3">{{ run.last_error }}</p>

        <!-- NEEDS-OPERATOR review hold. A GROUP's one automatic half-lane retry
             could not clear its review residue, so the run holds between the two
             groups rather than crossing into the next one. The operator decides:
             Retry runs another isolated half-lane pass; Continue accepts the
             residue and lets the next group begin. -->
        <div v-if="run.review_hold"
             class="mb-4 rounded-lg border-2 border-amber-500 bg-amber-950/60 px-4 py-3 animate-pulse-border">
            <div class="flex items-start justify-between gap-4 flex-wrap">
                <div class="text-sm text-amber-100">
                    <span class="font-semibold text-base">{{ t('c_shell_components.geodata_pull_panel.hold_paused', '⏸ RUN PAUSED — waiting on you') }}</span>
                    <span v-if="run.review_hold.since" class="ml-2 font-mono text-amber-300">
                        {{ t('c_shell_components.geodata_pull_panel.hold_counting', { elapsed: elapsedSince(run.review_hold.since) }) }}
                    </span>
                    <span class="block mt-1">
                        {{ t('c_shell_components.geodata_pull_panel.hold_retries_before', { label: run.review_hold.label }) }}
                        <span class="font-semibold">{{ run.review_hold.unresolved }}</span>
                        {{ run.review_hold.unresolved === 1 ? t('c_shell_components.geodata_pull_panel.hold_retries_after_one', 'item unresolved. No work is happening — the work timers are frozen until you decide.') : t('c_shell_components.geodata_pull_panel.hold_retries_after_other', { count: run.review_hold.unresolved }) }}
                    </span>
                    <span class="block text-amber-300/80 text-xs mt-1">
                        {{ t('c_shell_components.geodata_pull_panel.hold_actions', 'Retry re-runs the full automatic ladder. Continue accepts the residue as flagged items and moves on.') }}
                    </span>
                </div>
                <div class="flex gap-2 shrink-0">
                    <button type="button" :disabled="actionBusy"
                            @click="control('review_retry', run.review_hold.group)"
                            class="text-xs px-3 py-1.5 rounded border border-sky-600 text-sky-200 hover:bg-sky-900/40 disabled:opacity-50">
                        {{ t('c_shell_components.geodata_pull_panel.retry_isolated', 'Retry (isolated)') }}
                    </button>
                    <button type="button" :disabled="actionBusy"
                            @click="control('review_continue', run.review_hold.group)"
                            class="text-xs px-3 py-1.5 rounded border border-amber-500 bg-amber-900/40 text-amber-100 hover:bg-amber-900/70 disabled:opacity-50">
                        {{ t('c_shell_components.geodata_pull_panel.continue_anyway', 'Continue anyway →') }}
                    </button>
                </div>
            </div>
        </div>

        <!-- WORLD BUILD (Step 2 relay, 2026-09-08). Apportionment / borders /
             founding maps / legislature headers are dispatched at geodata
             completion (GeodataPumpCommand::completeRun), so they run at THIS
             step. Surface the same report the Step 3 panel shows, here where
             the work now happens, instead of only after Continue. -->
        <section v-if="worldBuild"
                 class="mb-5 rounded-lg p-5 border bg-gray-900/60 border-gray-800">
            <div class="flex items-center justify-between gap-3 mb-3">
                <h3 class="font-semibold text-white">{{ t('c_shell_components.geodata_pull_panel.world_build', 'World build') }}
                    <span class="text-gray-500 text-xs font-normal">{{ t('c_shell_components.geodata_pull_panel.world_build_sub', '— legislatures sized, maps drawn, shells provisioned') }}</span>
                </h3>
                <span :class="worldBuild.status === 'complete' ? 'text-emerald-400' : 'text-blue-300'"
                      class="text-xs uppercase tracking-wide">{{ worldBuild.status }}</span>
            </div>
            <div v-if="worldBuild.report" class="grid grid-cols-2 md:grid-cols-3 gap-3 text-sm">
                <div class="bg-gray-800/60 rounded p-3">
                    <div class="text-gray-400 text-xs uppercase mb-1">{{ t('c_shell_components.geodata_pull_panel.wb_apportionment', 'Apportionment') }}</div>
                    <div class="text-white">{{ localeFmt.number(worldBuild.report.apportionment.done) }} / {{ localeFmt.number(worldBuild.report.apportionment.total) }}</div>
                    <div v-if="worldBuild.report.apportionment.refusals > 0" class="text-amber-300 text-xs mt-1">{{ t('c_shell_components.geodata_pull_panel.wb_gate_refusals', { count: worldBuild.report.apportionment.refusals }) }}</div>
                </div>
                <div class="bg-gray-800/60 rounded p-3">
                    <div class="text-gray-400 text-xs uppercase mb-1">{{ t('c_shell_components.geodata_pull_panel.wb_borders', 'Borders precomputed') }}</div>
                    <div class="text-white">{{ localeFmt.number((worldBuild.report.adjacency.total - worldBuild.report.adjacency.open)) }} / {{ localeFmt.number(worldBuild.report.adjacency.total) }}</div>
                </div>
                <div class="bg-gray-800/60 rounded p-3">
                    <div class="text-gray-400 text-xs uppercase mb-1">{{ t('c_shell_components.geodata_pull_panel.wb_founding_maps', 'Founding maps') }}</div>
                    <div class="text-white">{{ worldBuild.report.maps.unstamped === 0 ? t('c_shell_components.geodata_pull_panel.wb_all_stamped', 'all stamped') : t('c_shell_components.geodata_pull_panel.wb_unstamped', { count: localeFmt.number(worldBuild.report.maps.unstamped) }) }}</div>
                </div>
                <div class="bg-gray-800/60 rounded p-3">
                    <div class="text-gray-400 text-xs uppercase mb-1">{{ t('c_shell_components.geodata_pull_panel.wb_legislatures', 'Legislatures') }}</div>
                    <div class="text-white">{{ worldBuild.report.legislatures.missing_headers === 0 ? t('c_shell_components.geodata_pull_panel.wb_all_covered', 'all covered') : t('c_shell_components.geodata_pull_panel.wb_uncovered', { count: localeFmt.number(worldBuild.report.legislatures.missing_headers) }) }}</div>
                </div>
                <div class="bg-gray-800/60 rounded p-3">
                    <div class="text-gray-400 text-xs uppercase mb-1">{{ t('c_shell_components.geodata_pull_panel.wb_block_keys', 'Block keys') }}</div>
                    <div class="text-white">{{ worldBuild.report.block_keys_missing === 0 ? t('c_shell_components.geodata_pull_panel.wb_stamped', 'stamped') : t('c_shell_components.geodata_pull_panel.wb_missing', { count: localeFmt.number(worldBuild.report.block_keys_missing) }) }}</div>
                </div>
                <div class="bg-gray-800/60 rounded p-3">
                    <div class="text-gray-400 text-xs uppercase mb-1">{{ t('c_shell_components.geodata_pull_panel.wb_bootstrap_board', 'Bootstrap board') }}</div>
                    <div class="text-white">{{ worldBuild.report.board ? t('c_shell_components.geodata_pull_panel.wb_seated', 'seated') : t('c_shell_components.geodata_pull_panel.wb_board_missing', 'missing') }}</div>
                </div>
            </div>
            <p v-if="worldBuild.status === 'complete'" class="text-emerald-300 text-sm mt-3">
                {{ t('c_shell_components.geodata_pull_panel.wb_complete', 'World build complete — every legislature sized, every map drawn, institution shells provisioned. Continue accepts the map data and starts the drawing.') }}
            </p>
            <p v-else class="text-blue-300/80 text-sm mt-3">
                {{ t('c_shell_components.geodata_pull_panel.wb_building', 'Building behind the ingest — sizing legislatures, precomputing borders, drawing founding maps. No action needed; this runs after geodata finishes.') }}
            </p>
            <p v-if="worldBuild.last_error" class="text-amber-400/80 text-xs mt-2">{{ worldBuild.last_error }}</p>
        </section>

        <!-- Phase pipeline — one bubble per dependency stage:
             Enumerate => [Boundaries + Rasters] => [Resolve + Attribution] => Finalize => Scan -->
        <ol class="flex flex-wrap items-center gap-1.5 mb-5" :aria-label="t('c_shell_components.geodata_pull_panel.pipeline_phases', 'Pipeline phases')">
            <template v-for="(group, gi) in GROUPS" :key="gi">
                <li
                    class="flex items-center gap-1.5 text-xs px-2.5 py-1 rounded-full border"
                    :class="{
                        'border-amber-500 bg-amber-900/40 text-amber-200': groupState(group) === 'held',
                        'border-emerald-800 bg-emerald-900/30 text-emerald-300': groupState(group) === 'done',
                        'border-sky-700 bg-sky-900/40 text-sky-200': groupState(group) === 'current',
                        'border-gray-800 text-gray-500': groupState(group) === 'pending',
                    }"
                >
                    <template v-for="(p, pi) in group" :key="p.key">
                        <span v-if="pi > 0" class="opacity-50" aria-hidden="true">+</span>
                        <span class="flex items-center gap-1"
                              :class="{
                                  'text-emerald-300': chipState(p) === 'done' && groupState(group) === 'done',
                                  'font-semibold': chipState(p) === 'current' || groupState(group) === 'held',
                                  'opacity-60': chipState(p) === 'pending' && groupState(group) === 'current',
                              }">
                            <!-- No ✓ while the group is HELD: the phase is not
                                 done, it is waiting on review (the old ✓-while-
                                 unresolved is exactly the lie the operator hit). -->
                            <span v-if="chipState(p) === 'done' && groupState(group) !== 'held'" aria-hidden="true">✓</span>
                            {{ phaseLabel(p) }}
                        </span>
                    </template>
                    <span v-if="groupState(group) === 'held'"
                          class="text-[10px] font-semibold uppercase tracking-wide">{{ t('c_shell_components.geodata_pull_panel.review_chip', '⚑ review') }}</span>
                    <span v-if="groupElapsed(group)" class="text-[10px] opacity-70">{{ groupElapsed(group) }}</span>
                </li>
                <li v-if="gi < GROUPS.length - 1" class="text-gray-700 text-xs" aria-hidden="true">⇒</li>
            </template>
        </ol>

        <!-- ("Jurisdictions loaded" retired 2026-08-03 — the Population by
             level table below fills in as rows load and carries the same
             count with far more detail, so it now owns the total.) -->

        <!-- Resolve-phase live parenting bar — visible only while the
             resolve barrier chains the planet's parent hierarchy -->
        <div v-if="resolve && resolve.total" class="mb-5">
            <div class="flex justify-between text-xs mb-1">
                <span class="text-gray-200 font-semibold">{{ t('c_shell_components.geodata_pull_panel.parent_chains', 'Parent chains (resolve)') }}</span>
                <span class="text-gray-300 tabular-nums">
                    {{ localeFmt.number((resolve.total - resolve.unparented)) }} / {{ localeFmt.number(resolve.total) }}
                    <span class="text-gray-500">· {{ resolvePct }}%</span>
                </span>
            </div>
            <div class="h-3 bg-gray-800 rounded overflow-hidden">
                <div
                    class="h-full rounded bg-violet-500 transition-all duration-700"
                    :style="{ width: resolvePct + '%' }"
                />
            </div>
            <div v-if="resolve.unparented === resolve.total" class="text-[11px] text-gray-500 mt-1">
                {{ t('c_shell_components.geodata_pull_panel.resolve_note', 'strategy passes run as set-based SQL — the count moves in steps as each pass commits') }}
            </div>
        </div>

        <!-- Per-level population census (the legacy by-level counts) -->
        <div v-if="levels.length" class="mb-5">
            <h3 class="text-gray-300 text-xs font-semibold uppercase tracking-wide mb-2">
                {{ t('c_shell_components.geodata_pull_panel.pop_by_level', 'Population by level') }}
            </h3>
            <SortedRows :rows="levels" :pick="false" v-slot="{ rows: sortedRows, sort: tableSort }"><table class="w-full text-xs tabular-nums">
                <!-- Named columns (operator, 2026-08-04). "3,216 / 3,240
                     populated" was ambiguous about which number was which, and
                     the distinction matters: the denominator is HOW MANY
                     JURISDICTIONS EXIST at that level. A zero-population row is
                     still a real place — it is not a row we failed to reach. -->
                <thead>
                    <tr class="border-b border-gray-700 text-[10px] uppercase tracking-wide text-gray-500">
                        <SortTh :sort="tableSort" col="adm_level" class="py-1 text-left font-semibold">{{ t('c_shell_components.geodata_pull_panel.col_level', 'Level') }}</SortTh>
                        <SortTh :sort="tableSort" col="with_pop" :value="(l) => Number(l.with_pop)" :label="t('c_shell_components.geodata_pull_panel.col_populated', 'Populated / Jurisdictions')" class="py-1 text-right font-semibold">
                            <span class="relative group inline-flex items-center gap-1 cursor-help">
                                {{ t('c_shell_components.geodata_pull_panel.col_populated', 'Populated / Jurisdictions') }}
                                <span class="text-gray-600 text-[9px]">?</span>
                                <div class="pointer-events-none absolute right-0 top-full mt-0.5 z-50 w-64 rounded bg-gray-700 border border-gray-600 p-2 text-[10px] text-gray-300 normal-case tracking-normal font-normal text-left leading-snug hidden group-hover:block shadow-lg">
                                    {{ t('c_shell_components.geodata_pull_panel.col_populated_hint', 'Right-hand number is how many jurisdictions exist at this level. Left is how many carry a population. A jurisdiction can legitimately hold zero — a neighbourhood smaller than a 100 m raster pixel that falls between populated pixels reads zero and is still a real place.') }}
                                </div>
                            </span>
                        </SortTh>
                        <SortTh :sort="tableSort" col="pop_sum" :value="(l) => Number(l.pop_sum)" class="py-1 text-right font-semibold">{{ t('c_shell_components.geodata_pull_panel.col_population', 'Population') }}</SortTh>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="l in sortedRows" :key="l.adm_level" class="border-b border-gray-800/60">
                        <td class="py-1 text-gray-400">L{{ l.adm_level }} {{ levelName(l.adm_level) }}</td>
                        <td class="py-1 text-right text-gray-300">{{ localeFmt.number(Number(l.with_pop)) }} / {{ localeFmt.number(Number(l.rows)) }}</td>
                        <td class="py-1 text-right" :class="Number(l.pop_sum) > 0 ? 'text-emerald-300' : 'text-gray-600'">
                            {{ localeFmt.number(Number(l.pop_sum)) }}
                        </td>
                    </tr>
                </tbody>
                <tfoot>
                    <!-- The table's own total — this is where "Jurisdictions
                         loaded" went (operator, 2026-08-03): the table already
                         fills in as rows load, so a separate bar was the same
                         number with less detail.

                         The POPULATION cell is deliberately NOT the column sum
                         (operator, 2026-08-04). Every level independently
                         attributes the whole planet, so adding them down the
                         column produced ~32 billion — six counts of the same
                         humanity. The only figure that rolls up is Earth, and
                         Earth is the sum of its countries, so that is what
                         belongs here. -->
                    <tr class="border-t-2 border-gray-700">
                        <td class="py-1.5 text-gray-200 font-semibold">{{ t('c_shell_components.geodata_pull_panel.total', 'Total') }}</td>
                        <td class="py-1.5 text-right text-gray-200 font-semibold">
                            {{ localeFmt.number(levelTotals.with_pop) }} / {{ localeFmt.number(levelTotals.rows) }}
                            <span v-if="world && world.expected" class="text-gray-500 font-normal">
                                {{ t('c_shell_components.geodata_pull_panel.pct_loaded', { pct: Math.round(levelTotals.rows / world.expected * 100) }) }}
                            </span>
                        </td>
                        <td class="py-1.5 text-right font-semibold"
                            :class="earthPopulation > 0 ? 'text-emerald-300' : 'text-gray-600'">
                            <span class="relative group inline-flex items-center gap-1 cursor-help">
                                {{ localeFmt.number(earthPopulation) }}
                                <span class="text-gray-600 text-[9px] font-normal">?</span>
                                <div class="pointer-events-none absolute right-0 bottom-full mb-0.5 z-50 w-64 rounded bg-gray-700 border border-gray-600 p-2 text-[10px] text-gray-300 font-normal text-left leading-snug hidden group-hover:block shadow-lg">
                                    {{ t('c_shell_components.geodata_pull_panel.earth_rollup', { level: rollupLevel }) }}
                                </div>
                            </span>
                        </td>
                    </tr>
                </tfoot>
            </table></SortedRows>
        </div>

        <!-- Per-kind progress bars -->
        <div class="space-y-2.5 mb-5">
            <div v-for="row in BAR_ROWS" :key="row.phase.key">
                <!-- The phase's own bar -->
                <div v-if="row.layer" class="flex justify-between text-xs mb-1">
                    <span class="text-gray-300 font-medium">{{ phaseLabel(row.phase) }}</span>
                    <span class="text-gray-400 tabular-nums">
                        {{ localeFmt.number((row.layer.total - row.layer.open)) }}
                        / {{ localeFmt.number(row.layer.total) }}
                        <span v-if="Number(row.layer.review)" class="text-amber-400"> {{ t('c_shell_components.geodata_pull_panel.n_review', { count: row.layer.review }) }}</span>
                        <span v-if="Number(row.layer.failed)" class="text-red-400"> {{ t('c_shell_components.geodata_pull_panel.n_failed', { count: row.layer.failed }) }}</span>
                    </span>
                </div>
                <div v-else class="text-xs text-gray-300 font-medium mb-1">{{ phaseLabel(row.phase) }}</div>
                <div v-if="row.layer" class="h-2 bg-gray-800 rounded overflow-hidden">
                    <div
                        class="h-full rounded transition-all duration-500"
                        :class="chipState(row.phase) === 'current' ? 'bg-sky-500' : 'bg-emerald-600'"
                        :style="{ width: pct(row.layer) + '%' }"
                    />
                </div>

                <!-- The lanes working THIS assignment, indented beneath it -->
                <ul v-if="row.lanes.length" class="mt-1.5 space-y-1 pl-4 border-l border-gray-800">
                    <li v-for="g in row.lanes" :key="g.lane.id">
                        <LaneStrip :it="g.lane" />
                        <!-- the coordinator's own slices, one level deeper -->
                        <ul v-if="g.kids.length" class="mt-1 space-y-1 pl-4 border-l border-gray-800/70">
                            <li v-for="k in g.kids" :key="k.id"><LaneStrip :it="k" /></li>
                        </ul>
                    </li>
                </ul>
            </div>
        </div>

        <!-- What every worker holds at this instant, with live per-feature
             progress (the legacy stacked-bar detail, one mini bar per country) -->
        <div v-if="active" class="mb-4">
            <h3 class="text-gray-300 text-xs font-semibold uppercase tracking-wide mb-2">
                {{ t('c_shell_components.geodata_pull_panel.workers', { count: workers.length }) }}
                <span v-if="workers.length" class="text-gray-500 normal-case font-normal">
                    — {{ t('c_shell_components.geodata_pull_panel.working', { count: inflight.length }) }}<template v-if="idleWorkers"> · {{ t('c_shell_components.geodata_pull_panel.idle', { count: idleWorkers }) }}</template>
                </span>
            </h3>
            <div v-if="workers.length === 0" class="text-gray-500 text-xs">
                {{ t('c_shell_components.geodata_pull_panel.no_workers', 'No live workers — the ETL supervisor seeds the pool within a few seconds of the run starting.') }}
            </div>
            <ul v-else class="space-y-1.5">
                <!-- Working lanes now live UNDER the bar they are advancing
                     (see the per-kind bars above). Only stragglers whose kind
                     has no bar land here, so nothing is ever hidden. -->
                <li
                    v-for="it in UNGROUPED" :key="it.id"
                    class="text-xs bg-gray-800/60 rounded px-2.5 py-2"
                >
                    <div class="flex items-center justify-between mb-1">
                        <span class="flex items-center gap-2 min-w-0">
                            <span class="w-1.5 h-1.5 rounded-full shrink-0 bg-sky-400 animate-pulse" aria-hidden="true" />
                            <span class="text-gray-200 font-medium">{{ itemLabel(it) }}</span>
                            <span v-if="it.live" class="text-gray-400 truncate">{{ it.live.label }}</span>
                        </span>
                        <span class="text-gray-500 tabular-nums shrink-0 ml-3">
                            <template v-if="it.live && it.live.total">
                                {{ localeFmt.number(it.live.current) }} / {{ localeFmt.number(it.live.total) }} {{ it.live.unit }} ·
                            </template>
                            {{ elapsedSince(it.started_at) }} {{ itemEta(it) }}
                        </span>
                    </div>
                    <div class="h-1.5 bg-gray-900 rounded overflow-hidden">
                        <div
                            v-if="it.live && it.live.total"
                            class="h-full rounded bg-sky-500 transition-all duration-700"
                            :style="{ width: Math.min(100, Math.round(it.live.current / it.live.total * 100)) + '%' }"
                        />
                        <div v-else class="h-full w-1/4 rounded bg-sky-800 animate-pulse" />
                    </div>
                </li>
                <li v-if="idleWorkers" class="text-xs text-gray-500 px-2.5 py-1">
                    {{ idleWorkers > 1 ? t('c_shell_components.geodata_pull_panel.idle_between_other', { count: idleWorkers }) : t('c_shell_components.geodata_pull_panel.idle_between_one', { count: idleWorkers }) }}
                </li>
            </ul>
        </div>

        <!-- The acceptance-scan detector bars used to render here. They are
             NOT ingestion work — they measure map health and their findings
             are the flag queue, so they moved to Review & Accept where those
             findings live (operator, 2026-08-04: expanding a detector here did
             nothing because the statistics were in another section). The scan
             state is emitted upward instead; see ScanDetectorBars.vue. -->

        <!-- Review census -->
        <div v-if="review.length">
            <h3 class="text-amber-300 text-xs font-semibold uppercase tracking-wide mb-2">
                {{ t('c_shell_components.geodata_pull_panel.needs_review', { count: review.length }) }}
            </h3>
            <ul class="space-y-1 max-h-48 overflow-y-auto pr-1">
                <li v-for="(r, i) in review" :key="i" class="text-xs text-gray-400">
                    <span class="text-gray-300">{{ r.kind }}</span>
                    <span v-if="r.iso_code"> · {{ r.iso_code }}</span><span v-if="r.adm_level !== null"> L{{ r.adm_level }}</span>
                    <span v-if="r.reason" class="text-gray-500"> — {{ r.reason }}</span>
                </li>
            </ul>
        </div>

        <p v-if="run.status === 'done'" class="text-emerald-300 text-sm mt-2">
            {{ t('c_shell_components.geodata_pull_panel.ingest_complete', { count: localeFmt.number(run.items_done) }) }}<template v-if="run.items_review"> {{ t('c_shell_components.geodata_pull_panel.items_review', { count: run.items_review }) }}</template>{{ t('c_shell_components.geodata_pull_panel.review_then_continue', '. Review any flags below, then continue.') }}
        </p>
    </section>
</template>

<style scoped>
/* The paused-run banner breathes its border so a wall of ambient amber can't
   swallow it (2026-08-06: a 5-hour operator hold went unnoticed overnight). */
@keyframes pulseBorder {
    0%, 100% { border-color: var(--status-warning); }
    50%      { border-color: color-mix(in oklch, var(--status-warning) 25%, transparent); }
}
.animate-pulse-border { animation: pulseBorder 1.6s ease-in-out infinite; }
</style>
