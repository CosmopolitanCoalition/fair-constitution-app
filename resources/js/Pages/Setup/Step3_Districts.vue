<script setup>import HelpBox from '@/Components/Ui/HelpBox.vue';
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import SetupStepper from '@/Components/SetupStepper.vue'
import { csrfFetch } from '@/lib/csrf'
import { Head, router } from '@inertiajs/vue3'
import { compactText, fixedText, percentText } from '@/lib/numberText.js';

const { t } = useI18n()

// Setup wizard: minimal chrome (header + footer, no sidebar), wide canvas.
defineOptions({
    // ShellV2 (operator, 2026-08-04). Setup ran on the v1 shell with
    // `chrome: 'minimal'`, which is why it had NO bottom command bar and the
    // OLD dev controls: CmdBar and the Dev* panels are ShellV2 components, so
    // a v1 setup page could never receive either. Menus that cannot work yet
    // are locked by MenuNav while instance.setupComplete is false.
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const props = defineProps({
    step: { type: Number, required: true },
    settings: { type: Object, required: true },
    root_jurisdiction: { type: Object, default: null },
    root_legislature_id: { type: String, default: null },
})

// Gate on the legislature existing, but address it by the root jurisdiction's
// slug (canonical, parity with the jurisdiction viewer). Fall back to the UUID
// if the slug somehow isn't present — the mapper route dual-accepts both.
const mapperHref = props.root_legislature_id
    ? `/legislatures/${props.root_jurisdiction?.slug ?? props.root_legislature_id}?setup=1`
    : null

// ── Autoscale dashboard (pull engine, 2026-07-19) ────────────────────────
// Map-data acceptance kicks off the full-scale run: every jurisdiction gets
// a sized legislature + a founding district map. This panel polls the run
// with the Step-2 contract: the poll is ALWAYS armed while the page is open
// (even with no run yet, or a halted one, so a run created or resumed
// elsewhere appears within a poll), and stops only on done/failed. Every
// action handler re-arms it.
//
// THE POLL CADENCE (fix 7, 2026-09-02): 2 s while the run works (queued,
// sizing, mapping, or no run yet), 10 s while it is halted or paused, none
// after done/failed. One request in flight at a time. A request aborts
// after 15 s. A hidden tab stops polling; the tab becoming visible again
// polls at once and restarts the chain.

const autoscale = ref(null)      // { run, layers, precompute, live_items, review_items }
const autoscaleError = ref('')
const actionBusy = ref(false)
const POLL_FAST_MS = 2000
const POLL_SLOW_MS = 10000
const POLL_ABORT_MS = 15000
let pollTimer = null             // the pending setTimeout of the poll chain
let pollArmed = false            // true while the page wants the chain running
let pollInFlight = false         // one request at a time
let pollAbort = null             // AbortController of the in-flight request

const run = computed(() => autoscale.value?.run ?? null)
const worldBuild = computed(() => autoscale.value?.world_build ?? null)
const layers = computed(() => autoscale.value?.layers ?? [])
// MAP QUALITY (operator order 2026-09-05): the planet-wide aggregates of a
// finished run, cached on the run row (never computed on the poll path),
// shown in the map view's MAP QUALITY style below the layer bars.
const quality = computed(() => autoscale.value?.quality ?? null)
// Layer tabs (operator order 2026-09-05): the card shows all layers or one
// layer at a time; each layer carries the same block shape as the whole.
const qualityTab = ref('all')
const qualityTabs = computed(() => {
    const q = quality.value
    if (!q?.levels) return [{ key: 'all', label: t('c_setup.step3_districts.all_layers', 'All layers') }]
    const tabs = [{ key: 'all', label: t('c_setup.step3_districts.all_layers', 'All layers') }]
    for (const k of Object.keys(q.levels).filter(k => k !== 'all').sort((x, y) => Number(x) - Number(y))) {
        tabs.push({ key: k, label: q.level_labels?.[k] ?? t('c_setup.step3_districts.level_n', { n: k }) })
    }
    return tabs
})
const qualityBlock = computed(() => {
    const q = quality.value
    if (!q) return null
    return q.levels?.[qualityTab.value] ?? q.levels?.all ?? q
})
const qualityAt = computed(() => autoscale.value?.quality_computed_at ?? null)
function qpct(a, b) { a = Number(a || 0); b = Number(b || 0); return b > 0 ? percentText(100 * a / b, 1) : '0%' }
function qpop(n) {
    n = Number(n || 0)
    if (n >= 1e9) return compactText(n, 2)
    if (n >= 1e6) return compactText(n, 2)
    if (n >= 1e3) return compactText(n, 1)
    return String(n)
}
function qnum(n) { return localeFmt.number(Number(n || 0)) }
const Q_DOT = { good: 'text-status-success', warn: 'text-status-warning', bad: 'text-status-danger', muted: 'text-gov-fg-muted' }
const Q_LADDER = ['shortest', 'box', 'community_cells', 'vertical_strips', 'horizontal_strips', 'components', 'mask', 'unrecorded']
const Q_METHOD_LABELS = { shortest: t('c_setup.step3_districts.method_shortest', 'Shortest split-line'), box: t('c_setup.step3_districts.method_box', 'Box'), community_cells: t('c_setup.step3_districts.method_community_cells', 'Community cells'), vertical_strips: t('c_setup.step3_districts.method_vertical_strips', 'Vertical strips'), horizontal_strips: t('c_setup.step3_districts.method_horizontal_strips', 'Horizontal strips'), components: t('c_setup.step3_districts.method_components', 'Whole components'), mask: t('c_setup.step3_districts.method_mask', 'Mask'), unrecorded: t('c_setup.step3_districts.method_unrecorded', 'Unrecorded') }
// The card's two columns as data — one statistic per line, every section
// with the tooltip the map views carry (operator order 2026-09-05).
const qualityColumns = computed(() => {
    const q = qualityBlock.value
    if (!q?.type_a || !q?.type_b) return []
    const a = q.type_a, b = q.type_b
    const zeroGood = n => (Number(n) === 0 ? 'good' : 'bad')
    const popShare = (pop, popTotal) => t('c_setup.step3_districts.pop_share', { pop: qpop(pop), pct: qpct(pop, popTotal) })
    const shapePop = k => (b.shapes_pop ? popShare(b.shapes_pop[k], b.shapes_pop.all) : undefined)
    const share = (count, total) => `${qnum(count)} (${qpct(count, total)})`
    // Rung rows nested under a parent row: ordered by the ladder's priority
    // (jsonb storage reorders object keys), each with its share of the
    // parent's count and population.
    const methodRows = (methods, total, popTotal) => Object.entries(methods ?? {})
        .sort(([x], [y]) => (Q_LADDER.indexOf(x) === -1 ? 99 : Q_LADDER.indexOf(x)) - (Q_LADDER.indexOf(y) === -1 ? 99 : Q_LADDER.indexOf(y)))
        .map(([m, v]) => {
            const n = typeof v === 'object' ? (v.maps ?? 0) : Number(v || 0)
            const pop = typeof v === 'object' ? (v.pop ?? 0) : null
            return {
                dot: 'muted', indent: true,
                label: t('c_setup.step3_districts.method_row', { label: Q_METHOD_LABELS[m] ?? m }),
                value: share(n, total),
                right: pop != null ? popShare(pop, popTotal) : undefined,
            }
        })
    const popRow = (dot, label, count, total, pop, popTotal) => ({
        dot, label, value: share(count, total),
        right: popShare(pop, popTotal),
    })
    return [
        {
            title: t('c_setup.step3_districts.col_a_title', 'Proportional Population District Maps'),
            meta: [t('c_setup.step3_districts.meta_maps', { n: qnum(a.maps) }), t('c_setup.step3_districts.meta_districts', { n: qnum(a.districts) }), t('c_setup.step3_districts.meta_seats', { n: qnum(a.seats) })],
            sections: [
                {
                    title: t('c_setup.step3_districts.sec_legality', 'Constitutional Legality'),
                    tip: t('c_setup.step3_districts.tip_a_legality', 'Every district map must seat exactly its apportioned total (no drift), keep every district inside the 5–9 seat band, and record any floor exception (Art. II §2) or ceiling exception (a forced 1- or 0-seat landing lifted to 2 with bonus seats) where the geography forces one.'),
                    rows: [
                        { dot: a.legality.sweeps_exact === a.legality.sweeps_done ? 'good' : 'bad', label: t('c_setup.step3_districts.row_exact_totals', 'Exact seat totals:'), value: share(a.legality.sweeps_exact, a.legality.sweeps_done), right: t('c_setup.step3_districts.right_drift', { n: qnum(a.legality.sweeps_done - a.legality.sweeps_exact) }) },
                        { dot: 'warn', label: t('c_setup.step3_districts.row_floor_exceptions', 'Floor exceptions, recorded:'), value: share(a.legality.floor_overrides, a.districts) },
                        { dot: 'warn', label: t('c_setup.step3_districts.row_ceiling_exceptions', 'Ceiling exceptions:'), value: t('c_setup.step3_districts.value_maps', { n: qnum(a.legality.bonus_maps) }), right: t('c_setup.step3_districts.right_bonus_seats', { n: qnum(a.legality.bonus_seats) }) },
                        { dot: zeroGood(a.legality.maps_review), label: t('c_setup.step3_districts.row_awaiting_review', 'Awaiting review:'), value: qnum(a.legality.maps_review) },
                    ],
                },
                {
                    title: t('c_setup.step3_districts.sec_integrity', 'Community Integrity'),
                    sub: a.integrity.maps != null ? t('c_setup.step3_districts.sub_composite_maps', { n: qnum(a.integrity.maps) }) : '',
                    tip: t('c_setup.step3_districts.tip_a_integrity', 'Judged on the composite maps only (jurisdictions with constituents). Districts drawn along pre-existing administrative boundaries keep communities intact; a line-split piece appears inside a composite map only where a constituent holds more seats than the ceiling allows and has no subdivisions of its own. Leaf maps have their own section below.'),
                    rows: [
                        popRow('good', t('c_setup.step3_districts.row_intact', 'Intact:'), a.integrity.intact_count, a.integrity.intact_count + a.integrity.segmented_count, a.integrity.intact_pop, a.integrity.intact_pop + a.integrity.segmented_pop),
                        popRow('warn', t('c_setup.step3_districts.row_segmented', 'Segmented:'), a.integrity.segmented_count, a.integrity.intact_count + a.integrity.segmented_count, a.integrity.segmented_pop, a.integrity.intact_pop + a.integrity.segmented_pop),
                        // The segmented pieces by the rung that filed them, nested under
                        // Segmented in the ladder's priority (jsonb reorders keys).
                        ...methodRows(a.integrity.methods, a.integrity.segmented_count, a.integrity.segmented_pop),
                    ],
                },
                {
                    title: t('c_setup.step3_districts.sec_constituentless', 'Constituentless Jurisdictions'),
                    sub: a.leaves ? t('c_setup.step3_districts.sub_maps', { n: qnum(a.leaves.at_large_maps + a.leaves.line_split_maps) }) : '',
                    tip: t('c_setup.step3_districts.tip_a_constituentless', 'Jurisdictions with no constituents. Within the seat band such a jurisdiction is one at-large district; above the ceiling it is line-split by the leaf ladder, whose rungs are tried in order (shortest split-line, box, community cells, vertical strips, horizontal strips, whole components) until one files. The rows name the rung that filed each map; "unrecorded" maps were drawn before the ladder timings were kept.'),
                    rows: a.leaves ? [
                        popRow('good', t('c_setup.step3_districts.row_at_large', 'At large:'), a.leaves.at_large_maps, a.leaves.at_large_maps + a.leaves.line_split_maps, a.leaves.at_large_pop, a.leaves.at_large_pop + a.leaves.line_split_pop),
                        popRow('warn', t('c_setup.step3_districts.row_line_split', 'Line-split:'), a.leaves.line_split_maps, a.leaves.at_large_maps + a.leaves.line_split_maps, a.leaves.line_split_pop, a.leaves.at_large_pop + a.leaves.line_split_pop),
                        // The filing rungs, indented under Line-split, in the ladder's
                        // priority (the mapper's picker and the auto ladder share it).
                        ...methodRows(a.leaves.methods, a.leaves.line_split_maps, a.leaves.line_split_pop),
                    ] : [{ dot: 'muted', label: t('c_setup.step3_districts.not_computed', 'Not yet computed'), value: '' }],
                },
                {
                    title: t('c_setup.step3_districts.sec_contiguity', 'Constitutional Contiguity'),
                    tip: t('c_setup.step3_districts.tip_a_contiguity', 'Contiguity is considered broken only when it was achievable in the first place. Geographic impossibilities are exempt. These include island jurisdictions with no land border to any sibling, members completely surrounded by jurisdictions too large to combine without breaching the constitutional ceiling, and single-member districts, which are never constitutionally incongruous.'),
                    rows: [
                        popRow('good', t('c_setup.step3_districts.row_contiguous', 'Contiguous:'), a.contiguity.contiguous_count, a.districts, a.contiguity.contiguous_pop, a.population),
                        popRow('bad', t('c_setup.step3_districts.row_non_contiguous', 'Non-contiguous:'), a.contiguity.non_contiguous_count, a.districts, a.contiguity.non_contiguous_pop, a.population),
                    ],
                },
                {
                    title: t('c_setup.step3_districts.sec_equality', 'Population Equality'),
                    sub: t('c_setup.step3_districts.sub_districts', { n: qnum(a.equality.district_count) }),
                    tip: t('c_setup.step3_districts.tip_a_equality', 'Measures how evenly each district\'s population-per-seat matches the ideal "one person, one vote" standard. Lower deviation means each vote carries more equal weight. Includes every composite district on the planet; at-large single districts have no deviation by construction.'),
                    rightLabel: t('c_setup.step3_districts.right_avg', 'Avg'), rightValue: percentText(a.equality.avg_pct), rightClass: 'text-status-success',
                    rows: [
                        popRow('good', t('c_setup.step3_districts.row_eq_good', 'Good (≤5%):'), a.equality.good_count, a.equality.district_count, a.equality.good_pop, a.equality.pop),
                        popRow('warn', t('c_setup.step3_districts.row_eq_ok', 'OK (5–10%):'), a.equality.ok_count, a.equality.district_count, a.equality.ok_pop, a.equality.pop),
                        popRow('bad', t('c_setup.step3_districts.row_eq_bad', 'Bad (>10%):'), a.equality.bad_count, a.equality.district_count, a.equality.bad_pop, a.equality.pop),
                    ],
                },
                {
                    title: t('c_setup.step3_districts.sec_diversity', 'Uniform Political Diversity'),
                    sub: a.diversity ? t('c_setup.step3_districts.sub_scopes', { n: qnum(a.diversity.scopes) }) : '',
                    tip: t('c_setup.step3_districts.tip_a_diversity', 'For every composite scope, the drawn district seat counts are compared with the Optimal the map view shows: the balanced partition of the scope\'s composed seats with the lowest average Droop threshold (the most uniform political diversity), a lawful one-jurisdiction single counted beside it. Optimal means the two match; Not optimal means the drawing differs, which includes every recorded floor exception.'),
                    rows: a.diversity ? [
                        { dot: 'good', label: t('c_setup.step3_districts.row_optimal', 'Optimal:'), value: share(a.diversity.optimal, a.diversity.scopes), right: popShare(a.diversity.optimal_pop, a.diversity.pop) },
                        { dot: 'warn', label: t('c_setup.step3_districts.row_not_optimal', 'Not optimal:'), value: share(a.diversity.suboptimal, a.diversity.scopes), right: popShare(a.diversity.suboptimal_pop, a.diversity.pop) },
                    ] : [{ dot: 'muted', label: t('c_setup.step3_districts.not_computed', 'Not yet computed'), value: '' }],
                },
                {
                    title: t('c_setup.step3_districts.sec_compactness', 'Shape Compactness'),
                    tip: t('c_setup.step3_districts.tip_a_compactness', 'Measures whether the district\'s outer boundary is compact or irregular using the Convex Hull Ratio: district area divided by the area of its convex hull (1.0 = perfectly convex).'),
                    rightLabel: t('c_setup.step3_districts.right_mean', 'Mean'), rightValue: fixedText(a.compactness.mean, 3), rightClass: 'text-gov-fg-strong',
                    rows: [
                        popRow('good', t('c_setup.step3_districts.row_compact', 'Compact (≥0.70):'), a.compactness.compact_count, a.compactness.count, a.compactness.compact_pop, a.compactness.pop),
                        popRow('warn', t('c_setup.step3_districts.row_moderate', 'Moderate (0.50–0.70):'), a.compactness.moderate_count, a.compactness.count, a.compactness.moderate_pop, a.compactness.pop),
                        popRow('bad', t('c_setup.step3_districts.row_irregular', 'Irregular (<0.50):'), a.compactness.irregular_count, a.compactness.count, a.compactness.irregular_pop, a.compactness.pop),
                    ],
                },
            ],
        },
        {
            title: t('c_setup.step3_districts.col_b_title', 'Equal-Constituent Jurisdiction Maps'),
            meta: [t('c_setup.step3_districts.meta_maps', { n: qnum(b.groupings) }), t('c_setup.step3_districts.meta_panels', { n: qnum(b.panels) }), t('c_setup.step3_districts.meta_seats', { n: qnum(b.seats) })],
            sections: [
                {
                    title: t('c_setup.step3_districts.sec_legality', 'Constitutional Legality'),
                    tip: t('c_setup.step3_districts.tip_b_legality', 'A panel map may never seat more than the Type B ceiling (the Type A total, capped so seats never exceed people), must place every constituent jurisdiction in exactly one panel, must hold no empty panel, and its panel seats must add up to the chamber\'s Type B seats. A chamber whose ladder already fits keeps one panel per constituent; a chamber whose ceiling holds less than one panel lawfully seats none.'),
                    rows: [
                        // Chamber shapes first, in the operator's order (2026-09-05): one
                        // panel per constituent at the floor; the claim ladder below the
                        // floor (2 = the hard floor, 4 = the floor minus one); a part too
                        // small to fill its panel; clumped. The four legality checks close
                        // the section.
                        { dot: 'good', label: t('c_setup.step3_districts.row_meet_floor', { seats: b.floor ?? 5 }), value: share(b.ungrouped_meet_floor ?? b.ungrouped, b.groupings), right: shapePop('meet_floor') },
                        { dot: 'warn', label: t('c_setup.step3_districts.row_sub_floor', { max: (b.floor ?? 5) - 1 }), value: share((b.ungrouped_rung4 ?? 0) + (b.ungrouped_rung3 ?? 0) + (b.ungrouped_rung2 ?? 0), b.groupings), right: shapePop('sub_floor') },
                        { dot: 'warn', label: t('c_setup.step3_districts.row_sub_floor_tiny', 'Sub floor, tiny constituent:'), value: share(b.ungrouped_tiny ?? 0, b.groupings), right: shapePop('tiny') },
                        { dot: 'warn', label: t('c_setup.step3_districts.row_clumped', 'Clumped:'), value: share(b.clumped, b.groupings), right: shapePop('clumped') },
                        { dot: zeroGood(b.legality.breach), label: t('c_setup.step3_districts.row_seat_breaches', 'Seat breaches:'), value: qnum(b.legality.breach) },
                        { dot: zeroGood(b.legality.unassigned_parts), label: t('c_setup.step3_districts.row_unassigned', 'Unassigned constituents:'), value: qnum(b.legality.unassigned_parts) },
                        { dot: zeroGood(b.legality.empty_panels), label: t('c_setup.step3_districts.row_empty_panels', 'Empty panels:'), value: qnum(b.legality.empty_panels) },
                        { dot: zeroGood(b.legality.identity_mismatch), label: t('c_setup.step3_districts.row_seat_mismatches', 'Seat mismatches:'), value: qnum(b.legality.identity_mismatch) },
                    ],
                },
                {
                    title: t('c_setup.step3_districts.sec_contiguity', 'Constitutional Contiguity'),
                    tip: t('c_setup.step3_districts.tip_b_contiguity', 'A panel is contiguous when its constituent jurisdictions form one connected piece of the chamber\'s border graph. A break is forced when the panel spans islands or separate landmasses that touch no sibling. The remaining breaks are the price of the even split: Clumping Spread comes before Contiguity, so where no contiguous even split exists a constituent joins the nearest panel by centroid.'),
                    rows: [
                        { dot: 'good', label: t('c_setup.step3_districts.row_contiguous', 'Contiguous:'), value: share(b.contiguity.contiguous_count, b.panels), right: t('c_setup.step3_districts.right_pop', { pop: qpop(b.contiguity.contiguous_pop) }) },
                        { dot: 'warn', label: t('c_setup.step3_districts.row_noncontig_islands', 'Non-contiguous, islands:'), value: share(b.contiguity.forced_count, b.panels), right: t('c_setup.step3_districts.right_pop', { pop: qpop(b.contiguity.forced_pop) }) },
                        { dot: 'bad', label: t('c_setup.step3_districts.row_noncontig_split', 'Non-contiguous, for the even split:'), value: share(b.contiguity.spread_count, b.panels), right: t('c_setup.step3_districts.right_pop', { pop: qpop(b.contiguity.spread_pop) }) },
                    ],
                },
                {
                    title: t('c_setup.step3_districts.sec_diversity', 'Uniform Political Diversity'),
                    tip: t('c_setup.step3_districts.tip_b_diversity', 'Tracks whether the clumps hold an even number of constituent parts. With equal seats per panel, equal member counts give equal representation. Spread is the difference between the largest and smallest panel of a map: 0 means every panel holds the same count, 1 means "equal except one", anything over 1 is uneven.'),
                    rows: [
                        { dot: 'good', label: t('c_setup.step3_districts.row_even_equal', 'Even, equal clumps:'), value: share(b.diversity.spread0, b.groupings), right: t('c_setup.step3_districts.right_spread0', 'spread 0') },
                        { dot: 'good', label: t('c_setup.step3_districts.row_even_except_one', 'Even, equal except one:'), value: share(b.diversity.spread1, b.groupings), right: t('c_setup.step3_districts.right_spread1', 'spread 1') },
                        { dot: zeroGood(b.diversity.spread_over), label: t('c_setup.step3_districts.row_uneven', 'Uneven:'), value: share(b.diversity.spread_over, b.groupings), right: t('c_setup.step3_districts.right_spread_over', 'spread over 1') },
                    ],
                },
            ],
        },
    ]
})
// The lane's work phase — the claim_label tail after the ' ⋯ ' base
// (operator order 2026-09-04): the map › scope base is now a linked
// breadcrumb, so the strip shows only the phase (e.g. "Line-split filed
// (shortest, 2 districts)"). No scope data (idle/old box) → the full label.
function lanePhase(w) {
    const l = w.claim_label ?? ''
    const i = l.indexOf(' ⋯ ')
    if (i >= 0) return l.slice(i + 3)
    return w.scope_slug ? '' : l
}

// A1 (operator order 2026-08-29): the parents SIZING PASS as a real bar —
// live count / total with rate, ETA and elapsed computed from this page's
// own poll samples (honest measurement, never fabricated). Active while
// the pass is genuinely mid-walk; the row-count bar steps aside then.
const sizingSamples = ref([])   // [{t, v}] of run.sized_parents
const parentsPassActive = computed(() =>
    run.value && run.value.status === 'sizing'
    && (run.value.parents_total ?? 0) > 0
    && run.value.sized_parents > 0
    && run.value.sized_parents < run.value.parents_total)
const sizingRatePerMin = computed(() => {
    const s = sizingSamples.value
    if (s.length < 2) return null
    const a = s[0], b = s[s.length - 1]
    const dt = (b.t - a.t) / 1000
    if (dt < 15 || b.v <= a.v) return null
    return (b.v - a.v) / (dt / 60)
})
const sizingEtaSeconds = computed(() => {
    if (!parentsPassActive.value || !sizingRatePerMin.value) return null
    return Math.round((run.value.parents_total - run.value.sized_parents) / sizingRatePerMin.value * 60)
})
const sizingElapsed = computed(() => {
    const s = sizingSamples.value
    if (!s.length) return null
    return Math.round((Date.now() - s[0].t) / 1000)
})
function sampleSizing(r) {
    if (!r || r.status !== 'sizing' || !(r.sized_parents > 0)) { sizingSamples.value = []; return }
    const s = sizingSamples.value
    if (s.length && s[s.length - 1].v === r.sized_parents) return
    s.push({ t: Date.now(), v: r.sized_parents })
    if (s.length > 40) s.splice(0, s.length - 40)
}

// THE GEODATA TIMING GRAMMAR, imported (operator order 2026-08-29): every
// live bar carries measured rate, honest ETA, and elapsed — computed from
// this page's own poll samples per bar key, exactly the ingestion panel's
// discipline (an ETA appears only once a real rate exists; never fabricated).
const barSamples = ref({})
const nowTick = ref(Date.now())
setInterval(() => { nowTick.value = Date.now() }, 1000)
function trackBar(key, v) {
    if (v == null || v <= 0) return
    const all = barSamples.value
    const s = (all[key] ??= [])
    if (s.length && s[s.length - 1].v === v) return
    s.push({ t: Date.now(), v })
    if (s.length > 40) s.splice(0, s.length - 40)
}
function barTiming(key, done, total) {
    void nowTick.value
    const s = barSamples.value[key]
    if (!s || s.length < 2 || !done) return ''
    const a = s[0], b = s[s.length - 1]
    const dt = (b.t - a.t) / 1000
    if (dt < 15 || b.v <= a.v) return ''
    const perMin = (b.v - a.v) / (dt / 60)
    // FREEZE ON COMPLETION (2026-09-03): a full bar (done >= total) stops its
    // clock at the last count change (b.t) instead of ticking off the live
    // clock forever. Only a still-running bar measures elapsed to now.
    const complete = total != null && done >= total
    const endT = complete ? b.t : Date.now()
    const elapsed = fmtEta(Math.round((endT - a.t) / 1000))
    let out = t('c_setup.step3_districts.bar_rate', { rate: localeFmt.number(Math.round(perMin)), elapsed })
    if (total && done < total && perMin > 0) {
        out += t('c_setup.step3_districts.bar_left', { eta: fmtEta(Math.round((total - done) / perMin * 60)) })
    }
    return out
}
function liveClaimSecs(w) {
    if (w.claim_secs == null) return null
    // Anchor the lane's clock once per payload row; the 1 s tick moves it.
    if (!w._t0) w._t0 = Date.now() - w.claim_secs * 1000
    return Math.max(0, Math.round((Date.now() - w._t0) / 1000))
}
function workerElapsed(w) {
    void nowTick.value
    const s = liveClaimSecs(w)
    return s == null ? '' : fmtEta(s)
}
// LANE WARNINGS (operator ruling 2026-09-02): deadlines are warnings, not
// kills. Past the first threshold the lane turns amber, past the second
// red. The thresholds come from the payload (run.lane_warn_seconds); this
// page never hard-codes them.
const laneWarn = computed(() => {
    const t = run.value?.lane_warn_seconds
    return Array.isArray(t) && t.length >= 2 ? [Number(t[0]), Number(t[1])] : null
})
function laneLevel(w) {
    void nowTick.value
    const s = liveClaimSecs(w)
    if (s == null || !laneWarn.value) return 'normal'
    if (s >= laneWarn.value[1]) return 'red'
    if (s >= laneWarn.value[0]) return 'amber'
    return 'normal'
}
const laneTone = {
    normal: { label: 'text-gov-fg-strong',  clock: 'text-gov-fg-muted',  dot: 'bg-blue-400',  bar: 'bg-blue-500',  pulse: 'bg-blue-800' },
    amber:  { label: 'text-status-warning', clock: 'text-status-warning', dot: 'bg-amber-400', bar: 'bg-amber-500', pulse: 'bg-amber-700' },
    red:    { label: 'text-status-danger',   clock: 'text-status-danger',   dot: 'bg-red-400',   bar: 'bg-red-500',   pulse: 'bg-red-700' },
}
function laneTitle(w) {
    const warn = laneWarn.value
    if (!warn || w.claim_secs == null) return ''
    const base = t('c_setup.step3_districts.lane_title_base', { elapsed: workerElapsed(w), amber: fmtEta(warn[0]), red: fmtEta(warn[1]) })
    const lvl = laneLevel(w)
    if (lvl === 'red') return base + t('c_setup.step3_districts.lane_title_red', ' Past the second warning. Kill parks the scope in review.')
    if (lvl === 'amber') return base + t('c_setup.step3_districts.lane_title_amber', ' Past the first warning.')
    return base
}
// STABLE SLOTS (operator, 2026-08-29: "everything seems bouncing around"):
// each worker keeps a fixed row, sorted by its id — the label and clock
// change in place, the rows never reshuffle. A batch lane's bar fills with
// its real i/N progress parsed from the label; other claims pulse.
const workersStable = computed(() =>
    // Longest-running claim first (operator order 2026-08-30); the id
    // tiebreak keeps equal-age rows from swapping between polls.
    [...(autoscale.value?.workers_detail ?? [])].sort((a, b) =>
        (b.claim_secs ?? -1) - (a.claim_secs ?? -1) || String(a.id).localeCompare(String(b.id))))
// THE INGESTION GROUPING (operator, 2026-08-29: "look at the geodata
// notes"): lanes render under the work they advance, clustered by kind —
// the flat strip was unreadable. Batch lanes eat the two-cutter wall,
// cascade lanes hold the giants, assessment closes maps.
const laneGroups = computed(() => {
    const g = { batch: [], cascade: [], assess: [], other: [], idle: [] }
    for (const w of workersStable.value) {
        const l = w.claim_label ?? ''
        if (!l) g.idle.push(w)
        else if (l.startsWith('2-cut batch')) g.batch.push(w)
        else if (l.startsWith('assessing')) g.assess.push(w)
        else if (w.claim_type === 'scope' || l.includes('depth')) g.cascade.push(w)
        else g.other.push(w)
    }
    return g
})
function batchFill(w) {
    const m = /(\d+)\s*\/\s*(\d+)/.exec(w.claim_label ?? '')
    if (!m) return null
    return Math.min(100, Math.round(Number(m[1]) / Number(m[2]) * 100))
}
// IDLE-CAUSE NAMING (operator approval 2026-08-29): an idle slot names WHY
// from the run's own aggregates — never a bare "idle" when the cause is
// knowable. The smalls-never-stop law makes "only giants remain" the one
// honest long-idle state.
const idleCause = computed(() => {
    const r = run.value
    if (!r) return t('c_setup.step3_districts.idle_next', 'idle — next claim within seconds')
    const left = Math.max(0, (r.sweeps_total ?? 0) - (r.sweeps_done ?? 0))
    if (left === 0) return t('c_setup.step3_districts.idle_drained', 'idle — pile drained, closing out')
    if (r.light_pending === false) {
        return t('c_setup.step3_districts.idle_giants', { running: r.heavy_running ?? '?', cap: r.heavy_cap ?? '?' })
    }
    return t('c_setup.step3_districts.idle_next', 'idle — next claim within seconds')
})
// PHASE BREADCRUMB (operator approval 2026-08-29): the run's own stamps,
// each phase with its measured elapsed; the live phase ticks.
const phaseTrail = computed(() => {
    const r = run.value
    if (!r) return []
    void nowTick.value
    const t = (s) => (s ? Date.parse(s) : null)
    const stamps = [
        { key: 'queued',     at: t(r.created_at) },
        { key: 'sizing',     at: t(r.sizing_started_at) },
        { key: 'precompute', at: t(r.precompute_started_at) },
        { key: 'mapping',    at: t(r.mapping_started_at) },
        { key: 'done',       at: t(r.finished_at) },
    ].filter((p) => p.at !== null)
    return stamps.map((p, i) => {
        const end = i + 1 < stamps.length ? stamps[i + 1].at : (r.finished_at ? t(r.finished_at) : Date.now())
        const live = i === stamps.length - 1 && !r.finished_at
        return {
            key: p.key,
            live,
            elapsed: p.key === 'done' ? null : fmtEta(Math.max(0, Math.round((end - p.at) / 1000))),
        }
    })
})
const precompute = computed(() => autoscale.value?.precompute ?? null)
const runActive = computed(() => run.value && ['queued', 'sizing', 'mapping'].includes(run.value.status))

// THE STEP 3 CONTINUE (Wave 6 item 1): Step 3 is done when the map run is
// done (or the root map was activated by hand). Posts step3/complete, which
// advances the ladder counter, and follows the ladder to the next step that
// applies (4, or 6 when the scale choice skips it).
const continuing = ref(false)
const continueError = ref('')
const canContinue = computed(() =>
    (run.value && run.value.status === 'done') || (props.settings?.setup_step_completed ?? 0) >= 4)
async function continueToNext() {
    if (continuing.value) return
    continuing.value = true
    continueError.value = ''
    try {
        const res = await csrfFetch('/api/setup/wizard/step3/complete', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({}),
        })
        const json = await res.json().catch(() => ({}))
        if (!res.ok) { continueError.value = json.error || t('c_setup.step3_districts.err_refused', { status: res.status }); return }
        router.visit(json.next || '/setup')
    } catch (e) {
        continueError.value = String(e)
    } finally {
        continuing.value = false
    }
}
const precomputeOpen = computed(() =>
    precompute.value && (precompute.value.done + precompute.value.failed) < precompute.value.total)

function pollDelayMs() {
    const r = run.value
    const status = r?.status
    if (status === 'done' || status === 'failed') return null
    if (status === 'halted' || r?.paused_until) return POLL_SLOW_MS
    return POLL_FAST_MS
}

function scheduleNextPoll() {
    if (pollTimer) { clearTimeout(pollTimer); pollTimer = null }
    if (!pollArmed) return
    if (typeof document !== 'undefined' && document.hidden) return   // resumes on visibilitychange
    const delay = pollDelayMs()
    if (delay === null) { pollArmed = false; return }
    pollTimer = setTimeout(fetchAutoscale, delay)
}

async function fetchAutoscale() {
    if (pollInFlight) return
    pollInFlight = true
    const ctl = typeof AbortController !== 'undefined' ? new AbortController() : null
    pollAbort = ctl
    const abortTimer = ctl ? setTimeout(() => ctl.abort(), POLL_ABORT_MS) : null
    try {
        const res = await fetch('/api/setup/wizard/step3/autoscale-progress', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
            signal: ctl?.signal,
        })
        if (!res.ok) {
            autoscaleError.value = t('c_setup.step3_districts.err_load_progress', { status: res.status })
            return
        }
        autoscaleError.value = ''
        const data = await res.json()
        autoscale.value = data
        sampleSizing(autoscale.value?.run)
        {
            const r = autoscale.value?.run
            const p = autoscale.value?.precompute
            if (r) {
                trackBar('singles', r.singles_done)
                trackBar('sweeps', r.sweeps_done)
                // Scope-based rate (operator order 2026-08-30): one total,
                // every scope — leaves included, since a leaf IS one scope.
                trackBar('all_scopes', (r.singles_done ?? 0)
                    + (autoscale.value?.layers ?? []).reduce((s, l) => s + (l.scopes_done ?? 0), 0))
                trackBar('mint', r.maps_minted)
            }
            if (p) trackBar('precompute', p.done + p.failed)
            for (const l of (autoscale.value?.layers ?? [])) trackBar(`layer:${l.key}`, l.scopes_total ? l.scopes_done : l.done)
        }

        const status = autoscale.value?.run?.status
        // Terminal short-circuit only — halted/null keep polling (Resume or
        // an accept elsewhere must surface without a page reload).
        if (status === 'done' || status === 'failed') {
            stopPolling()
        }
    } catch (e) {
        autoscaleError.value = e?.name === 'AbortError'
            ? t('c_setup.step3_districts.err_aborted', { s: POLL_ABORT_MS / 1000 })
            : String(e)
    } finally {
        if (abortTimer) clearTimeout(abortTimer)
        pollAbort = null
        pollInFlight = false
        scheduleNextPoll()
    }
}

