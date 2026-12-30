<template>
    <div class="bg-gray-800 rounded-lg p-3">
        <!-- Header: title + scan control -->
        <div class="flex items-center justify-between mb-2">
            <div class="text-xs text-gray-400">{{ t('c_shell_components.geodata_flag_queue.title', 'Data Review & Repair') }}</div>
            <button
                v-if="!readOnly"
                type="button"
                @click="runScan"
                :disabled="scanBusy || scanRunning"
                class="text-[11px] font-medium px-2 py-0.5 rounded border transition-colors
                       bg-gray-900 border-gray-600 text-gray-300
                       hover:text-white hover:border-gray-400
                       disabled:opacity-50 disabled:cursor-not-allowed">
                {{ scanRunning ? t('c_shell_components.geodata_flag_queue.scanning', 'Scanning…') : (scanBusy ? t('c_shell_components.geodata_flag_queue.starting', 'Starting…') : t('c_shell_components.geodata_flag_queue.run_scan', 'Run scan')) }}
            </button>
        </div>

        <!-- Read-only notice — post-acceptance the repair window is closed;
             the queue stays browsable as an audit surface but every mutating
             affordance is hidden. -->
        <div v-if="readOnly" class="mb-2 text-[11px] text-gray-400 italic">
            {{ t('c_shell_components.geodata_flag_queue.locked', 'Map data accepted — repairs are locked.') }}
        </div>

        <!-- Scan status line -->
        <div v-if="scanRunning" class="mb-2 flex items-center gap-1.5 text-[11px] text-indigo-300">
            <span class="inline-block w-1.5 h-1.5 rounded-full bg-indigo-400 animate-pulse"></span>
            {{ scanStatus?.started_at ? t('c_shell_components.geodata_flag_queue.scan_running_since', { time: formatTime(scanStatus.started_at) }) : t('c_shell_components.geodata_flag_queue.scan_running', 'Scan running…') }}
        </div>
        <div v-else-if="scanStatus?.finished_at" class="mb-2 text-[11px] text-gray-400">
            {{ t('c_shell_components.geodata_flag_queue.last_scan', { time: formatTime(scanStatus.finished_at) }) }}
        </div>
        <div v-if="scanError" class="mb-2 text-[11px] text-red-400">{{ scanError }}</div>

        <!-- Tab switcher: flag queue | repairs log -->
        <div class="flex gap-1 mb-2">
            <button type="button" @click="tab = 'flags'"
                    class="px-2 py-0.5 rounded text-[11px] border transition-colors"
                    :class="tab === 'flags'
                        ? 'bg-gray-700 border-gray-500 text-white'
                        : 'bg-gray-900 border-gray-700 text-gray-400 hover:text-white'">
                {{ t('c_shell_components.geodata_flag_queue.tab_flags', 'Flags') }}
            </button>
            <button type="button" @click="switchToRepairs"
                    class="px-2 py-0.5 rounded text-[11px] border transition-colors"
                    :class="tab === 'repairs'
                        ? 'bg-gray-700 border-gray-500 text-white'
                        : 'bg-gray-900 border-gray-700 text-gray-400 hover:text-white'">
                {{ t('c_shell_components.geodata_flag_queue.tab_repairs', 'Repairs log') }}
            </button>
        </div>

        <!-- ══ FLAGS TAB ══ -->
        <template v-if="tab === 'flags'">
            <!-- Status filter + counts. Buttons double as the open/accepted/
                 resolved counters so the numbers are always visible. -->
            <div class="flex gap-1 mb-2">
                <button v-for="s in ['open', 'accepted', 'resolved']" :key="s"
                        type="button" @click="setStatusFilter(s)"
                        class="px-2 py-0.5 rounded text-[11px] border transition-colors capitalize"
                        :class="statusFilter === s
                            ? 'bg-blue-900/60 border-blue-600 text-blue-200'
                            : 'bg-gray-900 border-gray-700 text-gray-400 hover:text-white'">
                    {{ s }} {{ counts?.[s] ?? 0 }}
                </button>
            </div>

            <!-- Open-severity summary chips (only meaningful on the open filter) -->
            <div v-if="statusFilter === 'open' && (counts?.open ?? 0) > 0"
                 class="flex flex-wrap gap-1.5 mb-2">
                <span v-if="openBySeverity.critical > 0"
                      class="px-2 py-0.5 rounded text-xs bg-red-900 text-red-200 border border-red-700">
                    {{ t('c_shell_components.geodata_flag_queue.sev_critical', { count: openBySeverity.critical }) }}
                </span>
                <span v-if="openBySeverity.warning > 0"
                      class="px-2 py-0.5 rounded text-xs bg-amber-900 text-amber-200 border border-amber-700">
                    {{ t('c_shell_components.geodata_flag_queue.sev_warning', { count: openBySeverity.warning }) }}
                </span>
                <span v-if="openBySeverity.info > 0"
                      class="px-2 py-0.5 rounded text-xs bg-gray-700 text-gray-300 border border-gray-600">
                    {{ t('c_shell_components.geodata_flag_queue.sev_info', { count: openBySeverity.info }) }}
                </span>
            </div>

            <!-- What this queue IS. These checks began as development
                 diagnostics proving the importer wasn't at fault; they persist
                 as the health readout for the common data set, the same way
                 the district mapping tool keeps population equality and shape
                 compactness on screen. Only orphaned rows describes a defect —
                 the rest describe the world, and "accept" is frequently the
                 correct resolution. Without this framing a first-time operator
                 reads a healthy planet as thousands of failures. -->
            <div v-if="statusFilter === 'open' && flags.length > 0"
                 class="relative group mb-2 px-2 py-1.5 rounded border border-gray-700 bg-gray-900/60 text-[11px] text-gray-400 flex items-start gap-1.5">
                <span class="shrink-0">🩺</span>
                <span class="flex-1 leading-snug">
                    {{ t('c_shell_components.geodata_flag_queue.health_before', 'These are') }} <span class="text-gray-300">{{ t('c_shell_components.geodata_flag_queue.health_term', 'map health statistics') }}</span>{{ t('c_shell_components.geodata_flag_queue.health_after', ', not blocking errors. Most describe real-world geography the import recorded faithfully — disputed borders, island groups administered from a mainland, a source that lists the same village twice. Accepting is often the right call.') }}
                </span>
                <HelpBox mark-class="text-gray-600 text-[9px] mt-0.5" box-class="pointer-events-none absolute end-0 top-full mt-0.5 z-50 w-72 rounded bg-gray-700 border border-gray-600 p-2 text-[10px] text-gray-300 leading-snug shadow-lg space-y-1">
                    <div>
                        <span class="text-red-300 font-semibold">{{ t('c_shell_components.geodata_flag_queue.nature_structural', 'Structural') }}</span>{{ t('c_shell_components.geodata_flag_queue.nature_structural_body', ' — the tree itself is wrong. Worth acting on; a detached parent hides its whole subtree from districting.') }}
                    </div>
                    <div>
                        <span class="text-sky-300 font-semibold">{{ t('c_shell_components.geodata_flag_queue.nature_realworld', 'Real-world') }}</span>{{ t('c_shell_components.geodata_flag_queue.nature_realworld_body', ' — geography recorded faithfully. Disputed territory is meant to coexist in one game space rather than be resolved away.') }}
                    </div>
                    <div>
                        <span class="text-gray-400 font-semibold">{{ t('c_shell_components.geodata_flag_queue.nature_measurement', 'Measurement') }}</span>{{ t('c_shell_components.geodata_flag_queue.nature_measurement_body', ' — a statistic to watch over time, not a list to clear.') }}
                    </div>
                    <div class="pt-1 border-t border-gray-600 text-gray-400">
                        {{ t('c_shell_components.geodata_flag_queue.hover_before', 'Hover any check\'s') }} <span class="text-gray-300">?</span>{{ tail(t('c_shell_components.geodata_flag_queue.hover_after', 'for what it measures and how to read it.')) }}
                    </div>
                </HelpBox>
            </div>

            <div v-if="flagsError" class="text-[11px] text-red-400 mb-2">{{ flagsError }}</div>
            <div v-if="loadingFlags && flags.length === 0" class="text-[11px] text-gray-400 italic">
                {{ t('c_shell_components.geodata_flag_queue.loading_flags', 'Loading flags…') }}
            </div>
            <div v-else-if="flags.length === 0" class="text-[11px] text-gray-400 italic">
                <template v-if="statusFilter === 'open'">
                    {{ t('c_shell_components.geodata_flag_queue.no_open_flags', 'No open flags. Run a scan to (re)check the imported data.') }}
                </template>
                <template v-else>{{ t('c_shell_components.geodata_flag_queue.no_status_flags', { status: statusFilter }) }}</template>
            </div>

            <!-- Truncation notice: the API caps the list at 500 rows but the
                 counts are real totals — never let a capped list read as
                 "that's everything" (world-scale chain scans run to thousands). -->
            <div v-if="flagsTruncated"
                 class="mb-2 px-2 py-1.5 rounded border border-amber-800 bg-amber-950/40 text-[11px] text-amber-200">
                {{ t('c_shell_components.geodata_flag_queue.truncated', { count: flags.length, total: flagsTotal, status: statusFilter }, flagsTotal) }}
            </div>

            <!-- Flags grouped by category. Each heading carries the Map Health
                 explainer for that check (same '?' affordance the district
                 mapping tool uses for population equality / compactness) —
                 most of these describe real-world geography rather than a
                 defect, and the queue is unreadable without that context. -->
            <div v-for="group in groupedFlags" :key="group.category" class="mb-2 last:mb-0">
                <!-- The HEADING collapses the whole category (operator,
                     2026-08-04). Individual flags already collapsed, but at
                     Earth level same-space chains alone is 8,547 rows, so the
                     queue was one unbroken scroll with no way to put a category
                     away once read. Big categories start closed — see
                     COLLAPSE_ABOVE. -->
                <div class="relative group flex items-center gap-1 mb-1 cursor-pointer select-none"
                     role="button"
                     :aria-expanded="isCategoryOpen(group) ? 'true' : 'false'"
                     @click="toggleCategory(group.category)">
                    <span class="text-gray-600 text-xs transition-transform shrink-0"
                          :class="isCategoryOpen(group) ? 'rotate-90' : ''">›</span>
                    <span class="text-[10px] uppercase font-semibold text-gray-400">
                        {{ categoryLabel(group.category) }}
                    </span>
                    <span class="text-gray-600 normal-case font-normal text-[10px]">{{ group.flags.length }}</span>
                    <span class="px-1 py-0 rounded text-[9px] border"
                          :class="natureChip(group.category)">
                        {{ natureText(group.category) }}
                    </span>

                    <HelpBox mark-class="text-gray-600 text-[9px] ms-0.5" box-class="pointer-events-none absolute start-0 top-full mt-0.5 z-50 w-72 rounded bg-gray-700 border border-gray-600 p-2 text-[10px] text-gray-300 leading-snug shadow-lg space-y-1">
                        <div><span class="text-gray-400 font-semibold">{{ t('c_shell_components.geodata_flag_queue.measures_label', 'Measures.') }}</span> {{ checkText(group.category, 'measures') }}</div>
                        <div><span class="text-gray-400 font-semibold">{{ t('c_shell_components.geodata_flag_queue.why_label', 'Why it matters.') }}</span> {{ checkText(group.category, 'why') }}</div>
                        <div><span class="text-gray-400 font-semibold">{{ t('c_shell_components.geodata_flag_queue.reading_label', 'How to read it.') }}</span> {{ checkText(group.category, 'reading') }}</div>
                        <div v-if="describeCheck(group.category).remedy">
                            <span class="text-gray-400 font-semibold">{{ t('c_shell_components.geodata_flag_queue.remedy_label', 'Default remedy.') }}</span> {{ checkText(group.category, 'remedy') }}
                        </div>
                        <div class="pt-1 border-t border-gray-600 text-gray-400">
                            {{ natureHint(group.category) }}
                        </div>
                    </HelpBox>
                </div>
                <div v-if="isCategoryOpen(group)" class="space-y-1">
                    <div v-for="flag in group.flags" :key="flag.id"
                         class="rounded border bg-gray-900/70"
                         :class="severityBorder(flag.severity)">
                        <!-- Row header — click to expand -->
                        <div class="flex items-start gap-1.5 px-2 py-1.5 cursor-pointer select-none"
                             @click="toggleExpanded(flag.id)">
                            <span class="shrink-0 px-1.5 py-0 rounded text-[10px] mt-0.5"
                                  :class="severityChip(flag.severity)">
                                {{ flag.severity }}
                            </span>
                            <span class="flex-1 text-[11px] text-gray-200 leading-snug">{{ flag.title }}</span>
                            <span class="text-gray-600 text-xs transition-transform shrink-0"
                                  :class="expandedId === flag.id ? 'rotate-90' : ''">›</span>
                        </div>

                        <!-- Expanded evidence + actions -->
                        <div v-if="expandedId === flag.id" class="px-2 pb-2 border-t border-gray-800 pt-1.5">
                            <div class="text-[10px] text-gray-400 mb-1.5">
                                {{ t('c_shell_components.geodata_flag_queue.detected', { time: formatTime(flag.detected_at) }) }}
                                <template v-if="flag.status !== 'open'">
                                    · {{ flag.status }}{{ flag.resolved_at ? ` ${formatTime(flag.resolved_at)}` : '' }}
                                </template>
                            </div>

                            <!-- Payload evidence: key → value; slug-like strings
                                 (and slug arrays) link into the viewer. -->
                            <div class="space-y-1 mb-2">
                                <div v-for="(value, key) in (flag.payload || {})" :key="key"
                                     class="text-[11px]">
                                    <span class="text-gray-400">{{ String(key).replace(/_/g, ' ') }}:</span>
                                    <template v-if="Array.isArray(value)">
                                        <span class="inline-flex flex-wrap gap-1 ms-1 align-top">
                                            <template v-for="(item, i) in value" :key="i">
                                                <a v-if="isSlugLike(item)" :href="`/jurisdictions/${item}`"
                                                   class="font-mono text-sky-300 hover:text-sky-200 underline decoration-sky-800">{{ item }}</a>
                                                <a v-else-if="item && typeof item === 'object' && isSlugLike(item.slug)"
                                                   :href="`/jurisdictions/${item.slug}`"
                                                   class="font-mono text-sky-300 hover:text-sky-200 underline decoration-sky-800">{{ item.name || item.slug }}</a>
                                                <span v-else class="font-mono text-gray-300">{{ formatScalar(item) }}</span>
                                            </template>
                                        </span>
                                    </template>
                                    <a v-else-if="isSlugLike(value)" :href="`/jurisdictions/${value}`"
                                       class="font-mono text-sky-300 hover:text-sky-200 underline decoration-sky-800 ms-1">{{ value }}</a>
                                    <span v-else class="font-mono text-gray-300 ms-1 break-all">{{ formatScalar(value) }}</span>
                                </div>
                            </div>

                            <!-- Resolution note (accepted / resolved flags) -->
                            <div v-if="flag.resolution" class="mb-2 text-[11px] text-gray-400">
                                <span class="text-gray-400">{{ t('c_shell_components.geodata_flag_queue.resolution_label', 'resolution:') }}</span>
                                <span class="font-mono break-all ms-1">{{ formatScalar(flag.resolution) }}</span>
                            </div>

                            <!-- Actions — only while the repair window is open
                                 and the flag itself is still open. -->
                            <div v-if="!readOnly && flag.status === 'open'" class="flex flex-wrap gap-1.5">
                                <button v-if="flag.suggested_action && flag.suggested_action !== 'accept_flag'"
                                        type="button"
                                        @click.stop="openModal(flag.suggested_action, flag)"
                                        class="px-2 py-1 rounded text-[11px] font-medium
                                               bg-blue-800 hover:bg-blue-700 text-blue-100 transition-colors">
                                    {{ actionLabel(flag.suggested_action) }}
                                </button>
                                <button type="button"
                                        @click.stop="openModal('accept_flag', flag)"
                                        class="px-2 py-1 rounded text-[11px] font-medium
                                               bg-gray-700 hover:bg-gray-600 text-gray-200 transition-colors">
                                    {{ t('c_shell_components.geodata_flag_queue.accept_flag', 'Accept flag') }}
                                </button>
                                <!-- Prune is the documented remedy for a dual coverage
                                     the operator rules OUT (e.g. a vendor-artifact
                                     absorption) — reachable here, not just where it is
                                     the suggested action. -->
                                <button v-if="flag.category === 'dual_coverage' && flag.suggested_action !== 'prune'"
                                        type="button"
                                        @click.stop="openModal('prune', flag)"
                                        class="px-2 py-1 rounded text-[11px] font-medium
                                               bg-gray-700 hover:bg-gray-600 text-gray-300 transition-colors">
                                    {{ t('c_shell_components.geodata_flag_queue.prune_ellipsis', 'Prune…') }}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </template>

        <!-- ══ REPAIRS LOG TAB ══ -->
        <template v-else>
            <div v-if="repairsError" class="text-[11px] text-red-400 mb-2">{{ repairsError }}</div>
            <div v-if="loadingRepairs && repairs.length === 0" class="text-[11px] text-gray-400 italic">
                {{ t('c_shell_components.geodata_flag_queue.loading_repairs', 'Loading repairs…') }}
            </div>
            <div v-else-if="repairs.length === 0" class="text-[11px] text-gray-400 italic">
                {{ t('c_shell_components.geodata_flag_queue.no_repairs', 'No repairs applied yet.') }}
            </div>
            <div class="space-y-1">
                <div v-for="repair in repairs" :key="repair.id"
                     class="rounded border border-gray-700 bg-gray-900/70 px-2 py-1.5">
                    <div class="flex items-start gap-1.5">
                        <span class="shrink-0 px-1.5 py-0 rounded text-[10px] bg-gray-700 text-gray-200 border border-gray-600">
                            {{ actionLabel(repair.action) }}
                        </span>
                        <a v-if="isSlugLike(repair.target_slug)" :href="`/jurisdictions/${repair.target_slug}`"
                           class="flex-1 text-[11px] font-mono text-sky-300 hover:text-sky-200 truncate">
                            {{ repair.target_slug }}
                        </a>
                        <span v-else class="flex-1 text-[11px] font-mono text-gray-300 truncate">
                            {{ repair.target_slug }}
                        </span>
                    </div>
                    <div class="mt-1 text-[10px] text-gray-400">
                        {{ t('c_shell_components.geodata_flag_queue.applied', { time: formatTime(repair.applied_at) }) }}
                        <span v-if="repair.params?.note" class="text-gray-400 italic">· {{ repair.params.note }}</span>
                    </div>
                    <div class="mt-1 flex items-center gap-2">
                        <span v-if="repair.reverted_at"
                              class="px-1.5 py-0 rounded text-[10px] bg-amber-900 text-amber-200 border border-amber-700">
                            {{ t('c_shell_components.geodata_flag_queue.reverted', { time: formatTime(repair.reverted_at) }) }}
                        </span>
                        <button v-else-if="!readOnly"
                                type="button"
                                @click="revertRepair(repair)"
                                :disabled="revertBusyId !== null"
                                class="px-2 py-0.5 rounded text-[10px] font-medium
                                       bg-red-900/60 hover:bg-red-800 text-red-200 border border-red-800
                                       disabled:opacity-50 transition-colors">
                            {{ revertBusyId === repair.id ? t('c_shell_components.geodata_flag_queue.reverting', 'Reverting…') : t('c_shell_components.geodata_flag_queue.revert', 'Revert') }}
                        </button>
                    </div>
                    <div v-if="revertBusyId === null && revertErrorId === repair.id"
                         class="mt-1 text-[10px] text-red-400">{{ revertError }}</div>
                </div>
            </div>
        </template>

        <!-- Repair modal (full-screen overlay so the narrow sidebar doesn't
             cramp the forms). -->
        <GeodataRepairModal
            v-if="modal"
            :mode="modal.mode"
            :flag="modal.flag"
            @close="modal = null"
            @applied="onRepairApplied"
        />
    </div>
