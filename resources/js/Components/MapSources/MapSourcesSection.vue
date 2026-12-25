<script setup>
/**
 * The map data section (W-0610), shown on the "What runs where" page. The map data of this box
 * comes from three sources, in this order: this box, a linked node, the official public
 * sources. The section shows the state of each. The node operator can ask for a copy from a
 * linked node that holds the map. The section never starts a map-data run by itself.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import Btn from '@/Components/Ui/Btn.vue';
import { hostOf } from '@/lib/hostOf.js';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const lf = useLocaleFormat(); // dates and numbers in the app language

const { t } = useI18n();
const state = ref(null);
const nodes = ref(null);
const loadingNodes = ref(true);
const busy = ref('');
const notice = ref('');
const error = ref('');
let timer = null;

const here = computed(() => state.value?.here || null);
const requests = computed(() => state.value?.requests || []);
const running = computed(() => requests.value.find(r => r.state === 'requested' || r.state === 'copying') || null);
const latest = computed(() => requests.value[0] || null);
const canCopy = computed(() => !!state.value?.can_copy);
// W-0794: the map baseline files, fetched from a linked node and loaded by the host step.
const baseline = computed(() => state.value?.baseline || null);
const baselineRunning = computed(() => ['listed', 'fetching', 'fetched', 'loading'].includes(baseline.value?.state));

async function getJson(url) {
    const r = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    if (!r.ok) throw new Error(String(r.status));
    return r.json();
}

async function loadState() {
    try { state.value = await getJson('/settings/map-sources/data'); } catch { error.value = t('c_personal.msr_load_failed'); }
    follow();
}

async function loadNodes() {
    loadingNodes.value = true;
    try { nodes.value = (await getJson('/settings/map-sources/linked')).nodes; } catch { nodes.value = null; error.value = t('c_personal.msr_nodes_failed'); } finally { loadingNodes.value = false; }
}

// While a copy runs, the section reads its progress every few seconds.
function follow() {
    clearTimeout(timer);
    if (running.value || baselineRunning.value) timer = setTimeout(loadState, 5000);
}

onMounted(() => { loadState(); loadNodes(); });
onBeforeUnmount(() => clearTimeout(timer));

const reasonText = reason => t(`c_personal.msr_reason_${reason}`, t('c_personal.msr_reason_other'));

async function post(url, body, key) {
    busy.value = key; notice.value = ''; error.value = '';
    try {
        const r = await csrfFetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok || !j.ok) error.value = reasonText(j.reason || 'other');
        return j;
    } catch (e) { error.value = e.message || reasonText('other'); return null; } finally { busy.value = ''; }
}

async function copyFrom(node) {
    const j = await post('/settings/map-sources/copy', { server_id: node.server_id }, node.server_id);
    if (j?.ok) notice.value = t('c_personal.msr_copy_started', { node: node.name });
    await loadState();
}

async function stopCopy() {
    if (!running.value) return;
    const j = await post(`/settings/map-sources/copy/${running.value.id}/stop`, {}, 'stop');
    if (j?.ok) notice.value = t('c_personal.msr_copy_stopped');
    await loadState();
}

async function fetchBaseline(node) {
    const j = await post('/settings/map-sources/baseline/start', { server_id: node.server_id }, 'bl-' + node.server_id);
    if (j?.ok) notice.value = t('c_mapserve.started', { node: node.name });
    else if (j?.reason) error.value = t(`c_mapserve.reason_${j.reason}`, t('c_mapserve.reason_other'));
    await loadState();
}

// Stop is an escape hatch: it is never disabled, whatever the run does.
async function stopBaseline() {
    const j = await post('/settings/map-sources/baseline/stop', {}, '');
    if (j?.ok) notice.value = t('c_mapserve.stopped');
    await loadState();
}

const mb = n => lf.number(Math.round((n || 0) / 1048576));
const eta = s => (s >= 3600 ? t('c_mapserve.eta_hours', { h: Math.floor(s / 3600), count: Math.floor(s / 3600), m: Math.round((s % 3600) / 60) }) : t('c_mapserve.eta_minutes', { m: Math.max(1, Math.round(s / 60)) }));
// A stopped or failed load of the files here can start again, even after its first tables hold rows.
const canResumeLoad = computed(() => canCopy.value && !baselineRunning.value && !!baseline.value?.resumable);
const canFetchFrom = n => canCopy.value && (!here.value.loaded || canResumeLoad.value) && !baselineRunning.value && (n.baseline_files || (n.serve_from || []).length > 0);

async function resumeLoad() {
    const j = await post('/settings/map-sources/baseline/start', { server_id: baseline.value?.source_node?.server_id || null }, 'bl-resume');
    if (j?.ok) notice.value = t('c_mapserve.resumed');
    else if (j?.reason) error.value = t(`c_mapserve.reason_${j.reason}`, t('c_mapserve.reason_other'));
    await loadState();
}

// A copy starts on a box with no map. A copy that did not finish goes on from the same node.
const isResume = n => !!here.value?.resume_from && String(here.value.resume_from).toLowerCase() === String(n.server_id).toLowerCase();
const canCopyFrom = n => canCopy.value && n.state === 'holds' && (!here.value.loaded || isResume(n));
const pill = s => (s === 'present' || s === 'holds' ? 'settings-pill settings-pill--ok' : s === 'files' || s === 'empty' ? 'settings-pill' : 'settings-pill settings-pill--warn');
const holders = computed(() => (nodes.value || []).filter(n => n.state === 'holds'));
const tableRows = r => Object.entries(r.tables || {});
</script>

<template>
    <section id="map-data" class="app-setting-card" aria-labelledby="msr-title">
        <h3 id="msr-title">{{ t('c_personal.msr_title') }}</h3>
        <p class="muted">{{ t('c_personal.msr_intro') }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="!state && !error" class="muted" role="status">{{ t('c_personal.msr_loading') }}</p>

        <template v-if="state">
            <h4 id="msr-here">{{ t('c_personal.msr_step_here') }}</h4>
            <p><span :class="pill(here.state)">{{ t(`c_personal.msr_here_${here.state}`) }}</span></p>
            <p v-if="here.places_estimate" class="muted">{{ t('c_personal.msr_here_places', { n: lf.number(here.places_estimate) }) }}</p>
            <p v-if="here.state === 'present'" class="muted">{{ here.accepted_at ? t('c_personal.msr_here_accepted') : t('c_personal.msr_here_not_accepted') }}</p>
            <p v-if="here.state === 'files'" class="muted">{{ t('c_personal.msr_here_files_next') }}</p>

            <h4 id="msr-linked">{{ t('c_personal.msr_step_linked') }}</h4>
            <p class="muted">{{ t('c_personal.msr_linked_note') }}</p>
            <p v-if="loadingNodes" class="muted" role="status">{{ t('c_personal.msr_asking') }}</p>
            <template v-else-if="nodes">
                <p v-if="nodes.length === 0">{{ t('c_personal.msr_linked_none') }} <Link href="/settings/sharing?part=links">{{ t('c_personal.msr_linked_join') }}</Link></p>
                <p v-else-if="holders.length === 0">{{ t('c_personal.msr_linked_no_holder') }}</p>
                <ul class="settings-list">
                    <li v-for="n in nodes" :key="n.server_id">
                        <div class="cluster" style="justify-content: space-between">
                            <span>
                                <strong>{{ n.name }}</strong>
                                <span :class="pill(n.state)">{{ t(`c_personal.msr_node_${n.state}`) }}</span>
                                <template v-if="n.places_estimate"><br><small class="muted">{{ t('c_personal.msr_here_places', { n: lf.number(n.places_estimate) }) }}</small></template>
                            </span>
                            <Btn v-if="canCopyFrom(n)" :disabled="!!running || busy !== ''" @click="copyFrom(n)">
                                {{ isResume(n) ? t('c_personal.msr_copy_resume') : t('c_personal.msr_copy') }}
                            </Btn>
                            <Btn v-if="canFetchFrom(n)" variant="secondary" :disabled="busy !== ''" @click="fetchBaseline(n)">
                                {{ n.baseline_files ? t('c_mapserve.fetch') : t('c_mapserve.fetch_referred') }}
                            </Btn>
                        </div>
                    </li>
                </ul>
                <p v-if="!canCopy && holders.length && !here.loaded" class="muted">{{ t('c_personal.msr_copy_operator_only') }}</p>
                <Btn variant="secondary" size="sm" :disabled="loadingNodes" @click="loadNodes">{{ t('c_personal.msr_ask_again') }}</Btn>
            </template>

            <div v-if="latest" class="msr-request" role="status" aria-live="polite">
                <p>
                    <strong>{{ t(`c_personal.msr_request_${latest.state}`, { node: latest.node_name || latest.server_id }) }}</strong>
                    <template v-if="latest.reason && latest.state !== 'done'"><br><small class="muted">{{ reasonText(latest.reason) }}</small></template>
                </p>
                <ul v-if="tableRows(latest).length" class="settings-list">
                    <li v-for="[name, row] in tableRows(latest)" :key="name">
                        {{ t(`c_personal.msr_table_${name}`) }}:
                        <span class="muted">{{ t(`c_personal.msr_table_state_${row.status}`) }}</span>
                        <small class="muted"> {{ row.total ? t('c_personal.msr_rows_of', { n: lf.number(row.rows), total: lf.number(row.total), count: row.total }) : t('c_personal.msr_rows', { n: lf.number(row.rows) }) }}</small>
                    </li>
                </ul>
                <p v-if="latest.state === 'done'" class="muted">{{ t('c_personal.msr_done_next') }}</p>
                <Btn v-if="running && canCopy" variant="secondary" :disabled="busy !== ''" @click="stopCopy">{{ t('c_personal.msr_stop') }}</Btn>
            </div>

            <div v-if="baseline && baseline.state !== 'absent'" class="msr-request" role="status" aria-live="polite" data-testid="mapserve-row">
                <p>
                    <strong>{{ t(`c_mapserve.state_${baseline.state}`, { node: baseline.source_node?.name || hostOf(baseline.source_url || '') }) }}</strong>
                    <template v-if="baseline.state === 'fetching' || baseline.state === 'listed'">
                        <br><small class="muted">{{ t('c_mapserve.progress', { done: baseline.files_done, total: baseline.files_total, mb: mb(baseline.bytes_done), mbTotal: mb(baseline.bytes_total) }) }}</small>
                        <template v-if="baseline.eta_seconds"><br><small class="muted">{{ eta(baseline.eta_seconds) }}</small></template>
                    </template>
                    <template v-if="baseline.load && baseline.state === 'loading'">
                        <br><small class="muted">{{ t('c_mapserve.load_progress', { loaded: baseline.load.loaded, indexed: baseline.load.indexed, total: baseline.load.tables_total }) }}</small>
                    </template>
                    <template v-if="baseline.state === 'failed' && baseline.error">
                        <br><small class="muted">{{ t(`c_mapserve.reason_${baseline.error}`, t('c_mapserve.reason_other')) }}</small>
                        <template v-if="baseline.error_file"><br><small class="muted">{{ t('c_mapserve.file', { file: baseline.error_file }) }}</small></template>
                    </template>
                </p>
                <ul v-if="baseline.link_first && baseline.link_first.length" class="settings-list">
                    <li v-for="h in baseline.link_first" :key="h.server_id">{{ t('c_mapserve.link_first', { url: h.url }) }}</li>
                </ul>
                <Btn v-if="canCopy && baselineRunning" variant="secondary" @click="stopBaseline">{{ t('c_mapserve.stop') }}</Btn>
                <Btn v-if="canResumeLoad" :disabled="busy !== ''" @click="resumeLoad">{{ t('c_mapserve.resume') }}</Btn>
            </div>

            <h4 id="msr-official">{{ t('c_personal.msr_step_official') }}</h4>
            <p class="muted">{{ t('c_personal.msr_official_note') }}</p>
            <ul class="settings-list">
                <li v-for="s in state.official" :key="s.id">
                    <strong>{{ s.name }}</strong>
                    <span class="muted"> {{ t(`c_personal.msr_gives_${s.gives}`) }}</span>
                    <br>
                    <small class="muted">{{ t('c_personal.msr_licence', { licence: s.licence }) }} · <a :href="s.site" target="_blank" rel="noopener noreferrer">{{ s.site }}</a></small>
                </li>
            </ul>
            <p v-if="state.setup_open && canCopy && !here.loaded"><Link href="/setup">{{ t('c_personal.msr_official_setup') }}</Link></p>
            <p v-else-if="!here.loaded" class="muted">{{ t('c_personal.msr_official_after_setup') }}</p>
        </template>
    </section>
</template>

<style scoped>
.msr-request { margin-top: var(--space-3, 0.75rem); }
</style>
