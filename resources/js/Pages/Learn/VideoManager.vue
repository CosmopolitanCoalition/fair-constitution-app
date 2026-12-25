<script setup>
/**
 * Learn/VideoManager (W-0449) - the list of every film, the upload of a film
 * and its sound and caption files, the assignment of films to surfaces for the
 * Learning Drawer, and the removal or hiding of a film.
 *
 * Reading is open to everyone: the film list shows for any viewer. A change
 * needs an operator or the agent of an organization (role R-23); can.manage
 * says which the viewer is. The controller is the real check and answers 403.
 * File writes are real. There is no demo mode here.
 *
 * Files go up in pieces (lib/videoUpload.js), so a large film never needs one
 * large request, and an upload that stops goes on from the byte it reached.
 *
 * Lane R3: the frame page head, cards and rows; labels bound to ids, role=status/alert
 * live regions, 44 px controls, strings through t().
 */
import { computed, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppShellV2 from '@/Layouts/AppShellV2.vue';
import SpaceHead from '@/Components/Frame/SpaceHead.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Icon from '@/Components/Ui/Icon.vue';
import { csrfFetch } from '@/lib/csrf';
import { sendFile, sizeText } from '@/lib/videoUpload';
import { languageName } from '@/lib/messageLanguage.js';
import { listText } from '@/lib/listText.js';

defineOptions({ layout: AppShellV2 });

const { t, locale } = useI18n();

const props = defineProps({
    surface: { type: Object, required: true },
    can: { type: Object, default: () => ({ manage: false }) },
    videos: { type: Array, default: () => [] },
    languages: { type: Array, default: () => [] },
    surfaces: { type: Array, default: () => [] },
    baseUrl: { type: String, default: null },
    libraryRoot: { type: String, default: '' },
    limits: { type: Object, default: null },
});

const surfaceTitle = computed(() => {
    const map = {};
    for (const s of props.surfaces) map[s.id] = s.title;
    return map;
});

// ── upload form ──────────────────────────────────────────────────────────────
// target is '' for a new film, or the id of a film already in the list.
const form = reactive({ target: '', title: '', subject: '', summary: '', replaceMaster: false });
const master = ref(null);
const audioTracks = ref([]);   // [{ file, name, lang }]
const captionTracks = ref([]); // [{ file, name, lang }]
const chosenSurfaces = ref([]);
const surfaceQuery = ref('');
const busy = ref(false);
const progress = ref(0);
const sending = ref(null); // { name, index, count } while a file goes up
let stopAsked = false;
const error = ref('');
const notice = ref('');

// Read the language from the filename suffix "-<English name>" (longest wins),
// mirroring the server. Empty when nothing matches; the operator picks it then.
function parseLang(filename) {
    const base = String(filename).replace(/\.[^.]+$/, '').toLowerCase();
    let best = '';
    let bestLen = -1;
    for (const l of props.languages) {
        const lower = String(l.name).toLowerCase();
        if ((base === lower || base.endsWith('-' + lower)) && l.name.length > bestLen) {
            best = l.code;
            bestLen = l.name.length;
        }
    }
    return best;
}

function onMaster(event) {
    master.value = event.target.files?.[0] ?? null;
}
function onAudio(event) {
    audioTracks.value = Array.from(event.target.files ?? []).map((file) => ({ file, name: file.name, lang: parseLang(file.name) }));
}
function onCaptions(event) {
    captionTracks.value = Array.from(event.target.files ?? []).map((file) => ({ file, name: file.name, lang: parseLang(file.name) }));
}

const filteredSurfaces = computed(() => {
    const q = surfaceQuery.value.trim().toLowerCase();
    if (!q) return props.surfaces;
    return props.surfaces.filter((s) => s.id.toLowerCase().includes(q) || String(s.title).toLowerCase().includes(q));
});

const hasFiles = computed(() => !!master.value || audioTracks.value.length > 0 || captionTracks.value.length > 0);
const canSubmit = computed(() => props.can.manage && !busy.value && hasFiles.value
    && (form.target !== '' || form.title.trim().length > 0));

// The limits line under the form heading.
const limitsLine = computed(() => {
    if (!props.limits) return '';
    const text = (n) => (n === null || n === undefined ? t('c_personal.vmg_no_limit', 'no fixed limit') : sizeText(n));
    return t('c_personal.vmg_limits', {
        master: text(props.limits.max_bytes?.master),
        captions: text(props.limits.max_bytes?.captions),
        piece: sizeText(props.limits.chunk_bytes),
    });
});

// The sentence for a refusal. `reason` is the short word the box or the sender gives.
function errorText(err) {
    const texts = {
        forbidden: t('c_personal.vmg_err_forbidden', 'You cannot change films on this box.'),
        busy: t('c_personal.vmg_err_busy', 'Too many requests. Wait a minute and try again.'),
        network: t('c_personal.vmg_err_network', 'The connection dropped. Pick the same file again and the upload goes on from where it stopped.'),
        stopped: t('c_personal.vmg_err_stopped', 'The upload was stopped.'),
        closed: t('c_personal.vmg_err_closed', 'This upload was closed. Start it again.'),
        broken: t('c_personal.vmg_err_broken', 'The file did not arrive whole. Send it again.'),
        wrong_type: t('c_personal.vmg_err_wrong_type', 'This file is not the right kind. A film is an MP4 file, a sound file is an M4A file and a caption file is a WebVTT file.'),
        too_big: t('c_personal.vmg_err_too_big', 'This file is larger than the limit for its kind.'),
        no_room: t('c_personal.vmg_err_no_room', 'The box does not have enough free space for this file.'),
        master_exists: t('c_personal.vmg_err_master_exists', 'This film is already on the box. Tick the box to replace it, or use another title.'),
        no_film: t('c_personal.vmg_err_no_film', 'Upload the film first. Then add sound and captions.'),
        no_language: t('c_personal.vmg_err_no_language', 'Choose the language of each sound and caption file.'),
        bad_name: t('c_personal.vmg_err_bad_name', 'Give the film a title with letters or digits.'),
        long_name: t('c_personal.vmg_err_long_name', 'This title is too long. Use a shorter title.'),
        empty: t('c_personal.vmg_err_empty', 'This file is empty.'),
        disk: t('c_personal.vmg_err_disk', 'The box could not write the file. Check the film folder and its free space.'),
        not_ready: t('c_personal.vmg_err_not_ready', 'This box needs its database update before it can take uploads.'),
    };
    return texts[err?.reason] || err?.message || t('c_front.video_manager.error_generic', 'The upload could not be saved. Please retry.');
}

function resetForm() {
    form.target = ''; form.title = ''; form.subject = ''; form.summary = ''; form.replaceMaster = false;
    master.value = null; audioTracks.value = []; captionTracks.value = []; chosenSurfaces.value = [];
}

function stopUpload() {
    stopAsked = true;
}

// Send the film first, then each sound file, then each caption file. The film
// must be on the box before its tracks, so the files go one after another.
async function submit() {
    if (!canSubmit.value) return;
    busy.value = true; error.value = ''; notice.value = ''; progress.value = 0; stopAsked = false;

    const jobs = [];
    if (master.value) jobs.push({ file: master.value, kind: 'master', lang: '' });
    for (const a of audioTracks.value) jobs.push({ file: a.file, kind: 'audio', lang: a.lang });
    for (const c of captionTracks.value) jobs.push({ file: c.file, kind: 'captions', lang: c.lang });

    let videoId = form.target || null;
    const isNew = !videoId;
    const surfaces = [...chosenSurfaces.value];

    try {
        for (let i = 0; i < jobs.length; i += 1) {
            const job = jobs[i];
            sending.value = { name: job.file.name, index: i + 1, count: jobs.length };
            progress.value = 0;
            const film = videoId
                ? { video_id: videoId }
                : { title: form.title.trim(), subject: form.subject.trim(), summary: form.summary.trim() };
            const done = await sendFile({
                file: job.file,
                start: { ...film, kind: job.kind, lang: job.lang || '', replace: job.kind === 'master' && form.replaceMaster },
                fetcher: (url, options) => csrfFetch(url, options, t),
                onProgress: (received, total) => { progress.value = total ? Math.round((received * 100) / total) : 0; },
                isStopped: () => stopAsked,
            });
            videoId = done.video_id;
        }

        resetForm();
        notice.value = t('c_personal.vmg_done', 'The files are in the library.');
        if (isNew && surfaces.length) {
            router.post('/videos/manage/assign', { video_id: videoId, surfaces, clear: 0 }, { preserveScroll: true });
        } else {
            router.reload({ preserveScroll: true });
        }
    } catch (err) {
        error.value = errorText(err);
        // Files that finished before the failure are in the library already.
        router.reload({ preserveScroll: true });
    } finally {
        busy.value = false;
        sending.value = null;
        progress.value = 0;
    }
}

// ── assign editor (one film at a time) ───────────────────────────────────────
const assigningId = ref(null);
const assignSurfaces = ref([]);
const assignQuery = ref('');
const assignBusy = ref(false);
const assignError = ref('');

function openAssign(video) {
    assigningId.value = video.id;
    assignSurfaces.value = [...(video.assigned || [])];
    assignQuery.value = '';
    assignError.value = '';
}
function cancelAssign() {
    assigningId.value = null;
}
const assignFiltered = computed(() => {
    const q = assignQuery.value.trim().toLowerCase();
    if (!q) return props.surfaces;
    return props.surfaces.filter((s) => s.id.toLowerCase().includes(q) || String(s.title).toLowerCase().includes(q));
});

function saveAssign(videoId, clear) {
    if (assignBusy.value) return;
    router.post('/videos/manage/assign', {
        video_id: videoId,
        surfaces: clear ? [] : assignSurfaces.value,
        clear: clear ? 1 : 0,
    }, {
        preserveScroll: true,
        onStart: () => { assignBusy.value = true; assignError.value = ''; },
        onFinish: () => { assignBusy.value = false; },
        onError: (errors) => { assignError.value = Object.values(errors)[0] || t('c_front.video_manager.error_generic', 'The upload could not be saved. Please retry.'); },
        onSuccess: () => { assigningId.value = null; notice.value = t('c_front.video_manager.notice_assigned', 'Assignments saved.'); },
    });
}

// ── remove and hide (one film at a time) ─────────────────────────────────────
const removingId = ref(null); // the film whose "remove?" question is open
const filmBusy = ref(false);
const filmError = ref({});    // video id -> sentence

function filmPost(url, data, videoId, done) {
    if (filmBusy.value) return;
    router.post(url, data, {
        preserveScroll: true,
        onStart: () => { filmBusy.value = true; filmError.value = {}; notice.value = ''; },
        onFinish: () => { filmBusy.value = false; },
        onError: (errors) => { filmError.value = { [videoId]: Object.values(errors)[0] || t('c_personal.vmg_err_change', 'The change could not be saved. Try again.') }; },
        onSuccess: done,
    });
}
function removeFilm(video) {
    filmPost('/videos/manage/remove', { video_id: video.id }, video.id, () => {
        removingId.value = null;
        notice.value = t('c_personal.vmg_removed', 'The film was removed.');
    });
}
function toggleHidden(video) {
    filmPost('/videos/manage/hide', { video_id: video.id, hidden: video.hidden ? 0 : 1 }, video.id, () => {
        notice.value = t('c_personal.vmg_saved', 'Saved.');
    });
}
</script>

<template>
    <div class="frame-page">
        <SpaceHead space="organizations" :title="t('c_front.video_manager.page_title', 'Manage videos')" :intro="t('c_orgspace_gov.vm_intro', 'Add films with their sound and caption files, and choose the pages that offer each film to learners.')" />

        <p v-if="!can.manage" role="status" class="og-note og-note--info">
            <Icon name="info" size="sm" /><span>{{ t('c_personal.vmg_preview', 'You can read this page. Only an operator or the agent of an organization can add, assign, hide or remove films.') }}</span>
        </p>
        <p v-if="notice" role="status" class="og-note og-note--ok"><Icon name="check" size="sm" /><span>{{ notice }}</span></p>

        <!-- Upload form (people who can manage films) -->
        <FrameCard v-if="can.manage" :title="t('c_front.video_manager.upload_h', 'Upload a film')">
            <form class="og-form" :aria-busy="busy" @submit.prevent="submit">
                <p class="og-muted">{{ t('c_personal.vmg_real_files', 'Uploads write real files to the film library on this box.') }}</p>
                <p class="og-muted">{{ t('c_front.video_manager.library_root', { path: libraryRoot }) }}</p>
                <p v-if="limitsLine" class="og-muted">{{ limitsLine }}</p>

                <label for="vm-target">{{ t('c_personal.vmg_target_label', 'Add files to') }}</label>
                <select id="vm-target" v-model="form.target" class="select">
                    <option value="">{{ t('c_personal.vmg_target_new', 'A new film') }}</option>
                    <option v-for="v in videos" :key="v.id" :value="v.id">{{ v.title_key ? t(v.title_key, v.title) : v.title }}</option>
                </select>

                <template v-if="form.target === ''">
                    <label for="vm-title">{{ t('c_front.video_manager.title_label', 'Title') }}</label>
                    <input id="vm-title" v-model="form.title" class="input" maxlength="160" required />

                    <label for="vm-subject">{{ t('c_front.video_manager.subject_label', 'Subject folder (optional)') }}</label>
                    <input id="vm-subject" v-model="form.subject" class="input" maxlength="160" aria-describedby="vm-subject-hint" />
                    <p id="vm-subject-hint" class="og-muted">{{ t('c_front.video_manager.subject_hint', 'Defaults to the title. Letters, digits, spaces and hyphens only. This is the on-disk folder name.') }}</p>

                    <label for="vm-summary">{{ t('c_front.video_manager.summary_label', 'Summary (optional)') }}</label>
                    <textarea id="vm-summary" v-model="form.summary" class="input" maxlength="2000" rows="2"></textarea>
                </template>

                <label for="vm-master">{{ t('c_front.video_manager.master_label', 'Master film (.mp4, silent)') }}</label>
                <input id="vm-master" class="input" type="file" accept="video/mp4" aria-describedby="vm-master-hint" @change="onMaster" />
                <p id="vm-master-hint" class="og-muted">{{ t('c_front.video_manager.master_hint', 'Required when this subject has no master yet.') }}</p>

                <label class="og-check">
                    <input v-model="form.replaceMaster" type="checkbox" />
                    <span>{{ t('c_front.video_manager.replace_master_label', 'Replace the existing master') }}</span>
                </label>

                <label for="vm-audio">{{ t('c_front.video_manager.audio_label', 'Audio tracks (.m4a)') }}</label>
                <input id="vm-audio" class="input" type="file" accept=".m4a,audio/mp4" multiple aria-describedby="vm-audio-hint" @change="onAudio" />
                <p id="vm-audio-hint" class="og-muted">{{ t('c_front.video_manager.audio_hint', 'One file per language. The language is read from the filename, or set it below.') }}</p>
                <ul v-if="audioTracks.length" class="frame-list">
                    <li v-for="(track, i) in audioTracks" :key="'a' + i" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ track.name }}</span></span>
                        <span class="frame-row-end">
                            <select v-model="track.lang" class="select" :aria-label="t('c_front.video_manager.file_language_label', { file: track.name })">
                                <option value="">{{ t('c_front.video_manager.select_language', 'Select a language') }}</option>
                                <option v-for="l in languages" :key="l.code" :value="l.code">{{ languageName(l.code, locale, l.name) }}</option>
                            </select>
                        </span>
                    </li>
                </ul>

                <label for="vm-captions">{{ t('c_front.video_manager.captions_label', 'Caption tracks (.vtt)') }}</label>
                <input id="vm-captions" class="input" type="file" accept=".vtt,text/vtt" multiple aria-describedby="vm-captions-hint" @change="onCaptions" />
                <p id="vm-captions-hint" class="og-muted">{{ t('c_front.video_manager.captions_hint', 'One file per language. The language is read from the filename, or set it below.') }}</p>
                <ul v-if="captionTracks.length" class="frame-list">
                    <li v-for="(track, i) in captionTracks" :key="'c' + i" class="frame-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ track.name }}</span></span>
                        <span class="frame-row-end">
                            <select v-model="track.lang" class="select" :aria-label="t('c_front.video_manager.file_language_label', { file: track.name })">
                                <option value="">{{ t('c_front.video_manager.select_language', 'Select a language') }}</option>
                                <option v-for="l in languages" :key="l.code" :value="l.code">{{ languageName(l.code, locale, l.name) }}</option>
                            </select>
                        </span>
                    </li>
                </ul>

                <fieldset v-if="form.target === ''" class="og-fieldset">
                    <legend>{{ t('c_orgspace_gov.vm_pages_label', 'Pages that offer this film (optional)') }}</legend>
                    <label for="vm-surface-search">{{ t('c_orgspace_gov.vm_pages_search', 'Search pages') }}</label>
                    <input id="vm-surface-search" v-model="surfaceQuery" class="input" type="search" :placeholder="t('c_orgspace_gov.vm_pages_placeholder', 'Type part of a page name')" />
                    <div class="og-checklist">
                        <label v-for="s in filteredSurfaces" :key="s.id" class="og-check">
                            <input v-model="chosenSurfaces" type="checkbox" :value="s.id" />
                            <span>{{ s.title }}</span>
                        </label>
                        <p v-if="!filteredSurfaces.length" class="og-muted">{{ t('c_orgspace_gov.vm_no_pages_match', 'No pages match your search.') }}</p>
                    </div>
                </fieldset>

                <div><button type="submit" class="btn btn--primary" :disabled="!canSubmit">{{ t('c_front.video_manager.submit', 'Upload film') }}</button></div>

                <div v-if="busy" class="og-progress">
                    <p role="status" class="og-muted">{{ sending ? t('c_personal.vmg_sending', sending) : t('c_front.video_manager.uploading', 'Uploading film…') }}</p>
                    <div role="progressbar" :aria-valuenow="progress" aria-valuemin="0" aria-valuemax="100" :aria-label="t('c_front.video_manager.upload_progress', 'Upload progress')" class="frame-bar">
                        <span :style="{ inlineSize: progress + '%' }"></span>
                    </div>
                    <p class="og-muted">{{ t('c_front.video_manager.progress_line', { done: progress }) }}</p>
                    <div><button type="button" class="btn btn--ghost" @click="stopUpload">{{ t('c_personal.vmg_stop', 'Stop the upload') }}</button></div>
                </div>
                <p v-if="error" class="og-err" role="alert">{{ error }}</p>
            </form>
        </FrameCard>

        <!-- Film list (everyone) -->
        <FrameCard :title="t('c_front.video_manager.films_h', 'Films in the library')">
            <EmptyState v-if="!videos.length" icon="play" :title="t('c_front.video_manager.no_films', 'No films in the library yet.')" :body="can.manage ? t('c_orgspace_gov.vm_none_body', 'Upload the first film with the form above.') : ''" />
            <ul v-else class="frame-list">
                <li v-for="v in videos" :key="v.id" class="og-film">
                    <div class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ v.title_key ? t(v.title_key, v.title) : v.title }}</span>
                            <span class="frame-row-s">{{ t('c_front.video_manager.tracks_line', { audio: v.audio, captions: v.captions, count: v.captions }) }} · {{ v.source === 'upload' ? t('c_front.video_manager.source_upload', 'Upload') : t('c_orgspace_gov.vm_source_library', 'Came with the library') }}</span>
                            <span class="frame-row-s">
                                <template v-if="v.assigned && v.assigned.length">{{ t('c_orgspace_gov.vm_offered_on', 'Offered on:') }} {{ listText(v.assigned.map((sid) => surfaceTitle[sid] || sid)) }}</template>
                                <template v-else>{{ t('c_orgspace_gov.vm_offered_none', 'Not offered on any page yet.') }}</template>
                            </span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="v.available ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="v.available ? 'check' : 'clock'" size="sm" />{{ v.available ? t('c_front.video_manager.available_yes', 'On this server') : t('c_front.video_manager.available_no', 'Not on this server yet') }}</span>
                            <span v-if="v.hidden" class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_personal.vmg_hidden_badge', 'Hidden') }}</span>
                        </span>
                    </div>

                    <div v-if="can.manage" class="og-actions">
                        <button v-if="assigningId !== v.id" type="button" class="btn btn--ghost btn--sm" @click="openAssign(v)">{{ t('c_orgspace_gov.vm_choose_pages', 'Choose pages') }}</button>
                        <button type="button" class="btn btn--ghost btn--sm" :disabled="filmBusy" @click="toggleHidden(v)">{{ v.hidden ? t('c_personal.vmg_show', 'Show in the library') : t('c_personal.vmg_hide', 'Hide from the library') }}</button>
                        <button v-if="v.removable && removingId !== v.id" type="button" class="btn btn--ghost btn--sm" :disabled="filmBusy" @click="removingId = v.id">{{ t('c_personal.vmg_remove', 'Remove film') }}</button>
                    </div>
                    <p v-if="can.manage && !v.removable" class="og-muted">{{ t('c_personal.vmg_library_film', 'This film came with the library. It can be hidden. It cannot be removed.') }}</p>

                    <div v-if="can.manage && assigningId === v.id" class="og-inset" :aria-busy="assignBusy">
                        <h3>{{ t('c_orgspace_gov.vm_choose_pages_for', { title: v.title_key ? t(v.title_key, v.title) : v.title }) }}</h3>
                        <label :for="'vm-assign-search-' + v.id">{{ t('c_orgspace_gov.vm_pages_search', 'Search pages') }}</label>
                        <input :id="'vm-assign-search-' + v.id" v-model="assignQuery" class="input" type="search" :placeholder="t('c_orgspace_gov.vm_pages_placeholder', 'Type part of a page name')" />
                        <div class="og-checklist">
                            <label v-for="s in assignFiltered" :key="s.id" class="og-check">
                                <input v-model="assignSurfaces" type="checkbox" :value="s.id" />
                                <span>{{ s.title }}</span>
                            </label>
                            <p v-if="!assignFiltered.length" class="og-muted">{{ t('c_orgspace_gov.vm_no_pages_match', 'No pages match your search.') }}</p>
                        </div>
                        <div class="og-actions">
                            <button type="button" class="btn btn--primary btn--sm" :disabled="assignBusy" @click="saveAssign(v.id, false)">{{ t('c_front.video_manager.assign_save', 'Save assignments') }}</button>
                            <button type="button" class="btn btn--ghost btn--sm" :disabled="assignBusy" @click="saveAssign(v.id, true)">{{ t('c_front.video_manager.assign_clear', 'Clear all assignments') }}</button>
                            <button type="button" class="btn btn--ghost btn--sm" :disabled="assignBusy" @click="cancelAssign">{{ t('c_front.video_manager.assign_cancel', 'Cancel') }}</button>
                        </div>
                        <p v-if="assignBusy" class="og-muted" role="status">{{ t('c_front.video_manager.assigning', 'Saving assignments…') }}</p>
                        <p v-if="assignError" class="og-err" role="alert">{{ assignError }}</p>
                    </div>

                    <div v-if="can.manage && removingId === v.id" class="og-inset" role="group" :aria-label="t('c_personal.vmg_remove', 'Remove film')">
                        <p class="og-text">{{ t('c_personal.vmg_remove_ask', 'Remove this film and its files from the box? This cannot be undone.') }}</p>
                        <div class="og-actions">
                            <button type="button" class="btn btn--primary btn--sm" :disabled="filmBusy" @click="removeFilm(v)">{{ t('c_personal.vmg_remove_yes', 'Yes, remove it') }}</button>
                            <button type="button" class="btn btn--ghost btn--sm" :disabled="filmBusy" @click="removingId = null">{{ t('c_personal.vmg_remove_no', 'Keep it') }}</button>
                        </div>
                    </div>
                    <p v-if="filmError[v.id]" class="og-err" role="alert">{{ filmError[v.id] }}</p>
                </li>
            </ul>
        </FrameCard>
    </div>