function startPolling() {
    pollArmed = true
    scheduleNextPoll()
}

function stopPolling() {
    pollArmed = false
    if (pollTimer) {
        clearTimeout(pollTimer)
        pollTimer = null
    }
}

function onVisibilityChange() {
    if (document.hidden) {
        if (pollTimer) { clearTimeout(pollTimer); pollTimer = null }
        return
    }
    if (pollArmed && !pollInFlight) fetchAutoscale()
}

async function haltRun() {
    if (!confirm(t('c_setup.step3_districts.halt_confirm', 'Halt the full-scale run? Workers stop at their next claim boundary; everything already committed stays. You can resume any time.'))) return
    actionBusy.value = true
    try {
        await csrfFetch('/api/setup/wizard/step3/autoscale-halt', { method: 'POST' })
        await fetchAutoscale()
        startPolling()
    } finally {
        actionBusy.value = false
    }
}

async function resumeRun(requeueReview = false) {
    actionBusy.value = true
    try {
        const res = await csrfFetch('/api/setup/wizard/step3/autoscale-resume', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ requeue_review: requeueReview }),
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok || !data.ok) {
            autoscaleError.value = data.error || t('c_setup.step3_districts.err_resume', { status: res.status })
            return
        }
        await fetchAutoscale()
        startPolling()
    } finally {
        actionBusy.value = false
    }
}

