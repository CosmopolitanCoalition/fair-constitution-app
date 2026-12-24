<script setup>
/**
 * Lane media-worker (W-0634, W-0633). One content project: its items and its jobs.
 *
 * Items are recordings, masters, cuts, caption files and translated caption files. Each is a
 * file in the media folder of the owner. A recording is added by upload, or by choosing a file
 * that is already in the owner's media library. The media worker makes a master from a
 * recording, step by step. Each job shows its steps, its time so far and its time left.
 * A job can be stopped and started again. It goes on from its last step.
 *
 * Two zones: the items and the work on them (the thing), and the project's controls (about,
 * name, archive, add a recording). One column on a narrow screen.
 */
import { sizeIn } from '@/lib/fileSize.js';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { csrfFetch } from '@/lib/csrf';
import { MWK_OPEN } from '@/lib/mediaWorker';
import { languageName } from '@/lib/messageLanguage.js';
import ContentJobList from '@/Components/Media/ContentJobList.vue';
// Lane raw-recording (W-0635): the products of each raw recording.
import RawRecordingPanel from '@/Components/Media/RawRecordingPanel.vue';
// Lane text-translation (W-0637): translation of caption files and transcripts of the project.
import TranslatePanel from '@/Components/Media/TranslatePanel.vue';
// Lane project-files: a large recording in pieces with progress, and the files of the items in the page.
import ProjectChunkUpload from '@/Components/Media/ProjectChunkUpload.vue';
import ProjectItemPlayer from '@/Components/Media/ProjectItemPlayer.vue';
// Lane deck-factory (W-0646): pitch decks of the project.
import DeckPanel from '@/Components/Media/DeckPanel.vue';

const props = defineProps({ project: Object, kinds: Array });
const { t, locale } = useI18n();
const p = ref({ ...props.project });
const busy = ref(false), error = ref(''), notice = ref('');
const newName = ref(props.project?.name || '');
const lib = ref(null); // { entries, dir, has_folder } while the library chooser is open
let timer = null;

