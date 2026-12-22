<script setup>
/**
 * The "Two-node check" page (W-0620). It lists the work rows that wait for a second node. The
 * owner of this node picks one linked node and runs the check. The page shows the result of each
 * step and the block for the work list, ready to copy. Anyone signed in reads the page.
 * Lane R5b: redrawn in the cards of the frame; each step result is a mark and a word.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const lf = useLocaleFormat(); // dates and numbers in the app language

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
/* A step result as a mark and a tone, never a colour alone. */
const look = s => ({ seen_working: ['check', 'ok'], fault: ['alert-triangle', 'warn'], not_installed: ['minus', 'muted'], skipped: ['minus', 'info'] }[s] || ['minus', 'muted']);
const when = iso => (iso ? lf.dateTime(iso) : '');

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
        <div v-if="notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ notice }}</p></div>
        <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>
        <div v-if="!state.ready" role="status" class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_personal.tnc_not_ready') }}</p></div>

        <template v-if="state.ready">
            <FrameCard :title="t('c_personal.tnc_run_title')" mark="play" space="box">
                <EmptyState v-if="!state.linked.length" icon="globe" :title="t('c_personal.tnc_no_linked')">
                    <Link href="/settings/sharing?part=links" class="btn btn--secondary">{{ t('c_personal.tnc_links_page') }}</Link>
                </EmptyState>
                <div v-else class="wz-form">
                    <Field :label="t('c_personal.tnc_node_label')" :hint="t('c_personal.tnc_run_note')"><template #control="{ id, describedBy }">
                        <select :id="id" v-model="node" :aria-describedby="describedBy" class="select">
                            <option v-for="n in state.linked" :key="n.server_id" :value="n.server_id">{{ n.name }}</option>
                        </select>
                    </template></Field>
                    <p v-if="!is_operator" class="frame-row-s"><Icon name="lock" size="sm" /> {{ t('c_personal.tnc_owner_only') }}</p>
                    <div v-else class="wz-actions"><span class="wz-grow"></span><Btn variant="primary" :disabled="busy || !node" @click="run">{{ busy ? t('c_personal.tnc_running') : t('c_personal.tnc_run') }}</Btn></div>
                </div>
                <div v-if="state.left" class="wz-msg">
                    <Icon name="info" size="sm" />
                    <div class="wz-msg-body">
                        <p>{{ t('c_personal.tnc_left', { count: state.left }) }}</p>
                        <p v-if="is_operator"><Btn variant="ghost" size="sm" :disabled="busy" @click="cleanup">{{ t('c_personal.tnc_cleanup') }}</Btn></p>
                    </div>
                </div>
            </FrameCard>

            <FrameCard :title="t('c_personal.tnc_latest_title')" mark="list-checks" space="box">
                <EmptyState v-if="!latest" icon="list-checks" :title="t('c_personal.tnc_no_run')" />
                <template v-else>
                    <p>{{ t('c_personal.tnc_run_line', { here: latest.here_name, peer: latest.peer_name, when: when(latest.started_at), by: latest.by_name }) }}</p>
                    <ul class="frame-list">
                        <li v-for="s in latest.steps" :key="s.step" class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ t(`c_personal.tnc_step_${s.step}`) }}</span>
                                <span class="frame-row-s">{{ when(s.at) }}<template v-if="s.detail"> · {{ s.detail }}</template></span>
                            </span>
                            <span class="frame-chip" :class="'frame-chip--' + look(s.status)[1]"><Icon :name="look(s.status)[0]" size="sm" />{{ t(`c_personal.tnc_status_${s.status}`) }}</span>
                        </li>
                    </ul>
                </template>
            </FrameCard>

            <FrameCard :title="t('c_personal.tnc_rows_title')" mark="file-text" space="box">
                <p class="frame-row-s">{{ t('c_personal.tnc_rows_note', { count: state.rows.length, day: state.read_on }) }}</p>
                <ul class="frame-list">
                    <li v-for="row in state.rows" :key="row.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ row.title }}</span>
                            <span v-if="!row.steps.length" class="frame-row-s">{{ t('c_personal.tnc_row_no_steps') }}</span>
                            <span v-else class="bx-chips">
                                <span v-for="step in row.steps" :key="step" class="frame-chip" :class="'frame-chip--' + (byStep[step] ? look(byStep[step].status)[1] : 'muted')">
                                    <Icon :name="byStep[step] ? look(byStep[step].status)[0] : 'minus'" size="sm" />{{ t(`c_personal.tnc_step_${step}`) }}<template v-if="byStep[step]">: {{ t(`c_personal.tnc_status_${byStep[step].status}`) }}</template>
                                </span>
                            </span>
                            <span v-if="row.by_hand" class="frame-row-s">{{ t('c_personal.tnc_by_hand', { what: row.by_hand }) }}</span>
                        </span>
                    </li>
                </ul>
            </FrameCard>

            <FrameCard v-if="latest" :title="t('c_personal.tnc_export_title')" mark="copy" space="box">
                <p class="frame-row-s">{{ t('c_personal.tnc_export_note') }}</p>
                <label class="sr-only" for="tnc-export-text">{{ t('c_personal.tnc_export_title') }}</label>
                <textarea id="tnc-export-text" class="field-input bx-pre" readonly rows="12" :value="latest.export" />
                <div class="frame-card-foot">
                    <Btn variant="secondary" size="sm" @click="copyExport"><Icon name="copy" size="sm" />{{ copied ? t('c_personal.tnc_copied') : t('c_personal.tnc_copy') }}</Btn>
                    <Btn as="a" variant="ghost" size="sm" :href="`/settings/two-node-check/export?run=${latest.id}`">{{ t('c_personal.tnc_export_open') }}</Btn>
                </div>
            </FrameCard>

            <FrameCard v-if="state.runs.length" :title="t('c_personal.tnc_runs_title')" mark="clock" space="box">
                <ul class="frame-list">
                    <li v-for="r in state.runs" :key="r.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ r.here_name }} · {{ r.peer_name }}</span>
                            <span class="frame-row-s">{{ when(r.started_at) }} · {{ t('c_personal.tnc_counts', { ok: r.counts.seen_working, fault: r.counts.fault, missing: r.counts.not_installed, skipped: r.counts.skipped }) }}</span>
                        </span>
                    </li>
                </ul>
            </FrameCard>
        </template>
    </SettingsShell>
</template>