// Review requeue + drift recheck, per-row and all (operator order 2026-09-03).
// The review and drift lists live in the ~60 s cached snapshot, so a map queued
// back or rechecked-to-zero would otherwise linger in the list until the
// snapshot catches up (operator, 2026-09-03: "it did queue back but the row
// stuck around"). We hide it the instant the action succeeds and keep hiding it
// until a poll's payload confirms it is gone — then stop, so a map that later
// returns to review reappears. rowBusy is the row acting now (per-row spinner).
const rowBusy = ref('')
const clearedDriftIds = ref(new Set())   // drift maps rechecked to 0, hidden until the snapshot drops them

// NEVER HIDE THE REQUEUE (operator ruling 2026-09-09): show the live review
// list straight from the snapshot — NO local hiding. A review item stays
// visible and requeue-able for as long as it is in review, and one that
// redraws and returns to review reappears on the next poll. (Drift keeps its
// own transient hide below; the ruling was about review.)
const reviewItems = computed(() => autoscale.value?.review_items ?? [])
const driftItems = computed(() =>
    (autoscale.value?.drifted_items ?? []).filter(it => !clearedDriftIds.value.has(it.legislature_id)))
const reviewCount = computed(() =>
    Math.max(reviewItems.value.length, run.value?.attention_count ?? run.value?.review_count ?? 0))
