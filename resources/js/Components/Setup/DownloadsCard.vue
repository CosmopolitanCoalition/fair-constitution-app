<script>
import { sizeIn } from '@/lib/fileSize.js';
/**
 * Setup flow S4.3 (W-0779, design R5): the Downloads card.
 *
 * Each long task of the box with done and total, elapsed time and time left. Every number comes
 * from the box: the server's own counts and times, or a rate measured from them. When a number
 * is not known the card says so. It never invents progress.
 *
 * The data source is a prop:
 *   tasks  the rehearsal clock (resources/js/lib/rehearsalClock.js taskAt shape:
 *          { label, done, total, elapsed_s, eta_s, state }); the card marks the sizes as samples;
 *   data   one answer of GET /api/setup/data/downloads (the map sources state of
 *          GET /settings/map-sources/data, plus 'films');
 *   none   the card fetches `url` itself.
 * With `live` the card polls `url` every `poll` milliseconds after the first answer.
 * With `quiet` (the Finish setting up card) the card shows only when a task is listed, and it
 * polls only while a task runs.
 *
 * The map download: the 'baseline' key of the map sources state (lane mapserve) when it is there.
 * When the key is absent, the card shows the copy from a linked box (map_source_requests).
 */
export const RUNNING = ['requested', 'copying', 'listed', 'fetching', 'fetched', 'loading', 'running'];

const COPY_OPEN = ['requested', 'copying'];

const finite = (value) => (typeof value === 'number' && Number.isFinite(value) ? value : null);

/** Whole seconds from an ISO time to a moment in milliseconds, or null when the time is not known. */
export function secondsBetween(fromIso, toMs) {
    const from = typeof fromIso === 'string' ? Date.parse(fromIso) : NaN;
    if (!Number.isFinite(from) || !Number.isFinite(toMs)) return null;
    return Math.max(0, Math.round((toMs - from) / 1000));
}

/**
 * Seconds left from the rate measured so far: what is left over what was done per second.
 * Null when nothing is done yet, no time passed, or the total is not known.
 */
export function timeLeft(done, total, elapsed) {
    if (finite(done) === null || finite(total) === null || finite(elapsed) === null) return null;
    if (done <= 0 || elapsed <= 0 || total < done) return null;
    return Math.ceil((total - done) / (done / elapsed));
}

function baselineRow(b, nowMs) {
    const running = RUNNING.includes(b.state);
    const bytes = finite(b.bytes_total) !== null;
    const done = bytes ? finite(b.bytes_done) ?? 0 : finite(b.files_done) ?? 0;
    const total = bytes ? finite(b.bytes_total) : finite(b.files_total);
    const elapsed = running && b.started_at ? secondsBetween(b.started_at, nowMs) : null;
    let left = null;
    // A task that ended shows no time. Every file is here and the load runs: the rate of the download says nothing about the load (W-0779).
    if (b.state === 'fetched' || b.state === 'loading') left = finite(b.eta_seconds);
    else if (running) left = finite(b.eta_seconds) ?? timeLeft(done, total, elapsed);
    return {
        load: b.state === 'loading' && finite(b.load?.tables_total) ? b.load : null,
        id: 'baseline', kind: 'baseline', label: 'c_setupdata.dl_baseline', state: String(b.state), running,
        unit: bytes ? 'bytes' : 'files', done, total, elapsed, left,
        files_done: finite(b.files_done), files_total: finite(b.files_total),
        // The fetch names its source as { server_id, name }; the rehearsal sample gives a plain name.
        source: (b.source_node && typeof b.source_node === 'object' ? b.source_node.name : b.source_node) ?? null,
        error: b.error ?? null, sample: false,
    };
}

function copyRow(r, nowMs) {
    const running = COPY_OPEN.includes(r.state);
    const tables = Object.values(r.tables || {});
    const total = tables.length > 0 && tables.every((x) => finite(x?.total) !== null)
        ? tables.reduce((sum, x) => sum + x.total, 0) : null;
    const done = finite(r.rows_copied) ?? 0;
    let elapsed = null;
    if (r.started_at) {
        const end = r.finished_at ? Date.parse(r.finished_at) : nowMs;
        elapsed = secondsBetween(r.started_at, end);
    }
    let left = null;
    if (r.state === 'done') left = 0;
    else if (running) left = timeLeft(done, total, elapsed);
    return {
        id: 'copy:' + r.id, kind: 'copy', label: 'c_setupdata.dl_copy', state: String(r.state), running,
        unit: 'rows', done, total, elapsed, left, source: r.node_name ?? null, error: r.reason ?? null,
        request_id: r.id, server_id: r.server_id, sample: false,
    };
}

