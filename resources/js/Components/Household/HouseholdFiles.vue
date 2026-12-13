<script setup>
/**
 * The files one household shares. Every member sees the list and downloads a file.
 * A member who is not a guest adds a file. The person who added it, or the head, renames or deletes it.
 */
import { ref, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ householdId: { type: String, required: true } });
const { t } = useI18n();
const files = ref([]), canAdd = ref(false), maxMb = ref(25), types = ref([]);
const loaded = ref(false), busy = ref(false), error = ref(''), notice = ref('');
const picked = ref(null), input = ref(null);
const renaming = ref(null), newName = ref('');
const base = `/household/${props.householdId}/files`;

function take(j) {
    files.value = j.data || []; canAdd.value = !!j.can_add; maxMb.value = j.max_mb || 25; types.value = j.types || [];
}
async function call(path, options, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(base + path, options);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(r.status === 413 ? t('c_personal.hhf_too_large', { mb: maxMb.value }) : (j.message || t('c_personal.failed')));
        take(j);
        if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; loaded.value = true; }
}
const json = (method, data) => ({ method, headers: { 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });

function pick(e) {
    picked.value = e.target.files[0] || null; error.value = '';
    if (picked.value && picked.value.size > maxMb.value * 1024 * 1024) {
        error.value = t('c_personal.hhf_too_large', { mb: maxMb.value }); picked.value = null; e.target.value = '';
    }
}
async function upload() {
    if (!picked.value) return;
    const body = new FormData();
    body.append('file', picked.value);
    if (await call('', { method: 'POST', body }, t('c_personal.hhf_added'))) {
        picked.value = null;
        if (input.value) input.value.value = '';
    }
}
function startRename(f) { renaming.value = f.id; newName.value = f.name; }
async function saveRename(f) {
    if (await call(`/${f.id}`, json('PATCH', { name: newName.value }), t('c_personal.hhf_renamed'))) renaming.value = null;
}
function remove(f) {
    if (window.confirm(t('c_personal.hhf_delete_sure', { name: f.name }))) call(`/${f.id}`, json('DELETE'), t('c_personal.hhf_deleted'));
}
function size(n) {
    if (n < 1024) return t('c_personal.hhf_size_b', { n });
    if (n < 1024 * 1024) return t('c_personal.hhf_size_kb', { n: Math.round(n / 1024) });
    return t('c_personal.hhf_size_mb', { n: (n / 1024 / 1024).toFixed(1) });
}
onMounted(() => call('', { method: 'GET' }));
</script>

<template>
    <div>
        <h4>{{ t('c_personal.hhf_title') }}</h4>
        <p class="muted">{{ t('c_personal.hhf_note') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!loaded" class="muted">{{ t('c_personal.hhf_loading') }}</p>
        <ul v-else class="settings-list">
            <li v-for="f in files" :key="f.id" class="cluster" style="justify-content: space-between">
                <form v-if="renaming === f.id" class="cluster" @submit.prevent="saveRename(f)">
                    <label>{{ t('c_personal.hhf_new_name', { name: f.name }) }} <input v-model="newName" required maxlength="180"></label>
                    <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.hhf_save') }}</button>
                    <button type="button" class="btn btn--ghost" :disabled="busy" @click="renaming = null">{{ t('c_personal.hhf_cancel') }}</button>
                </form>
                <template v-else>
                    <span>
                        <a :href="f.url" :download="f.name" :aria-label="t('c_personal.hhf_download', { name: f.name })">{{ f.name }}</a>
                        <span class="muted"> · {{ size(f.bytes) }}</span>
                        <span v-if="f.added_by" class="muted"> · {{ t('c_personal.hhf_by', { name: f.added_by }) }}</span>
                    </span>
                    <span v-if="f.can_change" class="cluster">
                        <button type="button" class="btn btn--ghost" :disabled="busy" @click="startRename(f)">{{ t('c_personal.hhf_rename') }}</button>
                        <button type="button" class="btn btn--ghost" :disabled="busy" @click="remove(f)">{{ t('c_personal.hhf_delete') }}</button>
                    </span>
                </template>
            </li>
            <li v-if="!files.length" class="muted">{{ t('c_personal.hhf_none') }}</li>
        </ul>
        <form v-if="canAdd" class="cluster" @submit.prevent="upload">
            <label>{{ t('c_personal.hhf_choose') }}
                <input ref="input" type="file" :accept="types.map(x => '.' + x).join(',')" @change="pick">
            </label>
            <button class="btn btn--secondary" :disabled="busy || !picked">{{ t('c_personal.hhf_upload') }}</button>
        </form>
        <p v-if="canAdd" class="muted">{{ t('c_personal.hhf_limit', { mb: maxMb }) }}</p>
    </div>
</template>
