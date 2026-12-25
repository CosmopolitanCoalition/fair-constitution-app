<script setup>
import SortedRows from '@/Components/Ui/SortedRows.vue';
import SortTh from '@/Components/Ui/SortTh.vue';
import { vStackTable } from '@/lib/stackTable.js'; // lane F29-W3: the narrow form of the tables below
// W-0611 - setup as one flow. Step 1 reviews the geography. Step 2 locks it (an operator act,
// recorded with who and when). Step 3 starts district generation through the existing start
// control and shows the existing progress. Step 4 links to the maps when generation ends.
// While the geography is locked this page offers no control that changes it. Every visitor
// may read the page; only the node operator gets the controls.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import { csrfFetch } from '@/lib/csrf'
import { levelName } from '@/lib/levelNames.js'
import { useLocaleFormat } from '@/composables/useLocaleFormat'

defineOptions({
    layout: (h, page) => h(AppShellV2, { variant: 'wide' }, () => page),
})

const props = defineProps({
    flow: { type: Object, required: true },
})

const { t } = useI18n()
const fmt = useLocaleFormat()

const flow = ref(props.flow)
const progress = ref(null)
const busy = ref(false)
const error = ref('')
const message = ref('')
const lockNote = ref('')
const liftNote = ref('')
const confirmLift = ref(false)

const geo = computed(() => flow.value.geography || {})
const lock = computed(() => flow.value.lock || {})
const generation = computed(() => flow.value.generation || {})
const has = id => (flow.value.controls || []).some(c => c.id === id)
const hrefOf = id => (flow.value.controls || []).find(c => c.id === id)?.href
const stepStatus = id => (flow.value.steps || []).find(s => s.id === id)?.status || 'waiting'
const live = computed(() => ['queued', 'sizing', 'mapping', 'halted'].includes(generation.value.status))
const layers = computed(() => progress.value?.layers || [])

const STEP_IDS = ['review', 'lock', 'generate', 'maps']
const statusText = s => t(`c_personal.sfl_status_${s}`)
const statusClass = s => s === 'done' ? 'bg-emerald-800 text-emerald-100' : (s === 'current' ? 'bg-blue-800 text-blue-100' : 'border border-gov-border-strong bg-gov-surface-2 text-gov-fg-strong')
const pct = l => {
    const total = Number(l.units_total || l.total || 0)
    const done = Number(l.units_done ?? l.done ?? 0)
    return total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 0
}

async function refresh() {
    try {
        const res = await fetch('/api/setup/flow', { headers: { Accept: 'application/json' } })
        if (res.ok) flow.value = await res.json()
    } catch (e) { /* the next poll tries again */ }
    if (live.value || stepStatus('generate') === 'done') {
        try {
            const res = await fetch('/api/setup/wizard/step3/autoscale-progress', { headers: { Accept: 'application/json' } })
            if (res.ok) progress.value = await res.json()
        } catch (e) { /* the next poll tries again */ }
    }
}

async function post(url, body) {
    const res = await csrfFetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(body || {}),
    })
    const data = await res.json().catch(() => ({}))
    return { res, data }
}

async function act(url, body, done) {
    if (busy.value) return
    busy.value = true
    error.value = ''
    message.value = ''
    try {
        const { res, data } = await post(url, body)
        if (!res.ok || data.ok === false) {
            error.value = data.error || data.message || t('c_personal.sfl_failed')
            return
        }
        if (data.flow) flow.value = data.flow
        message.value = done
    } catch (e) {
        error.value = String(e?.message || e)
    } finally {
        busy.value = false
    }
}

const doLock = () => act('/api/setup/flow/lock', { note: lockNote.value || null }, t('c_personal.sfl_locked_msg'))
const doLift = async () => {
    await act('/api/setup/flow/lift', { note: liftNote.value || null }, t('c_personal.sfl_lifted_msg'))
    confirmLift.value = false
}

