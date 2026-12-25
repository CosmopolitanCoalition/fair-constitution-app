<template>
    <CivicPage :title="t('c_jurisdictions.index.toolbar_title', 'Jurisdictions')" :area="t('c_civic_frame.area_places')">
        <template #intro>{{ t('c_civic_frame.ji_intro') }}</template>
        <template #actions>
            <a href="/explore" class="btn btn--ghost">{{ t('c_civic_frame.ji_open_map') }}</a>
        </template>

        <!-- The activation tools of the node operator (operator, 2026-08-08): they show only to the
             operator, after the map is accepted. A role gates actions, never the page. -->
        <FrameCard v-if="isOperator && scale?.map_accepted_at" :title="t('c_civic_frame.ji_operator_title')">
            <p><CivicChip tone="info" icon="sliders">{{ MODE_LABEL[scale.mode] ?? scale.mode }}</CivicChip></p>
            <p class="civ-note frame-card-foot">
                {{ scale.mode === 'eager'
                    ? t('c_jurisdictions.index.mode_help_eager', 'The full-scale build runs on its own; these controls are for reruns and spot work.')
                    : scale.mode === 'population'
                        ? t('c_jurisdictions.index.mode_help_population', 'Places boot automatically as verified residents cross their threshold, or activate them here ahead of demand.')
                        : scale?.is_sandbox
                        ? t('c_jurisdictions.index.mode_help_sandbox', 'Nothing is automatic: Activate rows here (or + children), draw maps, and Simulate populates an activated jurisdiction with simulated residents, orgs, and bills.')
                        : t('c_jurisdictions.index.mode_help_manual', 'Nothing is automatic: Activate rows here (or + children), draw maps, build institutions through their forms.') }}
            </p>
            <div class="civ-actions frame-card-foot">
                <a href="/setup/step/2" class="btn btn--ghost btn--sm">{{ t('c_jurisdictions.index.back_setup', '← Setup') }}</a>
                <button type="button" class="btn btn--secondary btn--sm" :disabled="advancingSetup" @click="continueSetup">
                    {{ advancingSetup ? t('c_jurisdictions.index.advancing', 'Advancing…') : t('c_jurisdictions.index.continue_setup', 'Continue setup →') }}
                </button>
                <button type="button" class="btn btn--secondary btn--sm" :disabled="bulkBusy || selectedCount === 0" @click="activateSelected">
                    {{ bulkBusy ? t('c_jurisdictions.index.activating', 'Activating…') : t('c_jurisdictions.index.activate_selected', { count: selectedCount }) }}
                </button>
                <button type="button" class="btn btn--secondary btn--sm" :disabled="bulkBusy || selectedCount === 0" :title="t('c_jurisdictions.index.activate_children_title', 'Each selected jurisdiction AND its whole subtree (queued)')" @click="activateSelectedChildren">
                    {{ t('c_jurisdictions.index.plus_children', '+ children') }}
                </button>
                <button v-if="halfCount" type="button" class="btn btn--secondary btn--sm" :disabled="healBusy" :title="t('c_jurisdictions.index.finish_all_title', 'These places have seats but no election board, so district plans cannot be accepted')" @click="finishActivations">
                    {{ healBusy ? t('c_jurisdictions.index.booting_left', { n: localeFmt.number(halfCount) }) : t('c_jurisdictions.index.finish_activation_n', { n: localeFmt.number(halfCount) }) }}
                </button>
                <button type="button" class="btn btn--primary btn--sm" :disabled="allBusy" @click="activateAll">
                    {{ allBusy ? t('c_jurisdictions.index.starting', 'Starting…') : t('c_jurisdictions.index.activate_all', 'Activate All: planet-wide build') }}
                </button>
            </div>
            <p v-for="m in [setupMsg, healMsg, bulkMsg, allMsg].filter(Boolean)" :key="m" class="civ-note" role="status">{{ m }}</p>
        </FrameCard>

        <FrameCard :title="t('c_civic_frame.ji_find')">
            <div class="civ-form ji-filters">
                <label class="field">
                    <span class="field-label">{{ t('c_jurisdictions.index.search_aria', 'Search jurisdictions by name') }}</span>
                    <input v-model="search" type="search" class="field-input" :placeholder="t('c_jurisdictions.index.search_ph', 'Search by name…')" @input="onSearch" />
                </label>
                <label class="field">
                    <span class="field-label">{{ t('c_jurisdictions.index.filter_activation_aria', 'Filter by activation') }}</span>
                    <select v-model="activeFilter" class="field-input" @change="onFilter">
                        <option value="">{{ t('c_jurisdictions.index.f_active_inactive', 'Active & inactive') }}</option>
                        <option value="1">{{ t('c_jurisdictions.index.f_activated', 'Activated only') }}</option>
                        <option value="0">{{ t('c_jurisdictions.index.f_not_activated', 'Not activated') }}</option>
                    </select>
                </label>
                <label class="field">
                    <span class="field-label">{{ t('c_jurisdictions.index.filter_adm_aria', 'Filter by administrative level') }}</span>
                    <select v-model="admLevel" class="field-input" @change="onFilter">
                        <option value="">{{ t('c_jurisdictions.index.l_all', 'All levels') }}</option>
                        <option v-for="lv in [0, 1, 2, 3, 4, 5, 6]" :key="lv" :value="String(lv)">{{ admLabel(lv) }}</option>
                    </select>
                </label>
            </div>
            <p class="civ-note frame-card-foot" role="status">{{ t('c_jurisdictions.index.total_count', { count: localeFmt.number(jurisdictions.total) }) }}</p>
        </FrameCard>

        <FrameCard :title="t('c_civic_frame.ji_list')">
            <p v-if="isOperator && jurisdictions.data.length" class="ji-selectall">
                <label class="civ-actions">
                    <input v-model="allSelected" type="checkbox" />
                    <span>{{ t('c_jurisdictions.index.select_all_title', 'Select all on this page') }}</span>
                </label>
            </p>
            <EmptyState v-if="!jurisdictions.data.length" icon="globe" :title="t('c_civic_frame.ji_none_title')" :body="t('c_civic_frame.ji_none_body')" />
            <ul v-else class="frame-list">
                <li v-for="j in jurisdictions.data" :key="j.id" class="frame-row ji-row">
                    <input v-if="isOperator" v-model="selected[j.id]" type="checkbox" :aria-label="t('c_jurisdictions.index.select_row_aria', 'Select this jurisdiction')" />
                    <span class="frame-row-main">
                        <a :href="`/jurisdictions/${j.slug}`" class="frame-row-t">{{ j.name }}</a>
                        <span class="frame-row-s">
                            {{ admLabel(j.adm_level) }}<template v-if="j.chain"> · {{ j.chain }}</template>
                            · {{ j.population ? t('c_civic_frame.ji_people', { n: localeFmt.number(Number(j.population)) }) : t('c_civic_frame.ji_no_count') }}<template v-if="j.population_year"> ({{ j.population_year }})</template>
                        </span>
                        <span v-if="rowErr[j.id]" class="field-error" role="alert">{{ rowErr[j.id] }}</span>
                    </span>
                    <span class="frame-row-end ji-end">
                        <CivicChip v-if="j.legislature_id && j.has_board" tone="ok" icon="check">{{ t('c_civic_frame.ji_active') }}</CivicChip>
                        <CivicChip v-else-if="j.legislature_id" tone="warn" icon="alert-triangle">{{ t('c_civic_frame.ji_half') }}</CivicChip>
                        <CivicChip v-else tone="muted" icon="minus">{{ t('c_civic_frame.ji_inactive') }}</CivicChip>
                        <template v-if="j.legislature_id">
                            <button v-if="isOperator && !j.has_board" type="button" class="btn btn--secondary btn--sm" :disabled="!!busy[j.id]" :title="t('c_jurisdictions.index.finish_row_title', 'Seats exist but this place never finished activation: no election board, so district plans cannot be accepted')" @click="activateRow(j)">
                                {{ busy[j.id] ? t('c_jurisdictions.index.booting', 'Booting…') : t('c_jurisdictions.index.finish_activation', 'Finish activation') }}
                            </button>
                            <a :href="`/legislatures/${j.slug}/districts`" class="btn btn--ghost btn--sm">{{ t('c_civic_frame.ji_districts') }}</a>
                            <button v-if="isOperator && scale?.is_sandbox" type="button" class="btn btn--ghost btn--sm" :disabled="!!busy[j.id]" :title="t('c_jurisdictions.index.simulate_title', 'Populate this jurisdiction\'s subtree with simulated residents, elections, orgs, and bills')" @click="simulateRow(j)">
                                {{ t('c_jurisdictions.index.simulate', 'Simulate') }}
                            </button>
                        </template>
                        <button v-else-if="isOperator" type="button" class="btn btn--secondary btn--sm" :disabled="!!busy[j.id]" @click="activateRow(j)">
                            {{ busy[j.id] ? t('c_jurisdictions.index.sizing', 'Sizing…') : t('c_jurisdictions.index.activate', 'Activate') }}
                        </button>
                        <span v-if="subtreeProgress[j.id]" class="ji-progress" :title="t('c_jurisdictions.index.subtree_title', { processed: subtreeProgress[j.id].processed, total: subtreeProgress[j.id].total })">
                            <progress :value="subtreeProgress[j.id].processed" :max="subtreeProgress[j.id].total || 1"></progress>
                            <span class="civ-note">
                                {{ subtreeProgress[j.id].finished
                                    ? t('c_jurisdictions.index.subtree_done', { n: localeFmt.number(subtreeProgress[j.id].total) })
                                    : `${localeFmt.number(subtreeProgress[j.id].processed)}/${localeFmt.number(subtreeProgress[j.id].total)}` }}
                            </span>
                        </span>
                        <button v-else-if="isOperator && j.inactive_children" type="button" class="btn btn--ghost btn--sm" :disabled="!!busy[j.id]" :title="t('c_jurisdictions.index.row_children_title', 'Activate this jurisdiction and its whole subtree (queued)')" @click="activateChildren(j)">
                            {{ t('c_jurisdictions.index.plus_children', '+ children') }}
                        </button>
                    </span>
                </li>
            </ul>

            <nav class="civ-actions frame-card-foot ji-pages" :aria-label="t('c_civic_frame.ji_pages')">
                <label class="civ-actions">
                    <span class="civ-note">{{ t('c_jurisdictions.index.rows', 'Rows') }}</span>
                    <select v-model="perPage" class="field-input ji-perpage" @change="onFilter">
                        <option v-for="n in (per_page_options || [25,50,100,200])" :key="n" :value="String(n)">{{ n }}</option>
                    </select>
                </label>
                <span class="civ-note">
                    {{ t('c_jurisdictions.index.showing', { from: jurisdictions.from == null ? 0 : localeFmt.number(jurisdictions.from), to: jurisdictions.to == null ? 0 : localeFmt.number(jurisdictions.to), total: localeFmt.number(jurisdictions.total) }) }}
                </span>
                <span class="civ-actions ji-links">
                    <component
                        :is="link.url ? 'button' : 'span'"
                        v-for="link in jurisdictions.links"
                        :key="link.label"
                        :type="link.url ? 'button' : undefined"
                        class="btn btn--sm"
                        :class="link.active ? 'btn--primary' : 'btn--ghost'"
                        :aria-current="link.active ? 'page' : undefined"
                        :aria-disabled="link.url ? undefined : 'true'"
                        @click="link.url && goToPage(link.url)"
                        v-html="link.label"
                    />
                </span>
            </nav>
        </FrameCard>
    </CivicPage>
