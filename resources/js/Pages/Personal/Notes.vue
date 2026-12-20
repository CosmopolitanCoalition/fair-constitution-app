<script setup>
import { useSpoken } from '@/lib/spokenAct';
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { assistantItem } from '@/composables/useAssistant.js';
import { usePage } from '@inertiajs/vue3';
import MePage from '@/Components/Me/MePage.vue';
import WhoCanSee from '@/Components/Sharing/WhoCanSee.vue';
import { parseTs, wapi } from '@/lib/workspaceApi';
import { useChangeFeed } from '@/composables/useChangeFeed.js';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { lockedCall, lockedState } from '@/lib/lockedArea';
import Field from '@/Components/Ui/Field.vue';
import { useOrgOwners } from '@/lib/orgAssetOwners.js'; // lane org-assets (W-0603): names the organization that owns a row
// Lane labels-projects (W-0604): the label filter of this list and the labels on each row.
import LabelFilter from '@/Components/Labels/LabelFilter.vue';
import ItemLabels from '@/Components/Labels/ItemLabels.vue';
// folders-books lane (W-0605): the folder the list shows, and the person's folders.
import GroupingBar from '@/Components/Personal/GroupingBar.vue';
import GroupingMove from '@/Components/Personal/GroupingMove.vue';
import { isOneGrouping, moveToGrouping } from '@/lib/groupings';
import LinkedShares from '@/Components/Sharing/LinkedShares.vue'; // lane linked-shares (W-0617): notes shared from linked nodes
// W-0589: the note open for edit is the item in front, and its unsaved edit is a draft that follows the person.
import { useContinue } from '@/composables/useContinue';
import { useDraft } from '@/composables/useDraft';
const folder = ref('all'), folders = ref([]);

