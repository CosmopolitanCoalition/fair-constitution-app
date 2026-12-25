<script setup>
/**
 * The posts page. A person writes a post and chooses who reads it: only me, a household, an
 * organization, a circle of named people, a community, or everyone on this box. The feed shows
 * the posts of every audience the person belongs to, newest first. Replies and reactions are read
 * by the same people as the post. The author can make the audience smaller or delete the post.
 * A reader can hide a post from their own feed or report it.
 */
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { useDraft } from '@/composables/useDraft';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
// Lane posts-reach: files in posts, and posts from linked nodes.
import PostFiles from '@/Components/Posts/PostFiles.vue';
import PostImport from '@/Components/Posts/PostImport.vue'; // W-0827: posts from another platform, at their original dates.
import LinkedPosts from '@/Components/Posts/LinkedPosts.vue';
// W-1114: an own post goes to outside accounts as drafts, and to the followers of the open profile.
import RepostPanel from '@/Components/Social/RepostPanel.vue';
import OpenPostState from '@/Components/Social/OpenPostState.vue';
const reposting = ref('');
// Lane post-kinds: the views of the page (short videos, pictures, text, long videos, live), and what the browser reads of a video.
import PostKindViews from '@/Components/Posts/PostKindViews.vue';
import { videoFacts } from '@/lib/postKinds';
// Lane feed-sources (W-0752): the feed by source. The chips choose; the choice is kept per person.
import FeedSourceChips from '@/Components/Posts/FeedSourceChips.vue';
import { sourceQuery, sourcesIn } from '@/lib/feedSources';
const view = ref('all');
const sources = ref([]);
const sourceList = ref([]);
const quiet = ref([]);
const newDays = ref(7);
let sourcesReady = false;
async function readBySource() {
    const j = await call(`/feed?limit=20${sourceQuery(sources.value)}`, 'GET');
    if (!j) return;
    posts.value = j.data || []; next.value = j.next || null;
    quiet.value = sourcesIn(sourceList.value, j.quiet || []);
    if ((j.dropped || []).length) sources.value = sources.value.filter(k => !j.dropped.includes(k));
}
async function keepChoice() {
    if (!sourcesReady) return;
    try {
        await csrfFetch('/posts/sources', { method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ sources: sources.value, view: view.value }) });
    } catch { /* The choice is a convenience. The feed works without it. */ }
}
function onSourcesLoaded({ choice, sources: list, newDays: days }) {
    sourceList.value = list; newDays.value = days;
    if (choice.view && choice.view !== view.value) view.value = choice.view;
    // The watcher below reads the feed for the kept sources.
    if ((choice.sources || []).length) sources.value = choice.sources;
    sourcesReady = true;
}
watch(sources, () => { if (sourcesReady) { readBySource(); keepChoice(); } });
watch(view, () => keepChoice());
const sourceParam = computed(() => sources.value.join(','));

const props = defineProps({ feed: Object, audiences: Object, circles: Array, reactions: Array, reports: Array, fileLimits: Object, postKinds: Object });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const posts = ref(props.feed?.data || []);
const next = ref(props.feed?.next || null);
const audiences = ref(props.audiences || { households: [], organizations: [], communities: [], circles: [] });
const circles = ref(props.circles || []);
const reports = ref(props.reports || []);
const busy = ref(false), error = ref(''), notice = ref('');
const draft = ref({ body: '', audience: 'me:' });
const open = ref({}); // post id -> { post, replies } once the replies are loaded
const replyText = ref({}); // post id -> text
const reportText = ref({}); // post id -> text, present while the report box is open
const lastHidden = ref(null);
const newCircle = ref('');
const circleEmail = ref({}); // circle id -> email

// The unsent post follows the person to their next screen, with the audience they chose.
const unsent = useDraft(() => 'post:new', {
    get: () => ({ text: draft.value.body, fields: draft.value.body.trim() ? { audience: draft.value.audience } : {} }),
    set: d => {
        const audience = d.fields?.audience;
        draft.value = { body: d.text || '', audience: options.value.some(o => o.value === audience) ? audience : draft.value.audience };
    },
});

