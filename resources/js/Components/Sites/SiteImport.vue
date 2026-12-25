<script setup>
/**
 * W-1034 and W-1047: bring a WordPress site (kind "wordpress") or a LifterLMS course (kind
 * "lifterlms") in as drafts. The person chooses the export file and the media folder. Only the
 * files of the folder the export names go up, twenty at a time. The import runs on the box and
 * this card shows its progress and then the report: each page with what was mapped and what was
 * not. Nothing is published: the owner publishes later in the editor.
 */
import { ref, computed, onBeforeUnmount, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfHeaders } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import DataTable from '@/Components/Ui/DataTable.vue';
import Field from '@/Components/Ui/Field.vue';
import SiteMoveProgress from '@/Components/Sites/SiteMoveProgress.vue';
import { listText } from '@/lib/listText.js';

const props = defineProps({ owner: Object, kind: { type: String, default: 'wordpress' }, withSlug: Boolean, last: { type: Object, default: null } });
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
    busy.value = true; error.value = ''; view.value = null; more.value = { items: [], media_not_mapped: [], events: [] };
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
    if (!view.value || ['done', 'failed'].includes(view.value.state) || view.value.stopped) { busy.value = false; return; }
    timer = setTimeout(async () => {
        // A dropped connection ends nothing: the next read tries again.
        const r = await fetch(`/settings/sites/imports/${id}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).catch(() => null);
        if (r?.ok) view.value = await r.json();
        poll(id);
    }, 2000);
}
onBeforeUnmount(() => clearTimeout(timer));
/* W-1037: a large import takes a while. The person can leave the page: its progress, its stop or its report is here again. */
onMounted(async () => {
    if (!props.last) return;
    const r = await fetch(`/settings/sites/imports/${props.last.id}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).catch(() => null);
    if (!r?.ok || busy.value) return;
    view.value = await r.json();
    busy.value = true; step.value = t('c_personal.imp_step_running');
    poll(props.last.id);
});
const halted = computed(() => view.value && (view.value.state === 'failed' || (view.value.stopped && view.value.state !== 'done')));

