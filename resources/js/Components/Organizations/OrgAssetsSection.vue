<script setup>
/**
 * What one organization owns: calendars, task lists, notes, files and media libraries.
 * A person who belongs to the organization sees the lists and opens a file. An officer adds and removes.
 * Anybody else sees one line that says members see this.
 */
import { onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import { csrfFetch } from '@/lib/csrf';
import { parseTs } from '@/lib/workspaceApi';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ organizationId: { type: String, required: true } });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const base = `/organizations/${props.organizationId}/assets`;
const view = ref(null), loaded = ref(false), closed = ref(false), busy = ref(false), error = ref(''), notice = ref('');
const form = reactive({ calendar: '', task_list: '', media_library: '', note_title: '', note_body: '' });
const item = reactive({}); // one small form for each calendar, task list and media library, by its id
const picked = ref(null), fileInput = ref(null);

const slot = id => (item[id] ??= { title: '', starts_at: '', ends_at: '', due_at: '', location: '', file: null });
const json = (method, data) => ({ method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
const upload = fields => {
    const body = new FormData();
    Object.entries(fields).forEach(([k, v]) => { if (v !== null && v !== '') body.append(k, v); });
    return { method: 'POST', headers: { Accept: 'application/json' }, body };
};

async function call(path, options, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(base + path, options);
        const j = await r.json().catch(() => ({}));
        if (!r.ok && path === '' && options.method === 'GET') { closed.value = true; return false; }
        if (!r.ok) throw new Error(r.status === 413 ? t('c_personal.oas_too_large', { mb: view.value?.max_mb || 25 }) : (j.message || t('c_personal.failed')));
        // One small form for each calendar, task list and media library, made before the page draws them.
        [...(j.calendars || []), ...(j.task_lists || []), ...(j.media_libraries || [])].forEach(row => slot(row.id));
        view.value = j;
        if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; loaded.value = true; }
}

async function addNamed(kind) {
    if (await call('', json('POST', { kind, name: form[kind] }), t('c_personal.oas_added'))) form[kind] = '';
}
async function addNote() {
    if (await call('', json('POST', { kind: 'note', title: form.note_title, body: form.note_body }), t('c_personal.oas_added'))) { form.note_title = ''; form.note_body = ''; }
}
async function addFile() {
    if (!picked.value) return;
    if (await call('', upload({ kind: 'file', file: picked.value }), t('c_personal.oas_added'))) {
        picked.value = null;
        if (fileInput.value) fileInput.value.value = '';
    }
}
const iso = v => (v ? new Date(v).toISOString() : null);
async function addEvent(c) {
    const f = slot(c.id);
    if (await call(`/calendar/${c.id}/items`, json('POST', { title: f.title, starts_at: iso(f.starts_at), ends_at: iso(f.ends_at), location: f.location }), t('c_personal.oas_added'))) {
        Object.assign(f, { title: '', starts_at: '', ends_at: '', location: '' });
    }
}
async function addTask(l) {
    const f = slot(l.id);
    if (await call(`/task_list/${l.id}/items`, json('POST', { title: f.title, due_at: iso(f.due_at) }), t('c_personal.oas_added'))) Object.assign(f, { title: '', due_at: '' });
}
async function addMedia(l, e) {
    const f = slot(l.id);
    if (!f.file) return;
    if (await call(`/media_library/${l.id}/items`, upload({ file: f.file }), t('c_personal.oas_added'))) { f.file = null; e.target.reset(); }
}
function remove(kind, row, name) {
    if (window.confirm(t('c_personal.oas_remove_sure', { name }))) call(`/${kind}/${row.id}`, json('DELETE'), t('c_personal.oas_removed'));
}
const when = v => (v ? localeFmt.dateTime(parseTs(v), { dateStyle: 'medium', timeStyle: 'short' }) : '');
const accept = list => (list || []).map(x => '.' + x).join(',');
onMounted(() => call('', { method: 'GET', headers: { Accept: 'application/json' } }));
</script>

<template>
    <FrameCard :title="t('c_personal.oas_title')">
        <p v-if="!loaded" class="muted">{{ t('c_personal.oas_loading') }}</p>
        <p v-else-if="closed || !view" class="muted">{{ t('c_personal.oas_members_only') }}</p>
        <div v-else>
            <p class="muted">{{ view.can_manage ? t('c_personal.oas_note_officer') : t('c_personal.oas_note_member') }}</p>
            <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
            <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

            <h4>{{ t('c_personal.oas_calendars') }}</h4>
            <ul class="settings-list">
                <li v-for="c in view.calendars" :key="c.id">
                    <div class="cluster org-split">
                        <strong>{{ c.name }}</strong>
                        <button v-if="view.can_manage" type="button" class="btn btn--ghost" :disabled="busy" @click="remove('calendar', c, c.name)">{{ t('c_personal.oas_remove') }}</button>
                    </div>
                    <ul>
                        <li v-for="e in c.items" :key="e.id" class="cluster org-split">
                            <span>{{ e.title }} <span class="muted">· {{ when(e.starts_at) }}<template v-if="e.location"> · {{ e.location }}</template></span></span>
                            <button v-if="view.can_manage" type="button" class="btn btn--ghost" :disabled="busy" @click="remove('event', e, e.title)">{{ t('c_personal.oas_remove') }}</button>
                        </li>
                        <li v-if="!c.items.length" class="muted">{{ t('c_personal.oas_no_events') }}</li>
                    </ul>
                    <form v-if="view.can_manage" class="cluster" @submit.prevent="addEvent(c)">
                        <label>{{ t('c_personal.oas_event_title') }} <input v-model="slot(c.id).title" required maxlength="200"></label>
                        <label>{{ t('c_personal.oas_starts') }} <input v-model="slot(c.id).starts_at" type="datetime-local" required></label>
                        <label>{{ t('c_personal.oas_ends') }} <input v-model="slot(c.id).ends_at" type="datetime-local" required></label>
                        <label>{{ t('c_personal.oas_location') }} <input v-model="slot(c.id).location" maxlength="200"></label>
                        <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.oas_add_event') }}</button>
                    </form>
                </li>
                <li v-if="!view.calendars.length" class="muted">{{ t('c_personal.oas_none') }}</li>
            </ul>
            <form v-if="view.can_manage" class="cluster" @submit.prevent="addNamed('calendar')">
                <label>{{ t('c_personal.oas_new_calendar') }} <input v-model="form.calendar" required maxlength="80"></label>
                <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.oas_add') }}</button>
            </form>

            <h4>{{ t('c_personal.oas_task_lists') }}</h4>
            <ul class="settings-list">
                <li v-for="l in view.task_lists" :key="l.id">
                    <div class="cluster org-split">
                        <strong>{{ l.name }}</strong>
                        <button v-if="view.can_manage" type="button" class="btn btn--ghost" :disabled="busy" @click="remove('task_list', l, l.name)">{{ t('c_personal.oas_remove') }}</button>
                    </div>
                    <ul>
                        <li v-for="k in l.items" :key="k.id" class="cluster org-split">
                            <span>{{ k.title }}<span v-if="k.due_at" class="muted"> · {{ t('c_personal.oas_due_on', { when: when(k.due_at) }) }}</span></span>
                            <button v-if="view.can_manage" type="button" class="btn btn--ghost" :disabled="busy" @click="remove('task', k, k.title)">{{ t('c_personal.oas_remove') }}</button>
                        </li>
                        <li v-if="!l.items.length" class="muted">{{ t('c_personal.oas_no_tasks') }}</li>
                    </ul>
                    <form v-if="view.can_manage" class="cluster" @submit.prevent="addTask(l)">
                        <label>{{ t('c_personal.oas_task_title') }} <input v-model="slot(l.id).title" required maxlength="240"></label>
                        <label>{{ t('c_personal.oas_due') }} <input v-model="slot(l.id).due_at" type="datetime-local"></label>
                        <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.oas_add_task') }}</button>
                    </form>
                </li>
                <li v-if="!view.task_lists.length" class="muted">{{ t('c_personal.oas_none') }}</li>
            </ul>
            <form v-if="view.can_manage" class="cluster" @submit.prevent="addNamed('task_list')">
                <label>{{ t('c_personal.oas_new_list') }} <input v-model="form.task_list" required maxlength="120"></label>
                <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.oas_add') }}</button>
            </form>

            <h4>{{ t('c_personal.oas_notes') }}</h4>
            <ul class="settings-list">
                <li v-for="n in view.notes" :key="n.id">
                    <div class="cluster org-split">
                        <strong>{{ n.title || t('c_personal.oas_untitled') }}</strong>
                        <button v-if="view.can_manage" type="button" class="btn btn--ghost" :disabled="busy" @click="remove('note', n, n.title || t('c_personal.oas_untitled'))">{{ t('c_personal.oas_remove') }}</button>
                    </div>
                    <p class="org-pre">{{ n.body }}</p>
                </li>
                <li v-if="!view.notes.length" class="muted">{{ t('c_personal.oas_none') }}</li>
            </ul>
            <form v-if="view.can_manage" @submit.prevent="addNote">
                <label>{{ t('c_personal.oas_note_title') }} <input v-model="form.note_title" maxlength="200"></label>
                <label>{{ t('c_personal.oas_note_body') }} <textarea v-model="form.note_body" required maxlength="20000" rows="3"></textarea></label>
                <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.oas_add_note') }}</button>
            </form>

            <h4>{{ t('c_personal.oas_files') }}</h4>
            <ul class="settings-list">
                <li v-for="f in view.files" :key="f.id" class="cluster org-split">
                    <a :href="f.url" :download="f.name" :aria-label="t('c_personal.oas_download', { name: f.name })">{{ f.name }}</a>
                    <button v-if="view.can_manage" type="button" class="btn btn--ghost" :disabled="busy" @click="remove('file', f, f.name)">{{ t('c_personal.oas_remove') }}</button>
                </li>
                <li v-if="!view.files.length" class="muted">{{ t('c_personal.oas_none') }}</li>
            </ul>
            <form v-if="view.can_manage" class="cluster" @submit.prevent="addFile">
                <label>{{ t('c_personal.oas_choose_file') }}
                    <input ref="fileInput" type="file" :accept="accept(view.types)" @change="picked = $event.target.files[0] || null">
                </label>
                <button class="btn btn--secondary" :disabled="busy || !picked">{{ t('c_personal.oas_add_file') }}</button>
            </form>

            <h4>{{ t('c_personal.oas_media') }}</h4>
            <ul class="settings-list">
                <li v-for="l in view.media_libraries" :key="l.id">
                    <div class="cluster org-split">
                        <strong>{{ l.name }}</strong>
                        <button v-if="view.can_manage" type="button" class="btn btn--ghost" :disabled="busy" @click="remove('media_library', l, l.name)">{{ t('c_personal.oas_remove') }}</button>
                    </div>
                    <ul>
                        <li v-for="m in l.items" :key="m.id" class="cluster org-split">
                            <a :href="m.play_url" target="_blank" rel="noopener" :aria-label="t('c_personal.oas_play', { name: m.name })">{{ m.name }}</a>
                            <button v-if="view.can_manage" type="button" class="btn btn--ghost" :disabled="busy" @click="remove('file', m, m.name)">{{ t('c_personal.oas_remove') }}</button>
                        </li>
                        <li v-if="!l.items.length" class="muted">{{ t('c_personal.oas_no_media') }}</li>
                    </ul>
                    <form v-if="view.can_manage" class="cluster" @submit.prevent="addMedia(l, $event)">
                        <label>{{ t('c_personal.oas_choose_media') }}
                            <input type="file" :accept="accept(view.media_types)" @change="slot(l.id).file = $event.target.files[0] || null">
                        </label>
                        <button class="btn btn--secondary" :disabled="busy || !slot(l.id).file">{{ t('c_personal.oas_add_media') }}</button>
                    </form>
                </li>
                <li v-if="!view.media_libraries.length" class="muted">{{ t('c_personal.oas_none') }}</li>
            </ul>
            <form v-if="view.can_manage" class="cluster" @submit.prevent="addNamed('media_library')">
                <label>{{ t('c_personal.oas_new_library') }} <input v-model="form.media_library" required maxlength="120"></label>
                <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.oas_add') }}</button>
            </form>
            <p v-if="view.can_manage" class="muted">{{ t('c_personal.oas_limit', { mb: view.max_mb }) }}</p>
        </div>
    </FrameCard>
</template>

<style scoped>
/* Lane R3: rows put the name first and the action at the row end; long words wrap; a wide table scrolls inside itself. */
.org-split { justify-content: space-between; flex-wrap: wrap; }
.org-split > :first-child { min-inline-size: 0; overflow-wrap: anywhere; }
.org-pre { white-space: pre-wrap; overflow-wrap: anywhere; }
.org-scroll { overflow-x: auto; max-inline-size: 100%; }
:deep(.btn), :deep(input:not([type=checkbox]):not([type=radio])), :deep(select) { min-block-size: var(--frame-target, 2.75rem); }
</style>
