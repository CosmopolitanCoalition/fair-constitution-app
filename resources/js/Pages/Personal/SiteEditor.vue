<script setup>
/**
 * Lane sites (W-0748): the editor of one site, with no code. The owner sets the title, the short
 * description and the look; adds pages and orders the menu; adds, moves, edits and removes the
 * blocks of a page; adds pictures; previews; publishes and unpublishes. A draft is never public:
 * visitors read the version made at the last publish. The owner can also serve the site at a host
 * name of their own and connect their own analytics.
 */
import { computed, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import BlockForm from '@/Components/Sites/BlockForm.vue';
import SearchServicesCard from '@/Components/Sites/SearchServicesCard.vue';
import SiteMoveOut from '@/Components/Sites/SiteMoveOut.vue';
import { BLOCK_KINDS, kindLabelKey, newBlock } from '@/Components/Sites/blockKinds.js';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

const props = defineProps({ site: Object });
const { t } = useI18n();
const state = ref(props.site);
const busy = ref(false), error = ref(''), notice = ref('');
const base = computed(() => `/settings/sites/${state.value.id}`);
const copy = (v) => JSON.parse(JSON.stringify(v));

async function call(path, method, data, done, isForm = false) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const headers = isForm ? {} : { 'Content-Type': 'application/json' };
        const r = await csrfFetch(`${base.value}${path}`, { method, headers, body: isForm ? data : (data ? JSON.stringify(data) : undefined) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        if (done) notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

/* Settings */
const settings = ref({ title: state.value.title, description: state.value.description, slug: state.value.slug, theme: state.value.theme, accent: state.value.accent,
    ...(state.value.search_ready ? { share_file_id: state.value.share_file_id || null, search_hidden: !!state.value.search_hidden } : {}) });
/* W-1035: the old addresses the owner keeps. They go live at the next publish. */
const redirect = ref({ from: '', to: '' });
async function addRedirect() {
    const j = await call('/redirects', 'POST', redirect.value, t('c_personal.sit_saved'));
    if (j) redirect.value = { from: '', to: '' };
}
const removeRedirect = async (r) => { if (await call(`/redirects/${r.id}`, 'DELETE', null, t('c_personal.sit_saved'))) forget('redirects', r.id); };
const saveSettings = () => call('', 'PUT', settings.value, t('c_personal.sit_saved'));

/* Publishing */
const publish = () => call('/publish', 'POST', null, t('c_personal.sit_published_note'));
const unpublish = () => { if (window.confirm(t('c_personal.sit_unpublish_confirm'))) call('/unpublish', 'POST', null, t('c_personal.sit_unpublished_note')); };
const previewHref = computed(() => `${base.value}/preview`);

/* Pages and menu */
const menu = ref(copy(state.value.menu));
const front = ref(state.value.front_page_id);
const pagesById = computed(() => Object.fromEntries(state.value.pages.map((p) => [p.id, p])));
const offMenu = computed(() => state.value.pages.filter((p) => !menu.value.includes(p.id)));
function moveInMenu(i, by) {
    const j = i + by;
    if (j < 0 || j >= menu.value.length) return;
    const m = [...menu.value];
    [m[i], m[j]] = [m[j], m[i]];
    menu.value = m;
}
const removeFromMenu = (id) => { menu.value = menu.value.filter((x) => x !== id); };
const addToMenu = (id) => { menu.value = [...menu.value, id]; };
const saveMenu = () => call('/menu', 'PUT', { menu: menu.value, front_page_id: front.value }, t('c_personal.sit_menu_saved'));

const newPage = ref({ title: '' });
async function addPage() {
    const j = await call('/pages', 'POST', { title: newPage.value.title }, t('c_personal.sit_page_added'));
    if (j) {
        newPage.value.title = '';
        menu.value = copy(j.menu);
        pick(j.page_id);
    }
}

/* The page being edited: a copy, saved with "Save page". W-1037: a large site sends its pages
   without their blocks, so the page is read when it is opened, with the pictures it names. */
const editing = ref(null);
let picked = '';
async function pick(id) {
    picked = id;
    const p = state.value.pages.find((x) => x.id === id);
    if (!p || p.blocks) { editing.value = p ? copy(p) : null; return; }
    editing.value = null;
    const j = await entryCall(`/pages/${id}`, 'GET');
    if (!j || picked !== id) return;
    known.value = [...known.value, ...j.files];
    editing.value = j.page;
}

/* W-1037: the pictures and old addresses of a large site come one part at a time, by a search. */
const known = ref([]); // pictures read after the page opened
const files = computed(() => {
    const have = new Set();
    return [...state.value.files, ...known.value].filter((f) => !have.has(f.id) && have.add(f.id));
});
const found = ref({ files: null, redirects: null }); // what -> { q, rows, more }
const search = ref({ files: '', redirects: '' });
async function find(what, onward = false) {
    const q = onward && found.value[what] ? found.value[what].q : search.value[what].trim();
    const have = onward ? (found.value[what]?.rows || state.value[what]) : [];
    if (!onward && q === '') { found.value = { ...found.value, [what]: null }; return; }
    const j = await entryCall(`/find?${new URLSearchParams({ what, q, from: have.length })}`, 'GET');
    if (!j) return;
    if (what === 'files') known.value = [...known.value, ...j.rows];
    found.value = { ...found.value, [what]: { q, rows: [...have, ...j.rows], more: j.more } };
}
const shownFiles = computed(() => found.value.files?.rows || state.value.files);
const shownRedirects = computed(() => found.value.redirects?.rows || state.value.redirects || []);
const moreOf = (what) => (found.value[what] ? found.value[what].more : (state.value[`${what}_total`] || 0) > (state.value[what] || []).length);
const largeList = (what) => found.value[what] !== null || (state.value[`${what}_total`] || 0) > (state.value[what] || []).length;
/* A changed row of a found list is taken from the new answer, and a removed one leaves it. */
function forget(what, id) {
    known.value = known.value.filter((f) => f.id !== id);
    if (found.value[what]) found.value = { ...found.value, [what]: { ...found.value[what], rows: found.value[what].rows.filter((r) => r.id !== id) } };
}
const offShown = ref(50);
onMounted(() => pick(state.value.front_page_id));
const addKind = ref('text');
const addBlock = () => { editing.value.blocks.push(newBlock(addKind.value)); };
function moveBlock(i, by) {
    const b = editing.value.blocks;
    const j = i + by;
    if (j < 0 || j >= b.length) return;
    [b[i], b[j]] = [b[j], b[i]];
}
const removeBlock = (i) => { if (window.confirm(t('c_personal.sit_block_remove_confirm'))) editing.value.blocks.splice(i, 1); };
async function savePage() {
    const p = editing.value;
    const seo = state.value.search_ready && p.seo ? { seo_title: p.seo.title, seo_description: p.seo.description, share_file_id: p.seo.share || null, page_kind: p.seo.kind } : {};
    const members = state.value.members_ready ? { members_only: p.members_only || '' } : {};
    const j = await call(`/pages/${p.id}`, 'PUT', { title: p.title, slug: p.slug, blocks: p.blocks, ...seo, ...members }, t('c_personal.sit_page_saved'));
    if (j) pick(p.id);
}
async function removePage() {
    const p = editing.value;
    if (!p || !window.confirm(t('c_personal.sit_page_remove_confirm', { title: p.title }))) return;
    const j = await call(`/pages/${p.id}`, 'DELETE', null, t('c_personal.sit_page_removed'));
    if (j) { menu.value = copy(j.menu); front.value = j.front_page_id; pick(j.front_page_id); }
}

/* Pictures */
const upload = ref(null), uploadInMedia = ref(true);
async function addPicture() {
    const file = upload.value?.files?.[0];
    if (!file) return;
    const body = new FormData();
    body.append('file', file);
    body.append('in_media', uploadInMedia.value ? '1' : '0');
    const j = await call('/files', 'POST', body, t('c_personal.sit_picture_added'), true);
    if (j && upload.value) upload.value.value = '';
}
const setInMedia = async (f, on) => { if (await call(`/files/${f.id}`, 'PUT', { in_media: on }, t('c_personal.sit_saved'))) f.in_media = on; };
const removePicture = async (f) => {
    if (!window.confirm(t('c_personal.sit_picture_remove_confirm', { name: f.name }))) return;
    if (await call(`/files/${f.id}`, 'DELETE', null, t('c_personal.sit_picture_removed'))) forget('files', f.id);
};

/* Own host names */
const host = ref({ host: '', share: 'private', with_subdomains: false });
async function addHost() {
    const j = await call('/hosts', 'POST', host.value, t('c_personal.sit_host_added'));
    if (j) { host.value.host = ''; host.value.with_subdomains = false; }
}
const checked = ref({});
async function checkHost(h) {
    const j = await call(`/hosts/${h.id}/check`, 'POST', null, null);
    if (j && j.checked) checked.value = { ...checked.value, [h.id]: j.checked.message };
}
// W-1037: one verified host name is the main one; every other host name of the site redirects to it.
const setMain = (h) => call('/hosts/main', 'POST', { host: h ? h.id : null }, t(h ? 'c_personal.sit_host_main_saved' : 'c_personal.sit_host_main_cleared'));
const setShare = (h, share) => call(`/hosts/${h.id}`, 'PUT', { share }, t('c_personal.sit_saved'));
const removeHost = (h) => { if (window.confirm(t('c_personal.sit_host_remove_confirm', { host: h.host }))) call(`/hosts/${h.id}`, 'DELETE', null, t('c_personal.sit_host_removed')); };

// Lane R1: the two ways a host name is shared, for the radio group and the select of each host.
const shareChoices = computed(() => [
    { value: 'private', label: t('c_personal.sit_share_private') },
    { value: 'tree', label: t('c_personal.sit_share_tree') },
]);

/* Analytics */
const analyticsChoice = ref(state.value.analytics?.current || '');
const saveAnalytics = () => call('/analytics', 'PUT', { integration_id: analyticsChoice.value || null }, t('c_personal.sit_saved'));

/* Wave V, lane 10. W-1048: who each event of the owner's calendar is for. */
const setEventRule = (e, members) => call(`/events/${e.id}`, 'PUT', { members: members || null }, t('c_personal.sit_saved'));

/* W-1049: the entries of the forms. They are read when the owner asks for them. */
const entries = ref(null);
async function entryCall(path, method, data) {
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch(`${base.value}${path}`, { method, headers: { 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
async function loadEntries() {
    const j = await entryCall('/entries', 'POST', {});
    if (j) { entries.value = j; state.value.form_entries_new = 0; }
}
async function moreEntries() {
    const last = entries.value.entries[entries.value.entries.length - 1];
    const j = await entryCall('/entries', 'POST', { before: last.id });
    if (j) entries.value = { ...j, entries: [...entries.value.entries, ...j.entries] };
}
async function removeEntry(e) {
    if (!window.confirm(t('c_personal.sit5_entry_remove_confirm'))) return;
    const j = await entryCall(`/entries/${e.id}`, 'DELETE');
    if (j) entries.value = j;
}

/* W-1053: the edge cache of the site, through one of the editor's own Cloudflare connections. */
const edgeChoice = ref(state.value.edge?.current || '');
const saveEdge = () => call('/edge', 'PUT', { integration_id: edgeChoice.value || null }, t('c_personal.sit_saved'));

/* The whole site */
async function removeSite() {
    if (!window.confirm(t('c_personal.sit_remove_confirm', { title: state.value.title }))) return;
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch(base.value, { method: 'DELETE' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        window.location.href = '/settings/sites';
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <MePage :title="t('c_personal.sit_editor_title', { title: state.title })">
        <template #intro>{{ t('c_personal.sit_editor_intro', { owner: state.owner.label }) }}</template>
        <template #actions>
            <Btn as="a" :href="previewHref" target="_blank" rel="noopener" variant="secondary" size="sm"><Icon name="external-link" size="sm" />{{ t('c_personal.sit_preview') }}</Btn>
            <Link href="/settings/sites" class="btn btn--ghost btn--sm"><Icon name="arrow-left" size="sm" />{{ t('c_personal.sit_back') }}</Link>
        </template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok sit-note"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <div class="sit-editor">
            <!-- The thing being edited: one page of the site and its blocks. -->
            <section class="frame-card sit-zone" aria-labelledby="sit-page">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="file-text" size="sm" /></span><h2 id="sit-page">{{ t('c_personal.sit_page_title') }}</h2></div>
                <Field id="sit-pick" :label="t('c_personal.sit_f_pick_page')"><template #control="{ id }"><select :id="id" :value="editing?.id" class="select" @change="pick($event.target.value)">
                    <option v-for="p in state.pages" :key="p.id" :value="p.id">{{ p.title }}</option>
                </select></template></Field>
                <p v-if="!editing && busy" role="status">{{ t('c_zo_sites.big_loading') }}</p>
                <template v-if="editing">
                    <div class="me-form-pair">
                        <Field id="sit-p-title" :label="t('c_personal.sit_f_page_title')"><template #control="{ id }"><input :id="id" v-model="editing.title" class="field-input" type="text" maxlength="120" required></template></Field>
                        <Field id="sit-p-slug" :label="t('c_personal.sit_f_page_slug')" :hint="t('c_personal.sit_page_slug_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="editing.slug" class="field-input" type="text" maxlength="40" autocomplete="off" spellcheck="false" required :aria-describedby="describedBy"></template></Field>
                    </div>
                    <!-- W-1035: what a search engine and a link preview show for this page. -->
                    <details v-if="state.search_ready && editing.seo" class="sit-gap">
                        <summary>{{ t('c_personal.seo_page_title') }}</summary>
                        <Field id="sit-p-seo-title" :label="t('c_personal.seo_f_title')" :hint="t('c_personal.seo_title_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="editing.seo.title" class="field-input" type="text" maxlength="120" :aria-describedby="describedBy"></template></Field>
                        <Field id="sit-p-seo-desc" :label="t('c_personal.seo_f_description')" :hint="t('c_personal.seo_description_hint')"><template #control="{ id, describedBy }"><textarea :id="id" v-model="editing.seo.description" class="field-input" rows="2" maxlength="300" :aria-describedby="describedBy"></textarea></template></Field>
                        <div class="me-form-pair">
                            <Field id="sit-p-seo-share" :label="t('c_personal.seo_f_share')"><template #control="{ id }"><select :id="id" v-model="editing.seo.share" class="select">
                                <option value="">{{ t('c_personal.seo_share_none') }}</option>
                                <option v-for="f in files" :key="f.id" :value="f.id">{{ f.name }}</option>
                            </select></template></Field>
                            <Field id="sit-p-seo-kind" :label="t('c_personal.seo_f_kind')"><template #control="{ id }"><select :id="id" v-model="editing.seo.kind" class="select">
                                <option v-for="k in state.page_kinds" :key="k" :value="k">{{ t(`c_personal.seo_kind_${k}`) }}</option>
                            </select></template></Field>
                        </div>
                    </details>
                    <Field v-if="state.members_ready" id="sit-p-members" :label="t('c_personal.mem_f_page_for')" :hint="t('c_personal.mem_page_for_hint')"><template #control="{ id, describedBy }"><select :id="id" v-model="editing.members_only" class="select" :aria-describedby="describedBy">
                        <option value="">{{ t('c_personal.mem_for_everyone') }}</option>
                        <option value="members">{{ t('c_personal.mem_for_members') }}</option>
                        <option v-for="l in state.levels" :key="l.id" :value="l.id">{{ t('c_personal.mem_for_level', { level: l.name }) }}</option>
                    </select></template></Field>

                    <p v-if="editing.blocks.length === 0" class="muted">{{ t('c_personal.sit_no_blocks') }}</p>
                    <ol v-else class="sit-blocks">
                        <li v-for="(b, i) in editing.blocks" :key="b.id || `new-${i}`" class="sit-block" :aria-label="t(kindLabelKey(b.kind))">
                            <div class="sit-block-head">
                                <h3>{{ i + 1 }}. {{ t(kindLabelKey(b.kind)) }}</h3>
                                <span class="frame-row-end">
                                    <Btn size="sm" variant="ghost" :disabled="i === 0" @click="moveBlock(i, -1)"><Icon name="arrow-up" size="sm" />{{ t('c_personal.sit_move_up') }}</Btn>
                                    <Btn size="sm" variant="ghost" :disabled="i === editing.blocks.length - 1" @click="moveBlock(i, 1)"><Icon name="arrow-down" size="sm" />{{ t('c_personal.sit_move_down') }}</Btn>
                                    <Btn size="sm" variant="secondary" @click="removeBlock(i)">{{ t('c_personal.sit_block_remove') }}</Btn>
                                </span>
                            </div>
                            <BlockForm v-model:block="editing.blocks[i]" :files="files" :pages="state.pages" :calendars="state.calendars || []" :subjects="state.video_subjects || []" :gifts="state.gift_buttons || []" :followers="state.follower_accounts || []" :uid="`${editing.id}-${i}`" />
                        </li>
                    </ol>

                    <div class="sit-add">
                        <Field id="sit-add-kind" :label="t('c_personal.sit_f_add_block')"><template #control="{ id }"><select :id="id" v-model="addKind" class="select">
                            <option v-for="k in state.kinds.filter((x) => x in BLOCK_KINDS)" :key="k" :value="k">{{ t(kindLabelKey(k)) }}</option>
                        </select></template></Field>
                        <Btn variant="secondary" :disabled="editing.blocks.length >= state.limits.blocks" @click="addBlock"><Icon name="plus" size="sm" />{{ t('c_personal.sit_block_add') }}</Btn>
                    </div>
                    <div class="frame-card-foot">
                        <Btn variant="primary" :disabled="busy" @click="savePage">{{ t('c_personal.sit_page_save') }}</Btn>
                        <Btn variant="secondary" :disabled="busy || state.pages.length <= 1" @click="removePage">{{ t('c_personal.sit_page_remove') }}</Btn>
                    </div>
                </template>
            </section>

            <!-- Its controls: publishing, the menu of pages and the pictures. -->
            <div class="sit-zone">
                <section class="frame-card" aria-labelledby="sit-publish">
                    <div class="frame-card-head">
                        <span class="frame-mk sp-me" aria-hidden="true"><Icon name="globe" size="sm" /></span>
                        <h2 id="sit-publish">{{ t('c_personal.sit_publish_title') }}</h2>
                        <span v-if="state.published" class="frame-chip frame-chip--ok"><Icon name="globe" size="sm" />{{ t('c_personal.sit_state_published') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="file-text" size="sm" />{{ t('c_personal.sit_state_draft') }}</span>
                    </div>
                    <p class="muted">{{ t('c_personal.sit_publish_note') }}</p>
                    <p v-if="state.changed" class="frame-chip frame-chip--warn sit-note"><Icon name="clock" size="sm" />{{ t('c_personal.sit_changed_note') }}</p>
                    <p v-if="state.published">{{ t('c_personal.sit_public_at') }} <a :href="state.address" target="_blank" rel="noopener">{{ state.address }}</a></p>
                    <div class="frame-card-foot">
                        <Btn variant="primary" :disabled="busy" @click="publish">{{ t(state.published ? 'c_personal.sit_publish_again' : 'c_personal.sit_publish') }}</Btn>
                        <Btn v-if="state.published" variant="secondary" :disabled="busy" @click="unpublish">{{ t('c_personal.sit_unpublish') }}</Btn>
                    </div>
                </section>

                <section class="frame-card" aria-labelledby="sit-menu">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="menu" size="sm" /></span><h2 id="sit-menu">{{ t('c_personal.sit_menu_title') }}</h2></div>
                    <p class="muted">{{ t('c_personal.sit_menu_note') }}</p>
                    <ol v-if="menu.length" class="frame-list">
                        <li v-for="(id, i) in menu" :key="id" class="frame-row sit-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ i + 1 }}. {{ pagesById[id]?.title }}</span></span>
                            <span class="frame-row-end">
                                <Btn size="sm" variant="ghost" :disabled="i === 0" @click="moveInMenu(i, -1)"><Icon name="arrow-up" size="sm" />{{ t('c_personal.sit_move_up') }}</Btn>
                                <Btn size="sm" variant="ghost" :disabled="i === menu.length - 1" @click="moveInMenu(i, 1)"><Icon name="arrow-down" size="sm" />{{ t('c_personal.sit_move_down') }}</Btn>
                                <Btn size="sm" variant="secondary" @click="removeFromMenu(id)">{{ t('c_personal.sit_menu_hide') }}</Btn>
                            </span>
                        </li>
                    </ol>
                    <ul v-if="offMenu.length" class="frame-list">
                        <li v-for="p in offMenu.slice(0, offShown)" :key="p.id" class="frame-row sit-row">
                            <span class="frame-row-main"><span class="frame-row-s">{{ t('c_personal.sit_not_in_menu', { title: p.title }) }}</span></span>
                            <span class="frame-row-end"><Btn size="sm" variant="secondary" @click="addToMenu(p.id)">{{ t('c_personal.sit_menu_show') }}</Btn></span>
                        </li>
                    </ul>
                    <div v-if="offMenu.length > offShown"><Btn variant="ghost" @click="offShown += 50">{{ t('c_zo_sites.big_more') }}</Btn></div>
                    <form class="me-form sit-gap" @submit.prevent="saveMenu">
                        <Field id="sit-front" :label="t('c_personal.sit_f_front')"><template #control="{ id }"><select :id="id" v-model="front" class="select">
                            <option v-for="p in state.pages" :key="p.id" :value="p.id">{{ p.title }}</option>
                        </select></template></Field>
                        <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.sit_menu_save') }}</Btn></div>
                    </form>
                    <form class="me-form sit-gap" @submit.prevent="addPage">
                        <Field id="sit-new-page" :label="t('c_personal.sit_f_new_page')"><template #control="{ id }"><input :id="id" v-model="newPage.title" class="field-input" type="text" maxlength="120" required></template></Field>
                        <div><Btn variant="secondary" type="submit" :disabled="busy"><Icon name="plus" size="sm" />{{ t('c_personal.sit_page_add') }}</Btn></div>
                    </form>
                </section>

                <section class="frame-card" aria-labelledby="sit-pictures">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="image" size="sm" /></span><h2 id="sit-pictures">{{ t('c_personal.sit_pictures_title') }}</h2></div>
                    <p class="muted">{{ t('c_personal.sit_pictures_note', { mb: state.limits.picture_max_mb }) }}</p>
                    <EmptyState v-if="state.files.length === 0" icon="image" :title="t('c_me_posts.sit_no_pictures_t')" :body="t('c_me_posts.sit_no_pictures_b')" />
                    <form v-if="largeList('files')" class="sit-find" role="search" @submit.prevent="find('files')">
                        <Field id="sit-find-files" :label="t('c_zo_sites.big_f_find_pictures')" :hint="t('c_zo_sites.big_pictures_total', { n: state.files_total })"><template #control="{ id, describedBy }"><input :id="id" v-model="search.files" class="field-input" type="search" maxlength="120" :aria-describedby="describedBy"></template></Field>
                        <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_zo_sites.big_find') }}</Btn>
                    </form>
                    <p v-if="found.files && found.files.rows.length === 0" role="status">{{ t('c_zo_sites.big_none') }}</p>
                    <ul v-if="shownFiles.length" class="frame-list">
                        <li v-for="f in shownFiles" :key="f.id" class="frame-row sit-row">
                            <img :src="f.url" alt="" width="48" height="48" class="me-thumb">
                            <span class="frame-row-main"><span class="frame-row-t">{{ f.name }}</span></span>
                            <span class="frame-row-end">
                                <CheckboxField :model-value="f.in_media" @update:model-value="setInMedia(f, $event)">{{ t('c_personal.sit_in_media') }}</CheckboxField>
                                <Btn size="sm" variant="ghost" :disabled="busy" @click="removePicture(f)">{{ t('c_personal.sit_picture_remove') }}</Btn>
                            </span>
                        </li>
                    </ul>
                    <div v-if="moreOf('files')"><Btn variant="ghost" :disabled="busy" @click="find('files', true)">{{ t('c_zo_sites.big_more') }}</Btn></div>
                    <form class="me-form sit-gap" @submit.prevent="addPicture">
                        <Field id="sit-upload" :label="t('c_personal.sit_f_upload')"><template #control="{ id }"><input :id="id" ref="upload" class="field-input" type="file" accept="image/jpeg,image/png,image/gif,image/webp"></template></Field>
                        <CheckboxField v-model="uploadInMedia">{{ t('c_personal.sit_in_media') }}</CheckboxField>
                        <div><Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.sit_picture_add') }}</Btn></div>
                    </form>
                </section>
            </div>
        </div>

        <div class="frame-grid">
            <section class="frame-card" aria-labelledby="sit-settings">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sliders" size="sm" /></span><h2 id="sit-settings">{{ t('c_personal.sit_settings_title') }}</h2></div>
                <form class="me-form" @submit.prevent="saveSettings">
                    <Field id="sit-s-title" :label="t('c_personal.sit_f_site_title')"><template #control="{ id }"><input :id="id" v-model="settings.title" class="field-input" type="text" maxlength="120" required></template></Field>
                    <Field id="sit-s-desc" :label="t('c_personal.sit_f_description')" :hint="t('c_personal.sit_description_hint')"><template #control="{ id, describedBy }"><textarea :id="id" v-model="settings.description" class="field-input" rows="2" maxlength="300" :aria-describedby="describedBy"></textarea></template></Field>
                    <Field id="sit-s-slug" :label="t('c_personal.sit_f_slug')" :hint="t('c_personal.sit_slug_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="settings.slug" class="field-input" type="text" maxlength="40" autocomplete="off" spellcheck="false" required :aria-describedby="describedBy"></template></Field>
                    <div class="me-form-pair">
                        <Field id="sit-s-theme" :label="t('c_personal.sit_f_theme')"><template #control="{ id }"><select :id="id" v-model="settings.theme" class="select">
                            <option v-for="th in state.themes" :key="th" :value="th">{{ t(`c_personal.sit_theme_${th}`) }}</option>
                        </select></template></Field>
                        <Field id="sit-s-accent" :label="t('c_personal.sit_f_accent')"><template #control="{ id }"><select :id="id" v-model="settings.accent" class="select">
                            <option v-for="a in state.accents" :key="a" :value="a">{{ t(`c_personal.sit_accent_${a}`) }}</option>
                        </select></template></Field>
                    </div>
                    <template v-if="state.search_ready">
                        <Field id="sit-s-share" :label="t('c_personal.seo_f_site_share')" :hint="t('c_personal.seo_site_share_hint')"><template #control="{ id, describedBy }"><select :id="id" v-model="settings.share_file_id" class="select" :aria-describedby="describedBy">
                            <option :value="null">{{ t('c_personal.seo_share_none') }}</option>
                            <option v-for="f in files" :key="f.id" :value="f.id">{{ f.name }}</option>
                        </select></template></Field>
                        <CheckboxField v-model="settings.search_hidden">{{ t('c_personal.seo_hidden') }}</CheckboxField>
                    </template>
                    <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.sit_save') }}</Btn></div>
                </form>
            </section>

            <!-- W-1035: old addresses. A visitor to an old address goes to the page it names. -->
            <section v-if="state.search_ready" class="frame-card" aria-labelledby="sit-redirects">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="link" size="sm" /></span><h2 id="sit-redirects">{{ t('c_personal.seo_redirects_title') }}</h2></div>
                <p class="muted">{{ t('c_personal.seo_redirects_note') }}</p>
                <form v-if="largeList('redirects')" class="sit-find" role="search" @submit.prevent="find('redirects')">
                    <Field id="sit-find-redirects" :label="t('c_zo_sites.big_f_find_redirects')" :hint="t('c_zo_sites.big_redirects_total', { n: state.redirects_total })"><template #control="{ id, describedBy }"><input :id="id" v-model="search.redirects" class="field-input" type="search" maxlength="120" :aria-describedby="describedBy"></template></Field>
                    <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_zo_sites.big_find') }}</Btn>
                </form>
                <p v-if="found.redirects && found.redirects.rows.length === 0" role="status">{{ t('c_zo_sites.big_none') }}</p>
                <ul v-if="shownRedirects.length" class="frame-list">
                    <li v-for="r in shownRedirects" :key="r.id" class="frame-row sit-row">
                        <span class="frame-row-main"><span class="frame-row-t">{{ r.from }}</span><span class="frame-row-s">{{ r.to }}</span></span>
                        <span class="frame-row-end">
                            <span v-if="!r.live" class="frame-chip frame-chip--muted">{{ t('c_personal.sit_state_draft') }}</span>
                            <Btn size="sm" variant="ghost" :disabled="busy" @click="removeRedirect(r)">{{ t('c_personal.seo_redirect_remove') }}</Btn>
                        </span>
                    </li>
                </ul>
                <div v-if="moreOf('redirects')"><Btn variant="ghost" :disabled="busy" @click="find('redirects', true)">{{ t('c_zo_sites.big_more') }}</Btn></div>
                <form class="me-form sit-gap" @submit.prevent="addRedirect">
                    <div class="me-form-pair">
                        <Field id="sit-r-from" :label="t('c_personal.seo_f_from')"><template #control="{ id }"><input :id="id" v-model="redirect.from" class="field-input" type="text" maxlength="255" autocomplete="off" spellcheck="false" required></template></Field>
                        <Field id="sit-r-to" :label="t('c_personal.seo_f_to')" :hint="t('c_personal.seo_to_hint')"><template #control="{ id, describedBy }"><input :id="id" v-model="redirect.to" class="field-input" type="text" maxlength="255" autocomplete="off" spellcheck="false" required :aria-describedby="describedBy"></template></Field>
                    </div>
                    <div><Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.seo_redirect_add') }}</Btn></div>
                </form>
            </section>

            <section class="frame-card" aria-labelledby="sit-analytics">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="bar-chart" size="sm" /></span><h2 id="sit-analytics">{{ t('c_personal.sit_analytics_title') }}</h2></div>
                <p class="muted">{{ t('c_personal.sit_analytics_note') }}</p>
                <EmptyState v-if="state.analytics.choices.length === 0" icon="bar-chart" :title="t('c_me_posts.sit_analytics_none_t')" :body="t('c_personal.sit_analytics_none')">
                    <Link href="/connections/services/site_analytics/setup" class="btn btn--ghost btn--sm">{{ t('c_personal.sit_analytics_connect') }}</Link>
                </EmptyState>
                <form v-else class="me-form" @submit.prevent="saveAnalytics">
                    <Field id="sit-analytics-pick" :label="t('c_personal.sit_f_analytics')"><template #control="{ id }"><select :id="id" v-model="analyticsChoice" class="select">
                        <option value="">{{ t('c_personal.sit_analytics_off') }}</option>
                        <option v-for="c in state.analytics.choices" :key="c.id" :value="c.id" :disabled="!c.valid">{{ c.valid ? c.label : t('c_personal.sit_analytics_invalid', { label: c.label }) }}</option>
                    </select></template></Field>
                    <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.sit_save') }}</Btn></div>
                </form>
                <p v-if="state.analytics.active" class="frame-chip frame-chip--ok sit-note"><Icon name="check" size="sm" />{{ t('c_personal.sit_analytics_active') }}</p>
            </section>
        </div>

        <section v-if="state.event_members && (state.events || []).length > 0" class="frame-card" aria-labelledby="sit-events">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="calendar" size="sm" /></span><h2 id="sit-events">{{ t('c_personal.sit5_events_title') }}</h2></div>
            <p class="muted">{{ t('c_personal.sit5_events_members_note') }}</p>
            <ul class="frame-rows">
                <li v-for="e in state.events" :key="e.id" class="frame-row">
                    <div class="frame-row-main">
                        <h3 class="frame-row-t">{{ e.title }}</h3>
                        <p class="frame-row-d">{{ e.when }} · {{ e.calendar }}</p>
                    </div>
                    <Field :id="`sit-event-${e.id}`" :label="t('c_personal.sit5_event_for', { title: e.title })"><template #control="{ id }">
                        <select :id="id" class="select" :value="e.members" :disabled="busy" @change="setEventRule(e, $event.target.value)">
                            <option value="">{{ t('c_personal.sit5_for_everyone') }}</option>
                            <option value="members">{{ t('c_personal.sit5_for_members') }}</option>
                            <option v-for="l in state.event_levels" :key="l.id" :value="l.id">{{ t('c_personal.sit5_for_level', { level: l.name }) }}</option>
                        </select>
                    </template></Field>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="sit-entries">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="mail" size="sm" /></span><h2 id="sit-entries">{{ t('c_personal.sit5_entries_title') }}</h2></div>
            <p class="muted">{{ t('c_personal.sit5_entries_note') }}</p>
            <p v-if="state.form_entries_new > 0" class="frame-chip frame-chip--ok sit-note">{{ t('c_personal.sit5_entries_new', { n: state.form_entries_new }) }}</p>
            <div v-if="entries === null"><Btn variant="ghost" :disabled="busy" @click="loadEntries">{{ t('c_personal.sit5_entries_show') }}</Btn></div>
            <p v-else-if="entries.entries.length === 0" class="muted">{{ t('c_personal.sit5_entries_none') }}</p>
            <ul v-else class="frame-rows">
                <li v-for="e in entries.entries" :key="e.id" class="frame-row">
                    <div class="frame-row-main">
                        <h3 class="frame-row-t">{{ e.form }}</h3>
                        <p class="frame-row-d">{{ e.at }}</p>
                        <dl>
                            <template v-for="(a, i) in e.answers" :key="i"><dt>{{ a.label }}</dt><dd class="sit-entry-value">{{ a.value }}</dd></template>
                        </dl>
                    </div>
                    <Btn variant="ghost" size="sm" :disabled="busy" @click="removeEntry(e)">{{ t('c_personal.sit5_entry_remove') }}</Btn>
                </li>
            </ul>
            <div v-if="entries && entries.more"><Btn variant="ghost" :disabled="busy" @click="moreEntries">{{ t('c_personal.sit5_entries_more') }}</Btn></div>
        </section>

        <section v-if="state.edge && state.edge.ready" class="frame-card" aria-labelledby="sit-edge">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="globe" size="sm" /></span><h2 id="sit-edge">{{ t('c_personal.sit5_edge_title') }}</h2></div>
            <p class="muted">{{ t('c_personal.sit5_edge_note') }}</p>
            <EmptyState v-if="state.edge.choices.length === 0" icon="globe" :title="t('c_personal.sit5_edge_none_t')" :body="t('c_personal.sit5_edge_none')">
                <Link href="/connections/services/cloudflare/setup" class="btn btn--ghost btn--sm">{{ t('c_personal.sit_analytics_connect') }}</Link>
            </EmptyState>
            <form v-else class="me-form" @submit.prevent="saveEdge">
                <Field id="sit-edge-pick" :label="t('c_personal.sit5_f_edge')"><template #control="{ id }"><select :id="id" v-model="edgeChoice" class="select">
                    <option value="">{{ t('c_personal.sit5_edge_off') }}</option>
                    <option v-for="c in state.edge.choices" :key="c.id" :value="c.id" :disabled="!c.valid">{{ c.valid ? c.label : t('c_personal.sit5_edge_invalid', { label: c.label }) }}</option>
                </select></template></Field>
                <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.sit_save') }}</Btn></div>
            </form>
            <p v-if="state.edge.message" class="sit-note" :class="state.edge.ok ? 'frame-chip frame-chip--ok' : 'muted'" role="status">{{ state.edge.message }}</p>
        </section>

        <!-- W-1050: the toolkit requests have a page of their own. -->
        <section v-if="state.toolkit && state.toolkit.ready" class="frame-card" aria-labelledby="sit-toolkits">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="mail" size="sm" /></span><h2 id="sit-toolkits">{{ t('c_zo_sites.tkp_title') }}</h2></div>
            <p class="muted">{{ t('c_zo_sites.tkp_editor_note', { asked: state.toolkit.counts.asked, count: state.toolkit.counts.asked, approved: state.toolkit.counts.approved }) }}</p>
            <div><Link :href="`/settings/toolkits?site=${state.id}`" class="btn btn--ghost btn--sm">{{ t('c_zo_sites.tkp_open') }}</Link></div>
        </section>
        <!-- W-1107: the verification marks of the search services and the search figures. -->
        <SearchServicesCard v-if="state.search_services && state.search_services.ready" :data="state.search_services" :busy="busy" :call="call" />

        <section class="frame-card" aria-labelledby="sit-hosts">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="globe" size="sm" /></span><h2 id="sit-hosts">{{ t('c_personal.sit_hosts_title') }}</h2></div>
            <p class="muted">{{ t('c_personal.sit_hosts_note') }}</p>
            <p v-if="!state.host_target" class="frame-chip frame-chip--warn sit-note"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.sit_hosts_no_address') }}</p>
            <ul v-if="state.hosts.length" class="frame-list">
                <li v-for="h in state.hosts" :key="h.id" class="frame-row sit-host">
                    <div class="frame-row-main">
                        <h3 class="frame-row-t">{{ h.host }}</h3>
                        <p v-if="h.state === 'verified'">{{ t('c_personal.sit_host_opens') }} <a :href="h.address" target="_blank" rel="noopener">{{ h.address }}</a></p>
                        <p v-if="h.with_subdomains">{{ t('c_personal.sit_host_whole_domain', { host: h.host }) }}</p>
                        <p v-if="h.is_main" data-main-host>{{ t('c_personal.sit_host_main_note') }}</p>
                        <p v-if="h.note" class="muted">{{ h.note }}</p>
                        <p v-if="checked[h.id]" role="status">{{ checked[h.id] }}</p>
                        <div v-if="h.pointing" class="sit-records">
                            <p>{{ t('c_personal.sit_record_point') }}</p>
                            <div class="me-form-pair">
                                <Field :id="`sit-pt-${h.id}`" :label="t('c_personal.sit_record_type')"><template #control="{ id }"><input :id="id" class="field-input" type="text" readonly :value="h.pointing.type"></template></Field>
                                <Field :id="`sit-ph-${h.id}`" :label="t('c_personal.sit_record_host')"><template #control="{ id }"><input :id="id" class="field-input" type="text" readonly :value="h.pointing.host"></template></Field>
                                <Field :id="`sit-pv-${h.id}`" :label="t('c_personal.sit_record_value')"><template #control="{ id }"><input :id="id" class="field-input" type="text" readonly :value="h.pointing.value"></template></Field>
                            </div>
                            <div v-if="h.pointing_subdomains" class="me-form-pair">
                                <Field :id="`sit-wt-${h.id}`" :label="t('c_personal.sit_record_type')"><template #control="{ id }"><input :id="id" class="field-input" type="text" readonly :value="h.pointing_subdomains.type"></template></Field>
                                <Field :id="`sit-wh-${h.id}`" :label="t('c_personal.sit_record_host')"><template #control="{ id }"><input :id="id" class="field-input" type="text" readonly :value="h.pointing_subdomains.host"></template></Field>
                                <Field :id="`sit-wv-${h.id}`" :label="t('c_personal.sit_record_value')"><template #control="{ id }"><input :id="id" class="field-input" type="text" readonly :value="h.pointing_subdomains.value"></template></Field>
                            </div>
                        </div>
                        <div v-if="h.proof" class="sit-records">
                            <p>{{ t('c_personal.sit_record_proof') }}</p>
                            <div class="me-form-pair">
                                <Field :id="`sit-xh-${h.id}`" :label="t('c_personal.sit_record_host')"><template #control="{ id }"><input :id="id" class="field-input" type="text" readonly :value="h.proof.host"></template></Field>
                                <Field :id="`sit-xv-${h.id}`" :label="t('c_personal.sit_record_value')"><template #control="{ id }"><input :id="id" class="field-input" type="text" readonly :value="h.proof.value"></template></Field>
                            </div>
                        </div>
                        <p v-else class="muted">{{ t('c_personal.sit_record_owned') }}</p>
                        <Field :id="`sit-share-${h.id}`" :label="t('c_personal.sit_f_share')"><template #control="{ id }"><select :id="id" :value="h.share" class="select" @change="setShare(h, $event.target.value)">
                            <option v-for="c in shareChoices" :key="c.value" :value="c.value">{{ c.label }}</option>
                        </select></template></Field>
                    </div>
                    <span class="frame-row-end">
                        <span v-if="h.state === 'verified'" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.sit_host_verified') }}</span>
                        <span v-else class="frame-chip frame-chip--warn"><Icon name="clock" size="sm" />{{ t('c_personal.sit_host_pending') }}</span>
                        <span v-if="h.is_main" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.sit_host_main') }}</span>
                        <Btn v-if="h.is_main" variant="ghost" size="sm" :disabled="busy" @click="setMain(null)">{{ t('c_personal.sit_host_main_clear') }}</Btn>
                        <Btn v-else-if="h.state === 'verified'" variant="secondary" size="sm" :disabled="busy" @click="setMain(h)">{{ t('c_personal.sit_host_main_set') }}</Btn>
                        <Btn variant="primary" size="sm" :disabled="busy" @click="checkHost(h)">{{ t('c_personal.sit_host_check') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="removeHost(h)">{{ t('c_personal.sit_host_remove') }}</Btn>
                    </span>
                </li>
            </ul>
            <form class="me-form sit-gap" @submit.prevent="addHost">
                <Field id="sit-host" :label="t('c_personal.sit_f_host')"><template #control="{ id }"><input :id="id" v-model="host.host" class="field-input" type="text" maxlength="253" autocomplete="off" spellcheck="false" required :placeholder="t('c_personal.sit_host_sample')"></template></Field>
                <div><CheckboxField v-model="host.with_subdomains">{{ t('c_personal.sit_f_whole_domain') }}</CheckboxField><p class="muted">{{ t('c_personal.sit_f_whole_domain_help') }}</p></div>
                <fieldset class="sit-group">
                    <legend>{{ t('c_personal.sit_f_share') }}</legend>
                    <RadioGroup v-model="host.share" :options="shareChoices" />
                </fieldset>
                <div><Btn variant="secondary" type="submit" :disabled="busy"><Icon name="plus" size="sm" />{{ t('c_personal.sit_host_add') }}</Btn></div>
            </form>
        </section>

        <!-- W-1037: the site moves to another box in one file. -->
        <SiteMoveOut v-if="state.move_ready" :site-id="state.id" />

        <section class="frame-card" aria-labelledby="sit-remove">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="alert-triangle" size="sm" /></span><h2 id="sit-remove">{{ t('c_personal.sit_remove_title') }}</h2></div>
            <p class="muted">{{ t('c_personal.sit_remove_note') }}</p>
            <div><Btn variant="danger" :disabled="busy" @click="removeSite">{{ t('c_personal.sit_remove') }}</Btn></div>
        </section>
    </MePage>
</template>

<style scoped>
:deep(.muted) { color: var(--gov-fg-muted); }
.sit-note { justify-self: start; }
/* The editor: the page being edited on one side, its controls on the other; one column under 64rem. */
.sit-editor { display: grid; gap: var(--space-4); grid-template-columns: minmax(0, 1fr); align-items: start; }
@media (min-width: 64rem) { .sit-editor { grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); } }
.sit-zone { display: grid; gap: var(--space-4); min-inline-size: 0; align-content: start; }
section.sit-zone { gap: var(--space-3); }
.sit-zone p, .sit-host p { margin: 0; }
.sit-blocks { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-3); }
.sit-block { display: grid; gap: var(--space-2); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); min-inline-size: 0; }
.sit-block-head { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; justify-content: space-between; }
.sit-block-head h3 { margin: 0; font-size: var(--text-base); }
.sit-add { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: flex-end; }
.sit-row, .sit-host { flex-wrap: wrap; }
.sit-row .frame-row-main { flex: 1 1 10rem; }
.sit-host { align-items: flex-start; }
.sit-host .frame-row-main { flex: 1 1 20rem; gap: var(--space-2); }
.sit-host h3 { margin: 0; font-size: var(--text-base); }
.sit-records { display: grid; gap: var(--space-2); }
.sit-find { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: flex-end; }
.sit-gap { margin-block-start: var(--space-4); }
.sit-group { border: 1px solid var(--gov-border); border-radius: var(--radius-lg); padding: var(--space-3); margin: 0; min-inline-size: 0; }
.sit-group legend { font-weight: 600; padding-inline: var(--space-1); }
</style>