const { t, locale } = useI18n();
// The signed-in person. The "Who can see this" control shows on their own items only.
const me = usePage().props.auth?.user?.id;
const orgOwner = useOrgOwners();
const SECTIONS = ['note', 'backlog', 'idea', 'scratch', 'decision', 'guide'];
const busy = ref(false), error = ref('');
const notes = ref([]);
const filter = ref({ section: '', status: 'active', q: '' });
const form = ref({ section: 'note', title: '', body: '', household_id: '' });
const households = ref([]);
fetch('/household/list', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(r => r.ok ? r.json() : { data: [] }).then(j => { households.value = j.data.filter(h => h.shared_with_others); }).catch(() => {});

async function run(action) {
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
// Two reads can be on the way at once (a filter change and a background read). The newest one wins.
let asked = 0;
async function load() {
    const n = ++asked;
    const q = new URLSearchParams({ status: filter.value.status });
    if (filter.value.section) q.set('section', filter.value.section);
    if (filter.value.q.trim()) q.set('q', filter.value.q.trim());
    if (labelId.value) q.set('label_id', labelId.value); // lane labels-projects
    if (folder.value !== 'all') q.set('grouping', folder.value); // folders-books lane
    const list = (await wapi(`/notes?${q}`)).data;
    if (n === asked) notes.value = list;
}
// Lane labels-projects (W-0604): the chosen label goes to the server with each read of the list.
const labelId = ref('');
watch(labelId, () => run(load));
onMounted(() => run(async () => { await load(); openFromContinue(); }));
watch(() => [filter.value.section, filter.value.status, folder.value], () => run(load));
// Another screen of the same person changed a note. Read the list again in the background.
// The form and the buttons are not touched, so what the person is typing stays.
let stale = false;
async function refresh() {
    if (busy.value) { stale = true; return; }
    stale = false;
    try { await load(); } catch { /* the next change reads again */ }
}
watch(busy, on => { if (!on && stale) refresh(); });
useChangeFeed(['note'], refresh);
let timer = null;
watch(() => filter.value.q, () => { clearTimeout(timer); timer = setTimeout(() => run(load), 300); });

const add = () => run(async () => {
    const f = form.value;
    const made = await wapi('/notes', 'POST', { section: f.section, title: f.title || null, body: f.body, household_id: f.household_id || null });
    // folders-books lane: a new note goes into the folder the list shows.
    if (isOneGrouping(folder.value)) await moveToGrouping('note_folder', made.data.id, folder.value);
    form.value = { ...f, title: '', body: '' };
    await load();
});
// W-0589: one note at a time is open for edit. It is the item in front for the Continue record,
// and the edit is kept as the draft "note:<id>" while the person types. The draft holds only the
// changed title and text; an edit with no change is no draft.
const editing = ref(null);
const edit = ref({ title: '', body: '' });
const { setItem, takeOpenItem } = useContinue();
watch(editing, n => setItem(n ? { kind: 'note', id: n.id, title: n.title || '' } : null));
const changed = () => !!editing.value && (edit.value.body !== (editing.value.body ?? '') || edit.value.title !== (editing.value.title ?? ''));
const editDraft = useDraft(() => (editing.value ? `note:${editing.value.id}` : null), {
    get: () => (changed() ? { text: edit.value.body, fields: { title: edit.value.title } } : { text: '', fields: {} }),
    set: d => {
        if (!editing.value || (!d.text && !d.fields?.title)) return;
        edit.value = { title: d.fields?.title ?? editing.value.title ?? '', body: d.text || '' };
    },
});
async function startEdit(n) {
    if (editing.value) await editDraft.leave();
    editing.value = n;
    edit.value = { title: n.title ?? '', body: n.body ?? '' };
}
const cancelEdit = async () => { await editDraft.discard(); editing.value = null; };
const saveEdit = () => run(async () => {
    const n = editing.value;
    await wapi(`/notes/${n.id}`, 'PATCH', { title: edit.value.title || null, body: edit.value.body });
    await editDraft.sent();
    editing.value = null;
    await load();
});
// The Continue card of another device opened this page: open the same note, with its draft.
function openFromContinue() {
    const asked = takeOpenItem('note');
    const n = asked ? notes.value.find(x => String(x.id) === asked.id) : null;
    if (n) startEdit(n);
}
const patch = (n, data) => run(async () => { await wapi(`/notes/${n.id}`, 'PATCH', data); await load(); });
const remove = n => run(async () => { await wapi(`/notes/${n.id}`, 'DELETE'); await load(); });
// Lane locked-area (W-0607): a person locks one of their own notes. The list then leaves it out
// until the person unlocks on the locked-area page. The server says only that a locked area exists.
const lockedArea = ref({ exists: false, open: false });
const readLocked = () => lockedState().then(s => { lockedArea.value = s; }).catch(() => {});
onMounted(readLocked);
const lockNote = n => run(async () => { lockedArea.value = await lockedCall('/items', 'POST', { kind: 'note', id: n.id }); await load(); });
const when = n => parseTs(n.updated_at).toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' });
// Spoken: "search for", "open the second one", "next message", and the filters of this page.
useSpoken('list', cmd => {
    const [verb, ...rest] = cmd.split(':');
    const value = rest.join(':');
    if (verb === 'search') filter.value.q = value;
    else if (verb === 'section') filter.value.section = value === 'all' ? '' : value;
});
</script>

<template>
    <MePage page="workspace-notes">
        <template #intro>{{ t('c_personal.notes_intro') }}</template>
        <template #actions><a href="#add-note" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_personal.notes_add') }}</a></template>
        <template #tabs>
            <Field :label="t('c_personal.notes_section')">
                <template #control="{ id }"><select :id="id" class="select" v-model="filter.section"><option value="">{{ t('c_personal.notes_s_all') }}</option><option v-for="s in SECTIONS" :key="s" :value="s">{{ t(`c_personal.notes_s_${s}`) }}</option></select></template>
            </Field>
            <Field :label="t('c_personal.notes_show')">
                <template #control="{ id }"><select :id="id" class="select" v-model="filter.status"><option value="active">{{ t('c_personal.notes_active') }}</option><option value="done">{{ t('c_personal.tasks_done') }}</option><option value="archived">{{ t('c_personal.notes_archived') }}</option></select></template>
            </Field>
            <Field :label="t('c_personal.notes_search')">
                <template #control="{ id }"><input :id="id" class="field-input" v-model="filter.q" type="search" maxlength="120"></template>
            </Field>
            <LabelFilter v-model="labelId" />
        </template>

        <section class="frame-card" aria-labelledby="list-note">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="file-text" size="sm" /></span><h2 id="list-note">{{ t('c_personal.notes_s_all') }}</h2></div>
            <!-- folders-books lane (W-0605) -->
            <GroupingBar kind="note_folder" v-model="folder" v-model:groupings="folders" @locked="load(); readLocked()" />
            <p v-if="lockedArea.exists && !lockedArea.open" class="frame-chip frame-chip--info nt-locked"><Icon name="lock" size="sm" />{{ t('c_personal.lck_notes_hidden') }} <a href="/settings/locked-area">{{ t('c_personal.lck_notes_unlock') }}</a></p>
            <EmptyState v-if="!notes.length" icon="file-text" :title="t('c_personal.notes_none')" :body="t('c_me.notes_none_body')">
                <a href="#add-note" class="btn btn--ghost btn--sm">{{ t('c_personal.notes_add') }}</a>
            </EmptyState>
            <ul v-else class="nt-grid">
                <li v-for="n in notes" :key="n.id" class="nt-card" :class="{ 'is-pinned': n.pinned }" :data-assistant-item="assistantItem('note', n.id)">
                    <div class="nt-head">
                        <strong v-if="n.title" class="nt-title">{{ n.title }}</strong>
                        <span v-if="n.pinned" class="frame-chip"><Icon name="map-pin" size="sm" />{{ t('c_me.notes_pinned') }}</span>
                    </div>
                    <p class="frame-row-s">{{ t(`c_personal.notes_s_${n.section}`) }} · {{ when(n) }}</p>
                    <p class="nt-body">{{ n.body }}</p>
                    <p v-if="n.household_id || n.organization_id" class="nt-owner">
                        <span v-if="n.household_id" class="frame-owner"><span class="frame-mk sp-household" aria-hidden="true"><Icon name="home" size="sm" /></span>{{ t('c_personal.hh_shared') }}</span>
                        <span v-if="n.organization_id" class="frame-owner"><span class="frame-mk sp-organizations" aria-hidden="true"><Icon name="building" size="sm" /></span>{{ t('c_personal.oas_owned_by', { name: orgOwner.name(n.organization_id) || t('c_personal.oas_an_org') }) }}</span>
                    </p>
                    <div v-if="!n.organization_id" class="me-seg nt-tools">
                        <Btn variant="ghost" size="sm" :disabled="busy" data-note-edit @click="startEdit(n)">{{ t('c_personal.notes_edit') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" :pressed="!!n.pinned" @click="patch(n, { pinned: !n.pinned })">{{ n.pinned ? t('c_personal.notes_unpin') : t('c_personal.notes_pin') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="patch(n, { status: n.status === 'done' ? 'active' : 'done' })">{{ n.status === 'done' ? t('c_personal.notes_reopen') : t('c_personal.notes_done') }}</Btn>
                        <Btn v-if="n.status !== 'archived'" variant="ghost" size="sm" :disabled="busy" @click="patch(n, { status: 'archived' })">{{ t('c_personal.notes_archive') }}</Btn>
                        <Btn v-if="n.user_id === me" variant="ghost" size="sm" :disabled="busy" @click="lockNote(n)"><Icon name="lock" size="sm" />{{ t('c_personal.lck_lock_note') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="remove(n)">{{ t('c_personal.ws_remove') }}</Btn>
                    </div>
                    <div class="me-seg nt-tools">
                        <GroupingMove v-if="n.user_id === me" kind="note_folder" :item="n.id" :current="n.grouping_id" :groupings="folders" :label="n.title || ''" @moved="run(load)" />
                        <WhoCanSee v-if="n.user_id === me" kind="note" :id="n.id" />
                        <ItemLabels kind="note" :item-key="n.id" @changed="labelId && refresh()" />
                    </div>
                </li>
            </ul>
        </section>

        <section v-if="editing" class="frame-card" aria-labelledby="edit-note">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="file-text" size="sm" /></span><h2 id="edit-note">{{ t('c_personal.notes_edit_title') }}</h2></div>
            <p v-if="editDraft.restored.value" class="frame-chip frame-chip--info" role="status">{{ t('c_personal.notes_edit_kept') }}</p>
            <form class="me-form" @submit.prevent="saveEdit">
                <Field :label="t('c_personal.notes_title')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="edit.title" maxlength="200"></template>
                </Field>
                <Field :label="t('c_personal.notes_body')">
                    <template #control="{ id }"><textarea :id="id" class="field-input" v-model="edit.body" required rows="6" maxlength="20000"></textarea></template>
                </Field>
                <div class="me-seg">
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.notes_edit_save') }}</Btn>
                    <Btn variant="ghost" :disabled="busy" @click="cancelEdit">{{ t('c_personal.notes_edit_cancel') }}</Btn>
                </div>
            </form>
        </section>

        <section class="frame-card" aria-labelledby="add-note">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="add-note">{{ t('c_personal.notes_add') }}</h2></div>
            <form class="me-form" @submit.prevent="add">
                <div class="me-form-pair">
                    <Field :label="t('c_personal.notes_section')">
                        <template #control="{ id }"><select :id="id" class="select" v-model="form.section"><option v-for="s in SECTIONS" :key="s" :value="s">{{ t(`c_personal.notes_s_${s}`) }}</option></select></template>
                    </Field>
                    <Field v-if="households.length" :label="t('c_personal.hh_note_who')">
                        <template #control="{ id }"><select :id="id" class="select" v-model="form.household_id">
                                <option value="">{{ t('c_personal.hh_only_me') }}</option>
                                <option v-for="h in households" :key="h.id" :value="h.id">{{ h.name }}</option>
                            </select></template>
                    </Field>
                </div>
                <Field :label="t('c_personal.notes_title')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.title" maxlength="200"></template>
                </Field>
                <Field :label="t('c_personal.notes_body')">
                    <template #control="{ id }"><textarea :id="id" class="field-input" v-model="form.body" required rows="4" maxlength="20000"></textarea></template>
                </Field>
                <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.notes_save') }}</Btn></div>
            </form>
        </section>

        <!-- lane linked-shares (W-0617): notes shared from linked nodes, marked and read-only -->
        <LinkedShares :kinds="['note']" />

        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </MePage>
</template>

<style scoped>
.nt-locked { white-space: normal; margin-block-end: var(--space-3); }
.nt-grid { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fill, minmax(min(100%, 18rem), 1fr)); }
[data-screen="tv"] .nt-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.nt-card { display: grid; gap: var(--space-2); align-content: start; padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface-2, var(--gov-surface)); min-inline-size: 0; }
.nt-card.is-pinned { border-color: var(--gov-gold); box-shadow: inset 0 0 0 1px var(--gov-gold); }
.nt-card p { margin: 0; }
.nt-head { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); }
.nt-title { overflow-wrap: anywhere; font-size: var(--text-lg); }
.nt-body { white-space: pre-wrap; overflow-wrap: anywhere; }
.nt-owner { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.nt-tools { gap: var(--space-1); }
</style>