</template>

<script setup>import HelpBox from '@/Components/Ui/HelpBox.vue';import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
import { tail } from '@/lib/joinText.js';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { csrfFetch } from '@/lib/csrf'
import { NATURE_BADGE, compareChecks, describeCheck } from '@/lib/mapHealth'
import GeodataRepairModal from '@/Components/Geodata/GeodataRepairModal.vue'

const { t } = useI18n()

// Data Review & Repair queue — the operator-facing surface over
// geodata_flags / geodata_repairs. Lives in the Jurisdiction Viewer sidebar
// at planet scope, above the Accept Map Data gate. All mutations run through
// GeodataRepairModal; this component owns fetching, grouping, and the
// scan-orchestration loop (POST scan → poll status → refresh flags).
const props = defineProps({
    // True once map_accepted_at is stamped — the repair window is closed and
    // every mutating affordance disappears (the backend enforces the same
    // window; this is presentation, not the gate).
    readOnly: { type: Boolean, default: false },
})

const emit = defineEmits(['counts'])

// Category display names, keyed by the exact backend category strings.
// Labels + the explanatory prose behind the '?' both come from the shared
// Map Health reference so this panel, Setup Step 2 and the jurisdiction list
// can never drift into describing the same statistic differently.
const CATEGORY_LABELS = {
    dual_coverage:        'Dual coverage',
    mis_anchored_cluster: 'Mis-anchored clusters',
    same_space_chain:     'Same-space chains',
    raster_coverage:      'Raster coverage',
    displaced_geometry:   'Displaced geometry',
    orphaned_rows:        'Orphaned rows',
    stray_synthetic:      'Stray synthetics',
    national_delta_gt5:   'Attribution delta',
}

