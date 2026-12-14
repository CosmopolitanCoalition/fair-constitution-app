<script setup>
import { useSpoken } from '@/lib/spokenAct';
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { assistantItem } from '@/composables/useAssistant.js';
import { usePage } from '@inertiajs/vue3';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import WhoCanSee from '@/Components/Sharing/WhoCanSee.vue';
import { parseTs, wapi } from '@/lib/workspaceApi';
import { useChangeFeed } from '@/composables/useChangeFeed.js';
import Btn from '@/Components/Ui/Btn.vue';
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
onMounted(() => run(load));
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
    <PageScaffold>
        <template #intro>{{ t('c_personal.notes_intro') }}</template>

        <section class="app-setting-card" aria-labelledby="add-note">
            <h2 id="add-note">{{ t('c_personal.notes_add') }}</h2>
            <form @submit.prevent="add">
                <Field :label="t('c_personal.notes_section')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="form.section"><option v-for="s in SECTIONS" :key="s" :value="s">{{ t(`c_personal.notes_s_${s}`) }}</option></select></template>
                </Field>
                <Field :label="t('c_personal.notes_title')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.title" maxlength="200"></template>
                </Field>
                <Field :label="t('c_personal.notes_body')">
                    <template #control="{ id }"><textarea :id="id" class="field-input" v-model="form.body" required rows="4" maxlength="20000"></textarea></template>
                </Field>
                <Field v-if="households.length" :label="t('c_personal.hh_note_who')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="form.household_id">
                            <option value="">{{ t('c_personal.hh_only_me') }}</option>
                            <option v-for="h in households" :key="h.id" :value="h.id">{{ h.name }}</option>
                        </select></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.notes_save') }}</Btn>
            </form>
        </section>

        <section class="app-setting-card" aria-labelledby="list-note">
            <h2 id="list-note">{{ t('c_personal.notes_s_all') }}</h2>
            <!-- folders-books lane (W-0605) -->
            <GroupingBar kind="note_folder" v-model="folder" v-model:groupings="folders" />
            <div class="app-setting-actions">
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
            </div>
            <p v-if="lockedArea.exists && !lockedArea.open" class="muted">{{ t('c_personal.lck_notes_hidden') }} <a href="/settings/locked-area">{{ t('c_personal.lck_notes_unlock') }}</a></p>
            <p v-if="!notes.length" class="muted">{{ t('c_personal.notes_none') }}</p>
            <ul class="ws-list">
                <li v-for="n in notes" :key="n.id" :data-assistant-item="assistantItem('note', n.id)">
                    <strong v-if="n.title">{{ n.title }}</strong>
                    <span v-if="n.household_id" class="settings-pill">{{ t('c_personal.hh_shared') }}</span>
                    <span v-if="n.organization_id" class="settings-pill">{{ t('c_personal.oas_owned_by', { name: orgOwner.name(n.organization_id) || t('c_personal.oas_an_org') }) }}</span>
                    <span class="muted"> · {{ t(`c_personal.notes_s_${n.section}`) }} · {{ when(n) }}</span>
                    <p class="ws-body">{{ n.body }}</p>
                    <div v-if="!n.organization_id" class="app-setting-actions">
                        <Btn variant="secondary" :disabled="busy" @click="patch(n, { pinned: !n.pinned })">{{ n.pinned ? t('c_personal.notes_unpin') : t('c_personal.notes_pin') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="patch(n, { status: n.status === 'done' ? 'active' : 'done' })">{{ n.status === 'done' ? t('c_personal.notes_reopen') : t('c_personal.notes_done') }}</Btn>
                        <Btn v-if="n.status !== 'archived'" variant="secondary" :disabled="busy" @click="patch(n, { status: 'archived' })">{{ t('c_personal.notes_archive') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="remove(n)">{{ t('c_personal.ws_remove') }}</Btn>
                        <Btn v-if="n.user_id === me" variant="secondary" :disabled="busy" @click="lockNote(n)">{{ t('c_personal.lck_lock_note') }}</Btn>
                    </div>
                    <GroupingMove v-if="n.user_id === me" kind="note_folder" :item="n.id" :current="n.grouping_id" :groupings="folders" :label="n.title || ''" @moved="run(load)" />
                    <WhoCanSee v-if="n.user_id === me" kind="note" :id="n.id" />
                    <ItemLabels kind="note" :item-key="n.id" @changed="labelId && refresh()" />
                </li>
            </ul>
        </section>

        <!-- lane linked-shares (W-0617): notes shared from linked nodes, marked and read-only -->
        <LinkedShares :kinds="['note']" />

        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </PageScaffold>
</template>

<style scoped>
.ws-list li { margin-block: 1rem; }
.ws-body { white-space: pre-wrap; margin-block: 0.25rem; }
</style>