function filmsRow(f) {
    const running = f.status === 'running';
    return {
        id: 'films', kind: 'films', label: 'c_setupdata.dl_films', state: String(f.status), running,
        unit: 'bytes', done: finite(f.bytes_done) ?? 0, total: finite(f.bytes_total),
        elapsed: finite(f.elapsed_seconds), left: running ? finite(f.eta_seconds) : null,
        source: null, error: f.error ?? null, sample: false,
    };
}

/** The rows of the card from one answer of the downloads address. */
export function downloadsFrom(state, nowMs = Date.now()) {
    const rows = [];
    if (!state || typeof state !== 'object') return rows;
    const b = state.baseline;
    const hasBaseline = b && typeof b === 'object' && b.state && b.state !== 'absent';
    if (hasBaseline) rows.push(baselineRow(b, nowMs));
    const requests = Array.isArray(state.requests) ? state.requests : [];
    const open = requests.find((r) => COPY_OPEN.includes(r?.state));
    // Without the download key (or with nothing downloaded) the copy request is the map task.
    const copy = open ?? (hasBaseline ? null : requests[0]);
    if (copy) rows.push(copyRow(copy, nowMs));
    if (state.films && typeof state.films === 'object') rows.push(filmsRow(state.films));
    return rows;
}

/** The rows of the card from the rehearsal clock tasks. */
export function downloadsFromTasks(tasks) {
    return (Array.isArray(tasks) ? tasks : []).map((task, i) => ({
        id: 'sample:' + i, kind: 'sample', label: task.label || 'c_setupdata.dl_sample', state: String(task.state || 'running'),
        running: (task.state || 'running') === 'running', unit: 'bytes', done: finite(task.done) ?? 0, total: finite(task.total),
        elapsed: finite(task.elapsed_s), left: finite(task.eta_s), source: null, error: null, sample: true,
    }));
}

/**
 * Which buttons a row shows (design S4.3: Halt and Resume on each task). The map copy needs the
 * copy permission of the map sources state; the film copy needs an operator (can_control_films).
 */
export function controlFor(row, canCopy, canFilms) {
    if (row.sample) return { halt: row.running, resume: row.state === 'halted' };
    if (row.kind === 'copy') return { halt: canCopy && row.running, resume: canCopy && ['stopped', 'failed'].includes(row.state) };
    if (row.kind === 'films') return { halt: canFilms && row.running, resume: canFilms && row.state === 'halted' };
    return { halt: false, resume: false };
}

/** The copy reasons the card names in words (MapSourceCopy and CopyMapFromNodeJob). */
export const COPY_REASONS = ['not_trusted', 'page_invalid', 'step_failed', 'stopped_by_operator', 'not_accepted'];

/** The reasons of a download that stopped (BaselineFetch, BaselineLoad), each with a sentence in c_mapserve. */
export const BASELINE_REASONS = ['stopped', 'not_trusted', 'manifest_missing', 'no_space', 'page_invalid', 'page_refused', 'unreachable',
    'disk', 'bad_checksum', 'link_first', 'list_failed', 'step_failed', 'load_failed', 'load_checksum', 'accept_failed', 'not_accepted', 'bundle_failed', 'bundle_changed'];

/** The catalogue key of the problem line of a row. */
export function problemKey(row) {
    if (row.kind === 'copy') return 'c_setupdata.dl_reason_' + (COPY_REASONS.includes(row.error) ? row.error : 'other');
    if (row.kind === 'baseline') return 'c_mapserve.reason_' + (BASELINE_REASONS.includes(row.error) ? row.error : 'other');
    return 'c_setupdata.dl_problem';
}