const NATURE_CHIPS = {
    structural:    'bg-red-950/60 text-red-300 border-red-800',
    reality:       'bg-sky-950/60 text-sky-300 border-sky-800',
    informational: 'bg-gray-800 text-gray-400 border-gray-700',
}

// A category bigger than this opens COLLAPSED. Small categories stay open so
// the queue still reads at a glance; the ones that would bury the page (Earth's
// same-space chains is 8,547) fold themselves away until asked for.
const COLLAPSE_ABOVE = 25

// Only categories the operator has explicitly toggled live here — everything
// else follows the size default. Keeping overrides separate from state means a
// refresh that changes group sizes can't strand a category open or shut.
const categoryOverride = ref({})

function categoryDefaultOpen(group) {
    return group.flags.length <= COLLAPSE_ABOVE
}
function isCategoryOpen(group) {
    return categoryOverride.value[group.category] ?? categoryDefaultOpen(group)
}
function toggleCategory(cat) {
    const group = groupedFlags.value.find(g => g.category === cat)
    if (!group) return
    categoryOverride.value = { ...categoryOverride.value, [cat]: ! isCategoryOpen(group) }
}

function natureBadge(cat) {
    return NATURE_BADGE[describeCheck(cat).nature] ?? NATURE_BADGE.informational
}
function natureChip(cat) {
    return NATURE_CHIPS[describeCheck(cat).nature] ?? NATURE_CHIPS.informational
}

