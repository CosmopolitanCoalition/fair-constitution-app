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
import { initialsOf } from '@/lib/spaces.js';
// Lane many-accounts (W-0606): the name the person gave the account an item was copied from.
import { useAccountNames } from '@/composables/useAccountNames.js';
import Field from '@/Components/Ui/Field.vue';
// Lane labels-projects (W-0604): the label filter of this list and the labels on each row.
import LabelFilter from '@/Components/Labels/LabelFilter.vue';
import ItemLabels from '@/Components/Labels/ItemLabels.vue';
// folders-books lane (W-0605): the contact book the list shows, and the person's books.
import GroupingBar from '@/Components/Personal/GroupingBar.vue';
import GroupingMove from '@/Components/Personal/GroupingMove.vue';
import { isOneGrouping, moveToGrouping } from '@/lib/groupings';
const book = ref('all'), books = ref([]);
// Lane group-contacts (W-0682): the list the page shows (all, mine, a household or an organization) and the card part about lists.
import ContactSources from '@/Components/Personal/ContactSources.vue';
import GroupContactCard from '@/Components/Personal/GroupContactCard.vue';
// Lane place-links: a household or organization page opens this page with ?source=<type>:<id>.
const source = ref(new URLSearchParams(String(usePage().url || '').split('?')[1] || '').get('source') || 'all'), sources = ref([]);
const sourceOf = c => c.source_type === 'household' || c.source_type === 'organization' ? c.source_name : '';
// W-0679: the handles a contact exchange brought in (chat and outside links too). A list of {kind, label, value}.
const handlesOf = c => {
    let list = c?.handles;
    if (typeof list === 'string') { try { list = JSON.parse(list); } catch { list = null; } }
    return Array.isArray(list) ? list.filter(h => h && typeof h.value === 'string') : [];
};
const isWebAddress = v => /^https:\/\//i.test(v);
const addTarget = () => sources.value.find(s => s.key === source.value && s.type !== 'mine' && s.can_edit) || null;
// Lane place-links: a group list the person reads but does not change. A new contact made while it is
// shown goes to the person's own list, and the page says so before and after the save.
const readOnlyGroup = () => sources.value.find(s => s.key === source.value && s.type !== 'mine' && !s.can_edit) || null;
const placed = ref('');
// Lane place-links: notes and follow-ups belong to the person's own contacts. A group contact has none.
const isGroupContact = c => Boolean(c && (c.household_id || c.organization_id));

const { t, locale } = useI18n();
const { accountName } = useAccountNames(); // lane many-accounts
// The signed-in person. The "Who can see this" control shows on their own cards only.
const me = usePage().props.auth?.user?.id;
const busy = ref(false), error = ref('');
const contacts = ref([]), query = ref('');
const open = ref(null); // { contact, notes, followups }
const form = ref({ name: '', phone: '', email: '', organization: '' });
const note = ref({ body: '', channel: 'note' });
const followup = ref({ what: '', due: '' });

