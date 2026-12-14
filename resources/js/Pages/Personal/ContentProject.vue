<script setup>
/**
 * Lane media-worker (W-0634, W-0633). One content project: its items and its jobs.
 *
 * Items are recordings, masters, cuts, caption files and translated caption files. Each is a
 * file in the media folder of the owner. A recording is added by upload, or by choosing a file
 * that is already in the owner's media library. The media worker makes a master from a
 * recording, step by step. Each job shows its steps, its time so far and its time left.
 * A job can be stopped and started again. It goes on from its last step.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { MWK_OPEN, mwkDuration } from '@/lib/mediaWorker';
// Lane raw-recording (W-0635): the products of each raw recording.
import RawRecordingPanel from '@/Components/Media/RawRecordingPanel.vue';
// Lane text-translation (W-0637): translation of caption files and transcripts of the project.
import TranslatePanel from '@/Components/Media/TranslatePanel.vue';
// Lane deck-factory (W-0646): pitch decks of the project.
import DeckPanel from '@/Components/Media/DeckPanel.vue';

const props = defineProps({ project: Object, kinds: Array });
const { t } = useI18n();
const p = ref({ ...props.project });
const busy = ref(false), error = ref(''), notice = ref('');
const newName = ref(props.project?.name || '');
const lib = ref(null); // { entries, dir, has_folder } while the library chooser is open
const fileInput = ref(null);
let timer = null;

const base = computed(() => `/workspace/content/${p.value.id}`);
// Lane raw-recording (W-0635): transcript, takes, audio and thumbnail are the products of a raw recording.
const ITEM_KINDS = ['recording', 'master', 'cut', 'captions', 'translated_captions', 'transcript', 'takes', 'audio', 'thumbnail'];
const groups = computed(() => ITEM_KINDS.map(kind => ({ kind, items: (p.value.items || []).filter(i => i.kind === kind) })).filter(g => g.items.length));
const openJobs = computed(() => (p.value.jobs || []).some(j => MWK_OPEN.includes(j.state)));
const hasMaster = computed(() => (props.kinds || []).some(k => k.kind === 'master'));
const dur = s => mwkDuration(t, s);
const size = b => (b === null || b === undefined ? '' : b >= 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);
const libraryUp = computed(() => {
    const dir = lib.value?.dir || '';
    return dir === '' ? null : dir.split('/').slice(0, -1).join('/');
});

async function send(path, method = 'POST', body = null, done = '') {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const isForm = body instanceof FormData;
        const r = await csrfFetch(path, {
            method, headers: isForm ? { Accept: 'application/json' } : { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: body === null ? null : (isForm ? body : JSON.stringify(body)),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.project) p.value = j.project; else await reload();
        if (done) notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

async function reload() {
    try {
        const r = await fetch(`${base.value}/data`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) p.value = (await r.json()).project;
    } catch { /* the next read tries again */ }
}

const rename = () => send(base.value, 'PATCH', { name: newName.value }, t('c_personal.mwk_saved'));
const archive = archived => send(`${base.value}/archive`, 'POST', { archived }, archived ? t('c_personal.mwk_archived_done') : t('c_personal.mwk_back_done'));
const removeItem = i => send(`${base.value}/items/${i.id}`, 'DELETE', null, t('c_personal.mwk_item_removed'));
const makeMaster = i => send(`${base.value}/jobs`, 'POST', { kind: 'master', input: { item_id: i.id } }, t('c_personal.mwk_job_queued'));
const jobAction = (j, action) => send(`/workspace/content/jobs/${j.id}/${action}`, 'POST', null, t(`c_personal.mwk_job_${action}_done`));

async function upload() {
    const file = fileInput.value?.files?.[0];
    if (!file) { error.value = t('c_personal.mwk_choose_file'); return; }
    const form = new FormData();
    form.append('file', file);
    const j = await send(`${base.value}/items/upload`, 'POST', form, t('c_personal.mwk_item_added'));
    if (j && fileInput.value) fileInput.value.value = '';
}