const driftCount = computed(() => {
    const base = run.value?.drifted_done ?? (autoscale.value?.drifted_items?.length ?? 0)
    return Math.max(driftItems.value.length, base - clearedDriftIds.value.size)
})

// Stop hiding an id once the fresh payload no longer lists it (snapshot caught up).
watch(autoscale, (data) => {
    if (!data) return
    const dr = new Set((data.drifted_items ?? []).map(i => i.legislature_id))
    clearedDriftIds.value.forEach(id => { if (!dr.has(id)) clearedDriftIds.value.delete(id) })
})

async function postRowAction(url, ids) {
    if (ids && ids.length === 1) rowBusy.value = ids[0]; else actionBusy.value = true
    try {
        const res = await csrfFetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(ids ? { legislature_ids: ids } : {}),
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok || data.ok === false) {
            autoscaleError.value = data.error || t('c_setup.step3_districts.err_request', { status: res.status })
        }
        await fetchAutoscale()
        return data
    } finally {
        rowBusy.value = ''
        actionBusy.value = false
    }
}
async function requeueReview(ids = null) {
    // No local hide (operator ruling 2026-09-09): the immediate fetch + the
    // live snapshot govern; a still-in-review item stays visible and
    // requeue-able. ids=null requeues every review map server-side.
    await postRowAction('/api/setup/wizard/step3/requeue-review', ids)
}
async function recheckDrift(ids = null) {
    const data = await postRowAction('/api/setup/wizard/step3/recheck-drift', ids)
    if (data?.ok && Array.isArray(data.results)) {
        data.results.forEach(r => { if (r.drift === 0) clearedDriftIds.value.add(r.legislature_id) })
    }
}

// "Rewind mapping" — the UI door to `autoscale:revert` (UI↔CLI parity). Only
// offered on a HALTED run (the command's own guard), and the confirm dialog is
// the deliberate-intent gate the CLI's --force represents. Deletes generated
// maps, keeps sizing + precompute + boards + the audit chain, re-mints fresh
// founding drafts. The run stays halted; Resume carries it forward.
async function rewindRun() {
    if (!confirm(t('c_setup.step3_districts.rewind_confirm', 'Rewind mapping to the start?\n\nThis DELETES every autoscale-generated district map and re-mints fresh founding drafts. Sizing, the founding boards, and the precomputed adjacency are kept; adopted/operator maps are never touched. The run stays halted — press Resume when ready.'))) return
    actionBusy.value = true
    try {
        const res = await csrfFetch('/api/setup/wizard/step3/autoscale-revert', { method: 'POST' })
        const data = await res.json().catch(() => ({}))
        if (!res.ok || !data.ok) {
            autoscaleError.value = data.error || t('c_setup.step3_districts.err_rewind', { status: res.status })
            return
        }
        await fetchAutoscale()
        startPolling()
    } finally {
        actionBusy.value = false
    }
}

// ── Lane kill + auto-kill (operator ruling 2026-09-02) ───────────────────
// A kill is a request: the lane stops at its next boundary and the scope
// parks in review. Two clicks per kill (arm, then confirm) so one stray
// click never kills a lane; the arm lapses after a few seconds. Auto-kill
// is the unattended dial, stored on the run.
const KILL_ARM_MS = 6000
const killArmed = ref({})        // lease_id -> true after the first click
const killPending = ref({})      // lease_id -> true while the POST is in flight
const killSent = ref({})         // lease_id -> the claim label the kill was sent for
const killArmTimers = {}
function laneKey(w) { return w.lease_id ?? w.id }
function killState(w) {
    const k = laneKey(w)
    if (w.kill_requested || killSent.value[k] === (w.claim_label ?? '')) return 'requested'
    if (killPending.value[k]) return 'pending'
    if (killArmed.value[k]) return 'armed'
    return 'idle'
}
function disarmKill(k) {
    clearTimeout(killArmTimers[k])
    delete killArmTimers[k]
    if (killArmed.value[k]) {
        const next = { ...killArmed.value }
        delete next[k]
        killArmed.value = next
    }
}
async function killLane(w) {
    const k = laneKey(w)
    if (!killArmed.value[k]) {
        killArmed.value = { ...killArmed.value, [k]: true }
        clearTimeout(killArmTimers[k])
        killArmTimers[k] = setTimeout(() => disarmKill(k), KILL_ARM_MS)
        return
    }
    disarmKill(k)
    killPending.value = { ...killPending.value, [k]: true }
    try {
        const res = await csrfFetch(`/api/setup/wizard/step3/lanes/${encodeURIComponent(k)}/kill`, { method: 'POST' })
        const data = await res.json().catch(() => ({}))
        if (!res.ok || !data.ok) {
            autoscaleError.value = data.error || data.message || t('c_setup.step3_districts.err_kill', { status: res.status })
            return
        }
        killSent.value = { ...killSent.value, [k]: w.claim_label ?? '' }
        await fetchAutoscale()
    } catch (e) {
        autoscaleError.value = String(e)
    } finally {
        const next = { ...killPending.value }
        delete next[k]
        killPending.value = next
    }
}

const autoKillOn = ref(false)
const autoKillMinutes = ref(null)
const autoKillBusy = ref(false)
const autoKillError = ref('')
// Default when the operator switches it on with no stored value: twice the
// red threshold, in whole minutes (derived from the payload, never typed).
const autoKillDefaultMinutes = computed(() => {
    const t = laneWarn.value
    return t ? Math.max(1, Math.ceil((t[1] * 2) / 60)) : 30
})
watch(() => run.value?.auto_kill_minutes, (m) => {
    if (autoKillBusy.value) return          // the POST in flight owns the value
    autoKillOn.value = m != null
    if (m != null) autoKillMinutes.value = m
}, { immediate: true })
async function saveAutoKill() {
    autoKillError.value = ''
    let minutes = null
    if (autoKillOn.value) {
        minutes = Math.round(Number(autoKillMinutes.value))
        if (!Number.isFinite(minutes) || minutes < 1) {
            minutes = autoKillDefaultMinutes.value
            autoKillMinutes.value = minutes
        }
        // The endpoint accepts 1..1440 (one day); clamp before the POST so
        // a typed 5000 never round-trips as a 422.
        if (minutes > 1440) {
            minutes = 1440
            autoKillMinutes.value = minutes
        }
    }
    autoKillBusy.value = true
    try {
        const res = await csrfFetch('/api/setup/wizard/step3/auto-kill', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ minutes }),
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok || !data.ok) {
            // A 422 carries Laravel's `message`, other failures carry `error`.
            autoKillError.value = data.error || data.message || t('c_setup.step3_districts.err_autokill', { status: res.status })
            const m = run.value?.auto_kill_minutes ?? null   // back to what the run holds
            autoKillOn.value = m != null
            if (m != null) autoKillMinutes.value = m
            return
        }
        const m = data.auto_kill_minutes ?? null
        autoKillOn.value = m != null
        if (m != null) autoKillMinutes.value = m
    } catch (e) {
        autoKillError.value = String(e)
    } finally {
        autoKillBusy.value = false
    }
}
function toggleAutoKill(on) {
    autoKillOn.value = on
    if (on && !(Number(autoKillMinutes.value) >= 1)) autoKillMinutes.value = autoKillDefaultMinutes.value
    saveAutoKill()
}

// ── Number tweening (the Step-2 feel) ────────────────────────────────────
// The backend counts are fresh every 2 s poll; tween the displayed numbers
// between polls so counters roll instead of jumping (simplified from
// StackedProgressBars' P.1.1 tween — same ease-out, adaptive-free).
const _tweened = ref({})
const _anim = {}
function _easeOutCubic(t) { return 1 - Math.pow(1 - t, 3) }
function tweenTo(key, target) {
    const start = _tweened.value[key] ?? target
    if (start === target) { _tweened.value = { ..._tweened.value, [key]: target }; return }
    const st = { t0: performance.now(), start, target, dur: 1700 }
    if (_anim[key]?.frame) cancelAnimationFrame(_anim[key].frame)
    _anim[key] = st
    const stepFn = () => {
        const p = Math.min((performance.now() - st.t0) / st.dur, 1)
        const v = Math.round(st.start + (st.target - st.start) * _easeOutCubic(p))
        _tweened.value = { ..._tweened.value, [key]: v }
        if (p < 1) st.frame = requestAnimationFrame(stepFn)
    }
    st.frame = requestAnimationFrame(stepFn)
}
function shown(key, fallback = 0) {
    return localeFmt.number((_tweened.value[key] ?? fallback))
}
watch(autoscale, (data) => {
    const r = data?.run
    if (!r) return
    tweenTo('singles_done', r.singles_done ?? 0)
    tweenTo('sweeps_done', r.sweeps_done ?? 0)
    if (r.sized_live != null) tweenTo('sized_live', r.sized_live)
    // Rate/ETA tracks SCOPES when the layer has them (operator order
    // 2026-08-30): scope completions are the fluid unit, so the per-minute
    // rate and the "~left" estimate come from them.
    for (const l of data?.layers ?? []) {
        const v = l.units_total != null ? l.units_done : (l.scopes_total ? l.scopes_done : l.done)
        tweenTo(`layer:${l.key}`, v)
        trackBar(`layer:${l.key}`, v)
    }
    if (data?.precompute) tweenTo('precompute', data.precompute.done)
})