// The Map Health explainer prose (lib/mapHealth.js) resolves through the
// c_map_health catalog, keyed by check id; the registry text is the fallback.
function checkText(cat, field) {
    return t(`c_map_health.${cat}.${field}`, describeCheck(cat)[field] || '')
}
function natureText(cat) {
    return t(`c_map_health.nature.${describeCheck(cat).nature}.text`, natureBadge(cat).text)
}
function natureHint(cat) {
    return t(`c_map_health.nature.${describeCheck(cat).nature}.hint`, natureBadge(cat).hint)
}

const ACTION_LABELS = {
    accept_flag:          'Accept flag',
    synthesize_anchor:    'Synthesize anchor',
    merge_chain:          'Merge chain',
    reparent:             'Reparent',
    recompute_population: 'Recompute population',
    prune:                'Prune',
    reimport_boundaries:  'Reimport boundaries',
}

const tab           = ref('flags')
const statusFilter  = ref('open')
const flags         = ref([])
const flagsTotal     = ref(0)     // real total behind the API's 500-row cap
const flagsTruncated = ref(false)
const counts        = ref(null)
const loadingFlags  = ref(false)
const flagsError    = ref('')
const expandedId    = ref(null)

const scanBusy   = ref(false)   // POST /scan in flight
const scanStatus = ref(null)    // { running, started_at, finished_at, last_summary }
const scanError  = ref('')
let scanPollTimer = null