</template>

<style scoped>
.og-text { margin: 0; overflow-wrap: anywhere; }
.og-muted { margin: 0; color: var(--gov-fg-muted); font-size: var(--text-sm); overflow-wrap: anywhere; }
.og-err { margin: 0; color: var(--status-danger-fg, var(--gov-fg)); font-weight: 600; }
.og-note { display: flex; align-items: flex-start; gap: var(--space-2); margin: 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius-lg); border: 1px solid var(--gov-border-strong); overflow-wrap: anywhere; }
.og-note--ok { border-color: var(--status-success); background: color-mix(in oklch, var(--status-success) 14%, var(--gov-surface)); color: var(--status-success-fg, var(--gov-fg)); }
.og-note--info { border-color: var(--status-info); background: color-mix(in oklch, var(--status-info) 12%, var(--gov-surface)); color: var(--status-info-fg, var(--gov-fg)); }
.og-form { display: grid; gap: var(--space-2); max-inline-size: 46rem; }
.og-form .input, .og-form .select, .og-inset .input { min-block-size: var(--frame-target, 2.75rem); inline-size: 100%; min-inline-size: 0; box-sizing: border-box; }
.frame-row-end .select { inline-size: auto; max-inline-size: 100%; min-block-size: var(--frame-target, 2.75rem); }
.og-check { display: flex; gap: var(--space-2); align-items: center; min-block-size: var(--frame-target, 2.75rem); overflow-wrap: anywhere; }
.og-check input { inline-size: 1.25rem; block-size: 1.25rem; flex: none; }
.og-fieldset { border: 1px solid var(--gov-border); border-radius: var(--radius-lg); padding: var(--space-3); margin: 0; min-inline-size: 0; display: grid; gap: var(--space-2); }
.og-fieldset legend { font-weight: 600; padding-inline: var(--space-1); }
.og-checklist { display: grid; gap: var(--space-1); max-block-size: 16rem; overflow: auto; }
.og-progress { display: grid; gap: var(--space-1); }
.og-film { border-block-start: 1px solid var(--gov-border); padding-block: var(--space-2); }
.og-film:first-child { border-block-start: 0; }
.og-film > .frame-row { border-block-start: 0; }
.og-actions { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block-start: var(--space-1); }
.og-inset { margin-block-start: var(--space-2); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface-2, var(--gov-surface)); display: grid; gap: var(--space-2); min-inline-size: 0; }
.og-inset h3 { margin: 0; font-size: var(--text-base); overflow-wrap: anywhere; }
.btn { min-block-size: var(--frame-target, 2.75rem); }
.btn:focus-visible, .og-check input:focus-visible { outline: var(--focus-ring-width, 3px) solid var(--gov-focus); outline-offset: 2px; }
.frame-chip { white-space: normal; }
</style>
