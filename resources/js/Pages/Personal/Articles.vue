<script setup>
/**
 * Lane long-posts (W-0749): the articles page. A person writes long posts as themselves or for an
 * organization they act for: a title, a summary, a cover picture and a body of blocks. A draft is
 * read by its author only. Publishing gives it the chosen audience, the same audiences as any
 * post. A change after the first publish shows "edited". The person also sees who follows each
 * writer, and the newest articles of the writers they follow.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import BlockForm from '@/Components/Sites/BlockForm.vue';
import { BLOCK_KINDS, kindLabelKey, newBlock } from '@/Components/Sites/blockKinds.js';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

const props = defineProps({ view: Object });
const { t } = useI18n();
const state = ref(props.view);
const busy = ref(false), error = ref(''), notice = ref('');
const copy = (v) => JSON.parse(JSON.stringify(v));

async function request(url, method = 'GET', data = null, isForm = false) {
    busy.value = true; error.value = '';
    try {
        const headers = isForm ? { Accept: 'application/json' } : { 'Content-Type': 'application/json', Accept: 'application/json' };
        const r = await csrfFetch(url, { method, headers, body: isForm ? data : (data ? JSON.stringify(data) : undefined) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
const reload = async () => { const j = await request('/settings/articles/data'); if (j) state.value = j; };

/* Start a new article */
const start = ref({ writer: state.value.writers[0] ? `${state.value.writers[0].type}:${state.value.writers[0].id}` : '', title: '' });
async function create() {
    notice.value = '';
    const [writer_type, writer_id] = start.value.writer.split(':');
    const j = await request('/settings/articles', 'POST', { writer_type, writer_id, title: start.value.title });
    if (j) { start.value.title = ''; open(j); notice.value = t('c_personal.lpo_started'); await reload(); }
}

/* The article being edited: a copy, saved with "Save". */
const editing = ref(null);
function open(article) {
    editing.value = copy(article);
    // Lane R1: the editor comes into view when an article is opened from the list.
    if (typeof document !== 'undefined') requestAnimationFrame(() => document.getElementById('lpo-edit')?.scrollIntoView?.({ block: 'start' }));
    // Lane age-and-article: the community select shows the community a publish goes to.
    communityChoice.value = article.communities?.[0]?.id || '';
}
async function pick(id) { const j = await request(`/settings/articles/${id}`); if (j) open(j); }
const base = computed(() => (editing.value ? `/settings/articles/${editing.value.id}` : ''));
const isOrg = computed(() => editing.value?.writer?.type === 'organization');
// Lane age-and-article: a published article reaches a community only through Publish to a community.
const scopeChoices = computed(() => (isOrg.value ? ['public', 'organization', 'community'] : (editing.value?.scopes || []))
    .filter((s) => s !== 'community' || !editing.value.published || editing.value.scope === 'community'));
const refChoices = computed(() => {
    const a = state.value.audiences || {};
    const scope = editing.value?.scope;
    // The communities offered for this article: the person's, or the organization's registered place.
    if (scope === 'community') return editing.value?.communities || [];
    if (isOrg.value) return scope === 'organization' ? [{ id: editing.value.writer.id, name: editing.value.writer.label }] : [];
    return { household: a.households, organization: a.organizations, circle: a.circles }[scope] || [];
});
function setScope(scope) {
    editing.value.scope = scope;
    editing.value.scope_ref = refChoices.value[0]?.id || null;
}
const addKind = ref('text');
const addBlock = () => { editing.value.blocks.push(newBlock(addKind.value)); };
function moveBlock(i, by) {
    const b = editing.value.blocks;
    const j = i + by;
    if (j < 0 || j >= b.length) return;
    [b[i], b[j]] = [b[j], b[i]];
}
const removeBlock = (i) => { if (window.confirm(t('c_personal.lpo_block_remove_confirm'))) editing.value.blocks.splice(i, 1); };