async function browse(dir = '') {
    error.value = '';
    try {
        const r = await fetch(`${base.value}/library?dir=${encodeURIComponent(dir)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        lib.value = j;
    } catch (e) { error.value = e.message; }
}

async function choose(entry) {
    if (entry.folder) { browse(entry.choice); return; }
    const j = await send(`${base.value}/items/library`, 'POST', { choice: entry.choice }, t('c_personal.mwk_item_added'));
    if (j) lib.value = null;
}

// The page reads the project again every few seconds while a job is not finished.
onMounted(() => { timer = setInterval(() => { if (openJobs.value) reload(); }, 5000); });
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <PageScaffold :title="p.name">
        <template #intro>{{ t('c_personal.mwk_project_intro') }}</template>
        <p><Link href="/workspace/content">{{ t('c_personal.mwk_back_to_list') }}</Link></p>
        <!-- Lane cuts-formats (W-0636): the cut page of the project. -->
        <p><Link :href="`${base}/cuts`">{{ t('c_personal.cut_open_page') }}</Link></p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!p.has_folder" role="status" class="settings-notice">{{ p.owner_kind === 'person' ? t('c_personal.mwk_no_folder_person') : t('c_personal.mwk_no_folder_org') }}</p>
        <p v-if="!p.worker_on" role="status" class="settings-notice">{{ t('c_personal.mwk_worker_off') }}</p>
        <p v-if="!p.can_manage" class="muted">{{ t('c_personal.mwk_read_only_note') }}</p>

        <section class="app-setting-card" aria-labelledby="mwk-about">
            <h3 id="mwk-about">{{ t('c_personal.mwk_about_title') }}</h3>
            <p>{{ t('c_personal.mwk_owned_by', { name: p.organization ? (p.organization.name || t('c_personal.mwk_owner_org')) : t('c_personal.mwk_owner_me') }) }}</p>
            <p class="muted">{{ t('c_personal.mwk_folder_is', { folder: p.folder }) }}</p>
            <p v-if="p.status === 'archived'"><span class="settings-pill">{{ t('c_personal.mwk_is_archived') }}</span></p>
            <form v-if="p.can_manage" class="cluster" @submit.prevent="rename">
                <Field :label="t('c_personal.mwk_name')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="newName" class="field-input" type="text" maxlength="160" autocomplete="off" required :aria-describedby="describedBy">
                    </template>
                </Field>
                <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.mwk_rename') }}</Btn>
                <Btn v-if="p.status === 'active'" variant="ghost" :disabled="busy" @click="archive(true)">{{ t('c_personal.mwk_archive') }}</Btn>
                <Btn v-else variant="ghost" :disabled="busy" @click="archive(false)">{{ t('c_personal.mwk_unarchive') }}</Btn>
            </form>
        </section>

        <section v-if="p.can_manage && p.has_folder" class="app-setting-card" aria-labelledby="mwk-add">
            <h3 id="mwk-add">{{ t('c_personal.mwk_add_title') }}</h3>
            <div class="stack">
                <Field :label="t('c_personal.mwk_upload')" :hint="t('c_personal.mwk_upload_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" ref="fileInput" class="field-input" type="file" accept="audio/*,video/*" :aria-describedby="describedBy">
                    </template>
                </Field>
                <div class="cluster">
                    <Btn variant="primary" :disabled="busy" @click="upload">{{ t('c_personal.mwk_upload_go') }}</Btn>
                    <Btn variant="secondary" :disabled="busy" @click="browse('')">{{ t('c_personal.mwk_from_library') }}</Btn>
                </div>
                <div v-if="lib" class="stack">
                    <p class="muted">{{ lib.dir ? t('c_personal.mwk_in_folder', { folder: lib.dir }) : t('c_personal.mwk_in_library') }}</p>
                    <div class="cluster">
                        <Btn v-if="libraryUp !== null" variant="ghost" @click="browse(libraryUp)">{{ t('c_personal.mwk_up') }}</Btn>
                        <Btn variant="ghost" @click="lib = null">{{ t('c_personal.mwk_close') }}</Btn>
                    </div>
                    <p v-if="!lib.entries.length" class="muted">{{ t('c_personal.mwk_library_empty') }}</p>
                    <ul v-else>
                        <li v-for="e in lib.entries" :key="e.choice">
                            <Btn variant="ghost" size="sm" :disabled="busy" @click="choose(e)">{{ e.folder ? t('c_personal.mwk_open_folder', { name: e.name }) : t('c_personal.mwk_add_file', { name: e.name }) }}</Btn>
                            <span v-if="!e.folder" class="muted"> {{ size(e.bytes) }}</span>
                        </li>
                    </ul>
                </div>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="mwk-items">
            <h3 id="mwk-items">{{ t('c_personal.mwk_items_title') }}</h3>
            <p v-if="!groups.length" class="muted">{{ t('c_personal.mwk_no_items') }}</p>
            <div v-for="g in groups" :key="g.kind">
                <h4>{{ t(`c_personal.mwk_item_${g.kind}`) }}</h4>
                <ul>
                    <li v-for="i in g.items" :key="i.id">
                        <strong>{{ i.name }}</strong>
                        <span v-if="i.lang" class="settings-pill">{{ i.lang }}</span>
                        <span class="muted"> {{ size(i.bytes) }}</span>
                        <span class="muted"> {{ i.path }}</span>
                        <div v-if="p.can_manage" class="cluster">
                            <Btn v-if="hasMaster && i.kind === 'recording' && p.status === 'active'" variant="secondary" size="sm" :disabled="busy" @click="makeMaster(i)">{{ t('c_personal.mwk_make_master') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="busy" @click="removeItem(i)">{{ t('c_personal.mwk_remove_item') }}</Btn>
                        </div>
                    </li>
                </ul>
            </div>
            <p class="muted">{{ t('c_personal.mwk_remove_note') }}</p>
        </section>

        <!-- Lane raw-recording (W-0635): prepare a recording and read its products. -->
        <RawRecordingPanel :project="p" @changed="j => { p = j }" />
        <!-- Lane text-translation (W-0637): caption files, transcripts and their translations. -->
        <TranslatePanel :project-id="p.id" :active="p.status === 'active'" :refresh="(p.jobs || []).filter(j => j.state === 'done').length" @queued="reload" />
        <!-- Lane deck-factory (W-0646): pitch decks built from a concept, the editor, the present view and the PDF export. -->
        <DeckPanel :project-id="p.id" :active="p.status === 'active'" @changed="reload" />

        <section class="app-setting-card" aria-labelledby="mwk-pjobs">
            <h3 id="mwk-pjobs">{{ t('c_personal.mwk_jobs_title') }}</h3>
            <p v-if="!(p.jobs || []).length" class="muted">{{ t('c_personal.mwk_no_jobs') }}</p>
            <ul v-else>
                <li v-for="j in p.jobs" :key="j.id">
                    <strong>{{ j.label }}</strong>
                    <span class="settings-pill">{{ t(`c_personal.mwk_state_${j.state}`) }}</span>
                    <span> {{ t('c_personal.mwk_steps', { done: j.progress.steps_done, total: j.progress.steps_total }) }}</span>
                    <span v-if="j.progress.elapsed_seconds !== null"> · {{ t('c_personal.mwk_elapsed', { time: dur(j.progress.elapsed_seconds) }) }}</span>
                    <span v-if="['queued', 'running', 'paused'].includes(j.state)"> · {{ j.progress.left_seconds === null ? t('c_personal.mwk_left_unknown') : t('c_personal.mwk_left', { time: dur(j.progress.left_seconds) }) }}</span>
                    <progress :value="j.progress.steps_done" :max="j.progress.steps_total" :aria-label="t('c_personal.mwk_steps', { done: j.progress.steps_done, total: j.progress.steps_total })" />
                    <p v-if="j.error" class="settings-notice settings-notice--error">{{ j.error }}</p>
                    <div v-if="p.can_manage" class="cluster">
                        <Btn v-if="['queued', 'running'].includes(j.state)" variant="secondary" size="sm" :disabled="busy" @click="jobAction(j, 'pause')">{{ t('c_personal.mwk_job_pause') }}</Btn>
                        <Btn v-if="['paused', 'failed'].includes(j.state)" variant="secondary" size="sm" :disabled="busy" @click="jobAction(j, 'resume')">{{ t('c_personal.mwk_job_resume') }}</Btn>
                        <Btn v-if="['queued', 'running', 'paused', 'failed'].includes(j.state)" variant="ghost" size="sm" :disabled="busy" @click="jobAction(j, 'cancel')">{{ t('c_personal.mwk_job_cancel') }}</Btn>
                    </div>
                </li>
            </ul>
        </section>
    </PageScaffold>
</template>
