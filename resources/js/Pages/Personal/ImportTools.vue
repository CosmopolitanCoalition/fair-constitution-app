<script setup>
/**
 * Lane import-tools (W-0665). The page "Bring your data in" (/settings/import).
 *
 * It lists the import commands in plain words, each with the exact line to run on the box, and
 * the last runs with their counts. The page starts nothing. An import runs only on the box, from a
 * folder on that box, and makes no network call.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({ initial: { type: Object, default: () => ({}) } });
const { t } = useI18n();
const state = ref(props.initial || {});
const notice = ref(''), error = ref(''), busy = ref(false);

const commands = computed(() => state.value.commands || []);
const runs = computed(() => state.value.runs || []);
// The documented form of one line of a chat history file. It is data, so it is not a translated text.
const chatExample = '{"conversation": "Trip", "role": "user", "text": "Where should we stay?", "at": "2025-03-01T10:00:00Z"}';
const when = v => (v ? new Date(v).toLocaleString() : '');

async function refresh() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await fetch('/settings/import/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) throw new Error(t('c_personal.imp_refresh_failed'));
        state.value = await r.json();
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

async function copy(text) {
    notice.value = ''; error.value = '';
    try {
        await navigator.clipboard.writeText(text);
        notice.value = t('c_personal.imp_copied');
    } catch { error.value = t('c_personal.imp_copy_failed'); }
}

function stateWord(run) {
    if (run.dry_run) return t('c_personal.imp_state_dry');
    return t(`c_personal.imp_state_${run.state}`);
}
</script>

<template>
    <SettingsShell current="import" :title="t('c_personal.imp_title')">
        <template #intro>{{ t('c_personal.imp_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="state.ready === false" class="muted">{{ t('c_personal.imp_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="imp-how">
            <h3 id="imp-how">{{ t('c_personal.imp_how_title') }}</h3>
            <p>{{ t('c_personal.imp_how_1') }}</p>
            <p>{{ t('c_personal.imp_how_2') }}</p>
            <p>{{ t('c_personal.imp_how_3') }}</p>
            <p class="muted">{{ t('c_personal.imp_how_docker') }}</p>
        </section>

        <section v-for="c in commands" :key="c.kind" class="app-setting-card" :aria-labelledby="`imp-${c.kind}`">
            <h3 :id="`imp-${c.kind}`">{{ t(`c_personal.imp_kind_${c.kind}`) }}</h3>
            <p>{{ t(`c_personal.imp_kind_${c.kind}_does`) }}</p>
            <p v-if="c.endings && c.endings.length" class="muted">{{ t('c_personal.imp_reads', { endings: c.endings.join(' ') }) }}</p>
            <p v-if="c.kind === 'chat'">{{ t('c_personal.imp_chat_example') }} <code>{{ chatExample }}</code></p>
            <p class="muted">{{ t('c_personal.imp_try_first') }}</p>
            <div class="cluster">
                <code>{{ c.dry_line }}</code>
                <Btn variant="secondary" @click="copy(c.dry_line)">{{ t('c_personal.imp_copy') }}</Btn>
            </div>
            <p class="muted">{{ t('c_personal.imp_then') }}</p>
            <div class="cluster">
                <code>{{ c.line }}</code>
                <Btn variant="secondary" @click="copy(c.line)">{{ t('c_personal.imp_copy') }}</Btn>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="imp-runs">
            <h3 id="imp-runs">{{ state.is_operator ? t('c_personal.imp_runs_all') : t('c_personal.imp_runs_mine') }}</h3>
            <div class="cluster">
                <Btn variant="secondary" :disabled="busy" @click="refresh">{{ t('c_personal.imp_refresh') }}</Btn>
            </div>
            <p v-if="runs.length === 0" class="muted">{{ t('c_personal.imp_runs_empty') }}</p>
            <ul v-else class="settings-list">
                <li v-for="run in runs" :key="run.id">
                    <strong>{{ t(`c_personal.imp_kind_${run.kind}`) }}</strong>
                    <span class="settings-pill">{{ stateWord(run) }}</span>
                    <span>{{ t('c_personal.imp_counts', { written: run.written, skipped: run.skipped, refused: run.refused }) }}</span>
                    <small class="muted"> · {{ when(run.started_at) }}</small>
                    <small v-if="state.is_operator && run.person" class="muted"> · {{ run.person }}</small>
                    <br><small class="muted">{{ run.source }}</small>
                    <br v-if="run.message"><small v-if="run.message">{{ run.message }}</small>
                </li>
            </ul>
        </section>
    </SettingsShell>
</template>