function fmtEta(seconds) {
    if (seconds == null) return '—'
    if (seconds < 90) return `${seconds}s`
    const h = Math.floor(seconds / 3600)
    const m = Math.round((seconds % 3600) / 60)
    if (h >= 48) return `${Math.floor(h / 24)}d ${h % 24}h`
    if (h >= 1) return `${h}h ${m}m`
    // The second hand survives the minute mark (operator order 2026-08-30):
    // "3m 42s", so the counter keeps visibly ticking.
    return `${Math.floor(seconds / 60)}m ${seconds % 60}s`
}

function pct(done, total) {
    if (!total) return 0
    return Math.min(100, Math.round((done / total) * 1000) / 10)
}

// Natural level names (operator order 2026-09-04): ADM numbers are developer
// vocabulary and never display. The lane strip and the lists show the same
// human labels the layer bars use. Mirrors SetupController::layerBars levelLabels.
const ADM_LABELS = [
    t('c_setup.step3_districts.adm_0', 'Planet'), t('c_setup.step3_districts.adm_1', 'Countries'),
    t('c_setup.step3_districts.adm_2', 'States / Provinces'), t('c_setup.step3_districts.adm_3', 'Counties'),
    t('c_setup.step3_districts.adm_4', 'Municipalities'), t('c_setup.step3_districts.adm_5', 'Townships'),
    t('c_setup.step3_districts.adm_6', 'Neighborhoods'),
]
function admLabel(level) {
    return ADM_LABELS[level] ?? t('c_setup.step3_districts.level_n', { n: level })
}

function layerLabel(l) {
    // Collapsed level rows carry their canonical name from the backend
    // (Planet, Countries, States / Provinces, ...). Legacy split rows keep
    // the old form until the payload refreshes.
    if (l.label) return l.label
    const kind = l.kind === 'single' ? t('c_setup.step3_districts.leaf_councils', 'leaf councils') : t('c_setup.step3_districts.sweeps', 'sweeps')
    return t('c_setup.step3_districts.layer_label', { level: admLabel(l.adm_level), kind })
}

const phaseLabel = computed(() => {
    if (!run.value) return ''
    switch (run.value.status) {
        case 'queued': return t('c_setup.step3_districts.phase_queued', 'Queued — the pump starts it within a minute')
        case 'sizing': return t('c_setup.step3_districts.phase_sizing', 'Phase A — sizing every legislature (cube-root law, True All Scale)')
        case 'mapping':
            return precomputeOpen.value
                ? t('c_setup.step3_districts.phase_mapping_precompute', 'Phase B — leaf councils + geometry precompute (borders paid once, not 48k times)')
                : t('c_setup.step3_districts.phase_mapping_drawing', 'Phase B — drawing every founding district map (trivials first, then biggest scopes first)')
        case 'done': return t('c_setup.step3_districts.phase_done', 'Complete — every jurisdiction has a legislature and a founding map')
        case 'halted': return t('c_setup.step3_districts.phase_halted', 'Halted by operator — resume any time')
        case 'failed': return t('c_setup.step3_districts.phase_failed', 'Failed — see the error below')
        default: return run.value.status
    }
})

onMounted(async () => {
    await fetchAutoscale()
    // ALWAYS arm unless the run is already terminal — a null or halted run
    // still polls (the old conditional arming was why the page froze until
    // a manual refresh).
    const status = run.value?.status
    if (status !== 'done' && status !== 'failed') {
        startPolling()
    }
    document.addEventListener('visibilitychange', onVisibilityChange)
})

onBeforeUnmount(() => {
    stopPolling()
    document.removeEventListener('visibilitychange', onVisibilityChange)
    pollAbort?.abort()
    for (const k of Object.keys(killArmTimers)) clearTimeout(killArmTimers[k])
})
</script>

