<script setup>
/**
 * W-1034 and W-1047: bring a WordPress site (kind "wordpress") or a LifterLMS course (kind
 * "lifterlms") in as drafts. The person chooses the export file and the media folder. Only the
 * files of the folder the export names go up, twenty at a time. The import runs on the box and
 * this card shows its progress and then the report: each page with what was mapped and what was
 * not. Nothing is published: the owner publishes later in the editor.
 */
import { ref, computed, onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfHeaders } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ owner: Object, kind: { type: String, default: 'wordpress' }, withSlug: Boolean });
const { t } = useI18n();
const exportFile = ref(null), folder = ref([]), slug = ref('');
const busy = ref(false), error = ref(''), step = ref(''), sent = ref(0), toSend = ref(0), view = ref(null);
let timer = null;
const uid = `imp-${props.kind}-${props.owner.type}-${props.owner.id}`;
const accept = computed(() => (props.kind === 'lifterlms' ? '.json,application/json' : '.xml,text/xml,application/xml'));

function pickExport(e) { exportFile.value = e.target.files?.[0] || null; }
function pickFolder(e) { folder.value = Array.from(e.target.files || []); }

async function post(url, body) {
    const r = await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', ...csrfHeaders() }, body });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}

/** The files of the folder the export names. A path ends with the name the export gives. */
function needed(needs) {
    const want = new Set(needs.map((n) => n.toLowerCase()));
    return folder.value.filter((f) => {
        const rel = (f.webkitRelativePath || f.name).toLowerCase();
        const parts = rel.split('/');
        for (let i = 0; i < parts.length; i++) if (want.has(parts.slice(i).join('/'))) return true;
        return false;
    });
}

async function start() {
    if (!exportFile.value) { error.value = t('c_personal.imp_need_file'); return; }
    busy.value = true; error.value = ''; view.value = null;
    try {
        step.value = t('c_personal.imp_step_reading');
        const fd = new FormData();
        fd.append('kind', props.kind); fd.append('owner_type', props.owner.type); fd.append('owner_id', props.owner.id);
        if (slug.value) fd.append('slug', slug.value);
        fd.append('file', exportFile.value);
        const begun = await post('/settings/sites/imports', fd);
        const files = needed(begun.needs || []);
        toSend.value = files.length; sent.value = 0;
        step.value = t('c_personal.imp_step_media');
        for (let i = 0; i < files.length; i += 20) {
            const part = new FormData();
            for (const f of files.slice(i, i + 20)) { part.append('files[]', f); part.append('paths[]', f.webkitRelativePath || f.name); }
            await post(`/settings/sites/imports/${begun.id}/media`, part);
            sent.value = Math.min(files.length, i + 20);
        }
        step.value = t('c_personal.imp_step_running');
        view.value = await post(`/settings/sites/imports/${begun.id}/run`, new FormData());
        poll(begun.id);
    } catch (e) { error.value = e.message; busy.value = false; }
}

function poll(id) {
    clearTimeout(timer);
    if (!view.value || ['done', 'failed'].includes(view.value.state)) { busy.value = false; return; }
    timer = setTimeout(async () => {
        const r = await fetch(`/settings/sites/imports/${id}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (r.ok) view.value = await r.json();
        poll(id);
    }, 2000);
}
onBeforeUnmount(() => clearTimeout(timer));

const items = computed(() => view.value?.report?.items || []);
/* W-1048: the events of the export: each went into a calendar of the owner, or was left out with a reason. */
const events = computed(() => view.value?.report?.events || []);
const mappedText = (m) => Object.entries(m || {}).map(([k, n]) => `${n} ${k}`).join(', ') || t('c_personal.imp_nothing');
</script>

<template>
    <form class="me-form" @submit.prevent="start">
        <h3>{{ kind === 'lifterlms' ? t('c_personal.imp_title_course') : t('c_personal.imp_title_wp') }}</h3>
        <p class="muted">{{ kind === 'lifterlms' ? t('c_personal.imp_intro_course') : t('c_personal.imp_intro_wp') }}</p>
        <Field :id="`${uid}-file`" :label="kind === 'lifterlms' ? t('c_personal.imp_f_course_file') : t('c_personal.imp_f_export')">
            <template #control="{ id }"><input :id="id" class="field-input" type="file" :accept="accept" @change="pickExport"></template>
        </Field>
        <Field :id="`${uid}-folder`" :label="t('c_personal.imp_f_folder')" :hint="t('c_personal.imp_folder_hint')">
            <template #control="{ id, describedBy }"><input :id="id" class="field-input" type="file" webkitdirectory multiple :aria-describedby="describedBy" @change="pickFolder"></template>
        </Field>
        <Field v-if="withSlug" :id="`${uid}-slug`" :label="t('c_personal.sit_f_slug')" :hint="t('c_personal.sit_slug_hint')">
            <template #control="{ id, describedBy }"><input :id="id" v-model="slug" class="field-input" type="text" maxlength="40" pattern="[a-z0-9][a-z0-9-]{1,38}[a-z0-9]" autocomplete="off" spellcheck="false" :aria-describedby="describedBy"></template>
        </Field>
        <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.imp_start') }}</Btn></div>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="busy" role="status">{{ step }}<span v-if="toSend"> {{ t('c_personal.imp_sent', { sent, total: toSend }) }}</span><span v-if="view && view.total"> {{ t('c_personal.imp_progress', { done: view.done, total: view.total }) }}</span></p>
        <template v-if="view && view.state === 'done'">
            <p role="status">{{ t('c_personal.imp_done') }}</p>
            <table class="imp-report">
                <caption>{{ t('c_personal.imp_report') }}</caption>
                <thead><tr><th scope="col">{{ t('c_personal.imp_col_item') }}</th><th scope="col">{{ t('c_personal.imp_col_new') }}</th><th scope="col">{{ t('c_personal.imp_col_mapped') }}</th><th scope="col">{{ t('c_personal.imp_col_not_mapped') }}</th></tr></thead>
                <tbody>
                    <tr v-for="it in items" :key="`${it.type}-${it.id}`">
                        <td>{{ it.title }}</td>
                        <td>{{ it.new || '' }}</td>
                        <td>{{ mappedText(it.mapped) }}</td>
                        <td><span v-if="!(it.not_mapped || []).length">{{ t('c_personal.imp_nothing') }}</span><ul v-else><li v-for="n in it.not_mapped" :key="n">{{ n }}</li></ul></td>
                    </tr>
                </tbody>
            </table>
            <table v-if="events.length > 0" class="imp-report">
                <caption>{{ t('c_personal.sit5_imp_events') }}</caption>
                <thead><tr><th scope="col">{{ t('c_personal.imp_col_item') }}</th><th scope="col">{{ t('c_personal.sit5_imp_events_result') }}</th></tr></thead>
                <tbody>
                    <tr v-for="(e, i) in events" :key="i">
                        <td>{{ e.title }}</td>
                        <td>{{ e.to === 'calendar' ? t('c_personal.sit5_imp_event_kept') : e.why }}</td>
                    </tr>
                </tbody>
            </table>
        </template>
        <p v-if="view && view.state === 'failed'" role="alert" class="field-error">{{ view.message }}</p>
    </form>
</template>

<style scoped>
.imp-report { width: 100%; border-collapse: collapse; font-size: var(--gov-fs-sm, 0.875rem); }
.imp-report th, .imp-report td { text-align: start; vertical-align: top; padding: 0.25rem 0.5rem; border-bottom: 1px solid var(--gov-border, #ddd); }
.imp-report ul { margin: 0; padding-inline-start: 1rem; }
</style>