/* W-1037: a long report comes one part at a time. */
const more = ref({ items: [], media_not_mapped: [], events: [] }), moreBusy = ref(false);
const lines = (list) => [...(view.value?.report?.[list] || []), ...more.value[list]];
const total = (list) => view.value?.report?.totals?.[list] ?? lines(list).length;
async function moreLines(list) {
    moreBusy.value = true; error.value = '';
    try {
        const r = await fetch(`/settings/sites/imports/${view.value.id}/lines?${new URLSearchParams({ list, from: lines(list).length })}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        more.value = { ...more.value, [list]: [...more.value[list], ...j.rows] };
    } catch (e) { error.value = e.message; } finally { moreBusy.value = false; }
}
/* A stopped import goes on from its next item. The files it needs are on the box already. */
async function goOn() {
    busy.value = true; error.value = ''; step.value = t('c_personal.imp_step_running'); toSend.value = 0;
    try { view.value = await post(`/settings/sites/imports/${view.value.id}/run`, new FormData()); poll(view.value.id); } catch (e) { error.value = e.message; busy.value = false; }
}

const mappedText = (m) => listText(Object.entries(m || {}).map(([k, n]) => `${n} ${k}`)) || t('c_personal.imp_nothing');
/** The report as rows of the shared table: one row for each page, lesson or other item. */
const rows = computed(() => lines('items').map((it) => ({
    key: `${it.type}-${it.id}`,
    title: it.title,
    new: it.new || '',
    mapped: mappedText(it.mapped),
    not_mapped: it.not_mapped || [],
})));
/* W-1048: the events of the export: each went into a calendar of the owner, or was left out with a reason. */
const eventRows = computed(() => lines('events').map((e, i) => ({
    key: i,
    title: e.title,
    result: e.to === 'calendar' ? t('c_personal.sit5_imp_event_kept') : e.why,
})));
const eventColumns = computed(() => [
    { key: 'title', label: t('c_personal.imp_col_item') },
    { key: 'result', label: t('c_personal.sit5_imp_events_result') },
]);
const columns = computed(() => [
    { key: 'title', label: t('c_personal.imp_col_item') },
    { key: 'new', label: t('c_personal.imp_col_new') },
    { key: 'mapped', label: t('c_personal.imp_col_mapped') },
    { key: 'not_mapped', label: t('c_personal.imp_col_not_mapped'), sortValue: (row) => row.not_mapped.length },
]);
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
            <template #control="{ id, describedBy }"><input :id="id" v-model="slug" class="field-input" type="text" maxlength="40" pattern="[a-z0-9][a-z0-9\-]{1,38}[a-z0-9]" autocomplete="off" spellcheck="false" :aria-describedby="describedBy"></template>
        </Field>
        <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.imp_start') }}</Btn></div>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="busy" role="status">{{ step }}<span v-if="toSend"> {{ t('c_personal.imp_sent', { sent, total: toSend }) }}</span><span v-if="view && view.total"> {{ t('c_personal.imp_progress', { done: view.done, total: view.total }) }}</span></p>
        <SiteMoveProgress v-if="busy && view && view.total" :label="step" :done="view.done" :total="view.total" />
        <template v-if="view && view.state === 'done'">
            <p role="status">{{ t('c_personal.imp_done') }}</p>
            <h4>{{ t('c_personal.imp_report') }}</h4>
            <DataTable :columns="columns" :rows="rows" row-key="key" :caption="t('c_personal.imp_report')">
                <template #cell-not_mapped="{ row }">
                    <span v-if="!row.not_mapped.length">{{ t('c_personal.imp_nothing') }}</span>
                    <ul v-else class="imp-list"><li v-for="n in row.not_mapped" :key="n">{{ n }}</li></ul>
                </template>
            </DataTable>
            <div v-if="total('items') > rows.length"><Btn variant="ghost" :disabled="moreBusy" @click="moreLines('items')">{{ t('c_zo_sites.big_more_of', { shown: rows.length, total: total('items') }) }}</Btn></div>
            <template v-if="lines('media_not_mapped').length > 0">
                <h4>{{ t('c_zo_sites.big_media_left') }}</h4>
                <ul class="imp-list"><li v-for="(m, i) in lines('media_not_mapped')" :key="i">{{ t('c_zo_sites.mv_left_line', { name: m.name, why: m.why }) }}</li></ul>
                <div v-if="total('media_not_mapped') > lines('media_not_mapped').length"><Btn variant="ghost" :disabled="moreBusy" @click="moreLines('media_not_mapped')">{{ t('c_zo_sites.big_more_of', { shown: lines('media_not_mapped').length, total: total('media_not_mapped') }) }}</Btn></div>
            </template>
            <template v-if="eventRows.length > 0">
                <h4>{{ t('c_personal.sit5_imp_events') }}</h4>
                <DataTable :columns="eventColumns" :rows="eventRows" row-key="key" :caption="t('c_personal.sit5_imp_events')" />
                <div v-if="total('events') > eventRows.length"><Btn variant="ghost" :disabled="moreBusy" @click="moreLines('events')">{{ t('c_zo_sites.big_more_of', { shown: eventRows.length, total: total('events') }) }}</Btn></div>
            </template>
        </template>
        <p v-if="halted && !busy" role="alert" class="field-error">{{ view.message || t('c_zo_sites.mv_stopped') }}</p>
        <div v-if="halted && !busy"><Btn variant="secondary" :disabled="busy" @click="goOn">{{ t('c_zo_sites.mv_go_on') }}</Btn></div>
    </form>
</template>

<style scoped>
.imp-list { margin: 0; padding-inline-start: 1rem; }
</style>