const repairs        = ref([])
const loadingRepairs = ref(false)
const repairsError   = ref('')
const revertBusyId   = ref(null)
const revertError    = ref('')
const revertErrorId  = ref(null)

const modal = ref(null)   // { mode, flag } | null

// ─── Formatting helpers ─────────────────────────────────────────────────────

function categoryLabel(cat) {
    return CATEGORY_LABELS[cat]
        ? t(`c_shell_components.geodata_flag_queue.cat_${cat}`, CATEGORY_LABELS[cat])
        : String(cat).replace(/_/g, ' ')
}
function actionLabel(action) {
    return ACTION_LABELS[action]
        ? t(`c_shell_components.geodata_flag_queue.action_${action}`, ACTION_LABELS[action])
        : String(action).replace(/_/g, ' ')
}
function severityChip(sev) {
    if (sev === 'critical') return 'bg-red-900 text-red-200 border border-red-700'
    if (sev === 'warning')  return 'bg-amber-900 text-amber-200 border border-amber-700'
    return 'bg-gray-700 text-gray-300 border border-gray-600'
}
function severityBorder(sev) {
    if (sev === 'critical') return 'border-red-900/70'
    if (sev === 'warning')  return 'border-amber-900/70'
    return 'border-gray-700'
}
// Slug heuristic for linking payload evidence into the viewer: the ETL slug
// pattern is '{iso lower}-{adm_level}-{sanitized-name}' — lowercase segments
// joined by hyphens. Anything matching gets a /jurisdictions/{slug} link.
function isSlugLike(v) {
    return typeof v === 'string' && /^[a-z0-9]+(-[a-z0-9]+)+$/.test(v)
}
function formatScalar(v) {
    if (v === null || v === undefined) return '—'
    if (typeof v === 'object') return JSON.stringify(v)
    if (typeof v === 'number') return localeFmt.number(v)
    return String(v)
}
function formatTime(iso) {
    if (!iso) return ''
    try {
        const d = new Date(iso)
        if (Number.isNaN(d.getTime())) return iso
        return localeFmt.dateTime(d)
    } catch (e) {
        return iso
    }
}