// Start generation. The existing start control may ask to confirm open map flags, or to go on
// while the world build still runs. Each question is asked in plain words before a second post.
async function doGenerate() {
    if (busy.value) return
    busy.value = true
    error.value = ''
    message.value = ''
    try {
        // The start is offered only when no run is live and none is done. On a box whose map data is
        // already accepted (a deferred or a failed run), start_autoscale asks the same control for a new run.
        const body = { scale_mode: 'eager', start_autoscale: !!geo.value.map_accepted_at }
        let { res, data } = await post('/api/setup/flow/generate', body)
        if (res.status === 422 && data.requires_acknowledgment) {
            const f = data.open_flags || {}
            if (!confirm(t('c_personal.sfl_confirm_flags', { n: (f.critical || 0) + (f.warning || 0) + (f.info || 0) }))) return
            body.acknowledge_open_flags = true
            ;({ res, data } = await post('/api/setup/flow/generate', body))
        }
        if (res.status === 422 && data.world_build_incomplete) {
            if (!confirm(t('c_personal.sfl_confirm_build'))) return
            body.acknowledge_open_flags = true
            body.force = true
            ;({ res, data } = await post('/api/setup/flow/generate', body))
        }
        if (!res.ok || data.ok === false) {
            error.value = data.error || t('c_personal.sfl_failed')
            return
        }
        message.value = t('c_personal.sfl_started_msg')
        await refresh()
    } catch (e) {
        error.value = String(e?.message || e)
    } finally {
        busy.value = false
    }
}

let timer = null
onMounted(() => {
    refresh()
    timer = setInterval(() => { if (!document.hidden) refresh() }, 5000)
})
onBeforeUnmount(() => { if (timer) clearInterval(timer) })
</script>

