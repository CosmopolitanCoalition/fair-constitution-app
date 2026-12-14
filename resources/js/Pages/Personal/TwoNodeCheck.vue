<script setup>
/**
 * The "Two-node check" page (W-0620). It lists the work rows that wait for a second node. The
 * owner of this node picks one linked node and runs the check. The page shows the result of each
 * step and the block for the work list, ready to copy. Anyone signed in reads the page.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import StatusBadge from '@/Components/Ui/StatusBadge.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ check: Object, is_operator: Boolean });
const { t } = useI18n();
const state = ref(props.check);
const node = ref(props.check?.linked?.[0]?.server_id || '');
const busy = ref(false);
const error = ref('');
const notice = ref('');
const copied = ref(false);

const latest = computed(() => state.value.latest);
const byStep = computed(() => Object.fromEntries((latest.value?.steps || []).map(s => [s.step, s])));
const tone = s => ({ seen_working: 'success', fault: 'danger', not_installed: 'neutral', skipped: 'warning' }[s] || 'neutral');
const when = iso => (iso ? new Date(iso).toLocaleString() : '');

async function call(path, done) {
    busy.value = true; error.value = ''; notice.value = ''; copied.value = false;
    try {
        const r = await csrfFetch(`/settings/two-node-check${path}`, {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ node: node.value }),
        });
        const j = await r.json().catch(() => ({}));
        if (j && j.ready !== undefined) state.value = j;
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const run = () => call('/run', t('c_personal.tnc_run_done'));
const cleanup = () => call('/cleanup', t('c_personal.tnc_cleanup_done'));

async function copyExport() {
    try { await navigator.clipboard.writeText(latest.value?.export || ''); copied.value = true; } catch { error.value = t('c_personal.tnc_copy_failed'); }
}
</script>

<template>
    <SettingsShell current="two-node-check" :title="t('c_personal.tnc_title')">
        <template #intro>{{ t('c_personal.tnc_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" class="muted">{{ t('c_personal.tnc_not_ready') }}</p>

        <template v-if="state.ready">
            <section class="app-setting-card" aria-labelledby="tnc-run">
                <h3 id="tnc-run">{{ t('c_personal.tnc_run_title') }}</h3>
                <p v-if="!state.linked.length" class="muted">
                    {{ t('c_personal.tnc_no_linked') }} <Link href="/node/sharing">{{ t('c_personal.tnc_links_page') }}</Link>
                </p>
                <template v-else>
                    <Field :label="t('c_personal.tnc_node_label')"><template #control="{ id }">
                        <select :id="id" v-model="node" class="select">
                            <option v-for="n in state.linked" :key="n.server_id" :value="n.server_id">{{ n.name }}</option>
                        </select>
                    </template></Field>
                    <p class="muted">{{ t('c_personal.tnc_run_note') }}</p>
                    <p v-if="!is_operator" class="muted">{{ t('c_personal.tnc_owner_only') }}</p>
                    <div class="cluster">
                        <Btn variant="primary" :disabled="busy || !is_operator || !node" @click="run">{{ busy ? t('c_personal.tnc_running') : t('c_personal.tnc_run') }}</Btn>
                    </div>
                </template>
                <p v-if="state.left" class="muted">
                    {{ t('c_personal.tnc_left', { count: state.left }) }}
                    <Btn v-if="is_operator" variant="ghost" size="sm" :disabled="busy" @click="cleanup">{{ t('c_personal.tnc_cleanup') }}</Btn>
                </p>
            </section>

            <section class="app-setting-card" aria-labelledby="tnc-latest">
                <h3 id="tnc-latest">{{ t('c_personal.tnc_latest_title') }}</h3>
                <p v-if="!latest" class="muted">{{ t('c_personal.tnc_no_run') }}</p>
                <template v-else>
                    <p>{{ t('c_personal.tnc_run_line', { here: latest.here_name, peer: latest.peer_name, when: when(latest.started_at), by: latest.by_name }) }}</p>
                    <ul class="settings-list">
                        <li v-for="s in latest.steps" :key="s.step">
                            <p>
                                <strong>{{ t(`c_personal.tnc_step_${s.step}`) }}</strong>
                                <StatusBadge :tone="tone(s.status)">{{ t(`c_personal.tnc_status_${s.status}`) }}</StatusBadge>
                                <span class="muted"> · {{ when(s.at) }}</span>
                            </p>
                            <p class="muted">{{ s.detail }}</p>
                        </li>
                    </ul>
                </template>
            </section>

            <section class="app-setting-card" aria-labelledby="tnc-rows">
                <h3 id="tnc-rows">{{ t('c_personal.tnc_rows_title') }}</h3>
                <p class="muted">{{ t('c_personal.tnc_rows_note', { count: state.rows.length, day: state.read_on }) }}</p>
                <ul class="settings-list">
                    <li v-for="row in state.rows" :key="row.id">
                        <p><strong>{{ row.id }}</strong> · {{ row.title }}</p>
                        <p v-if="!row.steps.length" class="muted">{{ t('c_personal.tnc_row_no_steps') }}</p>
                        <p v-else>
                            <span v-for="step in row.steps" :key="step" class="tnc-step">
                                {{ t(`c_personal.tnc_step_${step}`) }}
                                <StatusBadge v-if="byStep[step]" :tone="tone(byStep[step].status)">{{ t(`c_personal.tnc_status_${byStep[step].status}`) }}</StatusBadge>
                            </span>
                        </p>
                        <p v-if="row.by_hand" class="muted">{{ t('c_personal.tnc_by_hand', { what: row.by_hand }) }}</p>
                    </li>
                </ul>
            </section>

            <section v-if="latest" class="app-setting-card" aria-labelledby="tnc-export">
                <h3 id="tnc-export">{{ t('c_personal.tnc_export_title') }}</h3>
                <p class="muted">{{ t('c_personal.tnc_export_note') }}</p>
                <label class="sr-only" for="tnc-export-text">{{ t('c_personal.tnc_export_title') }}</label>
                <textarea id="tnc-export-text" class="tnc-export" readonly rows="12" :value="latest.export" />
                <div class="cluster">
                    <Btn variant="secondary" size="sm" @click="copyExport">{{ copied ? t('c_personal.tnc_copied') : t('c_personal.tnc_copy') }}</Btn>
                    <Btn as="a" variant="ghost" size="sm" :href="`/settings/two-node-check/export?run=${latest.id}`">{{ t('c_personal.tnc_export_open') }}</Btn>
                </div>
            </section>

            <section v-if="state.runs.length" class="app-setting-card" aria-labelledby="tnc-runs">
                <h3 id="tnc-runs">{{ t('c_personal.tnc_runs_title') }}</h3>
                <ul class="settings-list">
                    <li v-for="r in state.runs" :key="r.id">
                        {{ when(r.started_at) }} · {{ r.here_name }} · {{ r.peer_name }}
                        <span class="muted"> · {{ t('c_personal.tnc_counts', { ok: r.counts.seen_working, fault: r.counts.fault, missing: r.counts.not_installed, skipped: r.counts.skipped }) }}</span>
                    </li>
                </ul>
            </section>
        </template>
    </SettingsShell>
</template>

<style scoped>
.tnc-step { display: inline-flex; gap: 0.25rem; align-items: center; margin-inline-end: 0.75rem; }
.tnc-export { width: 100%; font-family: var(--font-mono, monospace); font-size: 0.85rem; }
</style>