// How wide each audience is. A post only moves to a smaller one.
const WIDTH = { me: 0, circle: 1, household: 1, organization: 1, community: 2, public: 3 };
const options = computed(() => [
    { value: 'me:', scope: 'me', label: t('c_personal.cpo_scope_me') },
    ...audiences.value.households.map(h => ({ value: `household:${h.id}`, scope: 'household', label: t('c_personal.cpo_scope_household', { name: h.name }) })),
    ...audiences.value.organizations.map(o => ({ value: `organization:${o.id}`, scope: 'organization', label: t('c_personal.cpo_scope_organization', { name: o.name }) })),
    ...audiences.value.circles.map(c => ({ value: `circle:${c.id}`, scope: 'circle', label: t('c_personal.cpo_scope_circle', { name: c.name }) })),
    ...audiences.value.communities.map(c => ({ value: `community:${c.id}`, scope: 'community', label: t('c_personal.cpo_scope_community', { name: c.name }) })),
    { value: 'public:', scope: 'public', label: t('c_personal.cpo_scope_public') },
]);
const split = value => { const i = value.indexOf(':'); return { scope: value.slice(0, i), scope_ref: value.slice(i + 1) || null }; };
const narrower = p => options.value.filter(o => WIDTH[o.scope] < WIDTH[p.scope] && o.scope !== 'community');
const audienceLabel = p => (p.scope_name ? t(`c_personal.cpo_scope_${p.scope}`, { name: p.scope_name }) : t(`c_personal.cpo_plain_${p.scope}`));
const when = iso => { const d = new Date(iso); return Number.isNaN(d.getTime()) ? '' : localeFmt.date(d); };