/** Seconds as hours, minutes and seconds: 3725 -> 1:02:05. */
export function clockText(seconds) {
    const s = Math.max(0, Math.round(seconds));
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    const r = s % 60;
    const two = (n) => String(n).padStart(2, '0');
    return h > 0 ? `${h}:${two(m)}:${two(r)}` : `${m}:${two(r)}`;
}

/** A size in bytes as GB or MB with one decimal. */
export function sizeText(bytes) {
    const gib = 1073741824;
    const mib = 1048576;
    if (bytes >= gib) return sizeIn((bytes / gib).toFixed(1), 'GB');
    if (bytes >= mib) return sizeIn((bytes / mib).toFixed(1), 'MB');
    return sizeIn(Math.round(bytes / 1024), 'KB');
}
</script>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({
    /** One answer of the downloads address. Null: the card fetches it. */
    data: { type: Object, default: null },
    /** The rehearsal clock tasks. When set, the card reads nothing else. */
    tasks: { type: Array, default: null },
    /** The address the card polls. */
    url: { type: String, default: '/api/setup/data/downloads' },
    /** Poll the address after the first answer. */
    live: { type: Boolean, default: true },
    /** Milliseconds between two polls. */
    poll: { type: Number, default: 5000 },
    /** The clock of the card, in milliseconds. */
    clock: { type: Function, default: () => Date.now() },
    /** Show nothing when no task is listed, and poll only while a task runs. */
    quiet: { type: Boolean, default: false },
});

const emit = defineEmits(['halt', 'resume']);
const { t } = useI18n();

const answer = ref(props.data);
const failed = ref(false);
const busy = ref('');
const now = ref(props.clock());
let pollTimer = null;
let tickTimer = null;

watch(() => props.data, (value) => { if (value) answer.value = value; });

const rows = computed(() => (props.tasks ? downloadsFromTasks(props.tasks) : downloadsFrom(answer.value, now.value)));
const anyRunning = computed(() => rows.value.some((row) => row.running));
const samples = computed(() => rows.value.some((row) => row.sample));
const canCopy = computed(() => Boolean(answer.value?.can_copy));

async function load() {
    try {
        const res = await fetch(props.url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!res.ok) throw new Error(String(res.status));
        answer.value = await res.json();
        failed.value = false;
    } catch {
        failed.value = true;
    }
}

function stopTimers() {
    if (pollTimer) clearInterval(pollTimer);
    if (tickTimer) clearInterval(tickTimer);
    pollTimer = null;
    tickTimer = null;
}

function startTimers() {
    if (pollTimer || !props.live || typeof setInterval !== 'function') return;
    pollTimer = setInterval(load, Math.max(1000, props.poll));
    tickTimer = setInterval(() => { now.value = props.clock(); }, 1000);
}

onMounted(() => {
    if (props.tasks) return;
    if (!props.data) load();
    if (!props.quiet) startTimers();
});

// The quiet card polls only while a task runs: the home page of a box with no download asks once.
watch(anyRunning, (running) => {
    if (!props.quiet || props.tasks) return;
    if (running) startTimers();
    else stopTimers();
}, { immediate: true });

onBeforeUnmount(stopTimers);

const amount = (row, value) => (row.unit === 'bytes' ? sizeText(value) : String(value));
const doneText = (row) => (row.total !== null
    ? t('c_setupdata.dl_done_of', { done: amount(row, row.done), total: amount(row, row.total) })
    : t('c_setupdata.dl_done_only', { done: amount(row, row.done) }));
const unitText = (row) => (row.unit === 'bytes' ? '' : t('c_setupdata.dl_unit_' + row.unit));
const percent = (row) => (row.total ? Math.min(100, Math.round((row.done / row.total) * 100)) : null);
const stateText = (row) => t('c_setupdata.dl_state_' + row.state);

/** The film copy has one control address: action 'halt' or 'resume' (MediaPullPlanner owns both). */
async function filmsControl(row, action) {
    busy.value = row.id;
    try {
        await csrfFetch('/api/setup/wizard/step2/media/control', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action }),
        }, t);
        await load();
    } finally {
        busy.value = '';
    }
}