// ─── Flags ──────────────────────────────────────────────────────────────────

const openBySeverity = computed(() =>
    counts.value?.open_by_severity ?? { critical: 0, warning: 0, info: 0 })

const groupedFlags = computed(() => {
    const byCat = new Map()
    for (const f of flags.value) {
        if (!byCat.has(f.category)) byCat.set(f.category, [])
        byCat.get(f.category).push(f)
    }
    // Stable presentation order comes from the shared Map Health reference:
    // the one structural check first, then real-world geography, then pure
    // measurement — so the top of the queue is always the part worth acting
    // on. Unknown categories the backend grows sort last, alphabetically.
    return [...byCat.entries()]
        .sort((a, b) => compareChecks(a[0], b[0]))
        .map(([category, list]) => ({ category, flags: list }))
})

async function fetchFlags() {
    loadingFlags.value = true
    flagsError.value = ''
    try {
        const res = await fetch(`/api/geodata/flags?status=${encodeURIComponent(statusFilter.value)}`, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok) {
            flagsError.value = data.error || t('c_shell_components.geodata_flag_queue.err_flags', { status: res.status })
            return
        }
        flags.value = Array.isArray(data.flags) ? data.flags : []
        flagsTotal.value = typeof data.total === 'number' ? data.total : flags.value.length
        flagsTruncated.value = data.truncated === true
        if (data.counts) {
            counts.value = data.counts
            emit('counts', data.counts)
        }
    } catch (e) {
        flagsError.value = String(e?.message || e)
    } finally {
        loadingFlags.value = false
    }
}

