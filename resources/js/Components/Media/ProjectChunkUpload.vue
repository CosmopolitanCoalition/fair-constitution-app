<script setup>
/**
 * Lane project-files. Sends a sound or video file into a content project in pieces, with progress.
 *
 * A large recording goes in many small requests, so no single request is too large. The bar shows
 * the bytes that arrived, the time so far and the time left. The time left is measured from the
 * pieces already sent, and it is not shown before the first piece. When the connection drops, the
 * same file picked again goes on from the byte the node already has. Stop ends the upload and the
 * node deletes the bytes that arrived.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { mwkDuration } from '@/lib/mediaWorker';
import { pjfSendFile } from '@/lib/projectFiles';
import { fixedText } from '@/lib/numberText.js';

const props = defineProps({ projectId: { type: String, required: true } });
const emit = defineEmits(['changed']);
const { t } = useI18n();

const fileInput = ref(null);
const busy = ref(false), error = ref(''), notice = ref('');
const progress = ref(null); // { received, total, elapsed, left, uploadId }
let stopAsked = false;

const base = () => `/workspace/content/${props.projectId}`;
const mb = b => fixedText(b / 1048576, 1);
const dur = s => mwkDuration(t, s);

async function start() {
    const file = fileInput.value?.files?.[0];
    error.value = ''; notice.value = '';
    if (!file) { error.value = t('c_personal.pjf_choose_file'); return; }
    busy.value = true; stopAsked = false; progress.value = null;
    try {
        const out = await pjfSendFile({
            file, name: file.name, base: base(), send: (url, o) => csrfFetch(url, o), read: (url, o) => fetch(url, o),
            onProgress: p => { progress.value = p; }, stopped: () => stopAsked,
        });
        if (out.stopped) {
            await csrfFetch(`${base()}/uploads/${out.upload.id}`, { method: 'DELETE' }).catch(() => null);
            notice.value = t('c_personal.pjf_stopped');
        } else {
            notice.value = t('c_personal.pjf_done');
            if (out.project) emit('changed', out.project);
            if (fileInput.value) fileInput.value.value = '';
        }
    } catch (e) {
        error.value = e.message && e.message !== 'failed' ? e.message : t('c_personal.pjf_failed');
    } finally { busy.value = false; }
}

function stop() { stopAsked = true; }
</script>

<template>
    <div class="stack">
        <Field :label="t('c_personal.pjf_file')" :hint="t('c_personal.pjf_file_hint')">
            <template #control="{ id, describedBy }">
                <input :id="id" ref="fileInput" class="field-input" type="file" accept="audio/*,video/*" :disabled="busy" :aria-describedby="describedBy">
            </template>
        </Field>
        <div class="cluster">
            <Btn variant="primary" :disabled="busy" @click="start">{{ t('c_personal.pjf_send') }}</Btn>
            <Btn v-if="busy" variant="ghost" @click="stop">{{ t('c_personal.pjf_stop') }}</Btn>
        </div>
        <div v-if="progress" role="status">
            <progress :value="progress.received" :max="progress.total" :aria-label="t('c_personal.pjf_progress_label')" />
            <p class="muted">
                {{ t('c_personal.pjf_progress', { sent: mb(progress.received), total: mb(progress.total), percent: Math.floor(progress.received * 100 / Math.max(1, progress.total)) }) }}
                <span v-if="progress.elapsed > 0"> · {{ t('c_personal.pjf_elapsed', { time: dur(progress.elapsed) }) }}</span>
                <span v-if="busy"> · {{ progress.left === null ? t('c_personal.pjf_left_unknown') : t('c_personal.pjf_left', { time: dur(progress.left) }) }}</span>
            </p>
        </div>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
    </div>
</template>
