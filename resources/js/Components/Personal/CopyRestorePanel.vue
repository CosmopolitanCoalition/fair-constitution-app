<script setup>
/**
 * Reading a copy back (W-0505, lane copies-restore). The person previews a restore of a copy,
 * sees what would be added and what differs, chooses keep mine, take the copy or keep both,
 * and confirms. The person also takes a key file of a copy, and brings a copy to this box with
 * a key file. The list at the end shows every restore and key file with who and when.
 */
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { listText } from '@/lib/listText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({
    copies: { type: Array, default: () => [] },
    boxes: { type: Array, default: () => [] },
});
const emit = defineEmits(['refresh']);
const { t } = useI18n();

const restores = ref([]);
const ready = ref(true);
const error = ref(''), notice = ref(''), busy = ref('');
const preview = ref(null);
const choice = ref('mine');
const rowChoice = ref({});
const phrase = ref({});
const importText = ref('');
const importName = ref('');
const importPhrase = ref('');
const importLink = ref('');
// The first box is chosen until the person chooses another.
watch(() => props.boxes, list => { if (!list.some(b => b.link_id === importLink.value)) importLink.value = list[0]?.link_id || ''; }, { immediate: true });

const active = computed(() => props.copies.filter(c => c.health !== 'stopped' && c.health !== 'stopping'));
const mineOnly = computed(() => active.value.filter(c => c.owner_type === 'person'));
const when = v => (v ? lf.dateTime(v) : '');

async function post(path, body) {
    const r = await csrfFetch(path, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body || {}) });
    const j = await r.json().catch(() => ({}));
    if (Array.isArray(j.restores)) restores.value = j.restores;
    if (!r.ok) throw new Error(j.error || j.message || t('c_personal.cpr_failed'));
    return j;
}