<template>
    <div class="max-w-4xl mx-auto px-6 py-8 w-full">
            <Head :title="t('c_setup.step3_districts.heading', 'Build Your Districts')" />
            <SetupStepper :current="3" :completed="settings.setup_step_completed" :steps="settings.ladder" />

            <header class="mt-8 mb-6">
                <h1 class="text-3xl font-bold text-gov-fg mb-2">
                    {{ t('c_setup.step3_districts.heading', 'Build Your Districts') }}
                </h1>
                <p class="text-gov-fg-strong leading-relaxed" v-html="t('c_setup.step3_districts.intro', 'Accepting the map data kicked off the <strong>full-scale build</strong>: every jurisdiction gets a legislature sized by the cube-root law, and every legislature gets a founding district map — real mixed-autoseed sweeps for jurisdictions with constituents, single at-large councils for the leaves. You can walk away; the run self-heals from any crash within minutes and this page tracks it live.')"></p>
            </header>

            <!-- Autoscale run dashboard -->
            <section
                v-if="run"
                class="rounded-lg p-5 mb-6 border"
                :class="{
                    'bg-status-info/15 border-status-info/50': runActive,
                    'bg-status-success/15 border-status-success/50': run.status === 'done',
                    'bg-status-warning/15 border-status-warning/50': run.status === 'halted',
                    'bg-status-danger/15 border-status-danger/50': run.status === 'failed',
                }"
            >
                <!-- The phase title and the queued/sizing/precompute/mapping
                     timeline were removed (operator order 2026-09-04): the
                     phase reads from the section border + the layer bars, and
                     the phase timers were superseded by Step 2. Run controls
                     (Halt / Resume / Rewind) moved to the auto-kill row below. -->

                <!-- Headline counters -->
                <div class="grid grid-cols-2 md:grid-cols-3 gap-4 text-sm mb-4">
                    <div>
                        <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step3_districts.legislatures_sized', 'Legislatures sized') }}</div>
                        <div class="text-gov-fg text-lg font-semibold mt-1 tabular-nums">{{ localeFmt.number((run.sized_parents + run.sized_leaves)) }}</div>
                    </div>
                    <div>
                        <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step3_districts.sweep_rate', 'Sweep rate') }}</div>
                        <div class="text-gov-fg text-lg font-semibold mt-1 tabular-nums">
                            {{ run.sweeps_per_hour != null && run.sweeps_per_hour > 0 ? `${localeFmt.number(run.sweeps_per_hour)}/h` : '—' }}
                        </div>
                    </div>
                    <div>
                        <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step3_districts.eta', 'ETA') }}</div>
                        <div class="text-gov-fg text-lg font-semibold mt-1 tabular-nums">{{ fmtEta(run.eta_seconds) }}</div>
                    </div>
                </div>

                <!-- Overall progress bars -->
                <div class="space-y-3">
                    <!-- Live sizing bar: during Phase A the phase counters only
                         land at phase end — the legislatures count is the real
                         heartbeat, polled every 2s. -->
                    <!-- THE SIZING PASS as a real bar (operator order
                         2026-08-29): live parents count over the true total,
                         with rate / ETA / elapsed measured from this page's
                         own polls. While it runs, the row-count bar below
                         steps aside — a full database does not mean a
                         finished pass, and showing 100% mid-walk was ruled
                         misinformation. -->
                    <div v-if="parentsPassActive">
                        <div class="flex justify-between text-xs text-gov-fg-muted mb-1">
                            <span>{{ t('c_setup.step3_districts.sizing_pass', 'Sizing pass — parent legislatures (re-verifies every parent)') }}</span>
                            <span class="tabular-nums">
                                {{ localeFmt.number(run.sized_parents) }} / {{ localeFmt.number(run.parents_total) }}
                                <span v-if="sizingRatePerMin"> · {{ t('c_setup.step3_districts.per_min', '{n}/min', { named: { n: localeFmt.number(Math.round(sizingRatePerMin)) } }) }}</span>
                                <span> · {{ t('c_setup.step3_districts.eta', 'ETA') }} {{ fmtEta(sizingEtaSeconds) }}</span>
                                <span v-if="sizingElapsed != null"> · {{ fmtEta(sizingElapsed) }} {{ t('c_setup.step3_districts.elapsed', 'elapsed') }}</span>
                            </span>
                        </div>
                        <div class="h-2 bg-gov-border rounded overflow-hidden">
                            <div class="h-full bg-amber-500 transition-all" :style="{ width: pct(run.sized_parents, run.parents_total) + '%' }"></div>
                        </div>
                    </div>
                    <!-- Founding-map mint: the step between sizing and the
                         mapping flip. Bar appears the moment maps exist. -->
                    <div v-if="run.status === 'sizing' && run.maps_minted > 0 && run.maps_total">
                        <div class="flex justify-between text-xs text-gov-fg-muted mb-1">
                            <span>{{ t('c_setup.step3_districts.founding_maps_minted', 'Founding maps minted (one per legislature)') }}</span>
                            <span class="tabular-nums">{{ localeFmt.number(run.maps_minted) }} / {{ localeFmt.number(run.maps_total) }}{{ barTiming('mint', run.maps_minted, run.maps_total) }}</span>
                        </div>
                        <div class="h-2 bg-gov-border rounded overflow-hidden">
                            <div class="h-full bg-sky-500 transition-all" :style="{ width: pct(run.maps_minted, run.maps_total) + '%' }"></div>
                        </div>
                    </div>
                    <div v-if="run.sized_live != null && run.sizing_total && !parentsPassActive">
                        <div class="flex justify-between text-xs text-gov-fg-muted mb-1">
                            <span>{{ t('c_setup.step3_districts.legislature_rows', 'Legislature rows in database') }}</span>
                            <span class="tabular-nums">{{ shown('sized_live', run.sized_live) }} / {{ localeFmt.number(run.sizing_total) }}</span>
                        </div>
                        <div class="h-2 bg-gov-border rounded overflow-hidden">
                            <div class="h-full bg-emerald-500 transition-all" :style="{ width: pct(run.sized_live, run.sizing_total) + '%' }"></div>
                        </div>
                    </div>
                    <!-- ONE TOTAL, ALL SCOPES (operator order 2026-08-30):
                         precompute retired to ingestion; leaf councils and
                         sweeps merged — a leaf IS one scope by definition,
                         so the single bar counts every scope on the planet
                         and moves at the true machine rate. -->
                    <div>
                        <div class="flex justify-between text-xs text-gov-fg-muted mb-1">
                            <span>{{ t('c_setup.step3_districts.scopes', 'Scopes') }}</span>
                            <!-- Total counts every future scope too: an
                                 unmaterialized sweep map holds at least its
                                 own root scope, so each layer contributes
                                 max(scopes seen, jurisdictions) and the
                                 planet reads ~940k, growing as giants
                                 materialize their sub-scopes. -->
                            <span class="tabular-nums">{{ localeFmt.number(((run.singles_done ?? 0) + layers.reduce((s, l) => s + (l.scopes_done ?? 0), 0))) }} / {{ localeFmt.number(layers.reduce((s, l) => s + (l.units_total ?? Math.max(l.scopes_total ?? 0, l.total ?? 0)), 0)) }}{{ barTiming('all_scopes', (run.singles_done ?? 0) + layers.reduce((s, l) => s + (l.scopes_done ?? 0), 0), layers.reduce((s, l) => s + (l.units_total ?? Math.max(l.scopes_total ?? 0, l.total ?? 0)), 0)) }}</span>
                        </div>
                        <div class="h-2 bg-gov-border rounded overflow-hidden">
                            <div class="h-full bg-blue-500 transition-all" :style="{ width: pct((run.singles_done ?? 0) + layers.reduce((s, l) => s + (l.scopes_done ?? 0), 0), layers.reduce((s, l) => s + (l.units_total ?? Math.max(l.scopes_total ?? 0, l.total ?? 0)), 0)) + '%' }"></div>
                        </div>
                    </div>
                </div>

                <!-- Per-ADM-layer bars (operator orders 2026-09-02 / 2026-09-05):
                     one bar per level, segmented by class in a FIXED visual
                     order, left to right — at-large district maps |
                     constituent-split maps | constituent panel maps (Type B)
                     | line-split maps — each segment filled by that class's
                     done count over the level's units; the void on the right
                     is what the level still owes. The processing order
                     differs (trivials, then composites with their panel map
                     last, then line-splits); the picture always fills left to
                     right. -->
                <div v-if="layers.length" class="mt-4 border-t border-gov-border-strong/50 pt-3">
                    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 mb-2">
                        <div class="text-gov-fg-muted text-xs uppercase tracking-wide">{{ t('c_setup.step3_districts.by_layer', 'By layer') }}</div>
                        <div class="flex flex-wrap items-center gap-3 text-[11px] text-gov-fg-muted">
                            <span class="flex items-center gap-1"><span class="inline-block w-2 h-2 rounded-sm bg-teal-500"></span>{{ t('c_setup.step3_districts.legend_at_large', 'At-Large District Maps') }}</span>
                            <span class="flex items-center gap-1"><span class="inline-block w-2 h-2 rounded-sm bg-violet-500"></span>{{ t('c_setup.step3_districts.legend_constituent_split', 'Constituent-Split Maps') }}</span>
                            <span class="flex items-center gap-1"><span class="inline-block w-2 h-2 rounded-sm bg-pink-500"></span>{{ t('c_setup.step3_districts.legend_constituent_panel', 'Constituent Panel Maps') }}</span>
                            <span class="flex items-center gap-1"><span class="inline-block w-2 h-2 rounded-sm bg-sky-500"></span>{{ t('c_setup.step3_districts.legend_line_split', 'Line-Split Maps') }}</span>
                        </div>
                    </div>
                    <div class="space-y-2">
                        <div v-for="l in layers" :key="l.key">
                            <div class="flex justify-between text-xs mb-0.5"
                                 :class="l.status === 'done' ? 'text-gov-fg-muted' : 'text-gov-fg-muted'">
                                <span>
                                    <span v-if="l.status === 'done'" class="text-emerald-500 me-1">✓</span>
                                    <span v-else-if="l.status === 'running'" class="inline-block w-1.5 h-1.5 rounded-full bg-blue-400 animate-pulse me-1"></span>
                                    {{ layerLabel(l) }}
                                    <span v-if="l.review" class="text-status-warning ms-1">· {{ t('c_setup.step3_districts.n_review', { n: l.review }) }}</span>
                                </span>
                                <span class="tabular-nums">
                                    <template v-if="l.units_total != null">{{ shown(`layer:${l.key}`, l.units_done) }} / {{ localeFmt.number(l.units_total) }}{{ l.status === 'running' ? barTiming(`layer:${l.key}`, l.units_done, l.units_total) : '' }}</template>
                                    <template v-else-if="l.scopes_total">{{ shown(`layer:${l.key}`, l.scopes_done) }} / {{ localeFmt.number(l.scopes_total) }} {{ t('c_setup.step3_districts.scopes_lower', 'scopes') }} · {{ localeFmt.number(l.done) }} / {{ localeFmt.number(l.total) }}{{ l.status === 'running' ? barTiming(`layer:${l.key}`, l.scopes_done, l.scopes_total) : '' }}</template>
                                    <template v-else>{{ shown(`layer:${l.key}`, l.done) }} / {{ localeFmt.number(l.total) }}{{ l.status === 'running' ? barTiming(`layer:${l.key}`, l.done, l.total) : '' }}</template>
                                </span>
                            </div>
                            <div v-if="l.units_total != null" class="h-1.5 bg-gov-border rounded overflow-hidden flex"
                                 :title="t('c_setup.step3_districts.layer_bar_title', { trivialDone: localeFmt.number(l.trivial_done), trivialTotal: localeFmt.number(l.trivial_total), compDone: localeFmt.number(l.comp_done), compTotal: localeFmt.number(l.comp_total), panelDone: localeFmt.number((l.panel_done ?? 0)), panelTotal: localeFmt.number((l.panel_total ?? 0)), lineDone: localeFmt.number(l.line_done), lineTotal: localeFmt.number(l.line_total) })">
                                <div class="h-full bg-teal-500 transition-all"   :style="{ width: pct(l.trivial_done, l.units_total) + '%' }"></div>
                                <div class="h-full bg-violet-500 transition-all" :style="{ width: pct(l.comp_done, l.units_total) + '%' }"></div>
                                <div class="h-full bg-pink-500 transition-all"   :style="{ width: pct(l.panel_done ?? 0, l.units_total) + '%' }"></div>
                                <div class="h-full bg-sky-500 transition-all"    :style="{ width: pct(l.line_done, l.units_total) + '%' }"></div>
                            </div>
                            <div v-else class="h-1.5 bg-gov-border rounded overflow-hidden">
                                <div class="h-full transition-all"
                                     :class="l.kind === 'single' ? 'bg-teal-500' : 'bg-blue-500'"
                                     :style="{ width: pct(l.scopes_total ? l.scopes_done : l.done, l.scopes_total || l.total) + '%' }"></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Drift is always wrong (operator ruling 2026-07-26, 0e9eda0). -->
                <p v-if="run.drifted_done > 0" class="text-status-warning text-xs mt-3">
                    {{ t('c_setup.step3_districts.drift_note', { n: localeFmt.number(run.drifted_done), net: (run.net_drift > 0 ? '+' : '') + localeFmt.number(run.net_drift) }) }}
                </p>

                <p v-if="run.last_error" class="text-status-danger text-xs mt-3 font-mono break-all">
                    {{ t('c_setup.step3_districts.last_error', { error: run.last_error }) }}
                </p>

                <!-- THE WORKER STRIP: one honest line per live worker — what
                     each one holds RIGHT NOW (fast sweeps blink through the
                     scope list below; this never lies about the pool). -->
                <!-- Workers as live bars (operator order 2026-08-29: the
                     geodata idiom — each lane is a bar naming its claim with
                     a ticking clock, never a hex-id listing; the id survives
                     as a small suffix). No per-claim totals exist for these
                     units, so the fill is the ingestion panel's honest
                     working-pulse sliver. -->
                <!-- LANE WARNINGS + AUTO-KILL (operator ruling 2026-09-02):
                     deadlines are warnings. A lane turns amber past the
                     first threshold and red past the second; the thresholds
                     come from the payload. Auto-kill is the unattended
                     dial: a lane past N minutes on one claim is killed and
                     its scope parks in review. Stored on the run. -->
                <div v-if="run.status !== 'done' && run.status !== 'failed'" class="mt-4 border-t border-gov-border-strong/50 pt-3">
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-xs">
                        <!-- One label per control: the label owns the
                             checkbox only; the minutes input carries its
                             own accessible name. -->
                        <div class="flex items-center gap-2 text-gov-fg-strong select-none">
                            <label class="flex items-center gap-2">
                                <input type="checkbox"
                                       class="rounded border-gov-border-strong bg-gov-border"
                                       :checked="autoKillOn"
                                       :disabled="autoKillBusy"
                                       @change="toggleAutoKill($event.target.checked)" />
                                <span>{{ t('c_setup.step3_districts.autokill_after', 'Auto-kill a lane after') }}</span>
                            </label>
                            <input type="number" min="1" max="1440" step="1"
                                   :aria-label="t('c_setup.step3_districts.autokill_minutes_aria', 'Auto-kill minutes on one claim')"
                                   class="w-16 rounded bg-gov-border border border-gov-border-strong px-1.5 py-0.5 text-gov-fg tabular-nums disabled:opacity-50"
                                   v-model.number="autoKillMinutes"
                                   :placeholder="autoKillDefaultMinutes"
                                   :disabled="!autoKillOn || autoKillBusy"
                                   @change="saveAutoKill" />
                            <span>{{ t('c_setup.step3_districts.autokill_min_on_claim', 'min on one claim') }}</span>
                            <span v-if="autoKillBusy" class="text-gov-fg-muted">{{ t('c_setup.step3_districts.autokill_saving', 'saving') }}</span>
                            <span v-else-if="run.auto_kill_minutes != null" class="text-status-success">{{ t('c_setup.step3_districts.autokill_on', { n: run.auto_kill_minutes }) }}</span>
                            <span v-else class="text-gov-fg-muted">{{ t('c_setup.step3_districts.autokill_off', 'off') }}</span>
                        </div>
                        <!-- Workers count (moved here 2026-09-04): beside the
                             auto-kill control, not a headline stat. -->
                        <div v-if="run.workers_target" class="flex items-center gap-1.5 text-gov-fg-strong">
                            <span class="text-gov-fg-muted uppercase tracking-wide">{{ t('c_setup.step3_districts.workers', 'Workers') }}</span>
                            <span class="tabular-nums font-semibold text-gov-fg">{{ run.workers }}<span class="text-gov-fg-muted font-normal">/{{ run.workers_target }}</span></span>
                            <span v-if="run.paused_until" class="text-status-warning">{{ t('c_setup.step3_districts.paused_pg', 'paused (pg recovering)') }}</span>
                        </div>
                        <!-- Run controls (moved here 2026-09-04): Halt / Resume /
                             Rewind share the row with workers + auto-kill. -->
                        <div class="flex items-center gap-2 ms-auto">
                            <button
                                v-if="runActive && !run.halt_requested"
                                @click="haltRun"
                                :disabled="actionBusy"
                                class="px-3 py-1 rounded border border-amber-700 text-status-warning hover:bg-status-warning/25 transition-colors"
                            >
                                {{ t('c_setup.step3_districts.btn_halt', 'Halt') }}
                            </button>
                            <span v-else-if="runActive && run.halt_requested" class="text-status-warning italic">
                                {{ t('c_setup.step3_districts.halting_boundary', 'halting at the next boundary…') }}
                            </span>
                            <button
                                v-if="run.status === 'halted'"
                                @click="resumeRun(false)"
                                :disabled="actionBusy"
                                class="px-3 py-1 rounded border border-emerald-700 text-status-success hover:bg-status-success/25 transition-colors"
                            >
                                {{ t('c_setup.step3_districts.btn_resume', 'Resume') }}
                            </button>
                            <button
                                v-if="run.status === 'halted'"
                                @click="rewindRun"
                                :disabled="actionBusy"
                                class="px-3 py-1 rounded border border-rose-700 text-status-danger hover:bg-status-danger/25 transition-colors"
                                :title="t('c_setup.step3_districts.rewind_title', 'Delete generated maps and re-mint fresh founding drafts (sizing + precompute kept)')"
                            >
                                {{ t('c_setup.step3_districts.btn_rewind', 'Rewind mapping') }}
                            </button>
                        </div>
                    </div>
                    <p v-if="laneWarn" class="text-gov-fg-muted mt-1.5">
                        {{ t('c_setup.step3_districts.lane_warn_note', { amber: fmtEta(laneWarn[0]), red: fmtEta(laneWarn[1]) }) }}
                    </p>
                    <p v-if="autoKillError" class="text-status-danger text-xs mt-1">{{ autoKillError }}</p>
                </div>

                <div v-if="autoscale.workers_detail?.length" class="mt-4 border-t border-gov-border-strong/50 pt-3">
                    <!-- Workers heading + per-group titles removed (operator
                         order 2026-09-04): the lanes speak for themselves; the
                         grouping order is kept, the labels dropped. -->
                    <div class="space-y-3">
                        <div v-for="grp in [
                                { key: 'batch',   list: laneGroups.batch },
                                { key: 'cascade', list: laneGroups.cascade },
                                { key: 'assess',  list: laneGroups.assess },
                                { key: 'other',   list: laneGroups.other },
                                { key: 'idle',    list: laneGroups.idle },
                             ].filter(x => x.list.length)" :key="grp.key">
                    <ul class="space-y-1.5">
                        <!-- Lane color by claim age against run.lane_warn_seconds
                             (normal, amber, red). Kill is two clicks: arm,
                             then confirm; "kill requested" once the lane
                             holds the flag. -->
                        <li v-for="w in grp.list" :key="w.id"
                            class="text-xs bg-gov-border/60 rounded px-2.5 py-2"
                            :class="{ 'ring-1 ring-amber-700/60': laneLevel(w) === 'amber', 'ring-1 ring-red-700/70': laneLevel(w) === 'red' }"
                            :title="laneTitle(w)">
                            <div class="flex items-center justify-between mb-1">
                                <span class="flex items-center gap-2 min-w-0">
                                    <span class="w-1.5 h-1.5 rounded-full shrink-0"
                                          :class="w.claim_label ? [laneTone[laneLevel(w)].dot, 'animate-pulse'] : 'bg-gray-600'" aria-hidden="true" />
                                    <!-- Scope in hand, linked, breadcrumbed under
                                         its map (operator order 2026-09-04): the
                                         map prefix shows only when it differs
                                         from the scope (composites), then the
                                         work phase from the claim label. -->
                                    <span v-if="w.scope_slug" class="truncate min-w-0" :class="laneTone[laneLevel(w)].label">
                                        <template v-if="w.map_slug && w.map_name && w.map_name !== w.scope_name">
                                            <a :href="`/legislatures/${w.map_slug}`" target="_blank" class="text-gov-fg-muted hover:text-gov-fg-strong underline-offset-2 hover:underline">{{ w.map_name }}</a><span class="text-gov-fg-subtle"> › </span>
                                        </template>
                                        <a :href="`/legislatures/${w.scope_slug}`" target="_blank" class="font-medium underline-offset-2 hover:underline">{{ w.scope_name }}</a>
                                        <span v-if="w.adm_level != null" class="text-gov-fg-muted ms-1">{{ admLabel(w.adm_level) }}</span>
                                        <span v-if="lanePhase(w)" class="text-gov-fg-muted"> · {{ lanePhase(w) }}</span>
                                    </span>
                                    <span v-else-if="w.claim_label" class="font-medium truncate" :class="laneTone[laneLevel(w)].label">{{ w.claim_label }}</span>
                                    <span v-else class="text-gov-fg-muted italic">{{ idleCause }}</span>
                                </span>
                                <span class="flex items-center gap-2 tabular-nums shrink-0 ms-3" :class="laneTone[laneLevel(w)].clock">
                                    <template v-if="w.claim_label">
                                        <span>{{ workerElapsed(w) }} {{ t('c_setup.step3_districts.on_claim', 'on claim') }}<span v-if="laneLevel(w) !== 'normal'"> {{ t('c_setup.step3_districts.lane_warning_paren', { level: laneLevel(w) }) }}</span></span>
                                        <span v-if="killState(w) === 'requested'" class="text-status-danger italic">{{ t('c_setup.step3_districts.kill_requested', 'kill requested') }}</span>
                                        <button v-else
                                                type="button"
                                                @click="killLane(w)"
                                                :disabled="killState(w) === 'pending' || run.status === 'done' || run.status === 'failed'"
                                                class="px-2 py-0.5 rounded border transition-colors disabled:opacity-50"
                                                :class="killState(w) === 'armed'
                                                    ? 'border-status-danger bg-status-danger/15 text-[var(--status-danger-fg)]'
                                                    : 'border-gov-border-strong text-gov-fg-strong hover:border-red-600 hover:text-[var(--status-danger-fg)]'"
                                                :title="killState(w) === 'armed'
                                                    ? t('c_setup.step3_districts.kill_title_armed', 'Click again to kill this lane. The scope parks in review.')
                                                    : t('c_setup.step3_districts.kill_title_idle', 'Kill this lane at its next boundary. Two clicks.')">
                                            {{ killState(w) === 'pending' ? t('c_setup.step3_districts.kill_killing', 'Killing') : (killState(w) === 'armed' ? t('c_setup.step3_districts.kill_confirm', 'Confirm kill') : t('c_setup.step3_districts.kill', 'Kill')) }}
                                        </button>
                                        <span>·</span>
                                    </template>
                                    <span class="font-mono text-gov-fg-muted">{{ w.id }}</span>
                                </span>
                            </div>
                            <div class="h-1.5 bg-gov-surface rounded overflow-hidden">
                                <div v-if="batchFill(w) !== null"
                                     class="h-full rounded transition-all duration-700"
                                     :class="laneTone[laneLevel(w)].bar"
                                     :style="{ width: batchFill(w) + '%' }" />
                                <div v-else-if="w.claim_label" class="h-full w-1/4 rounded animate-pulse" :class="laneTone[laneLevel(w)].pulse" />
                                <div v-else class="h-full w-0" />
                            </div>
                        </li>
                    </ul>
                        </div>
                    </div>
                </div>

                <!-- "Sweeping now" removed (operator order 2026-09-04): each
                     lane in the Workers strip now names its scope in hand as a
                     link, breadcrumbed under its map, so the flat list was
                     redundant. -->

                <!-- Review list -->
                <div v-if="reviewItems.length" class="mt-4 border-t border-gov-border-strong/50 pt-3">
                    <div class="flex items-center justify-between mb-2">
                        <div class="text-status-warning text-xs uppercase tracking-wide">
                            {{ t('c_setup.step3_districts.needs_attention', { n: localeFmt.number(reviewCount) }) }}
                        </div>
                        <div class="flex items-center gap-2">
                            <!-- Queue all back is visible MID-RUN (operator order
                                 2026-09-03): put every review map back on the pile
                                 at priority without resuming. The halted-state
                                 button still resumes and requeues in one step. -->
                            <button
                                v-if="runActive"
                                @click="requeueReview()"
                                :disabled="actionBusy"
                                class="text-xs px-2 py-1 rounded border border-amber-700 text-[var(--status-warning-fg)] hover:bg-status-warning/25 transition-colors disabled:opacity-50"
                            >
                                {{ t('c_setup.step3_districts.requeue_all', 'Requeue all') }}
                            </button>
                            <button
                                v-else
                                @click="resumeRun(true)"
                                :disabled="actionBusy"
                                class="text-xs px-2 py-1 rounded border border-gov-border-strong text-gov-fg-strong hover:bg-gov-border transition-colors"
                            >
                                {{ t('c_setup.step3_districts.retry_all_review', 'Retry all review items') }}
                            </button>
                        </div>
                    </div>
                    <div class="max-h-64 overflow-y-auto">
                        <SortedRows :rows="reviewItems" :pick="false" v-slot="{ rows: sortedRows, sort: tableSort }"><table class="w-full text-xs text-start">
                            <thead class="text-gov-fg-muted uppercase">
                                <tr>
                                    <SortTh :sort="tableSort" col="jurisdiction_name" class="py-1 pe-2">{{ t('c_setup.step3_districts.th_legislature', 'Legislature') }}</SortTh>
                                    <SortTh :sort="tableSort" col="kind" class="py-1 pe-2">{{ t('c_setup.step3_districts.th_kind', 'Kind') }}</SortTh>
                                    <SortTh :sort="tableSort" col="status" class="py-1 pe-2">{{ t('c_setup.step3_districts.th_status', 'Status') }}</SortTh>
                                    <SortTh :sort="tableSort" col="reason" class="py-1 pe-2">{{ t('c_setup.step3_districts.th_reason', 'Reason') }}</SortTh>
                                    <th class="py-1 text-end">{{ t('c_setup.step3_districts.th_action', 'Action') }}</th>
                                </tr>
                            </thead>
                            <tbody class="text-gov-fg-strong">
                                <tr v-for="it in sortedRows" :key="it.legislature_id" class="border-t border-gov-border">
                                    <td class="py-1.5 pe-2 whitespace-nowrap">
                                        <a :href="`/legislatures/${it.jurisdiction_slug}`" target="_blank"
                                           class="text-status-warning hover:text-[var(--status-warning-fg)] underline-offset-2 hover:underline">
                                            {{ it.jurisdiction_name }}
                                        </a>
                                        <span class="text-gov-fg-muted"> {{ admLabel(it.adm_level) }}</span>
                                    </td>
                                    <td class="py-1.5 pe-2">{{ it.kind === 'sweep' ? t('c_setup.step3_districts.kind_sweep', 'sweep') : t('c_setup.step3_districts.kind_single', 'single') }}</td>
                                    <td class="py-1.5 pe-2">{{ it.status }}</td>
                                    <td class="py-1.5 pe-2 text-gov-fg-muted">{{ it.reason || '—' }}</td>
                                    <td class="py-1.5 ps-2 text-end whitespace-nowrap">
                                        <button
                                            @click="requeueReview([it.legislature_id])"
                                            :disabled="actionBusy || rowBusy === it.legislature_id"
                                            class="text-[11px] px-2 py-0.5 rounded border border-amber-700 text-[var(--status-warning-fg)] hover:bg-status-warning/25 transition-colors disabled:opacity-50"
                                        >
                                            {{ rowBusy === it.legislature_id ? t('c_setup.step3_districts.requeuing', 'Requeuing…') : t('c_setup.step3_districts.requeue', 'Requeue') }}
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table></SortedRows>
                    </div>
                </div>

                <!-- Drifted-done drilldown (operator order 2026-08-29): every
                     completed map whose NET seat total misses the budget,
                     clickable straight into its mapper like the review list.
                     Pure bonus-lift maps net to zero and never appear here. -->
                <div v-if="driftItems.length" class="mt-4 border-t border-gov-border-strong/50 pt-3">
                    <div class="flex items-center justify-between mb-2">
                        <div class="text-status-danger text-xs uppercase tracking-wide">
                            {{ t('c_setup.step3_districts.completed_drift', { n: localeFmt.number(driftCount) }) }}
                        </div>
                        <!-- Recheck all recomputes every drifted map's seated total
                             from its current districts (operator order 2026-09-03):
                             a map hand-fixed in the mapper to sum exactly drops off
                             this list. No redraw — manual work is preserved. -->
                        <button
                            @click="recheckDrift()"
                            :disabled="actionBusy"
                            class="text-xs px-2 py-1 rounded border border-rose-700 text-[var(--status-danger-fg)] hover:bg-status-danger/25 transition-colors disabled:opacity-50"
                        >
                            {{ t('c_setup.step3_districts.recheck_all', 'Recheck all') }}
                        </button>
                    </div>
                    <div class="max-h-64 overflow-y-auto">
                        <SortedRows :rows="driftItems" :pick="false" v-slot="{ rows: sortedRows, sort: tableSort }"><table class="w-full text-xs text-start">
                            <thead class="text-gov-fg-muted uppercase">
                                <tr>
                                    <SortTh :sort="tableSort" col="jurisdiction_name" class="py-1 pe-2">{{ t('c_setup.step3_districts.th_legislature', 'Legislature') }}</SortTh>
                                    <SortTh :sort="tableSort" col="seats_expected" class="py-1 pe-2">{{ t('c_setup.step3_districts.th_expected', 'Expected') }}</SortTh>
                                    <SortTh :sort="tableSort" col="seats_seated" class="py-1 pe-2">{{ t('c_setup.step3_districts.th_seated', 'Seated') }}</SortTh>
                                    <SortTh :sort="tableSort" col="drift" class="py-1 pe-2">{{ t('c_setup.step3_districts.th_net_drift', 'Net drift') }}</SortTh>
                                    <th class="py-1 text-end">{{ t('c_setup.step3_districts.th_action', 'Action') }}</th>
                                </tr>
                            </thead>
                            <tbody class="text-gov-fg-strong">
                                <tr v-for="it in sortedRows" :key="it.legislature_id" class="border-t border-gov-border">
                                    <td class="py-1.5 pe-2 whitespace-nowrap">
                                        <a :href="it.map_id ? `/legislatures/${it.jurisdiction_slug}/districts?map=${it.map_id}` : `/legislatures/${it.jurisdiction_slug}`"
                                           target="_blank"
                                           class="text-status-danger hover:text-[var(--status-danger-fg)] underline-offset-2 hover:underline">
                                            {{ it.jurisdiction_name }}
                                        </a>
                                        <span class="text-gov-fg-muted"> {{ admLabel(it.adm_level) }}</span>
                                    </td>
                                    <td class="py-1.5 pe-2">{{ it.seats_expected }}</td>
                                    <td class="py-1.5 pe-2">{{ it.seats_seated }}</td>
                                    <td class="py-1.5 pe-2" :class="it.drift > 0 ? 'text-status-warning' : 'text-status-danger'">
                                        {{ it.drift > 0 ? '+' + it.drift : it.drift }}
                                    </td>
                                    <td class="py-1.5 ps-2 text-end whitespace-nowrap">
                                        <button
                                            @click="recheckDrift([it.legislature_id])"
                                            :disabled="actionBusy || rowBusy === it.legislature_id"
                                            class="text-[11px] px-2 py-0.5 rounded border border-rose-700 text-[var(--status-danger-fg)] hover:bg-status-danger/25 transition-colors disabled:opacity-50"
                                        >
                                            {{ rowBusy === it.legislature_id ? t('c_setup.step3_districts.rechecking', 'Rechecking…') : t('c_setup.step3_districts.recheck', 'Recheck') }}
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table></SortedRows>
                    </div>
                </div>
            </section>

            <div v-else-if="autoscaleError" class="bg-status-danger/15 border border-status-danger rounded p-4 text-sm text-[var(--status-danger-fg)] mb-6">
                {{ autoscaleError }}
            </div>

            <!-- Phase 2 — the world build (no run yet): the same numbers the
                 accept gate verifies, live. -->
            <section
                v-else-if="worldBuild"
                class="rounded-lg p-5 mb-6 border bg-gov-surface/60 border-gov-border"
            >
                <div class="flex items-center justify-between gap-3 mb-3">
                    <h2 class="font-semibold text-gov-fg">{{ t('c_setup.step3_districts.world_build', 'World build') }}</h2>
                    <span
                        :class="worldBuild.status === 'complete' ? 'text-status-success' : 'text-status-info'"
                        class="text-xs uppercase tracking-wide"
                    >{{ worldBuild.status }}</span>
                </div>
                <div v-if="worldBuild.report" class="grid grid-cols-2 md:grid-cols-3 gap-3 text-sm">
                    <div class="bg-gov-border/60 rounded p-3">
                        <div class="text-gov-fg-muted text-xs uppercase mb-1">{{ t('c_setup.step3_districts.wb_apportionment', 'Apportionment') }}</div>
                        <div class="text-gov-fg">{{ localeFmt.number(worldBuild.report.apportionment.done) }} / {{ localeFmt.number(worldBuild.report.apportionment.total) }}</div>
                        <div v-if="worldBuild.report.apportionment.refusals > 0" class="text-status-warning text-xs mt-1">{{ t('c_setup.step3_districts.wb_gate_refusals', { n: worldBuild.report.apportionment.refusals }) }}</div>
                    </div>
                    <div class="bg-gov-border/60 rounded p-3">
                        <div class="text-gov-fg-muted text-xs uppercase mb-1">{{ t('c_setup.step3_districts.wb_borders', 'Borders precomputed') }}</div>
                        <div class="text-gov-fg">{{ localeFmt.number((worldBuild.report.adjacency.total - worldBuild.report.adjacency.open)) }} / {{ localeFmt.number(worldBuild.report.adjacency.total) }}</div>
                    </div>
                    <div class="bg-gov-border/60 rounded p-3">
                        <div class="text-gov-fg-muted text-xs uppercase mb-1">{{ t('c_setup.step3_districts.wb_founding_maps', 'Founding maps') }}</div>
                        <div class="text-gov-fg">{{ worldBuild.report.maps.unstamped === 0 ? t('c_setup.step3_districts.wb_all_stamped', 'all stamped') : t('c_setup.step3_districts.wb_n_unstamped', { n: localeFmt.number(worldBuild.report.maps.unstamped) }) }}</div>
                    </div>
                    <div class="bg-gov-border/60 rounded p-3">
                        <div class="text-gov-fg-muted text-xs uppercase mb-1">{{ t('c_setup.step3_districts.wb_legislatures', 'Legislatures') }}</div>
                        <div class="text-gov-fg">{{ worldBuild.report.legislatures.missing_headers === 0 ? t('c_setup.step3_districts.wb_all_covered', 'all covered') : t('c_setup.step3_districts.wb_n_uncovered', { n: localeFmt.number(worldBuild.report.legislatures.missing_headers) }) }}</div>
                    </div>
                    <div class="bg-gov-border/60 rounded p-3">
                        <div class="text-gov-fg-muted text-xs uppercase mb-1">{{ t('c_setup.step3_districts.wb_block_keys', 'Block keys') }}</div>
                        <div class="text-gov-fg">{{ worldBuild.report.block_keys_missing === 0 ? t('c_setup.step3_districts.wb_stamped', 'stamped') : t('c_setup.step3_districts.wb_n_missing', { n: localeFmt.number(worldBuild.report.block_keys_missing) }) }}</div>
                    </div>
                    <div class="bg-gov-border/60 rounded p-3">
                        <div class="text-gov-fg-muted text-xs uppercase mb-1">{{ t('c_setup.step3_districts.wb_board', 'Bootstrap board') }}</div>
                        <div class="text-gov-fg">{{ worldBuild.report.board ? t('c_setup.step3_districts.wb_seated', 'seated') : t('c_setup.step3_districts.wb_missing', 'missing') }}</div>
                    </div>
                </div>
                <p v-if="worldBuild.status === 'complete'" class="text-status-success text-sm mt-3">
                    {{ t('c_setup.step3_districts.wb_complete', 'Phase 2 is complete. Accepting the map data starts the drawing immediately.') }}
                </p>
            </section>

            <!-- MAP QUALITY (operator order 2026-09-05): the planet's quality
                 aggregates once a run is done, in the map view's MAP QUALITY
                 style — Type A district maps beside Type B panel maps, each
                 section a count and a population per row. Cached on the run
                 row by the done flip (MapQualityStatsJob) or by
                 `autoscale:quality-stats`; the poll only reads it. -->
            <section v-if="run && (run.status === 'done' || quality)"
                     class="rounded-lg mb-6 border bg-gov-surface border-gov-border">
                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-5 pt-4 pb-2">
                    <div class="flex items-baseline gap-3">
                        <h2 class="text-status-info text-xs font-bold uppercase tracking-wide">{{ t('c_setup.step3_districts.map_quality', 'Map Quality') }}</h2>
                        <span v-if="quality" class="text-gov-fg-muted text-[10px]">{{ t('c_setup.step3_districts.quality_computed', { date: localeFmt.dateTime(new Date(qualityAt)), sec: quality.seconds }) }}</span>
                    </div>
                    <!-- Layer tabs: all layers, then one tab per layer. -->
                    <div v-if="quality" class="flex flex-wrap items-center gap-1">
                        <button v-for="t in qualityTabs" :key="t.key"
                                @click="qualityTab = t.key"
                                class="px-2 py-0.5 rounded text-[11px] border transition-colors"
                                :class="qualityTab === t.key
                                    ? 'bg-status-info/15 border-status-info text-[var(--status-info-fg)]'
                                    : 'bg-gov-border/60 border-gov-border-strong text-gov-fg-muted hover:text-gov-fg-strong'">
                            {{ t.label }}
                        </button>
                    </div>
                </div>
                <div v-if="!quality" class="px-5 pb-4 text-gov-fg-muted text-xs">
                    {{ t('c_setup.step3_districts.quality_computing', 'Computing the planet-wide statistics — they appear here when the job finishes.') }}
                </div>
                <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-x-8 gap-y-4 px-5 pb-5 text-xs">
                    <div v-for="col in qualityColumns" :key="col.title" class="space-y-3">
                        <!-- Column header: the map class, then one total per line. -->
                        <div class="flex items-start justify-between gap-3 border-b border-gov-border pb-1">
                            <div class="text-gov-fg-strong font-semibold">{{ col.title }}</div>
                            <div class="text-end shrink-0">
                                <div v-for="m in col.meta" :key="m" class="text-gov-fg-muted tabular-nums">{{ m }}</div>
                            </div>
                        </div>
                        <!-- Sections: label with hover tooltip (the map view's pattern), an
                             optional right-hand statistic, then one row per statistic. -->
                        <div v-for="sec in col.sections" :key="sec.title">
                            <div class="flex items-baseline justify-between gap-2 mb-0.5">
                                <div class="relative group inline-flex items-center gap-1">
                                    <span class="text-gov-fg-muted text-[10px] uppercase font-semibold">{{ sec.title }}</span>
                                    <span v-if="sec.sub" class="text-gov-fg-subtle normal-case font-normal text-[10px]">{{ sec.sub }}</span>
                                    <HelpBox mark-class="text-gov-fg-subtle text-[9px] ms-0.5" box-class="pointer-events-none absolute start-0 top-full mt-0.5 z-50 w-64 rounded bg-gray-700 border border-gray-600 p-1.5 text-[10px] text-gray-300 leading-snug shadow-lg">
                                        {{ sec.tip }}
                                    </HelpBox>
                                </div>
                                <span v-if="sec.rightLabel" class="text-[10px] whitespace-nowrap">
                                    <span class="text-gov-fg-muted">{{ sec.rightLabel }}</span>
                                    <span :class="sec.rightClass" class="font-semibold">{{ sec.rightValue }}</span>
                                </span>
                            </div>
                            <div class="space-y-0.5">
                                <div v-for="row in sec.rows" :key="row.label" class="flex items-baseline gap-1" :class="row.indent ? 'ps-4' : ''">
                                    <span :class="Q_DOT[row.dot]">&#9632;</span>
                                    <span class="text-gov-fg-muted whitespace-nowrap">{{ row.label }}</span>
                                    <span class="text-gov-fg-strong">{{ row.value }}</span>
                                    <span v-if="row.right" class="text-gov-fg-muted ms-auto whitespace-nowrap">{{ row.right }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="bg-gov-surface border border-gov-border rounded-lg p-6 space-y-4">
                <div v-if="!mapperHref" class="bg-status-warning/15 border border-status-warning rounded p-4 text-sm text-[var(--status-warning-fg)]">
                    <div class="font-semibold mb-1">{{ t('c_setup.step3_districts.no_root_title', 'No root legislature found.') }}</div>
                    <p>{{ t('c_setup.step3_districts.no_root_body', 'Step 1 must finish loading at least ADM0 data before districts can be drawn. Go back to the map-data step to verify.') }}</p>
                </div>

                <div v-else>
                    <!-- Intro paragraph + bullet list removed (operator order
                         2026-09-04): extraneous; the controls below remain. -->
                    <div class="flex items-center justify-between gap-4 pt-3 border-t border-gov-border">
                        <a href="/setup/step/2" class="text-gov-fg-muted hover:text-gov-fg-strong text-sm px-2 py-2">
                            {{ t('c_setup.step3_districts.back', '← Back') }}
                        </a>
                        <div class="flex items-center gap-3">
                            <a
                                :href="mapperHref"
                                class="bg-blue-600 hover:bg-blue-500 text-white px-5 py-2 rounded-md font-semibold transition-colors inline-flex items-center gap-2"
                            >
                                {{ t('c_setup.step3_districts.go_to_mapper', 'Go to District Mapper →') }}
                            </a>
                            <button
                                type="button"
                                :disabled="!canContinue || continuing"
                                @click="continueToNext"
                                class="bg-emerald-700 hover:bg-emerald-800 disabled:bg-gray-700 disabled:text-gray-400 text-white px-5 py-2 rounded-md font-semibold transition-colors"
                                :title="canContinue ? t('c_setup.step3_districts.continue_title_ready', 'Districts are built. Continue to the next step.') : t('c_setup.step3_districts.continue_title_wait', 'Continue opens when the map run is done')"
                            >
                                {{ continuing ? t('c_setup.step3_districts.continuing', 'Continuing…') : t('c_setup.step3_districts.continue', 'Continue →') }}
                            </button>
                        </div>
                    </div>
                    <div v-if="continueError" class="mt-3 bg-status-danger/15 border border-status-danger rounded p-3 text-sm text-[var(--status-danger-fg)]">{{ continueError }}</div>
                </div>
            </section>
    </div>
</template>