async function save() {
    notice.value = '';
    const e = editing.value;
    const data = { title: e.title, summary: e.summary, cover_file_id: e.cover_file_id || null, blocks: e.blocks };
    if (e.scope) Object.assign(data, { scope: e.scope, scope_ref: e.scope === 'public' ? null : e.scope_ref });
    const j = await request(base.value, 'PUT', data);
    if (j) { open(j); notice.value = t('c_personal.lpo_saved'); await reload(); }
}
async function publish() {
    notice.value = '';
    // Lane age-and-article: a publish to a community is asked for again, because it cannot be undone.
    const toCommunity = editing.value.scope === 'community';
    if (toCommunity && !window.confirm(t('c_personal.aaa_art_confirm'))) return;
    if (!(await saveQuiet())) return;
    const j = await request(`${base.value}/publish`, 'POST', toCommunity ? { confirm_fixed: true } : null);
    if (j) { open(j); notice.value = t(j.mail_queued ? 'c_personal.lpo_published_mail' : 'c_personal.lpo_published'); await reload(); }
}
async function saveQuiet() {
    const e = editing.value;
    const data = { title: e.title, summary: e.summary, cover_file_id: e.cover_file_id || null, blocks: e.blocks };
    if (!e.published) Object.assign(data, { scope: e.scope, scope_ref: e.scope === 'public' ? null : e.scope_ref });
    const j = await request(base.value, 'PUT', data);
    if (j) open(j);
    return !!j;
}
/* Lane age-and-article (ruling 2026-12-14): an article already published elsewhere goes to a
   community offered for it. From then it cannot be edited or unpublished. */
const communityChoice = ref('');
const communities = computed(() => editing.value?.communities || []);
const scopeLabel = (s) => t(s === 'community' ? 'c_personal.aaa_art_scope_community' : `c_personal.lpo_scope_${s}`);
async function publishToCommunity() {
    notice.value = '';
    const ref_ = communityChoice.value;
    if (!ref_ || !window.confirm(t('c_personal.aaa_art_confirm'))) return;
    const j = await request(`${base.value}/publish`, 'POST', { scope: 'community', scope_ref: ref_, confirm_fixed: true });
    if (j) { open(j); notice.value = t('c_personal.aaa_art_published_community'); await reload(); }
}
async function unpublish() {
    if (!window.confirm(t('c_personal.lpo_unpublish_confirm'))) return;
    const j = await request(`${base.value}/unpublish`, 'POST');
    if (j) { open(j); notice.value = t('c_personal.lpo_unpublished'); await reload(); }
}
async function removeArticle() {
    if (!window.confirm(t('c_personal.lpo_remove_confirm', { title: editing.value.title }))) return;
    const j = await request(base.value, 'DELETE');
    if (j) { state.value = j; editing.value = null; notice.value = t('c_personal.lpo_removed'); }
}

/* Pictures are files of the article's post. */
const upload = ref(null);
async function addPicture() {
    const file = upload.value?.files?.[0];
    if (!file) return;
    const body = new FormData();
    body.append('file', file);
    const j = await request(`/posts/${editing.value.id}/files`, 'POST', body, true);
    if (j) { if (upload.value) upload.value.value = ''; await refreshFiles(); notice.value = t('c_personal.lpo_picture_added'); }
}
async function removePicture(f) {
    if (!window.confirm(t('c_personal.lpo_picture_remove_confirm', { name: f.name }))) return;
    const j = await request(`/posts/${editing.value.id}/files/${f.id}`, 'DELETE');
    if (j) await refreshFiles();
}
async function refreshFiles() {
    const j = await request(base.value);
    if (j) { editing.value.files = j.files; if (!j.files.some((f) => f.id === editing.value.cover_file_id)) editing.value.cover_file_id = ''; }
}

/* Followers of a writer */
const followersOf = ref(state.value.writers[0] ? `${state.value.writers[0].type}:${state.value.writers[0].id}` : '');
const followerData = ref(null);
async function loadFollowers() {
    const [writer_type, writer_id] = followersOf.value.split(':');
    const j = await request(`/settings/articles/followers?writer_type=${encodeURIComponent(writer_type)}&writer_id=${encodeURIComponent(writer_id)}`);
    if (j) followerData.value = j;
}

/* Writers I follow and their newest articles */
const feedPage = ref(1), feed = ref(null);
async function loadFeed(page = 1) {
    const j = await request(`/settings/articles/following?page=${page}`);
    if (j) { feed.value = j; feedPage.value = page; }
}
async function unfollow(w) {
    const j = await request('/settings/articles/follow', 'DELETE', { writer_type: w.type, writer_id: w.id });
    if (j) { state.value.following = j.following; notice.value = t('c_personal.lpo_unfollowed', { name: w.name }); }
}
const writerKey = (w) => `${w.type}:${w.id}`;
</script>