function setStatusFilter(s) {
    if (statusFilter.value === s) return
    statusFilter.value = s
    expandedId.value = null
    fetchFlags()
}

function toggleExpanded(id) {
    expandedId.value = expandedId.value === id ? null : id
}

// ─── Scan orchestration ─────────────────────────────────────────────────────

const scanRunning = computed(() => !!scanStatus.value?.running)

async function fetchScanStatus() {
    try {
        const res = await fetch('/api/geodata/scan/status', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
        })
        if (!res.ok) return
        const wasRunning = scanRunning.value
        scanStatus.value = await res.json()
        // Scan just finished → stop polling and pull the fresh flag set.
        if (wasRunning && !scanRunning.value) {
            stopScanPolling()
            fetchFlags()
        }
    } catch (e) {
        // swallow — poll retries
    }
}

function startScanPolling() {
    stopScanPolling()
    scanPollTimer = setInterval(fetchScanStatus, 2000)
}
function stopScanPolling() {
    if (scanPollTimer) clearInterval(scanPollTimer)
    scanPollTimer = null
}

async function runScan() {
    if (scanBusy.value || scanRunning.value) return
    scanBusy.value = true
    scanError.value = ''
    try {
        const res = await csrfFetch('/api/geodata/scan', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({}),
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok) {
            scanError.value = data.error || t('c_shell_components.geodata_flag_queue.err_scan', { status: res.status })
            return
        }
        // Mark running optimistically so the button disables before the
        // first status poll lands.
        scanStatus.value = { ...(scanStatus.value || {}), running: true, started_at: new Date().toISOString() }
        startScanPolling()
    } catch (e) {
        scanError.value = String(e?.message || e)
    } finally {
        scanBusy.value = false
    }
}