const base = computed(() => `/workspace/content/${p.value.id}`);
// Lane raw-recording (W-0635): transcript, takes, audio and thumbnail are the products of a raw recording.
const ITEM_KINDS = ['recording', 'master', 'cut', 'captions', 'translated_captions', 'transcript', 'takes', 'audio', 'thumbnail'];
const groups = computed(() => ITEM_KINDS.map(kind => ({ kind, items: (p.value.items || []).filter(i => i.kind === kind) })).filter(g => g.items.length));
const openJobs = computed(() => (p.value.jobs || []).some(j => MWK_OPEN.includes(j.state)));
const hasMaster = computed(() => (props.kinds || []).some(k => k.kind === 'master'));
const size = b => (b === null || b === undefined ? '' : b >= 1048576 ? sizeIn((b / 1048576).toFixed(1), 'MB') : sizeIn(Math.max(1, Math.round(b / 1024)), 'KB'));
const itemFacts = i => [size(i.bytes), i.lang ? languageName(i.lang, locale.value) : ''].filter(Boolean).join(' · ');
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
    <MePage :title="p.name">
        <template #intro>{{ t('c_personal.mwk_project_intro') }}</template>
        <template #actions>
            <!-- Lane cuts-formats (W-0636): the cut page of the project. -->
            <Link :href="`${base}/cuts`" class="btn btn--primary btn--sm"><Icon name="film" size="sm" />{{ t('c_me_content.cuts_open') }}</Link>
            <Link href="/workspace/content" class="btn btn--ghost btn--sm"><Icon name="arrow-left" size="sm" />{{ t('c_personal.mwk_back_to_list') }}</Link>
        </template>

        <p v-if="notice" role="status" class="settings-notice"><Icon name="check" size="sm" /> {{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
        <p v-if="!p.has_folder" role="status" class="frame-notice"><Icon name="folder" size="sm" />{{ p.owner_kind === 'person' ? t('c_personal.mwk_no_folder_person') : t('c_personal.mwk_no_folder_org') }}</p>
        <p v-if="!p.worker_on" role="status" class="frame-notice"><Icon name="power" size="sm" />{{ t('c_personal.mwk_worker_off') }}</p>

        <div class="mc-zones">
            <div class="mc-zone-main">
                <section class="frame-card" aria-labelledby="mwk-items">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="folder" size="sm" /></span><h2 id="mwk-items">{{ t('c_personal.mwk_items_title') }}</h2></div>
                    <EmptyState v-if="!groups.length" icon="mic" :title="t('c_me_content.items_none_title')" :body="t('c_personal.mwk_no_items')">
                        <a v-if="p.can_manage && p.has_folder" href="#mwk-add" class="btn btn--ghost btn--sm"><Icon name="plus" size="sm" />{{ t('c_personal.mwk_add_title') }}</a>
                    </EmptyState>
                    <div v-for="g in groups" :key="g.kind" class="mc-group">
                        <h3>{{ t(`c_personal.mwk_item_${g.kind}`) }}</h3>
                        <ul class="frame-list">
                            <li v-for="i in g.items" :key="i.id" class="frame-row mc-item">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ i.name }}</span>
                                    <span v-if="itemFacts(i)" class="frame-row-s">{{ itemFacts(i) }}</span>
                                    <span class="frame-row-s mc-path">{{ i.path }}</span>
                                </span>
                                <span v-if="p.can_manage" class="frame-row-end">
                                    <Btn v-if="hasMaster && i.kind === 'recording' && p.status === 'active'" variant="secondary" size="sm" :disabled="busy" @click="makeMaster(i)">{{ t('c_personal.mwk_make_master') }}</Btn>
                                    <Btn variant="ghost" size="sm" :disabled="busy" @click="removeItem(i)">{{ t('c_personal.mwk_remove_item') }}</Btn>
                                </span>
                                <!-- Lane project-files: the picture, or the player with the caption tracks. -->
                                <div class="mc-wide"><ProjectItemPlayer :project-id="p.id" :item="i" :items="p.items || []" /></div>
                            </li>
                        </ul>
                    </div>
                    <p v-if="groups.length" class="frame-row-s">{{ t('c_personal.mwk_remove_note') }}</p>
                </section>

                <section class="frame-card" aria-labelledby="mwk-pjobs">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="refresh-cw" size="sm" /></span><h2 id="mwk-pjobs">{{ t('c_personal.mwk_jobs_title') }}</h2></div>
                    <EmptyState v-if="!(p.jobs || []).length" icon="refresh-cw" :title="t('c_personal.mwk_no_jobs')" :body="t('c_me_content.jobs_none_body')" />
                    <ContentJobList v-else :jobs="p.jobs" :can-manage="!!p.can_manage" :busy="busy" @action="jobAction" />
                </section>

                <!-- Lane raw-recording (W-0635): prepare a recording and read its products. -->
                <RawRecordingPanel :project="p" @changed="j => { p = j }" />
                <!-- Lane text-translation (W-0637): caption files, transcripts and their translations. -->
                <TranslatePanel :project-id="p.id" :active="p.status === 'active'" :refresh="(p.jobs || []).filter(j => j.state === 'done').length" @queued="reload" />
                <!-- Lane deck-factory (W-0646): pitch decks built from a concept, the editor, the present view and the PDF export. -->
                <DeckPanel :project-id="p.id" :active="p.status === 'active'" @changed="reload" />
            </div>

            <aside class="mc-zone-side" :aria-label="t('c_me_content.project_controls')">
                <section class="frame-card" aria-labelledby="mwk-about">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="info" size="sm" /></span><h2 id="mwk-about">{{ t('c_personal.mwk_about_title') }}</h2></div>
                    <ul class="frame-list">
                        <li class="frame-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ t('c_personal.mwk_owned_by', { name: p.organization ? (p.organization.name || t('c_personal.mwk_owner_org')) : t('c_personal.mwk_owner_me') }) }}</span>
                                <span class="frame-row-s">{{ t('c_personal.mwk_folder_is', { folder: p.folder }) }}</span>
                            </span>
                        </li>
                        <li class="frame-row">
                            <span class="frame-row-end mc-chips">
                                <span v-if="p.status === 'archived'" class="frame-chip frame-chip--muted"><Icon name="box" size="sm" />{{ t('c_personal.mwk_is_archived') }}</span>
                                <span v-else class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me_content.project_current') }}</span>
                                <span v-if="!p.can_manage" class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_personal.mwk_read_only') }}</span>
                            </span>
                        </li>
                    </ul>
                    <p v-if="!p.can_manage" class="frame-row-s">{{ t('c_personal.mwk_read_only_note') }}</p>
                    <form v-if="p.can_manage" class="me-form" @submit.prevent="rename">
                        <Field :label="t('c_personal.mwk_name')">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="newName" class="field-input" type="text" maxlength="160" autocomplete="off" required :aria-describedby="describedBy">
                            </template>
                        </Field>
                        <div class="me-seg">
                            <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.mwk_rename') }}</Btn>
                            <Btn v-if="p.status === 'active'" variant="ghost" :disabled="busy" @click="archive(true)">{{ t('c_personal.mwk_archive') }}</Btn>
                            <Btn v-else variant="ghost" :disabled="busy" @click="archive(false)">{{ t('c_personal.mwk_unarchive') }}</Btn>
                        </div>
                    </form>
                </section>

                <section v-if="p.can_manage && p.has_folder" id="mwk-add" class="frame-card" aria-labelledby="mwk-add-h" tabindex="-1">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="mwk-add-h">{{ t('c_personal.mwk_add_title') }}</h2></div>
                    <!-- Lane project-files: the recording goes in pieces, so a large file works too. -->
                    <ProjectChunkUpload :project-id="p.id" @changed="j => { p = j }" />
                    <div class="frame-card-foot">
                        <Btn variant="secondary" :disabled="busy" @click="browse('')"><Icon name="folder" size="sm" />{{ t('c_personal.mwk_from_library') }}</Btn>
                    </div>
                    <div v-if="lib" class="mc-chooser">
                        <p class="frame-row-s">{{ lib.dir ? t('c_personal.mwk_in_folder', { folder: lib.dir }) : t('c_personal.mwk_in_library') }}</p>
                        <div class="me-seg">
                            <Btn v-if="libraryUp !== null" variant="ghost" size="sm" @click="browse(libraryUp)"><Icon name="arrow-up" size="sm" />{{ t('c_personal.mwk_up') }}</Btn>
                            <Btn variant="ghost" size="sm" @click="lib = null"><Icon name="x" size="sm" />{{ t('c_personal.mwk_close') }}</Btn>
                        </div>
                        <p v-if="!lib.entries.length" class="frame-row-s">{{ t('c_personal.mwk_library_empty') }}</p>
                        <ul v-else class="frame-list">
                            <li v-for="e in lib.entries" :key="e.choice" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t"><Icon :name="e.folder ? 'folder' : 'film'" size="sm" /> {{ e.name }}</span>
                                    <span v-if="!e.folder" class="frame-row-s">{{ size(e.bytes) }}</span>
                                </span>
                                <span class="frame-row-end">
                                    <Btn variant="ghost" size="sm" :disabled="busy" :aria-label="e.folder ? t('c_personal.mwk_open_folder', { name: e.name }) : t('c_personal.mwk_add_file', { name: e.name })" @click="choose(e)">{{ e.folder ? t('c_me_content.open') : t('c_me_content.add') }}</Btn>
                                </span>
                            </li>
                        </ul>
                    </div>
                </section>
            </aside>
        </div>
    </MePage>
</template>

<style scoped>
/* Two zones: the thing and its controls. They wrap to one column when the screen is narrow. */
.mc-zones { display: flex; flex-wrap: wrap; gap: var(--space-4); align-items: flex-start; }
.mc-zone-main { flex: 3 1 min(100%, 32rem); min-inline-size: 0; display: grid; gap: var(--space-4); }
.mc-zone-side { flex: 1 1 min(100%, 18rem); min-inline-size: 0; display: grid; gap: var(--space-4); }
.mc-group + .mc-group { margin-block-start: var(--space-3); }
.mc-group h3 { margin: 0 0 var(--space-1); font-size: var(--text-base); }
.mc-item { flex-wrap: wrap; }
.mc-wide { flex-basis: 100%; min-inline-size: 0; }
.mc-wide:empty { display: none; }
.mc-path { overflow-wrap: anywhere; }
.mc-chips { justify-content: flex-start; }
.mc-chooser { display: grid; gap: var(--space-2); margin-block-start: var(--space-3); }
</style>