<template>
    <div class="max-w-4xl mx-auto px-6 py-8 w-full">
        <Head :title="t('c_personal.sfl_title')" />

        <header class="mb-6">
            <h1 class="text-3xl font-bold text-gov-fg mb-2">{{ t('c_personal.sfl_title') }}</h1>
            <p class="text-gov-fg-strong leading-relaxed">{{ t('c_personal.sfl_intro') }}</p>
            <p v-if="!flow.can_act" class="text-gov-fg-muted text-sm mt-2">{{ t('c_personal.sfl_read_only') }}</p>
        </header>

        <ol class="grid grid-cols-2 md:grid-cols-4 gap-2 mb-8" :aria-label="t('c_personal.sfl_steps')">
            <li v-for="(id, i) in STEP_IDS" :key="id" class="bg-gov-surface border border-gov-border rounded p-3">
                <div class="text-gov-fg-muted text-xs">{{ t('c_personal.sfl_step_n', { n: i + 1 }) }}</div>
                <div class="text-gov-fg font-semibold">{{ t(`c_personal.sfl_step_${id}`) }}</div>
                <span class="inline-block mt-1 text-xs px-2 py-0.5 rounded" :class="statusClass(stepStatus(id))">{{ statusText(stepStatus(id)) }}</span>
            </li>
        </ol>

        <div v-if="error" role="alert" class="bg-status-danger/15 border border-status-danger rounded p-4 text-sm text-[var(--status-danger-fg)] mb-6">{{ error }}</div>
        <div v-if="message" role="status" class="bg-status-success/15 border border-status-success rounded p-4 text-sm text-[var(--status-success-fg)] mb-6">{{ message }}</div>

        <!-- Step 1: review the geography. -->
        <section class="bg-gov-surface border border-gov-border rounded-lg p-5 mb-4">
            <h2 class="text-gov-fg font-semibold mb-2">{{ t('c_personal.sfl_step_n', { n: 1 }) }}. {{ t('c_personal.sfl_step_review') }}</h2>
            <p v-if="!geo.root" class="text-gov-fg-strong text-sm">{{ t('c_personal.sfl_no_geography') }}</p>
            <template v-else>
                <p class="text-gov-fg-strong text-sm">{{ t('c_personal.sfl_root', { name: geo.root.name }) }}</p>
                <p class="text-gov-fg-strong text-sm">{{ t('c_personal.sfl_places', { n: fmt.number(geo.places), people: fmt.number(geo.population) }) }}</p>
                <p v-if="geo.counts_state === 'computing'" class="text-gov-fg-muted text-xs">{{ t('c_personal.sfl_counting') }}</p>
                <p v-else-if="geo.counts_at" class="text-gov-fg-muted text-xs">{{ t('c_personal.sfl_counted_at', { at: fmt.dateTime(geo.counts_at) }) }}</p>
                <SortedRows v-if="geo.levels && geo.levels.length" :rows="geo.levels" v-slot="{ rows: sortedRows, sort: tableSort }"><table v-stack-table class="mt-3 text-sm text-gov-fg-strong w-full">
                    <caption class="sr-only">{{ t('c_personal.sfl_levels') }}</caption>
                    <thead>
                        <tr class="text-gov-fg-muted text-xs text-start">
                            <SortTh :sort="tableSort" col="level" scope="col" class="py-1">{{ t('c_personal.sfl_level') }}</SortTh>
                            <SortTh :sort="tableSort" col="count" scope="col" class="py-1">{{ t('c_personal.sfl_count') }}</SortTh>
                            <SortTh :sort="tableSort" col="with_pop" scope="col" class="py-1">{{ t('c_personal.sfl_with_people') }}</SortTh>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="l in sortedRows" :key="l.level" class="border-t border-gov-border">
                            <td class="py-1">{{ levelName(t, l.level) }}</td>
                            <td class="py-1">{{ fmt.number(l.count) }}</td>
                            <td class="py-1">{{ fmt.number(l.with_pop) }}</td>
                        </tr>
                    </tbody>
                </table></SortedRows>
                <p v-if="geo.jurisdiction_map" class="text-gov-fg-strong text-sm mt-3">{{ t('c_personal.sfl_map_version', { name: geo.jurisdiction_map.name, v: geo.jurisdiction_map.version }) }}</p>
                <p v-if="geo.map_data_run" class="text-gov-fg-strong text-sm">{{ t('c_personal.sfl_map_run', { status: geo.map_data_run.status, phase: geo.map_data_run.phase }) }}</p>
            </template>
            <div class="flex flex-wrap gap-3 mt-3 text-sm">
                <a href="/jurisdictions" class="text-gov-link hover:text-gov-fg underline">{{ t('c_personal.sfl_see_places') }}</a>
                <a v-if="has('edit_map_data')" :href="hrefOf('edit_map_data')" class="text-gov-link hover:text-gov-fg underline">{{ t('c_personal.sfl_edit_map_data') }}</a>
                <a v-if="has('repair_places')" :href="hrefOf('repair_places')" class="text-gov-link hover:text-gov-fg underline">{{ t('c_personal.sfl_repair_places') }}</a>
            </div>
        </section>

        <!-- Step 2: lock the geography. -->
        <section class="bg-gov-surface border border-gov-border rounded-lg p-5 mb-4">
            <h2 class="text-gov-fg font-semibold mb-2">{{ t('c_personal.sfl_step_n', { n: 2 }) }}. {{ t('c_personal.sfl_step_lock') }}</h2>
            <template v-if="lock.locked">
                <p class="text-gov-fg-strong text-sm">{{ t('c_personal.sfl_locked_by', { name: lock.locked_by || '?', at: fmt.dateTime(lock.locked_at) }) }}</p>
                <p v-if="lock.note" class="text-gov-fg-strong text-sm">{{ t('c_personal.sfl_note_was', { note: lock.note }) }}</p>
                <p class="text-gov-fg-muted text-sm mt-1">{{ t('c_personal.sfl_locked_help') }}</p>
                <div v-if="has('lift')" class="mt-3">
                    <button v-if="!confirmLift" type="button" class="bg-gray-700 hover:bg-gray-600 text-white px-4 py-2 rounded text-sm" @click="confirmLift = true">{{ t('c_personal.sfl_lift') }}</button>
                    <div v-else class="space-y-2">
                        <p class="text-status-warning text-sm">{{ t('c_personal.sfl_lift_warn') }}</p>
                        <label for="sfl-lift-note" class="block text-gov-fg-strong text-sm">{{ t('c_personal.sfl_note_label') }}</label>
                        <textarea id="sfl-lift-note" v-model="liftNote" rows="2" maxlength="500" class="w-full bg-gov-surface-2 border border-gov-border-strong rounded p-2 text-gov-fg text-sm"></textarea>
                        <div class="flex gap-2">
                            <button type="button" :disabled="busy" class="bg-amber-800 hover:bg-amber-900 disabled:bg-gray-700 text-white px-4 py-2 rounded text-sm" @click="doLift">{{ t('c_personal.sfl_lift_confirm') }}</button>
                            <button type="button" class="text-gov-fg-strong px-3 py-2 text-sm" @click="confirmLift = false">{{ t('c_personal.sfl_cancel') }}</button>
                        </div>
                    </div>
                </div>
            </template>
            <template v-else>
                <p class="text-gov-fg-strong text-sm">{{ t('c_personal.sfl_lock_help') }}</p>
                <div v-if="has('lock')" class="mt-3 space-y-2">
                    <label for="sfl-lock-note" class="block text-gov-fg-strong text-sm">{{ t('c_personal.sfl_note_label') }}</label>
                    <textarea id="sfl-lock-note" v-model="lockNote" rows="2" maxlength="500" class="w-full bg-gov-surface-2 border border-gov-border-strong rounded p-2 text-gov-fg text-sm"></textarea>
                    <button type="button" :disabled="busy" class="bg-emerald-700 hover:bg-emerald-800 disabled:bg-gray-700 text-white px-4 py-2 rounded text-sm" @click="doLock">{{ t('c_personal.sfl_lock') }}</button>
                </div>
            </template>
            <details v-if="lock.history && lock.history.length" class="mt-3 text-sm text-gov-fg-strong">
                <summary class="cursor-pointer text-gov-fg-muted">{{ t('c_personal.sfl_history') }}</summary>
                <ul class="mt-2 space-y-1">
                    <li v-for="(h, i) in lock.history" :key="i">{{ t(`c_personal.sfl_history_${h.action}`, { name: h.by || '?', at: fmt.dateTime(h.at) }) }}<span v-if="h.note">: {{ h.note }}</span></li>
                </ul>
            </details>
        </section>

        <!-- Step 3: generate the district maps. -->
        <section class="bg-gov-surface border border-gov-border rounded-lg p-5 mb-4">
            <h2 class="text-gov-fg font-semibold mb-2">{{ t('c_personal.sfl_step_n', { n: 3 }) }}. {{ t('c_personal.sfl_step_generate') }}</h2>
            <p v-if="!lock.locked && stepStatus('generate') !== 'done'" class="text-gov-fg-strong text-sm">{{ t('c_personal.sfl_generate_waits') }}</p>
            <p v-if="generation.status" class="text-gov-fg-strong text-sm">{{ t('c_personal.sfl_run_status', { status: generation.status }) }}</p>
            <button v-if="has('generate')" type="button" :disabled="busy" class="mt-3 bg-emerald-700 hover:bg-emerald-800 disabled:bg-gray-700 text-white px-4 py-2 rounded text-sm" @click="doGenerate">{{ t('c_personal.sfl_generate') }}</button>
            <div v-if="layers.length" class="mt-4 space-y-2">
                <div v-for="l in layers" :key="l.key">
                    <div class="flex justify-between text-xs text-gov-fg-strong">
                        <span>{{ levelName(t, l.adm_level) }}</span>
                        <span>{{ fmt.number(l.units_done ?? l.done ?? 0) }} / {{ fmt.number(l.units_total ?? l.total ?? 0) }}</span>
                    </div>
                    <div class="h-2 bg-gov-border rounded" role="progressbar" :aria-label="levelName(t, l.adm_level)" :aria-valuenow="pct(l)" aria-valuemin="0" aria-valuemax="100">
                        <div class="h-2 bg-emerald-700 rounded" :style="{ width: pct(l) + '%' }"></div>
                    </div>
                </div>
            </div>
            <a v-if="generation.status" href="/setup/step/3" class="inline-block mt-3 text-sm text-gov-link hover:text-gov-fg underline">{{ t('c_personal.sfl_full_progress') }}</a>
        </section>

        <!-- Step 4: the maps. -->
        <section class="bg-gov-surface border border-gov-border rounded-lg p-5 mb-4">
            <h2 class="text-gov-fg font-semibold mb-2">{{ t('c_personal.sfl_step_n', { n: 4 }) }}. {{ t('c_personal.sfl_step_maps') }}</h2>
            <p v-if="!flow.maps || !flow.maps.length" class="text-gov-fg-strong text-sm">{{ t('c_personal.sfl_maps_wait') }}</p>
            <ul v-else class="space-y-1 text-sm">
                <li v-for="m in flow.maps" :key="m.id"><a :href="m.href" class="text-gov-link hover:text-gov-fg underline">{{ t(`c_personal.sfl_link_${m.id}`) }}</a></li>
            </ul>
        </section>
    </div>
</template>