async function call(path, method, data) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/posts${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
// Puts a changed post back in the list and in its open thread.
function place(thread) {
    if (!thread?.post) return;
    const i = posts.value.findIndex(p => p.id === thread.post.id);
    if (i >= 0) posts.value[i] = thread.post; else posts.value.unshift(thread.post);
    if (open.value[thread.post.id]) open.value[thread.post.id] = thread;
}
async function send() {
    const j = await call('', 'POST', { body: draft.value.body, ...split(draft.value.audience) });
    if (j) { place(j); draft.value.body = ''; unsent.sent(); notice.value = t('c_personal.cpo_posted'); await sendFiles(j.post.id); }
}
// Lane posts-reach: the files chosen for a new post are added one by one after the post is written.
const chosen = ref([]);
const fileInput = ref(null);
const accept = computed(() => (props.fileLimits?.endings || []).map(e => `.${e}`).join(','));
async function sendFiles(postId) {
    const files = chosen.value;
    chosen.value = [];
    if (fileInput.value) fileInput.value.value = '';
    for (const f of files) {
        busy.value = true; error.value = '';
        try {
            const form = new FormData();
            form.append('file', f);
            // Lane post-kinds: the length and shape of a video, so the post lands in the right view.
            const facts = await videoFacts(f);
            if (facts) { form.append('seconds', String(facts.seconds)); form.append('width', String(facts.width)); form.append('height', String(facts.height)); }
            const r = await csrfFetch(`/posts/${postId}/files`, { method: 'POST', headers: { Accept: 'application/json' }, body: form });
            const j = await r.json().catch(() => ({}));
            if (!r.ok) throw new Error(t('c_personal.prc_file_failed', { name: f.name, why: j.message || t('c_personal.failed') }));
            place(j);
        } catch (e) { error.value = e.message; } finally { busy.value = false; }
    }
}
async function more() {
    const j = await call(`/feed?after=${encodeURIComponent(next.value)}${sourceQuery(sources.value)}`, 'GET'); // Lane feed-sources: the same sources.
    if (j) { posts.value.push(...j.data); next.value = j.next; }
}
async function toggle(p) {
    if (open.value[p.id]) { delete open.value[p.id]; return; }
    const j = await call(`/${p.id}`, 'GET');
    if (j) open.value[p.id] = j;
}
async function reply(p) {
    const j = await call(`/${p.id}/replies`, 'POST', { body: replyText.value[p.id] || '' });
    if (j) { open.value[p.id] = j; place(j); replyText.value[p.id] = ''; }
}
async function react(p, kind) {
    const j = await call(`/${p.id}/react`, 'POST', { kind: p.my_reaction === kind ? '' : kind });
    if (j) place(j);
}
async function narrow(p, value) {
    if (!value) return;
    const j = await call(`/${p.id}`, 'PATCH', split(value));
    if (j) { place(j); notice.value = t('c_personal.cpo_narrowed'); }
}
async function remove(p, parent = null) {
    const j = await call(`/${p.id}`, 'DELETE');
    if (!j) return;
    if (parent) { const again = await call(`/${parent.id}`, 'GET'); if (again) { open.value[parent.id] = again; place(again); } return; }
    posts.value = posts.value.filter(x => x.id !== p.id);
    delete open.value[p.id];
}
async function hide(p) {
    const j = await call(`/${p.id}/hide`, 'POST');
    if (j) { posts.value = posts.value.filter(x => x.id !== p.id); lastHidden.value = p; }
}
async function unhide() {
    const p = lastHidden.value;
    const j = await call(`/${p.id}/hide`, 'DELETE');
    if (j) { posts.value.unshift(p); posts.value.sort((a, b) => (a.at < b.at ? 1 : -1)); lastHidden.value = null; }
}
async function report(p) {
    const j = await call(`/${p.id}/report`, 'POST', { reason: reportText.value[p.id] || '' });
    if (j) { delete reportText.value[p.id]; notice.value = t('c_personal.cpo_reported'); }
}
async function decide(r, action) {
    const j = await call(`/reports/${r.id}`, 'POST', { action });
    if (j) reports.value = j.data;
}
// Circles. After a change the list of audiences is read again, so the new circle can be chosen.
async function circleCall(path, method, data) {
    const j = await call(`/circles${path}`, method, data);
    if (!j) return false;
    circles.value = j.data;
    const a = await call('/audiences', 'GET');
    if (a) audiences.value = a;
    return true;
}
const addCircle = () => circleCall('', 'POST', { name: newCircle.value }).then(ok => { if (ok) newCircle.value = ''; });
const addMember = c => circleCall(`/${c.id}/members`, 'POST', { email: circleEmail.value[c.id] || '' }).then(ok => { if (ok) circleEmail.value[c.id] = ''; });
const dropMember = (c, m) => circleCall(`/${c.id}/members/${m.user_id}`, 'DELETE');
const dropCircle = c => circleCall(`/${c.id}`, 'DELETE');
// Lane R1: the mark of each audience, beside its word.
const SCOPE_ICON = { me: 'lock', household: 'home', organization: 'building', circle: 'users', community: 'landmark', public: 'globe' };
const scopeIcon = scope => SCOPE_ICON[scope] || 'users';
</script>

<template>
    <MePage page="posts" :title="t('c_personal.cpo_title')">
        <template #intro>{{ t('c_personal.cpo_intro') }}</template>
        <template #actions>
            <a href="#cpo-write" class="btn btn--primary btn--sm"><Icon name="plus" size="sm" />{{ t('c_personal.cpo_write') }}</a>
            <a href="/workspace/post-archive" class="btn btn--ghost btn--sm"><Icon name="folder" size="sm" />{{ t('c_outsocial.ar_title') }}</a>
            <a href="#cpo-circles" class="btn btn--ghost btn--sm"><Icon name="users" size="sm" />{{ t('c_personal.cpo_circles') }}</a>
        </template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok cpo-note"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section class="frame-card" aria-labelledby="cpo-write">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="message-square" size="sm" /></span><h2 id="cpo-write">{{ t('c_personal.cpo_write') }}</h2></div>
            <form class="cpo-compose" @submit.prevent="send">
                <div class="cpo-compose-text">
                    <p v-if="unsent.restored.value" role="status" class="muted">{{ t('c_personal.drf_restored') }}
                        <Btn variant="ghost" size="sm" @click="unsent.discard()">{{ t('c_personal.drf_discard') }}</Btn>
                    </p>
                    <Field :label="t('c_personal.cpo_body')">
                        <template #control="{ id }"><textarea :id="id" class="field-input" v-model="draft.body" @blur="unsent.leave()" required rows="6" maxlength="20000"></textarea></template>
                    </Field>
                </div>
                <div class="cpo-compose-controls">
                    <Field :label="t('c_personal.cpo_who')">
                        <template #control="{ id }"><select :id="id" class="select" v-model="draft.audience"><option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option></select></template>
                    </Field>
                    <p v-if="draft.audience.startsWith('community:')" class="muted">{{ t('c_personal.cpo_community_note') }}</p>
                    <Field :label="t('c_personal.prc_files')" :hint="t('c_personal.prc_files_hint', { n: props.fileLimits?.max_pictures ?? 0, pic: props.fileLimits?.picture_max_mb ?? 0, media: props.fileLimits?.media_max_mb ?? 0 })">
                        <template #control="{ id, describedBy }"><input :id="id" ref="fileInput" type="file" class="field-input" multiple :accept="accept" :aria-describedby="describedBy" @change="chosen = Array.from($event.target.files || [])"></template>
                    </Field>
                    <div><Btn type="submit" variant="primary" :disabled="busy || !draft.body.trim()">{{ t('c_personal.cpo_post') }}</Btn></div>
                </div>
            </form>
        </section>

        <section v-if="reports.length" class="frame-card" aria-labelledby="cpo-reports">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="flag" size="sm" /></span><h2 id="cpo-reports">{{ t('c_personal.cpo_reports') }}</h2></div>
            <p class="muted">{{ t('c_personal.cpo_reports_hint') }}</p>
            <ul class="frame-list">
                <li v-for="r in reports" :key="r.id" class="frame-row cpo-row">
                    <div class="frame-row-main">
                        <span class="frame-row-t">{{ r.author }}</span>
                        <span class="me-prose">{{ r.body }}</span>
                        <span class="frame-row-s">{{ t('c_personal.cpo_report_reason', { reason: r.reason }) }}</span>
                        <span v-if="r.scope === 'community'" class="frame-row-s">{{ t('c_personal.cpo_community_no_removal') }}</span>
                    </div>
                    <span class="frame-row-end">
                        <span class="frame-chip frame-chip--muted"><Icon :name="scopeIcon(r.scope)" size="sm" />{{ t(`c_personal.cpo_plain_${r.scope}`) }}</span>
                        <Btn v-if="r.scope !== 'community'" variant="secondary" size="sm" :disabled="busy" @click="decide(r, 'take_down')">{{ t('c_personal.cpo_take_down') }}</Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="decide(r, 'dismiss')">{{ t('c_personal.cpo_dismiss') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <!-- Lane feed-sources (W-0752): the sources of the feed, combined with the view below. -->
        <FeedSourceChips v-model="sources" @loaded="onSourcesLoaded" />
        <PostKindViews v-model="view" :sources="sourceParam" />
        <section v-show="view === 'all'" class="frame-card" aria-labelledby="cpo-feed">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="cpo-feed">{{ t('c_personal.cpo_feed') }}</h2></div>
            <p v-if="lastHidden" role="status" class="muted">{{ t('c_personal.cpo_hidden') }}
                <Btn variant="ghost" size="sm" :disabled="busy" @click="unhide">{{ t('c_personal.cpo_undo') }}</Btn>
            </p>
            <p v-for="q in quiet" :key="q.key" class="muted" role="status">{{ t('c_personal.fsr_quiet', { name: q.name || t(`c_personal.fsr_plain_${q.type}`), days: newDays, count: newDays }) }}</p>
            <EmptyState v-if="!posts.length && sources.length" icon="message-square" :title="t('c_personal.fsr_empty')" :body="t('c_me_posts.cpo_empty_sources_body')" />
            <EmptyState v-else-if="!posts.length" icon="message-square" :title="t('c_personal.cpo_empty')" :body="t('c_me_posts.cpo_empty_body')">
                <a href="#cpo-write" class="btn btn--ghost btn--sm">{{ t('c_personal.cpo_write') }}</a>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="p in posts" :key="p.id" class="frame-row cpo-post">
                    <article class="cpo-post-in" :aria-label="t('c_personal.cpo_post_by', { name: p.author })">
                        <div class="cpo-post-head">
                            <span class="frame-row-t">{{ p.author }}</span>
                            <span v-if="p.mine" class="frame-chip frame-chip--muted"><Icon name="user" size="sm" />{{ t('c_personal.hh_you') }}</span>
                            <span class="frame-chip frame-chip--muted"><Icon :name="scopeIcon(p.scope)" size="sm" />{{ audienceLabel(p) }}</span>
                            <span class="frame-row-s">{{ when(p.at) }}</span>
                        </div>
                        <p v-if="p.taken_down" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.cpo_taken_down') }}</p>
                        <p v-if="p.article" class="cpo-article"><a :href="p.article.url"><strong>{{ p.article.title }}</strong></a>
                            <span v-if="p.article.draft" class="frame-chip frame-chip--muted"><Icon name="file-text" size="sm" />{{ t('c_personal.lpo_state_draft') }}</span>
                            <span v-if="p.article.edited" class="frame-row-s">{{ t('c_personal.lpo_edited') }}</span></p>
                        <p class="me-prose">{{ p.body }}</p>
                        <PostFiles :files="p.files || []" :post-id="p.id" :mine="p.mine" @changed="place" />
                        <p v-if="p.in_square" class="frame-row-s"><Icon name="landmark" size="sm" /> {{ t('c_personal.cpo_in_square') }}</p>
                        <div class="frame-card-foot cpo-actions">
                            <Btn v-for="k in props.reactions" :key="k" variant="ghost" size="sm" :pressed="p.my_reaction === k" :disabled="busy" @click="react(p, k)">
                                <Icon v-if="p.my_reaction === k" name="check" size="sm" />{{ t(`c_personal.cpo_react_${k}`) }}<span v-if="p.reactions[k]"> {{ p.reactions[k] }}</span>
                            </Btn>
                            <Btn variant="secondary" size="sm" :disabled="busy" :aria-expanded="!!open[p.id]" @click="toggle(p)"><Icon :name="open[p.id] ? 'chevron-down' : 'chevron-right'" size="sm" />{{ t('c_personal.cpo_replies', { n: p.replies }) }}</Btn>
                            <template v-if="p.mine">
                                <select v-if="narrower(p).length" class="select cpo-narrow" :disabled="busy" :aria-label="t('c_personal.cpo_narrow')" @change="narrow(p, $event.target.value); $event.target.value = ''">
                                    <option value="">{{ t('c_personal.cpo_narrow') }}</option>
                                    <option v-for="o in narrower(p)" :key="o.value" :value="o.value">{{ o.label }}</option>
                                </select>
                                <Btn variant="ghost" size="sm" :disabled="busy" :aria-expanded="reposting === p.id" @click="reposting = reposting === p.id ? '' : p.id">{{ t('c_outsocial.rp_title') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="busy" @click="remove(p)">{{ t('c_personal.cpo_delete') }}</Btn>
                            </template>
                            <template v-else>
                                <Btn variant="ghost" size="sm" :disabled="busy" @click="hide(p)">{{ t('c_personal.cpo_hide') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="busy" :aria-expanded="reportText[p.id] !== undefined" @click="reportText[p.id] = reportText[p.id] ?? ''"><Icon name="flag" size="sm" />{{ t('c_personal.cpo_report') }}</Btn>
                            </template>
                        </div>
                        <OpenPostState v-if="p.mine && p.scope === 'public'" :post="p.id" />
                        <RepostPanel v-if="reposting === p.id" source="feed" :post="p.id" @close="reposting = ''" />
                        <form v-if="reportText[p.id] !== undefined" class="me-form" @submit.prevent="report(p)">
                            <Field :label="t('c_personal.cpo_report_why')" :hint="t('c_personal.cpo_report_note')">
                                <template #control="{ id, describedBy }"><input :id="id" class="field-input" v-model="reportText[p.id]" required maxlength="500" :aria-describedby="describedBy"></template>
                            </Field>
                            <div><Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.cpo_report_send') }}</Btn></div>
                        </form>
                        <div v-if="open[p.id]" class="cpo-replies">
                            <ul class="frame-list">
                                <li v-for="r in open[p.id].replies" :key="r.id" class="frame-row cpo-row">
                                    <div class="frame-row-main">
                                        <span class="frame-row-t">{{ r.author }} <span class="frame-row-s">{{ when(r.at) }}</span></span>
                                        <span class="me-prose">{{ r.body }}</span>
                                    </div>
                                    <span class="frame-row-end">
                                        <Btn v-for="k in props.reactions" :key="k" variant="ghost" size="sm" :pressed="r.my_reaction === k" :disabled="busy" @click="call(`/${r.id}/react`, 'POST', { kind: r.my_reaction === k ? '' : k }).then(j => { if (j) open[p.id] = j; })">
                                            <Icon v-if="r.my_reaction === k" name="check" size="sm" />{{ t(`c_personal.cpo_react_${k}`) }}<span v-if="r.reactions[k]"> {{ r.reactions[k] }}</span>
                                        </Btn>
                                        <Btn v-if="r.mine || p.mine" variant="ghost" size="sm" :disabled="busy" @click="remove(r, p)">{{ t('c_personal.cpo_delete') }}</Btn>
                                    </span>
                                </li>
                            </ul>
                            <form class="me-form" @submit.prevent="reply(p)">
                                <Field :label="t('c_personal.cpo_reply')" :hint="t('c_personal.cpo_reply_note')">
                                    <template #control="{ id, describedBy }"><textarea :id="id" class="field-input" v-model="replyText[p.id]" required rows="2" maxlength="20000" :aria-describedby="describedBy"></textarea></template>
                                </Field>
                                <div><Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.cpo_reply_send') }}</Btn></div>
                            </form>
                        </div>
                    </article>
                </li>
            </ul>
            <div v-if="next" class="frame-card-foot"><Btn variant="secondary" :disabled="busy" @click="more">{{ t('c_personal.cpo_more') }}</Btn></div>
        </section>

        <section class="frame-card" aria-labelledby="cpo-circles">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="users" size="sm" /></span><h2 id="cpo-circles">{{ t('c_personal.cpo_circles') }}</h2></div>
            <p class="muted">{{ t('c_personal.cpo_circles_hint') }}</p>
            <div class="frame-grid">
                <section v-for="c in circles" :key="c.id" class="cpo-circle" :aria-labelledby="`cpo-c-${c.id}`">
                    <h3 :id="`cpo-c-${c.id}`">{{ c.name }}</h3>
                    <p v-if="!c.members.length" class="muted">{{ t('c_me_posts.cpo_circle_empty') }}</p>
                    <ul v-else class="frame-list">
                        <li v-for="m in c.members" :key="m.user_id" class="frame-row">
                            <span class="frame-row-main"><span class="frame-row-t">{{ m.name }}</span></span>
                            <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" @click="dropMember(c, m)">{{ t('c_personal.cpo_circle_remove') }}</Btn></span>
                        </li>
                    </ul>
                    <form class="me-form" @submit.prevent="addMember(c)">
                        <Field :label="t('c_personal.cpo_circle_email')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="circleEmail[c.id]" type="email" required maxlength="255"></template>
                        </Field>
                        <div class="frame-card-foot">
                            <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.cpo_circle_add') }}</Btn>
                            <Btn variant="ghost" :disabled="busy" @click="dropCircle(c)">{{ t('c_personal.cpo_circle_delete') }}</Btn>
                        </div>
                    </form>
                </section>
            </div>
            <form class="me-form cpo-new-circle" @submit.prevent="addCircle">
                <Field :label="t('c_personal.cpo_circle_name')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="newCircle" required maxlength="80"></template>
                </Field>
                <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.cpo_circle_make') }}</Btn></div>
            </form>
        </section>

        <LinkedPosts :circles="circles" />
        <PostImport @imported="readBySource" />
    </MePage>
</template>

<style scoped>
:deep(.muted) { color: var(--gov-fg-muted); }
.cpo-note { justify-self: start; }
/* The editor: the words on one side, who reads them and the files on the other; one column on a phone. */
.cpo-compose { display: grid; gap: var(--space-4); grid-template-columns: minmax(0, 1fr); align-items: start; }
.cpo-compose-text, .cpo-compose-controls { display: grid; gap: var(--space-3); min-inline-size: 0; }
@media (min-width: 56rem) { .cpo-compose { grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); } }
.cpo-row { flex-wrap: wrap; align-items: flex-start; }
.cpo-row .frame-row-main { flex: 1 1 16rem; gap: var(--space-1); }
.cpo-post { display: block; padding-block: var(--space-3); }
.cpo-post-in { display: grid; gap: var(--space-2); min-inline-size: 0; }
.cpo-post-in p { margin: 0; }
.cpo-post-head, .cpo-article { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; }
.cpo-actions { margin-block-start: 0; align-items: center; }
.cpo-narrow { inline-size: auto; max-inline-size: 100%; }
.cpo-replies { display: grid; gap: var(--space-3); padding-inline-start: var(--space-4); border-inline-start: 3px solid var(--gov-border); }
.cpo-circle { display: grid; gap: var(--space-2); align-content: start; padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); min-inline-size: 0; }
.cpo-circle h3 { margin: 0; font-size: var(--text-base); overflow-wrap: anywhere; }
.cpo-new-circle { margin-block-start: var(--space-4); }
</style>