async function halt(row) {
    if (row.sample) { emit('halt', row); return; }
    if (row.kind === 'films') { await filmsControl(row, 'halt'); return; }
    busy.value = row.id;
    try {
        await csrfFetch('/settings/map-sources/copy/' + encodeURIComponent(row.request_id) + '/stop', { method: 'POST' }, t);
        await load();
    } finally {
        busy.value = '';
    }
}

async function resume(row) {
    if (row.sample) { emit('resume', row); return; }
    if (row.kind === 'films') { await filmsControl(row, 'resume'); return; }
    busy.value = row.id;
    try {
        await csrfFetch('/settings/map-sources/copy', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ server_id: row.server_id }),
        }, t);
        await load();
    } finally {
        busy.value = '';
    }
}

const canFilms = computed(() => Boolean(answer.value?.can_control_films));
const canHalt = (row) => controlFor(row, canCopy.value, canFilms.value).halt;
const canResume = (row) => controlFor(row, canCopy.value, canFilms.value).resume;
</script>

<template>
    <section v-if="!quiet || rows.length > 0" class="bg-gray-900 border border-gray-800 rounded-lg p-5" data-downloads-card>
        <h2 class="text-lg font-semibold text-white mb-1">{{ t('c_setupdata.dl_title') }}</h2>
        <p v-if="anyRunning" class="text-sm text-gray-400 mb-3" data-go-on>{{ t('c_setupdata.dl_go_on') }}</p>
        <p v-if="samples" class="text-xs text-amber-300 mb-3" data-samples>{{ t('c_setupdata.dl_samples') }}</p>
        <p v-if="failed" role="alert" class="text-sm text-red-400 mb-3">{{ t('c_setupdata.dl_error') }}</p>

        <p v-if="rows.length === 0" class="text-sm text-gray-400" data-empty>{{ t('c_setupdata.dl_none') }}</p>
        <ul v-else class="space-y-4">
            <li v-for="row in rows" :key="row.id" :data-download="row.id" class="border border-gray-800 rounded p-3">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <span class="text-gray-100 font-medium">{{ t(row.label) }}</span>
                    <span class="text-sm text-gray-400" data-state>{{ stateText(row) }}</span>
                </div>
                <p v-if="row.source" class="text-xs text-gray-500">{{ t('c_setupdata.dl_from', { box: row.source }) }}</p>
                <div v-if="percent(row) !== null" class="mt-2 h-2 bg-gray-800 rounded" role="progressbar"
                    :aria-valuenow="percent(row)" aria-valuemin="0" aria-valuemax="100" :aria-label="t(row.label)">
                    <div class="h-2 bg-emerald-600 rounded" :style="{ width: percent(row) + '%' }"></div>
                </div>
                <p class="text-sm text-gray-300 mt-2" data-amount>{{ doneText(row) }} <span class="text-gray-500">{{ unitText(row) }}</span></p>
                <p v-if="row.load" class="text-sm text-gray-300" data-load>{{ t('c_mapserve.load_progress', { loaded: row.load.loaded, indexed: row.load.indexed, total: row.load.tables_total }) }}</p>
                <p class="text-sm text-gray-400" data-times>
                    <span v-if="row.elapsed !== null" data-elapsed>{{ t('c_setupdata.dl_elapsed', { time: clockText(row.elapsed) }) }}</span>
                    <span v-if="row.left !== null" data-left> · {{ t('c_setupdata.dl_left', { time: clockText(row.left) }) }}</span>
                    <span v-else-if="row.running" data-left-unknown> · {{ t('c_setupdata.dl_left_unknown') }}</span>
                </p>
                <p v-if="row.error && !row.running && row.state !== 'done'" class="text-xs text-red-300" data-error>{{ t(problemKey(row), { reason: row.error }) }}</p>
                <div class="mt-2 flex gap-2">
                    <button v-if="canHalt(row)" type="button" :disabled="busy === row.id" @click="halt(row)"
                        class="px-3 py-1 text-sm rounded border border-gray-700 text-gray-200">{{ t('c_setupdata.dl_halt') }}</button>
                    <button v-if="canResume(row)" type="button" :disabled="busy === row.id" @click="resume(row)"
                        class="px-3 py-1 text-sm rounded border border-emerald-700 text-emerald-200">{{ t('c_setupdata.dl_resume') }}</button>
                </div>
            </li>
        </ul>
    </section>
</template>