</template>

<style scoped>
.ji-filters { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); }
.ji-row { flex-wrap: wrap; }
.ji-end { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.ji-progress { display: inline-flex; align-items: center; gap: var(--space-2); }
.ji-progress progress { inline-size: 6rem; }
.ji-perpage { inline-size: auto; }
.ji-pages { justify-content: space-between; flex-wrap: wrap; }
.ji-links { flex-wrap: wrap; }
.ji-selectall { margin-block-end: var(--space-2); }
</style>

<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
import { computed, onBeforeUnmount, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import { csrfFetch } from '@/lib/csrf'
import CivicPage from '@/Components/Community/CivicPage.vue'
import CivicChip from '@/Components/Community/CivicChip.vue'
import FrameCard from '@/Components/Frame/FrameCard.vue'
import EmptyState from '@/Components/Frame/EmptyState.vue'

// Table-led tool surface: full chrome + flush main, reproducing the legacy
// full-height column (toolbar / scrolling table / pinned pagination).
// Phase-2 restyle wave: the v3 player chrome (MASTER_PLAN).
defineOptions({ layout: AppShellV2 })

const { t } = useI18n()

const admLabels = {
    0: t('c_jurisdictions.index.adm_world', 'World'),
    1: t('c_jurisdictions.index.adm_country', 'Country'),
    2: t('c_jurisdictions.index.adm_state', 'State / Province'),
    3: t('c_jurisdictions.index.adm_county', 'County / District'),
    4: t('c_jurisdictions.index.adm_4', 'ADM 4'),
    5: t('c_jurisdictions.index.adm_5', 'ADM 5'),
    6: t('c_jurisdictions.index.adm_6', 'ADM 6'),
}

function admLabel(level) {
    return admLabels[level] ?? t('c_jurisdictions.index.adm_n', { level })
}

const props = defineProps({
    jurisdictions: Object,
    filters: Object,
    scale: Object,             // { mode, map_accepted_at, is_sandbox, half_activated }
    per_page_options: Array,   // allowlisted rows-per-page choices
})

const search       = ref(props.filters?.search    ?? '')
const admLevel     = ref(props.filters?.adm_level ?? '')
const activeFilter = ref(props.filters?.active    ?? '')
const perPage      = ref(String(props.filters?.per_page ?? 50))

// ACTIVATE-per-row (manual-first arc, operator 2026-08-06): sizes ONE
// jurisdiction's legislature (apportionment:seed via the endpoint) and swaps
// the button for the Districts link in place — no page reload, the 940k-row
// table keeps its position.
const isOperator = computed(() => !! usePage().props.auth?.user?.is_operator)
const busy   = ref({})
const rowErr = ref({})

async function activateRow(j) {
    if (busy.value[j.id]) return
    busy.value   = { ...busy.value, [j.id]: true }
    rowErr.value = { ...rowErr.value, [j.id]: '' }
    try {
        const res = await csrfFetch(`/api/jurisdictions/${j.id}/activate-legislature`, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    '{}',
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok || !data.ok) {
            rowErr.value = { ...rowErr.value, [j.id]: data.error || `HTTP ${res.status}` }
            return
        }
        j.legislature_id = data.legislature_id   // in-place swap → Districts link
        j.has_board = !!data.has_board           // clears "Finish activation"
        if (!data.has_board) {
            rowErr.value = { ...rowErr.value, [j.id]: t('c_jurisdictions.index.board_not_constitute', 'activated, but the election board did not constitute. Check the logs') }
        }
    } catch (e) {
        rowErr.value = { ...rowErr.value, [j.id]: String(e?.message || e) }
    } finally {
        busy.value = { ...busy.value, [j.id]: false }
    }
}

// ── The harmonized activation surface (operator, 2026-08-08) ────────────────
// Selection + Activate Selected (sequential, per-row feedback), per-row
// "+ children recursively" (queued subtree job; big trees are refused toward
// Activate All), and Activate All = the planet-wide build (re-hook).
const MODE_LABEL = {
    eager:      t('c_jurisdictions.index.mode_eager', 'Activate & Scale Institutions Now'),
    population: t('c_jurisdictions.index.mode_population', 'Activate & Scale Institutions As Players Join'),
    manual:     t('c_jurisdictions.index.mode_manual', 'Activate & Scale Institutions Manually'),
}
const selected = ref({})
const selectedCount = computed(() => Object.values(selected.value).filter(Boolean).length)

// Select-all for the visible page (operator tour, 2026-08-08).
const allSelected = computed({
    get: () => props.jurisdictions.data.length > 0
        && props.jurisdictions.data.every(j => !!selected.value[j.id]),
    set: (v) => {
        const next = { ...selected.value }
        for (const j of props.jurisdictions.data) next[j.id] = v
        selected.value = next
    },
})

// The list + mapper ARE step 3 in practice (operator, 2026-08-08): give the
// wizard rails here — back to Step 2, or advance the wizard and continue to
// the review/confirm step when this surface's work is done.
const advancingSetup = ref(false)
const setupMsg = ref('')

async function continueSetup() {
    if (advancingSetup.value) return
    advancingSetup.value = true
    setupMsg.value = ''
    try {
        const res = await csrfFetch('/api/setup/wizard/step1/activate', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: '{}',
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok) {
            setupMsg.value = data.error || t('c_jurisdictions.index.advance_failed', { status: res.status })
            return
        }
        router.visit('/setup/step/3')
    } catch (e) {
        setupMsg.value = String(e?.message || e)
    } finally {
        advancingSetup.value = false
    }
}
const bulkBusy = ref(false)
const bulkMsg  = ref('')

async function activateSelected() {
    if (bulkBusy.value) return
    bulkBusy.value = true
    bulkMsg.value = ''
    let done = 0
    try {
        for (const j of props.jurisdictions.data) {
            // Skip only rows that are FULLY activated (seats AND board) — a
            // half-activated row must still be bootable in bulk, or the heal
            // path is unreachable exactly where it is needed (the b3161b9
            // lesson, 2026-08-08).
            if (!selected.value[j.id] || (j.legislature_id && j.has_board)) continue
            await activateRow(j)
            if (j.legislature_id && j.has_board) done++
        }
        bulkMsg.value = t('c_jurisdictions.index.activated_n', { done, total: selectedCount.value, count: queued })
        selected.value = {}
    } finally {
        bulkBusy.value = false
    }
}

// The companion to Activate Selected (operator tour, 2026-08-08): each
// selected row's whole subtree, queued — same per-row recursive endpoint,
// same big-tree refusal toward Activate All.
async function activateSelectedChildren() {
    if (bulkBusy.value) return
    bulkBusy.value = true
    bulkMsg.value = ''
    let queued = 0
    try {
        for (const j of props.jurisdictions.data) {
            if (!selected.value[j.id]) continue
            await activateChildren(j)
            if ((rowErr.value[j.id] || '').startsWith('queued')) queued++
        }
        bulkMsg.value = t('c_jurisdictions.index.queued_n', { queued, total: selectedCount.value, count: queued })
        selected.value = {}
    } finally {
        bulkBusy.value = false
    }
}

// The narrow co-test (operator, 2026-08-08): simulate THIS jurisdiction's
// subtree — sandbox worlds only; the backend also requires activation first.
async function simulateRow(j) {
    if (busy.value[j.id]) return
    busy.value   = { ...busy.value, [j.id]: true }
    rowErr.value = { ...rowErr.value, [j.id]: '' }
    try {
        const res = await csrfFetch(`/api/jurisdictions/${j.id}/simulate`, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    '{}',
        })
        const data = await res.json().catch(() => ({}))
        rowErr.value = { ...rowErr.value,
            [j.id]: (!res.ok || !data.ok) ? (data.error || `HTTP ${res.status}`) : t('c_jurisdictions.index.simulation_queued', 'simulation queued') }
    } catch (e) {
        rowErr.value = { ...rowErr.value, [j.id]: String(e?.message || e) }
    } finally {
        busy.value = { ...busy.value, [j.id]: false }
    }
}

// Per-row subtree progress: { [jurisdictionId]: {total, processed, finished} }
// fed by ActivateSubtreeJob's published counters, so the bar tracks real
// work instead of a "queued" message that never moves.
const subtreeProgress = ref({})
const subtreePolls = {}

function stopSubtreePoll(id) {
    if (subtreePolls[id]) { clearInterval(subtreePolls[id]); delete subtreePolls[id] }
}

function startSubtreePoll(j) {
    stopSubtreePoll(j.id)
    subtreePolls[j.id] = setInterval(async () => {
        try {
            const res = await fetch(`/api/jurisdictions/${j.id}/subtree-progress`, {
                headers: { Accept: 'application/json' },
            })
            if (!res.ok) return
            const { progress } = await res.json()
            if (!progress) {           // finished and expired, or never started
                stopSubtreePoll(j.id)
                subtreeProgress.value = { ...subtreeProgress.value, [j.id]: undefined }
                j.inactive_children = 0
                return
            }
            subtreeProgress.value = { ...subtreeProgress.value, [j.id]: progress }
            if (progress.finished) {
                stopSubtreePoll(j.id)
                j.inactive_children = 0
                setTimeout(() => {
                    subtreeProgress.value = { ...subtreeProgress.value, [j.id]: undefined }
                }, 4000)
            }
        } catch { /* transient — next tick retries */ }
    }, 2000)
}

async function activateChildren(j) {
    if (busy.value[j.id]) return
    busy.value   = { ...busy.value, [j.id]: true }
    rowErr.value = { ...rowErr.value, [j.id]: '' }
    try {
        const res = await csrfFetch(`/api/jurisdictions/${j.id}/activate-legislature`, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify({ recursive: true }),
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok || !data.ok) {
            rowErr.value = { ...rowErr.value, [j.id]: data.error || `HTTP ${res.status}` }
            return
        }
        // Seed the bar immediately so the click has a visible effect before
        // the job's first publish lands.
        subtreeProgress.value = { ...subtreeProgress.value, [j.id]: {
            total: Number(data.subtree_count || 0), processed: 0, finished: false,
        } }
        startSubtreePoll(j)
    } catch (e) {
        rowErr.value = { ...rowErr.value, [j.id]: String(e?.message || e) }
    } finally {
        busy.value = { ...busy.value, [j.id]: false }
    }
}

// Bulk heal: boot every half-activated place (legislature, no election
// board) in one queued pass — hundreds of rows are normal after a subtree
// queue, and nine pages of clicking is not a heal path.
const healBusy = ref(false)
const healMsg  = ref('')
// LIVE count (operator, 2026-08-08: "a progress indicator that runs would be
// nice") — the badge polls while the queued boot drains, instead of sitting
// frozen until a manual refresh.
const halfCount = ref(Number(props.scale?.half_activated ?? 0))
let healPoll = null

async function pollHalfCount() {
    try {
        const res = await fetch('/api/jurisdictions/activation-status', {
            headers: { Accept: 'application/json' },
        })
        if (!res.ok) return
        const data = await res.json()
        const prev = halfCount.value
        halfCount.value = Number(data.half_activated ?? 0)
        if (halfCount.value === 0) {
            stopHealPoll()
            healMsg.value = t('c_jurisdictions.index.all_have_board', 'All activated places have their election board.')
            healBusy.value = false
        } else if (halfCount.value !== prev) {
            healMsg.value = t('c_jurisdictions.index.booting_remaining', { n: localeFmt.number(halfCount.value) })
        }
    } catch { /* transient — the next tick retries */ }
}

function stopHealPoll() {
    if (healPoll) { clearInterval(healPoll); healPoll = null }
}

async function finishActivations() {
    if (healBusy.value) return
    healBusy.value = true
    healMsg.value = ''
    try {
        const res = await csrfFetch('/api/jurisdictions/finish-activations', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: '{}',
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok || !data.ok) {
            healMsg.value = data.error || `HTTP ${res.status}`
            healBusy.value = false
            return
        }
        if (!data.queued) {
            healMsg.value = t('c_jurisdictions.index.nothing_to_finish', 'Nothing to finish. Every activated place has its board.')
            healBusy.value = false
            return
        }
        // Stay "busy" while the queued job drains; the poll ends it.
        healMsg.value = t('c_jurisdictions.index.booting_remaining', { n: localeFmt.number(Number(data.count)) })
        stopHealPoll()
        healPoll = setInterval(pollHalfCount, 2500)
    } catch (e) {
        healMsg.value = String(e?.message || e)
        healBusy.value = false
    }
}

// Adopt any run already in flight when the page loads (his refresh habit
// must not orphan a running bar).
for (const j of props.jurisdictions.data) {
    if (j.subtree_progress) {
        subtreeProgress.value[j.id] = j.subtree_progress
        if (!j.subtree_progress.finished) startSubtreePoll(j)
    }
}

function subtreePct(j) {
    const p = subtreeProgress.value[j.id]
    if (!p || !p.total) return 0
    return Math.min(100, Math.round((p.processed / p.total) * 100))
}

onBeforeUnmount(() => {
    stopHealPoll()
    Object.keys(subtreePolls).forEach(stopSubtreePoll)
})

const allBusy = ref(false)
const allMsg  = ref('')

async function activateAll() {
    if (allBusy.value) return
    if (!confirm(t('c_jurisdictions.index.confirm_activate_all', 'Activate ALL: start the planet-wide build (every legislature sized, every founding map drawn)?'))) return
    allBusy.value = true
    allMsg.value = ''
    try {
        const res = await csrfFetch('/api/jurisdictions/accept-maps', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify({ start_autoscale: true }),
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok || !data.ok) {
            allMsg.value = data.error || t('c_jurisdictions.index.start_failed', { status: res.status })
            return
        }
        allMsg.value = data.autoscale_run_id
            ? t('c_jurisdictions.index.build_running', { run: String(data.autoscale_run_id).slice(0, 8) })
            : t('c_jurisdictions.index.build_started', 'Planet-wide build started.')
    } catch (e) {
        allMsg.value = String(e?.message || e)
    } finally {
        allBusy.value = false
    }
}

let searchTimer = null

function onSearch() {
    clearTimeout(searchTimer)
    searchTimer = setTimeout(() => applyFilters(), 350)
}

function onFilter() {
    applyFilters()
}

function applyFilters() {
    router.get('/jurisdictions', {
        view: 'operations',
        search:    search.value || undefined,
        adm_level: admLevel.value !== '' ? admLevel.value : undefined,
        active:    activeFilter.value !== '' ? activeFilter.value : undefined,
        // Changing rows-per-page returns to page 1 — page 9 of 50/page does
        // not exist at 200/page.
        per_page:  perPage.value !== '50' ? perPage.value : undefined,
    }, {
        preserveState: true,
        replace: true,
    })
}

function goToPage(url) {
    router.visit(url, { preserveState: true })
}

function visit(slug) {
    // Slug-based URLs for the public viewer; UUID-bound API endpoints stay
    // unchanged. Slugs are unique per parent and human-readable.
    router.visit(`/jurisdictions/${slug}`)
}
</script>