async function run(action) {
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
// The search words of the list that is shown. A background read uses these, never words the person is still typing.
// Two reads can be on the way at once. The newest one wins.
let shown = '', asked = 0;
async function list(q) {
    const n = ++asked;
    // Lane labels-projects (W-0604): the chosen label goes to the server with the search words.
    const label = labelId.value ? `&label_id=${labelId.value}` : '';
    const grouping = book.value !== 'all' ? `&grouping=${book.value}` : ''; // folders-books lane: one book or all
    const from = source.value !== 'all' ? `&source=${encodeURIComponent(source.value)}` : ''; // lane group-contacts
    const rows = (await wapi(`/contacts?q=${encodeURIComponent(q)}${label}${grouping}${from}`)).data;
    if (n === asked) { contacts.value = rows; shown = q; }
}
const load = () => list(query.value);
// Lane labels-projects (W-0604): the chosen label goes to the server with each read of the list.
const labelId = ref('');
watch(labelId, () => run(load));
onMounted(() => run(load));
const search = () => run(load);
watch(book, () => run(() => list(shown))); // folders-books lane
watch(source, () => run(() => list(shown))); // lane group-contacts
// Another screen of the same person changed a contact. Read the list again in the background, and
// the open card when it is one of the changed ones. The forms are not touched, so typing stays.
let stale = null;
async function refresh(changes) {
    if (busy.value) { stale = { ids: [...(stale?.ids || []), ...changes.ids], all: Boolean(stale?.all || changes.all) }; return; }
    stale = null;
    try {
        await list(shown);
        const id = open.value?.contact?.id;
        if (id && (changes.all || changes.ids.includes(id))) {
            const out = await wapi(`/contacts/${id}`);
            if (open.value?.contact?.id === id) open.value = { contact: out.data, notes: out.notes, followups: out.followups };
        }
    } catch { /* the next change reads again */ }
}
watch(busy, on => { if (!on && stale) refresh(stale); });
useChangeFeed(['contact'], refresh);
const add = () => run(async () => {
    const f = form.value;
    placed.value = '';
    // Lane group-contacts (W-0682): with a group list chosen that the person may change, the new contact goes to that list.
    const group = addTarget();
    if (group) {
        await wapi(`/group-contacts/${group.type}/${group.id}`, 'POST', { name: f.name, phone: f.phone || null, email: f.email || null, organization: f.organization || null });
        form.value = { name: '', phone: '', email: '', organization: '' };
        await load();
        return;
    }
    const made = await wapi('/contacts', 'POST', { name: f.name, phone: f.phone || null, email: f.email || null, organization: f.organization || null });
    // folders-books lane: a new contact goes into the book the list shows.
    if (isOneGrouping(book.value)) await moveToGrouping('contact_book', made.data.id, book.value);
    // Lane place-links: the shown group list is read-only, so the contact went to the person's own list.
    if (readOnlyGroup()) placed.value = t('c_personal.pll_added_to_own', { name: f.name });
    form.value = { name: '', phone: '', email: '', organization: '' };
    await load();
});
const show = id => run(async () => {
    const out = await wapi(`/contacts/${id}`);
    open.value = { contact: out.data, notes: out.notes, followups: out.followups };
});
const addNote = () => run(async () => { await wapi(`/contacts/${open.value.contact.id}/notes`, 'POST', note.value); note.value = { body: '', channel: 'note' }; await show(open.value.contact.id); });
const addFollowup = () => run(async () => {
    await wapi(`/contacts/${open.value.contact.id}/followups`, 'POST', { what: followup.value.what, due_at: followup.value.due ? new Date(`${followup.value.due}T09:00`).toISOString() : null });
    followup.value = { what: '', due: '' };
    await show(open.value.contact.id);
});
const done = id => run(async () => { await wapi(`/followups/${id}/complete`, 'POST'); await show(open.value.contact.id); });
const stamp = v => parseTs(v).toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' });
// Spoken: "search for", "open the second one", "next message", and the filters of this page.
useSpoken('list', cmd => {
    const [verb, ...rest] = cmd.split(':');
    const value = rest.join(':');
    if (verb === 'search') { query.value = value; search(); }
    else if (verb === 'open' && contacts.value[Number(value) - 1]) show(contacts.value[Number(value) - 1].id);
});
</script>

<template>
    <MePage page="workspace-contacts">
        <template #intro>{{ t('c_personal.crm_intro') }}</template>
        <template #actions><a href="#new-contact" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_personal.crm_add') }}</a></template>

        <div class="crm-layout" :class="{ 'crm-layout--open': open }">
        <section class="frame-card" aria-labelledby="find-contact">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="users" size="sm" /></span><h2 id="find-contact">{{ t('c_personal.crm_find') }}</h2></div>
            <form class="crm-search" @submit.prevent="search">
                <Field :label="t('c_personal.crm_search')"><template #control="{ id }"><input :id="id" v-model="query" type="search" maxlength="120" class="field-input"></template></Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.crm_search_go') }}</Btn>
            </form>
            <LabelFilter v-model="labelId" />
            <!-- folders-books lane (W-0605) -->
            <GroupingBar kind="contact_book" v-model="book" v-model:groupings="books" />
            <!-- lane group-contacts (W-0682) -->
            <ContactSources v-model="source" v-model:sources="sources" />
            <EmptyState v-if="!contacts.length" icon="users" :title="t('c_personal.crm_none')" :body="t('c_me.crm_none_body')">
                <a href="#new-contact" class="btn btn--ghost btn--sm">{{ t('c_personal.crm_add') }}</a>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="c in contacts" :key="c.id" class="frame-row crm-row">
                    <Btn variant="row" class="crm-open" :aria-current="open?.contact.id === c.id ? 'true' : undefined" :disabled="busy" @click="show(c.id)">
                        <span class="avatar" aria-hidden="true">{{ initialsOf(c.name) }}</span>
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ c.name }}</span>
                            <span class="frame-row-s">{{ [c.organization, c.phone, c.email].filter(Boolean).join(' · ') }}<template v-if="sourceOf(c)"> · {{ sourceOf(c) }}</template><template v-if="c.external_source && c.user_id === me"> · {{ t('c_personal.mac_from', { account: accountName(c.external_source) }) }}</template></span>
                        </span>
                    </Btn>
                    <span class="frame-row-end">
                        <span v-if="c.contact_class !== 'standard'" class="frame-chip"><Icon name="info" size="sm" />{{ t('c_personal.crm_class_' + c.contact_class) }}</span>
                        <ItemLabels kind="contact" :item-key="c.id" @changed="labelId && search()" />
                        <GroupingMove v-if="c.user_id === me" kind="contact_book" :item="c.id" :current="c.grouping_id" :groupings="books" :label="c.name" @moved="run(() => list(shown))" />
                    </span>
                </li>
            </ul>
        </section>

        <section v-if="open" class="frame-card crm-card" aria-labelledby="one-contact" :data-assistant-item="assistantItem('contact', open.contact.id)">
            <div class="frame-card-head"><span class="avatar" aria-hidden="true">{{ initialsOf(open.contact.name) }}</span><h2 id="one-contact">{{ open.contact.name }}</h2></div>
            <p class="muted">{{ [open.contact.organization, open.contact.phone, open.contact.email].filter(Boolean).join(' · ') }}</p>
            <p v-if="open.contact.external_source && open.contact.user_id === me" class="muted">{{ t('c_personal.mac_from', { account: accountName(open.contact.external_source) }) }}</p>
            <template v-if="handlesOf(open.contact).length">
                <h3>{{ t('c_personal.crm_exchange_handles') }}</h3>
                <ul class="frame-list">
                    <li v-for="(h, i) in handlesOf(open.contact)" :key="i" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ h.label || h.kind }}</span>
                            <a v-if="isWebAddress(h.value)" class="frame-row-s" :href="h.value" rel="noopener noreferrer nofollow" target="_blank">{{ h.value }}</a>
                            <span v-else class="frame-row-s">{{ h.value }}</span>
                        </span>
                    </li>
                </ul>
            </template>
            <WhoCanSee v-if="open.contact.user_id === me" :key="open.contact.id" kind="contact" :id="open.contact.id" />
            <p v-else-if="!open.contact.household_id && !open.contact.organization_id" class="muted">{{ t('c_personal.aur_shared_card') }}</p>
            <!-- lane group-contacts (W-0682) -->
            <GroupContactCard v-if="contacts.find(c => c.id === open.contact.id)" :row="contacts.find(c => c.id === open.contact.id)" :sources="sources"
                @changed="refresh({ ids: [open.contact.id], all: false })" @removed="open = null; run(() => list(shown))" />
            <!-- Lane place-links: notes and follow-ups are kept on the person's own contacts only. -->
            <p v-if="isGroupContact(open.contact)" class="muted">{{ t('c_personal.pll_group_no_notes') }}</p>
            <template v-else>
            <h3>{{ t('c_personal.crm_followups') }}</h3>
            <p v-if="!open.followups.length" class="muted">{{ t('c_personal.crm_followups_none') }}</p>
            <ul v-else class="frame-list">
                <li v-for="f in open.followups" :key="f.id" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ f.what }}</span><span v-if="f.due_at" class="frame-row-s">{{ stamp(f.due_at) }}</span></span>
                    <span class="frame-row-end"><Btn variant="secondary" size="sm" :disabled="busy" @click="done(f.id)"><Icon name="check" size="sm" />{{ t('c_personal.crm_done') }}</Btn></span>
                </li>
            </ul>
            <form class="me-form" @submit.prevent="addFollowup">
                <Field :label="t('c_personal.crm_followup_what')"><template #control="{ id }"><input :id="id" v-model="followup.what" required maxlength="240" class="field-input"></template></Field>
                <Field :label="t('c_personal.tasks_due')"><template #control="{ id }"><input :id="id" v-model="followup.due" type="date" class="field-input"></template></Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.crm_followup_add') }}</Btn>
            </form>
            <h3>{{ t('c_personal.crm_notes') }}</h3>
            <p v-if="!open.notes.length" class="muted">{{ t('c_personal.crm_notes_none') }}</p>
            <ul v-else class="frame-list">
                <li v-for="n in open.notes" :key="n.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-s">{{ stamp(n.created_at) }} · {{ t('c_personal.crm_channel_' + n.channel) }}</span><span class="crm-note">{{ n.body }}</span></span></li>
            </ul>
            <form class="me-form" @submit.prevent="addNote">
                <Field :label="t('c_personal.crm_note')"><template #control="{ id }"><textarea :id="id" v-model="note.body" required rows="3" maxlength="10000" class="field-input"></textarea></template></Field>
                <Field :label="t('c_personal.crm_channel')"><template #control="{ id }">
                    <select :id="id" v-model="note.channel" class="select"><option v-for="c in ['note', 'call', 'text', 'email', 'meeting']" :key="c" :value="c">{{ t('c_personal.crm_channel_' + c) }}</option></select>
                </template></Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.crm_note_add') }}</Btn>
            </form>
            </template>
        </section>
        </div>

        <section class="frame-card" aria-labelledby="new-contact">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="new-contact">{{ t('c_personal.crm_add') }}</h2></div>
            <p v-if="addTarget()" class="muted">{{ t('c_personal.gct_add_to', { name: addTarget().name || t('c_personal.gct_unnamed') }) }}</p>
            <p v-else-if="readOnlyGroup()" class="muted">{{ t('c_personal.pll_add_to_own', { name: readOnlyGroup().name || t('c_personal.gct_unnamed') }) }}</p>
            <p v-if="placed" role="status"><span class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ placed }}</span></p>
            <form class="me-form" @submit.prevent="add">
                <Field :label="t('c_personal.crm_name')"><template #control="{ id }"><input :id="id" v-model="form.name" required maxlength="160" class="field-input"></template></Field>
                <Field :label="t('c_personal.crm_phone')"><template #control="{ id }"><input :id="id" v-model="form.phone" type="tel" maxlength="40" class="field-input"></template></Field>
                <Field :label="t('c_personal.crm_email')"><template #control="{ id }"><input :id="id" v-model="form.email" type="email" maxlength="255" class="field-input"></template></Field>
                <Field :label="t('c_personal.crm_org')"><template #control="{ id }"><input :id="id" v-model="form.organization" maxlength="160" class="field-input"></template></Field>
                <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.crm_save') }}</Btn>
            </form>
        </section>

        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </MePage>
</template>

<style scoped>
.crm-layout { display: grid; gap: var(--space-4); grid-template-columns: minmax(0, 1fr); align-items: start; }
@media (min-width: 64rem) { .crm-layout--open { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } }
.crm-search { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: flex-end; max-inline-size: none; margin-block-end: var(--space-3); }
.crm-search .field { flex: 1 1 14rem; margin: 0; }
.crm-row { flex-wrap: wrap; }
.crm-open { display: flex; align-items: center; gap: var(--space-3); flex: 1 1 14rem; min-inline-size: 0; background: none; border: 0; padding: 0; color: inherit; font: inherit; text-align: start; cursor: pointer; min-block-size: var(--frame-target, 2.75rem); }
.crm-open[aria-current] .frame-row-t { text-decoration: underline; }
.crm-card h3 { font-size: var(--text-base); margin: var(--space-4) 0 var(--space-2); }
.crm-note { white-space: pre-wrap; overflow-wrap: anywhere; }
</style>