// ─── Repairs log ────────────────────────────────────────────────────────────

async function fetchRepairs() {
    loadingRepairs.value = true
    repairsError.value = ''
    try {
        const res = await fetch('/api/geodata/repairs', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok) {
            repairsError.value = data.error || t('c_shell_components.geodata_flag_queue.err_repairs', { status: res.status })
            return
        }
        repairs.value = Array.isArray(data.repairs) ? data.repairs : []
    } catch (e) {
        repairsError.value = String(e?.message || e)
    } finally {
        loadingRepairs.value = false
    }
}

function switchToRepairs() {
    tab.value = 'repairs'
    fetchRepairs()
}

async function revertRepair(repair) {
    if (revertBusyId.value) return
    revertBusyId.value = repair.id
    revertError.value = ''
    revertErrorId.value = null
    try {
        const res = await csrfFetch(`/api/geodata/repairs/${repair.id}/revert`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({}),
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok) {
            revertError.value = data.error || t('c_shell_components.geodata_flag_queue.err_revert', { status: res.status })
            revertErrorId.value = repair.id
            return
        }
        if (data.counts) {
            counts.value = data.counts
            emit('counts', data.counts)
        }
        // A revert can reopen the linked flag — refresh both lists.
        await Promise.all([fetchRepairs(), fetchFlags()])
    } catch (e) {
        revertError.value = String(e?.message || e)
        revertErrorId.value = repair.id
    } finally {
        revertBusyId.value = null
    }
}

// ─── Modal wiring ───────────────────────────────────────────────────────────

function openModal(mode, flag) {
    modal.value = { mode, flag }
}

function onRepairApplied(data) {
    modal.value = null
    if (data?.counts) {
        counts.value = data.counts
        emit('counts', data.counts)
    }
    // The flag list changed (resolved flag) and the repairs log grew.
    fetchFlags()
    if (tab.value === 'repairs') fetchRepairs()
}

// ─── Lifecycle ──────────────────────────────────────────────────────────────

onMounted(async () => {
    await fetchFlags()
    // If a scan was already running when the page loaded (e.g. kicked off
    // from another tab or the artisan command), resume polling.
    await fetchScanStatus()
    if (scanRunning.value) startScanPolling()
})
onBeforeUnmount(stopScanPolling)

// Parent (Show.vue) can force a refresh after reopen-maps etc.
defineExpose({ refresh: fetchFlags })
</script>
