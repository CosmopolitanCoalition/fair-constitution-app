<script setup>
/**
 * Lane text-translation (W-0637). Translation on the page of one content project.
 *
 * Add a caption file (.srt, .vtt) or a transcript (.txt). Choose a language and start a
 * translation: the media worker does it batch by batch with the model connection of the owner.
 * A translation is marked machine translated until the owner reads it and marks it reviewed.
 * The glossary of the owner is checked after the translation. Lines that lack a required
 * translation are counted here and shown on the translation page. They are never changed for you.
 */
import { onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { languageName } from '@/lib/messageLanguage.js';

// refresh: the count of finished jobs of the project. A new finished job reads the list again.
const props = defineProps({ projectId: { type: String, required: true }, active: { type: Boolean, default: true }, refresh: { type: Number, default: 0 } });
const emit = defineEmits(['queued']);
const { t, locale } = useI18n();
const st = ref(null); // { sources, translations, can_manage, has_model, owner_kind }
const busy = ref(false), error = ref(''), notice = ref('');
const fileInput = ref(null);
const fileLang = ref('');
const form = ref({ item_id: '', to: '', from: '' });
const base = () => `/workspace/content/${props.projectId}`;

async function load() {
    try {
        const r = await fetch(`${base()}/translations`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        st.value = j;
        if (!form.value.item_id && j.sources?.length) form.value.item_id = j.sources[0].id;
    } catch (e) { error.value = e.message; }
}

async function send(path, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const isForm = body instanceof FormData;
        const r = await csrfFetch(path, {
            method: 'POST', headers: isForm ? { Accept: 'application/json' } : { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: isForm ? body : JSON.stringify(body),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.sources) st.value = j;
        notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

async function upload() {
    const file = fileInput.value?.files?.[0];
    if (!file) { error.value = t('c_personal.ttr_choose_file'); return; }
    const data = new FormData();
    data.append('file', file);
    if (fileLang.value) data.append('lang', fileLang.value);
    const j = await send(`${base()}/captions/upload`, data, t('c_personal.ttr_file_added'));
    if (j && fileInput.value) fileInput.value.value = '';
    if (j && !form.value.item_id && j.sources?.length) form.value.item_id = j.sources[0].id;
}

async function translate() {
    const j = await send(`${base()}/translations`, { item_id: form.value.item_id, to: form.value.to, from: form.value.from || null }, t('c_personal.ttr_queued'));
    if (j) emit('queued', j.job_id);
}

onMounted(load);
watch(() => props.refresh, load);
defineExpose({ load });
</script>

<template>
    <section class="frame-card" aria-labelledby="ttr-title">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="languages" size="sm" /></span><h2 id="ttr-title">{{ t('c_personal.ttr_title') }}</h2></div>
        <p class="muted">{{ t('c_personal.ttr_intro') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <template v-if="st">
            <p v-if="st.can_manage && !st.has_model" role="status" class="settings-notice">{{ st.owner_kind === 'organization' ? t('c_personal.ttr_no_model_org') : t('c_personal.ttr_no_model') }}</p>

            <div v-if="st.can_manage && active" class="stack">
                <h3>{{ t('c_personal.ttr_add_title') }}</h3>
                <Field :label="t('c_personal.ttr_file')" :hint="t('c_personal.ttr_file_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" ref="fileInput" type="file" accept=".srt,.vtt,.txt,text/plain,text/vtt" :aria-describedby="describedBy">
                    </template>
                </Field>
                <Field :label="t('c_personal.ttr_file_lang')" :hint="t('c_personal.ttr_lang_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="fileLang" class="field-input" type="text" maxlength="16" autocomplete="off" :aria-describedby="describedBy">
                    </template>
                </Field>
                <div class="cluster"><Btn variant="secondary" :disabled="busy" @click="upload">{{ t('c_personal.ttr_upload') }}</Btn></div>
            </div>

            <div v-if="st.can_manage && active && st.sources.length" class="stack">
                <h3>{{ t('c_personal.ttr_start_title') }}</h3>
                <Field :label="t('c_personal.ttr_source')">
                    <template #control="{ id, describedBy }">
                        <select :id="id" v-model="form.item_id" class="field-input" :aria-describedby="describedBy">
                            <option v-for="s in st.sources" :key="s.id" :value="s.id">{{ s.lang ? `${s.name} (${languageName(s.lang, locale)})` : s.name }}</option>
                        </select>
                    </template>
                </Field>
                <Field :label="t('c_personal.ttr_to')" :hint="t('c_personal.ttr_lang_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="form.to" class="field-input" type="text" maxlength="16" autocomplete="off" required :aria-describedby="describedBy">
                    </template>
                </Field>
                <Field :label="t('c_personal.ttr_from')" :hint="t('c_personal.ttr_from_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="form.from" class="field-input" type="text" maxlength="16" autocomplete="off" :aria-describedby="describedBy">
                    </template>
                </Field>
                <div class="cluster">
                    <Btn variant="primary" :disabled="busy || !st.has_model || !form.item_id || !form.to" @click="translate">{{ t('c_personal.ttr_start') }}</Btn>
                    <Link href="/workspace/content/glossary">{{ t('c_personal.ttr_glossary_link') }}</Link>
                </div>
            </div>

            <h3>{{ t('c_personal.ttr_list_title') }}</h3>
            <p v-if="!st.translations.length" class="muted">{{ t('c_personal.ttr_none') }}</p>
            <ul v-else>
                <li v-for="tr in st.translations" :key="tr.id">
                    <Link :href="`${base()}/translations/${tr.id}`">{{ tr.name }}</Link>
                    <span v-if="tr.lang" class="frame-chip"><Icon name="languages" size="sm" />{{ languageName(tr.lang, locale) }}</span>
                    <span class="settings-pill">{{ tr.review === 'reviewed' ? t('c_personal.ttr_reviewed') : t('c_personal.ttr_machine') }}</span>
                    <span v-if="tr.flags" class="muted"> {{ t('c_personal.ttr_flag_count', { n: tr.flags }) }}</span>
                </li>
            </ul>
        </template>
    </section>
</template>