<template>
    <MePage page="settings-articles" :title="t('c_personal.lpo_title')">
        <template #intro>{{ t('c_personal.lpo_intro') }}</template>
        <template #actions>
            <a v-if="state.ready" href="#lpo-new" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_personal.lpo_new_title') }}</a>
            <Link href="/settings" class="btn btn--ghost btn--sm"><Icon name="sliders" size="sm" />{{ t('c_me.all_settings') }}</Link>
        </template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok lpo-note"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <EmptyState v-if="!state.ready" icon="file-text" :title="t('c_me_posts.lpo_not_ready_t')" :body="t('c_personal.lpo_not_ready')" />

        <template v-else>
            <div class="frame-grid">
                <section class="frame-card" aria-labelledby="lpo-new">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="lpo-new">{{ t('c_personal.lpo_new_title') }}</h2></div>
                    <form class="me-form" @submit.prevent="create">
                        <Field id="lpo-writer" :label="t('c_personal.lpo_f_writer')" :hint="t('c_personal.lpo_writer_hint')"><template #control="{ id, describedBy }"><select :id="id" v-model="start.writer" class="select" :aria-describedby="describedBy">
                            <option v-for="w in state.writers" :key="writerKey(w)" :value="writerKey(w)">{{ w.label }}</option>
                        </select></template></Field>
                        <Field id="lpo-new-title" :label="t('c_personal.lpo_f_title')"><template #control="{ id }"><input :id="id" v-model="start.title" class="field-input" type="text" maxlength="160" required></template></Field>
                        <div><Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.lpo_start') }}</Btn></div>
                    </form>
                </section>

                <section class="frame-card" aria-labelledby="lpo-mine">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="file-text" size="sm" /></span><h2 id="lpo-mine">{{ t('c_personal.lpo_mine_title') }}</h2></div>
                    <EmptyState v-if="state.articles.length === 0" icon="file-text" :title="t('c_personal.lpo_none')" :body="t('c_me_posts.lpo_none_body')">
                        <a href="#lpo-new" class="btn btn--ghost btn--sm">{{ t('c_personal.lpo_new_title') }}</a>
                    </EmptyState>
                    <ul v-else class="frame-list">
                        <li v-for="a in state.articles" :key="a.id" class="frame-row lpo-row">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ a.title }}</span>
                                <span v-if="a.edited" class="frame-row-s">{{ t('c_personal.lpo_edited') }}</span>
                            </span>
                            <span class="frame-row-end">
                                <span v-if="a.published" class="frame-chip frame-chip--ok"><Icon name="globe" size="sm" />{{ t('c_personal.lpo_state_published') }}</span>
                                <span v-else class="frame-chip frame-chip--muted"><Icon name="file-text" size="sm" />{{ t('c_personal.lpo_state_draft') }}</span>
                                <Btn as="a" size="sm" variant="ghost" :href="a.address" target="_blank" rel="noopener"><Icon name="external-link" size="sm" />{{ t('c_personal.lpo_open_page') }}</Btn>
                                <Btn size="sm" variant="secondary" :disabled="busy" :aria-current="editing?.id === a.id ? 'true' : undefined" @click="pick(a.id)">{{ t(a.fixed ? 'c_personal.aaa_art_view' : 'c_personal.lpo_edit') }}</Btn>
                            </span>
                        </li>
                    </ul>
                </section>
            </div>

            <section v-if="editing" class="frame-card" aria-labelledby="lpo-edit">
                <div class="frame-card-head">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon name="file-text" size="sm" /></span>
                    <h2 id="lpo-edit">{{ t('c_personal.lpo_edit_title', { title: editing.title }) }}</h2>
                    <span v-if="editing.published" class="frame-chip frame-chip--ok"><Icon name="globe" size="sm" />{{ t('c_personal.lpo_state_published') }}</span>
                    <span v-else class="frame-chip frame-chip--muted"><Icon name="file-text" size="sm" />{{ t('c_personal.lpo_state_draft') }}</span>
                </div>
                <!-- Lane age-and-article: an article published to a community is read only. -->
                <p v-if="editing.fixed" role="status" class="frame-chip frame-chip--info lpo-note"><Icon name="lock" size="sm" />{{ t('c_personal.aaa_art_fixed') }}</p>
                <fieldset :disabled="editing.fixed" class="lpo-editor">
                    <!-- The article itself: its title, summary and blocks. -->
                    <div class="lpo-zone">
                        <Field id="lpo-e-title" :label="t('c_personal.lpo_f_title')"><template #control="{ id }"><input :id="id" v-model="editing.title" class="field-input" type="text" maxlength="160" required></template></Field>
                        <Field id="lpo-e-summary" :label="t('c_personal.lpo_f_summary')" :hint="t('c_personal.lpo_summary_hint')"><template #control="{ id, describedBy }"><textarea :id="id" v-model="editing.summary" class="field-input" rows="2" maxlength="400" :aria-describedby="describedBy"></textarea></template></Field>

                        <h3 class="lpo-sub">{{ t('c_personal.lpo_body_title') }}</h3>
                        <p v-if="editing.blocks.length === 0" class="muted">{{ t('c_personal.lpo_no_blocks') }}</p>
                        <ol v-else class="lpo-blocks">
                            <li v-for="(b, i) in editing.blocks" :key="b.id || `new-${i}`" class="lpo-block" :aria-label="t(kindLabelKey(b.kind))">
                                <div class="lpo-block-head">
                                    <h4>{{ i + 1 }}. {{ t(kindLabelKey(b.kind)) }}</h4>
                                    <span class="frame-row-end">
                                        <Btn size="sm" variant="ghost" :disabled="i === 0" @click="moveBlock(i, -1)"><Icon name="arrow-up" size="sm" />{{ t('c_personal.sit_move_up') }}</Btn>
                                        <Btn size="sm" variant="ghost" :disabled="i === editing.blocks.length - 1" @click="moveBlock(i, 1)"><Icon name="arrow-down" size="sm" />{{ t('c_personal.sit_move_down') }}</Btn>
                                        <Btn size="sm" variant="secondary" @click="removeBlock(i)">{{ t('c_personal.lpo_block_remove') }}</Btn>
                                    </span>
                                </div>
                                <BlockForm v-model:block="editing.blocks[i]" :files="editing.files" :pages="[]" :uid="`lpo-${editing.id}-${i}`" />
                            </li>
                        </ol>
                        <div class="lpo-add">
                            <Field id="lpo-add-kind" :label="t('c_personal.lpo_f_add_block')"><template #control="{ id }"><select :id="id" v-model="addKind" class="select">
                                <option v-for="k in editing.kinds.filter((x) => x in BLOCK_KINDS)" :key="k" :value="k">{{ t(kindLabelKey(k)) }}</option>
                            </select></template></Field>
                            <Btn variant="secondary" :disabled="editing.blocks.length >= editing.limits.blocks" @click="addBlock"><Icon name="plus" size="sm" />{{ t('c_personal.lpo_block_add') }}</Btn>
                        </div>
                    </div>

                    <!-- Its controls: who reads it, its pictures, and publishing. -->
                    <div class="lpo-zone">
                        <p class="muted">{{ t('c_personal.lpo_writer_is', { name: editing.writer.label }) }}</p>
                        <p>{{ t('c_personal.lpo_address_is') }} <a :href="editing.address" target="_blank" rel="noopener">{{ editing.address }}</a></p>
                        <p v-if="editing.edited_at" class="muted">{{ t('c_personal.lpo_edited_note') }}</p>

                        <fieldset class="lpo-group">
                            <legend>{{ t('c_personal.lpo_f_audience') }}</legend>
                            <p class="muted">{{ t(editing.published ? 'c_personal.lpo_audience_published' : 'c_personal.lpo_audience_draft') }}</p>
                            <Field id="lpo-e-scope" :label="t('c_personal.lpo_f_who')"><template #control="{ id }"><select :id="id" :value="editing.scope" class="select" @change="setScope($event.target.value)">
                                <option v-for="s in scopeChoices" :key="s" :value="s">{{ scopeLabel(s) }}</option>
                            </select></template></Field>
                            <Field v-if="editing.scope !== 'public'" id="lpo-e-ref" :label="t('c_personal.lpo_f_which')"><template #control="{ id }"><select :id="id" v-model="editing.scope_ref" class="select">
                                <option v-for="g in refChoices" :key="g.id" :value="g.id">{{ g.name }}</option>
                            </select></template></Field>
                            <p v-if="editing.scope !== 'public' && refChoices.length === 0" class="muted">{{ t('c_personal.lpo_no_groups') }}</p>
                            <p v-if="editing.scope === 'community' && !editing.fixed" class="frame-chip frame-chip--warn lpo-note"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.aaa_art_warn') }}</p>
                        </fieldset>

                        <fieldset class="lpo-group">
                            <legend>{{ t('c_personal.lpo_pictures_title') }}</legend>
                            <p class="muted">{{ t('c_personal.lpo_pictures_note', { n: editing.limits.pictures, mb: editing.limits.picture_max_mb }) }}</p>
                            <ul v-if="editing.files.length" class="frame-list">
                                <li v-for="f in editing.files" :key="f.id" class="frame-row">
                                    <img :src="f.url" alt="" width="48" height="48" class="me-thumb">
                                    <span class="frame-row-main"><span class="frame-row-t">{{ f.name }}</span></span>
                                    <span class="frame-row-end"><Btn size="sm" variant="ghost" :disabled="busy" @click="removePicture(f)">{{ t('c_personal.lpo_picture_remove') }}</Btn></span>
                                </li>
                            </ul>
                            <form class="me-form" @submit.prevent="addPicture">
                                <Field id="lpo-upload" :label="t('c_personal.lpo_f_upload')"><template #control="{ id }"><input :id="id" ref="upload" class="field-input" type="file" accept="image/jpeg,image/png,image/gif,image/webp"></template></Field>
                                <div><Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.lpo_picture_add') }}</Btn></div>
                            </form>
                            <Field id="lpo-e-cover" :label="t('c_personal.lpo_f_cover')"><template #control="{ id }"><select :id="id" v-model="editing.cover_file_id" class="select">
                                <option value="">{{ t('c_personal.lpo_no_cover') }}</option>
                                <option v-for="f in editing.files" :key="f.id" :value="f.id">{{ f.name }}</option>
                            </select></template></Field>
                        </fieldset>

                        <div v-if="!editing.fixed" class="frame-card-foot">
                            <Btn variant="primary" :disabled="busy" @click="save">{{ t('c_personal.lpo_save') }}</Btn>
                            <Btn v-if="!editing.published" variant="primary" :disabled="busy" @click="publish"><Icon name="globe" size="sm" />{{ t('c_personal.lpo_publish') }}</Btn>
                            <Btn v-else variant="secondary" :disabled="busy" @click="unpublish">{{ t('c_personal.lpo_unpublish') }}</Btn>
                            <Btn variant="danger" :disabled="busy" @click="removeArticle">{{ t('c_personal.lpo_remove') }}</Btn>
                        </div>
                        <!-- Lane age-and-article: a published article may also go to a community, once. -->
                        <div v-if="editing.published && !editing.fixed && communities.length" class="lpo-group">
                            <p class="frame-chip frame-chip--warn lpo-note"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.aaa_art_warn') }}</p>
                            <Field id="lpo-e-community" :label="t('c_personal.aaa_art_f_community')"><template #control="{ id }"><select :id="id" v-model="communityChoice" class="select">
                                <option v-for="g in communities" :key="g.id" :value="g.id">{{ g.name }}</option>
                            </select></template></Field>
                            <div><Btn variant="secondary" :disabled="busy" @click="publishToCommunity"><Icon name="landmark" size="sm" />{{ t('c_personal.aaa_art_to_community') }}</Btn></div>
                        </div>
                        <p class="muted"><Icon :name="state.mail_available ? 'mail' : 'info'" size="sm" /> {{ t(state.mail_available ? 'c_personal.lpo_mail_on' : 'c_personal.lpo_mail_off') }}</p>
                    </div>
                </fieldset>
            </section>

            <div class="frame-grid">
                <section class="frame-card" aria-labelledby="lpo-followers">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="users" size="sm" /></span><h2 id="lpo-followers">{{ t('c_personal.lpo_followers_title') }}</h2></div>
                    <p class="muted">{{ t('c_personal.lpo_followers_note') }}</p>
                    <form class="me-form" @submit.prevent="loadFollowers">
                        <Field id="lpo-followers-of" :label="t('c_personal.lpo_f_writer')"><template #control="{ id }"><select :id="id" v-model="followersOf" class="select">
                            <option v-for="w in state.writers" :key="writerKey(w)" :value="writerKey(w)">{{ w.label }}</option>
                        </select></template></Field>
                        <div><Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.lpo_followers_show') }}</Btn></div>
                    </form>
                    <template v-if="followerData">
                        <ul class="me-counts">
                            <li class="frame-chip frame-chip--muted"><Icon name="users" size="sm" />{{ t('c_personal.lpo_followers_count', { n: followerData.count }) }}</li>
                            <li class="frame-chip frame-chip--muted"><Icon name="mail" size="sm" />{{ t('c_personal.lpo_mail_readers_count', { n: followerData.mail_readers }) }}</li>
                        </ul>
                        <ul v-if="followerData.people.length" class="frame-list">
                            <li v-for="(p, i) in followerData.people" :key="i" class="frame-row">
                                <span class="frame-row-main"><span class="frame-row-t">{{ p.name }}</span><span class="frame-row-s">{{ t('c_personal.lpo_since', { date: p.since }) }}</span></span>
                            </li>
                        </ul>
                    </template>
                </section>

                <section class="frame-card" aria-labelledby="lpo-following">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="book-open" size="sm" /></span><h2 id="lpo-following">{{ t('c_personal.lpo_following_title') }}</h2></div>
                    <p class="muted">{{ t('c_personal.lpo_following_note') }}</p>
                    <EmptyState v-if="state.following.length === 0" icon="book-open" :title="t('c_personal.lpo_following_none')" :body="t('c_me_posts.lpo_following_none_body')" />
                    <template v-else>
                        <ul class="frame-list">
                            <li v-for="w in state.following" :key="writerKey(w)" class="frame-row">
                                <span class="frame-row-main"><span class="frame-row-t">{{ w.name }}</span></span>
                                <span class="frame-row-end"><Btn size="sm" variant="ghost" :disabled="busy" @click="unfollow(w)">{{ t('c_personal.lpo_unfollow') }}</Btn></span>
                            </li>
                        </ul>
                        <div class="frame-card-foot"><Btn variant="secondary" :disabled="busy" @click="loadFeed(1)">{{ t('c_personal.lpo_feed_show') }}</Btn></div>
                    </template>
                    <template v-if="feed">
                        <p v-if="feed.articles.length === 0" class="muted">{{ t('c_personal.lpo_feed_empty') }}</p>
                        <ul v-else class="frame-list">
                            <li v-for="a in feed.articles" :key="a.id" class="frame-row">
                                <span class="frame-row-main">
                                    <a :href="a.url" class="frame-row-t">{{ a.title }}</a>
                                    <span class="frame-row-s">{{ a.writer }} · {{ a.date }}<template v-if="a.edited"> {{ t('c_personal.lpo_edited') }}</template></span>
                                    <span v-if="a.summary">{{ a.summary }}</span>
                                </span>
                            </li>
                        </ul>
                        <div class="frame-card-foot">
                            <Btn v-if="feedPage > 1" variant="ghost" :disabled="busy" @click="loadFeed(feedPage - 1)"><Icon name="chevron-left" size="sm" />{{ t('c_personal.lpo_newer') }}</Btn>
                            <Btn v-if="feed.more" variant="ghost" :disabled="busy" @click="loadFeed(feedPage + 1)">{{ t('c_personal.lpo_older') }}<Icon name="chevron-right" size="sm" /></Btn>
                        </div>
                    </template>
                </section>
            </div>
        </template>
    </MePage>
