<script setup>
/**
 * Lane import-tools (W-0665). The page "Bring your data in" (/settings/import).
 *
 * It lists the import commands in plain words, each with the exact line to run on the box, and
 * the last runs with their counts. The page starts nothing. An import runs only on the box, from a
 * folder on that box, and makes no network call.
 * Lane R5b: redrawn in the cards of the frame. Each line to run is a value with a Copy button;
 * the state of a run is a mark and a word.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import Field from '@/Components/Ui/Field.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import CopyValue from '@/Components/Wizard/CopyValue.vue';
import StateChip from '@/Components/Node/StateChip.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({ initial: { type: Object, default: () => ({}) } });
const { t } = useI18n();
const state = ref(props.initial || {});
const notice = ref(''), error = ref(''), busy = ref(false);

const commands = computed(() => state.value.commands || []);
const mediaOwner = ref('');
const ownerLines = computed(() => (state.value.media_owners || []).find((o) => o.id === mediaOwner.value) || null);
const runs = computed(() => state.value.runs || []);
// The documented form of one line of a chat history file. It is data, so it is not a translated text.
const chatExample = '{"conversation": "Trip", "role": "user", "text": "Where should we stay?", "at": "2025-03-01T10:00:00Z"}';
const when = v => (v ? lf.dateTime(v) : '');

async function refresh() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await fetch('/settings/import/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) throw new Error(t('c_personal.imp_refresh_failed'));
        state.value = await r.json();
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

function stateWord(run) {
    if (run.dry_run) return t('c_personal.imp_state_dry');
    return t(`c_personal.imp_state_${run.state}`);
}
</script>

<template>
    <SettingsShell current="import" :title="t('c_personal.imp_title')">
        <template #intro>{{ t('c_personal.imp_intro') }}</template>
        <div v-if="notice" role="status" class="wz-msg wz-msg--ok"><Icon name="check" size="sm" /><p>{{ notice }}</p></div>
        <div v-if="error" role="alert" class="wz-msg wz-msg--bad"><Icon name="alert-triangle" size="sm" /><p>{{ error }}</p></div>
        <div v-if="state.ready === false" role="status" class="wz-msg"><Icon name="info" size="sm" /><p>{{ t('c_personal.imp_not_ready') }}</p></div>

        <FrameCard :title="t('c_personal.imp_how_title')" mark="info" space="box">
            <ol class="wz-steps-plain">
                <li><p>{{ t('c_personal.imp_how_1') }}</p></li>
                <li><p>{{ t('c_personal.imp_how_2') }}</p></li>
                <li><p>{{ t('c_personal.imp_how_3') }}</p></li>
            </ol>
            <p class="frame-row-s">{{ t('c_personal.imp_how_docker') }}</p>
        </FrameCard>

        <FrameCard v-for="c in commands" :key="c.kind" :title="t(`c_personal.imp_kind_${c.kind}`)" mark="folder" space="box">
            <p>{{ t(`c_personal.imp_kind_${c.kind}_does`) }}</p>
            <p v-if="c.endings && c.endings.length" class="frame-row-s">{{ t('c_personal.imp_reads', { endings: c.endings.join(' ') }) }}</p>
            <template v-if="c.kind === 'chat'">
                <CopyValue :label="t('c_personal.imp_chat_example')" :value="chatExample" />
            </template>
            <ol class="wz-steps-plain">
                <li><CopyValue :label="t('c_personal.imp_try_first')" :value="c.dry_line" :copy-label="t('c_personal.imp_copy')" /></li>
                <li><CopyValue :label="t('c_personal.imp_then')" :value="c.line" :copy-label="t('c_personal.imp_copy')" /></li>
            </ol>
            <!-- W-1037: the same files with an organization as their owner. -->
            <template v-if="c.kind === 'media' && (state.media_owners || []).length">
                <h3>{{ t('c_zo_sites.io_title') }}</h3>
                <p class="frame-row-s">{{ t('c_zo_sites.io_note') }}</p>
                <Field id="imp-owner" :label="t('c_zo_sites.io_f_owner')"><template #control="{ id }"><select :id="id" v-model="mediaOwner" class="select">
                    <option value="">{{ t('c_zo_sites.io_choose') }}</option>
                    <option v-for="o in state.media_owners" :key="o.id" :value="o.id">{{ o.label }}</option>
                </select></template></Field>
                <ol v-if="ownerLines" class="wz-steps-plain">
                    <li><CopyValue :label="t('c_personal.imp_try_first')" :value="ownerLines.dry_line" :copy-label="t('c_personal.imp_copy')" /></li>
                    <li><CopyValue :label="t('c_personal.imp_then')" :value="ownerLines.line" :copy-label="t('c_personal.imp_copy')" /></li>
                </ol>
            </template>
        </FrameCard>

        <FrameCard :title="state.is_operator ? t('c_personal.imp_runs_all') : t('c_personal.imp_runs_mine')" mark="clock" space="box">
            <EmptyState v-if="runs.length === 0" icon="folder" :title="t('c_personal.imp_runs_empty')" />
            <ul v-else class="frame-list">
                <li v-for="run in runs" :key="run.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t(`c_personal.imp_kind_${run.kind}`) }}</span>
                        <span class="frame-row-s">{{ t('c_personal.imp_counts', { written: run.written, skipped: run.skipped, refused: run.refused }) }}</span>
                        <span class="frame-row-s">{{ when(run.started_at) }}<template v-if="state.is_operator && run.person"> · {{ run.person }}</template></span>
                        <span v-if="run.organization" class="frame-row-s">{{ t('c_zo_sites.io_for', { name: run.organization }) }}</span>
                        <span class="frame-row-s">{{ run.source }}</span>
                        <span v-if="run.message" class="frame-row-s">{{ run.message }}</span>
                    </span>
                    <StateChip :state="run.dry_run ? '' : run.state" :tone="run.dry_run ? 'info' : ''">{{ stateWord(run) }}</StateChip>
                </li>
            </ul>
            <div class="frame-card-foot"><Btn variant="secondary" :disabled="busy" @click="refresh"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.imp_refresh') }}</Btn></div>
        </FrameCard>
    </SettingsShell>
</template>