async function load() {
    try {
        const r = await fetch('/settings/copies/restores', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json();
        ready.value = j.ready !== false;
        restores.value = j.restores || [];
    } catch { /* The list stays as it was. */ }
}
onMounted(load);

async function run(tag, fn) {
    error.value = ''; notice.value = ''; busy.value = tag;
    try { await fn(); } catch (e) { error.value = e.message; } finally { busy.value = ''; }
}

function startPreview(copy) {
    run(`preview:${copy.id}`, async () => {
        preview.value = null; rowChoice.value = {}; choice.value = 'mine';
        const j = await post(`/settings/copies/${copy.id}/restore`);
        preview.value = j.restore;
    });
}

function confirmRestore() {
    if (!preview.value) return;
    run('confirm', async () => {
        const j = await post(`/settings/copies/restores/${preview.value.id}/confirm`, { choice: choice.value, choices: rowChoice.value });
        const c = j.restore?.counts || {};
        notice.value = t('c_personal.cpr_done', { add: c.add ?? 0, replaced: c.replaced ?? 0, both: c.both ?? 0, kept: c.kept ?? 0 });
        preview.value = null;
    });
}

function makeKey(copy) {
    run(`key:${copy.id}`, async () => {
        const j = await post(`/settings/copies/${copy.id}/key`, { phrase: phrase.value[copy.id] || '' });
        const blob = new Blob([JSON.stringify(j.file, null, 2)], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url; a.download = j.name || 'copy-key.json';
        document.body.appendChild(a); a.click(); a.remove();
        URL.revokeObjectURL(url);
        phrase.value[copy.id] = '';
        notice.value = t('c_personal.cpr_key_made');
        await load();
    });
}

function pickFile(event) {
    const file = event.target.files?.[0];
    importText.value = ''; importName.value = '';
    if (!file) return;
    const reader = new FileReader();
    reader.onload = () => { importText.value = String(reader.result || ''); importName.value = file.name; };
    reader.readAsText(file);
}

function bringCopy() {
    run('import', async () => {
        await post('/settings/copies/import', { key_file: importText.value, phrase: importPhrase.value, link_id: importLink.value });
        importPhrase.value = '';
        notice.value = t('c_personal.cpr_import_done');
        emit('refresh');
    });
}

const kindText = r => t(`c_personal.cpr_kind_${r.kind}`);
const statusText = r => t(`c_personal.cpr_status_${r.status}`);
</script>

<template>
    <section v-if="ready" class="app-setting-card" aria-labelledby="cpr-title">
        <h3 id="cpr-title">{{ t('c_personal.cpr_title') }}</h3>
        <p class="muted">{{ t('c_personal.cpr_intro') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <p v-if="active.length === 0" class="muted">{{ t('c_personal.cpr_no_copies') }}</p>
        <ul v-else class="settings-list">
            <li v-for="c in active" :key="c.id">
                <strong>{{ t(`c_personal.rep_store_${c.store}`) }}</strong>
                <span v-if="c.owner_name" class="muted"> · {{ c.owner_name }}</span>
                <span class="muted"> · {{ c.node }}</span>
                <div class="cluster">
                    <Btn variant="secondary" :disabled="busy !== ''" @click="startPreview(c)">{{ t('c_personal.cpr_preview') }}</Btn>
                </div>
            </li>
        </ul>

        <div v-if="preview" class="app-setting-card" aria-live="polite">
            <h4>{{ t('c_personal.cpr_preview_title') }}</h4>
            <p>{{ t('c_personal.cpr_preview_counts', { add: preview.counts.add, count: preview.counts.add, same: preview.counts.same, differ: preview.counts.differ, skipped: preview.counts.skipped }) }}</p>
            <p v-if="preview.files_left_out > 0" class="muted">{{ t('c_personal.cpr_files_left_out', { n: preview.files_left_out }) }}</p>
            <template v-if="preview.counts.differ > 0">
                <fieldset>
                    <legend>{{ t('c_personal.cpr_choice_legend') }}</legend>
                    <label><input v-model="choice" type="radio" value="mine"> {{ t('c_personal.cpr_choice_mine') }}</label>
                    <label><input v-model="choice" type="radio" value="copy"> {{ t('c_personal.cpr_choice_copy') }}</label>
                    <label><input v-model="choice" type="radio" value="both"> {{ t('c_personal.cpr_choice_both') }}</label>
                </fieldset>
                <ul class="settings-list">
                    <li v-for="row in preview.rows" :key="row.key">
                        <strong>{{ row.label || row.id }}</strong>
                        <small class="muted"> · {{ t('c_personal.cpr_row_changed', { columns: listText(row.columns) }) }}</small>
                        <label :for="`cpr-row-${row.key}`" class="visually-hidden">{{ t('c_personal.cpr_choice_legend') }}</label>
                        <select :id="`cpr-row-${row.key}`" v-model="rowChoice[row.key]" class="select">
                            <option :value="undefined">{{ t('c_personal.cpr_choice_same_as_all') }}</option>
                            <option value="mine">{{ t('c_personal.cpr_choice_mine') }}</option>
                            <option value="copy">{{ t('c_personal.cpr_choice_copy') }}</option>
                            <option value="both">{{ t('c_personal.cpr_choice_both') }}</option>
                        </select>
                    </li>
                </ul>
                <p v-if="preview.more_rows > 0" class="muted">{{ t('c_personal.cpr_more_rows', { n: preview.more_rows }) }}</p>
            </template>
            <div class="cluster">
                <Btn variant="primary" :disabled="busy !== ''" @click="confirmRestore">{{ t('c_personal.cpr_confirm') }}</Btn>
                <Btn variant="secondary" :disabled="busy !== ''" @click="preview = null">{{ t('c_personal.cpr_cancel') }}</Btn>
            </div>
        </div>

        <h4>{{ t('c_personal.cpr_key_title') }}</h4>
        <p class="muted">{{ t('c_personal.cpr_key_intro') }}</p>
        <ul v-if="mineOnly.length > 0" class="settings-list">
            <li v-for="c in mineOnly" :key="`key-${c.id}`">
                <strong>{{ t(`c_personal.rep_store_${c.store}`) }}</strong>
                <Field :id="`cpr-phrase-${c.id}`" :label="t('c_personal.cpr_phrase_label')" :hint="t('c_personal.cpr_phrase_hint')">
                    <template #control="{ id }"><input :id="id" v-model="phrase[c.id]" type="text" class="field-input" autocomplete="off" spellcheck="false"></template>
                </Field>
                <Btn variant="secondary" :disabled="busy !== '' || (phrase[c.id] || '').length < 8" @click="makeKey(c)">{{ t('c_personal.cpr_key_make') }}</Btn>
            </li>
        </ul>

        <h4>{{ t('c_personal.cpr_import_title') }}</h4>
        <p class="muted">{{ t('c_personal.cpr_import_intro') }}</p>
        <form @submit.prevent="bringCopy">
            <Field id="cpr-import-file" :label="t('c_personal.cpr_import_file')">
                <template #control="{ id }"><input :id="id" type="file" accept="application/json,.json" @change="pickFile"></template>
            </Field>
            <Field id="cpr-import-phrase" :label="t('c_personal.cpr_phrase_label')">
                <template #control="{ id }"><input :id="id" v-model="importPhrase" type="text" class="field-input" autocomplete="off" spellcheck="false"></template>
            </Field>
            <Field id="cpr-import-box" :label="t('c_personal.cpr_import_box')">
                <template #control="{ id }"><select :id="id" v-model="importLink" class="select">
                    <option v-for="b in boxes" :key="b.link_id" :value="b.link_id">{{ b.node || b.target }}</option>
                </select></template>
            </Field>
            <Btn variant="primary" type="submit" :disabled="busy !== '' || !importText || !importPhrase || !importLink">{{ t('c_personal.cpr_import_go') }}</Btn>
        </form>

        <h4>{{ t('c_personal.cpr_history_title') }}</h4>
        <p v-if="restores.length === 0" class="muted">{{ t('c_personal.cpr_history_empty') }}</p>
        <ul v-else class="settings-list">
            <li v-for="r in restores" :key="r.id">
                <strong>{{ kindText(r) }}</strong>
                <span class="muted"> · {{ t(`c_personal.rep_store_${r.store}`) }}</span>
                <span class="settings-pill">{{ statusText(r) }}</span>
                <br>
                <small class="muted">
                    {{ t('c_personal.cpr_history_who', { who: r.who || '', when: when(r.confirmed_at || r.when) }) }}
                    <template v-if="r.kind === 'restore' && r.status === 'done'"> · {{ t('c_personal.cpr_done', { add: r.counts.add, replaced: r.counts.replaced, both: r.counts.both, kept: r.counts.kept }) }}</template>
                </small>
                <p v-if="r.reason" class="muted">{{ r.reason }}</p>
            </li>
        </ul>
    </section>
</template>