</template>

<style scoped>
:deep(.muted) { color: var(--gov-fg-muted); }
.lpo-note { justify-self: start; }
.lpo-row { flex-wrap: wrap; }
.lpo-row .frame-row-main { flex: 1 1 14rem; }
/* The editor: the article on one side, its controls on the other; one column under 56rem. */
.lpo-editor { display: grid; gap: var(--space-5); grid-template-columns: minmax(0, 1fr); align-items: start; border: 0; padding: 0; margin: 0; min-inline-size: 0; }
@media (min-width: 56rem) { .lpo-editor { grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); } }
.lpo-zone { display: grid; gap: var(--space-3); min-inline-size: 0; align-content: start; }
.lpo-zone p { margin: 0; }
.lpo-sub { margin: var(--space-2) 0 0; font-size: var(--text-base); }
.lpo-blocks { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-3); }
.lpo-block { display: grid; gap: var(--space-2); padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); min-inline-size: 0; }
.lpo-block-head { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; justify-content: space-between; }
.lpo-block-head h4 { margin: 0; font-size: var(--text-base); }
.lpo-add { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: flex-end; }
.lpo-group { display: grid; gap: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); padding: var(--space-3); margin: 0; min-inline-size: 0; }
.lpo-group legend { font-weight: 600; padding-inline: var(--space-1); }
</style>
