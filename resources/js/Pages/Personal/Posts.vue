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
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { useDraft } from '@/composables/useDraft';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
// Lane posts-reach: files in posts, and posts from linked nodes.
import PostFiles from '@/Components/Posts/PostFiles.vue';
import LinkedPosts from '@/Components/Posts/LinkedPosts.vue';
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
</script>

<template>
    <SettingsShell current="posts" :title="t('c_personal.cpo_title')">
        <template #intro>{{ t('c_personal.cpo_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="cpo-write">
            <h3 id="cpo-write">{{ t('c_personal.cpo_write') }}</h3>
            <form @submit.prevent="send">
                <p v-if="unsent.restored.value" role="status" class="muted">{{ t('c_personal.drf_restored') }}
                    <Btn variant="ghost" @click="unsent.discard()">{{ t('c_personal.drf_discard') }}</Btn>
                </p>
                <Field :label="t('c_personal.cpo_body')">
                    <template #control="{ id }"><textarea :id="id" class="field-input" v-model="draft.body" @blur="unsent.leave()" required rows="3" maxlength="20000"></textarea></template>
                </Field>
                <Field :label="t('c_personal.cpo_who')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="draft.audience"><option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option></select></template>
                </Field>
                <p v-if="draft.audience.startsWith('community:')" class="muted">{{ t('c_personal.cpo_community_note') }}</p>
                <Field :label="t('c_personal.prc_files')">
                    <template #control="{ id }"><input :id="id" ref="fileInput" type="file" class="field-input" multiple :accept="accept" @change="chosen = Array.from($event.target.files || [])"></template>
                </Field>
                <p class="muted">{{ t('c_personal.prc_files_hint', { n: props.fileLimits?.max_pictures ?? 0, pic: props.fileLimits?.picture_max_mb ?? 0, media: props.fileLimits?.media_max_mb ?? 0 }) }}</p>
                <Btn type="submit" variant="primary" :disabled="busy || !draft.body.trim()">{{ t('c_personal.cpo_post') }}</Btn>
            </form>
        </section>

        <section v-if="reports.length" class="app-setting-card settings-tile--open" aria-labelledby="cpo-reports">
            <h3 id="cpo-reports">{{ t('c_personal.cpo_reports') }}</h3>
            <p class="muted">{{ t('c_personal.cpo_reports_hint') }}</p>
            <ul class="settings-list">
                <li v-for="r in reports" :key="r.id">
                    <p><strong>{{ r.author }}</strong> <span class="settings-pill">{{ t(`c_personal.cpo_plain_${r.scope}`) }}</span></p>
                    <p style="white-space: pre-wrap">{{ r.body }}</p>
                    <p class="muted">{{ t('c_personal.cpo_report_reason', { reason: r.reason }) }}</p>
                    <div class="cluster">
                        <Btn v-if="r.scope !== 'community'" variant="secondary" :disabled="busy" @click="decide(r, 'take_down')">{{ t('c_personal.cpo_take_down') }}</Btn>
                        <Btn variant="ghost" :disabled="busy" @click="decide(r, 'dismiss')">{{ t('c_personal.cpo_dismiss') }}</Btn>
                    </div>
                    <p v-if="r.scope === 'community'" class="muted">{{ t('c_personal.cpo_community_no_removal') }}</p>
                </li>
            </ul>
        </section>

        <!-- Lane feed-sources (W-0752): the sources of the feed, combined with the view below. -->
        <FeedSourceChips v-model="sources" @loaded="onSourcesLoaded" />
        <PostKindViews v-model="view" :sources="sourceParam" />
        <section v-show="view === 'all'" class="app-setting-card" aria-labelledby="cpo-feed">
            <h3 id="cpo-feed">{{ t('c_personal.cpo_feed') }}</h3>
            <p v-if="lastHidden" role="status" class="muted">{{ t('c_personal.cpo_hidden') }}
                <Btn variant="ghost" :disabled="busy" @click="unhide">{{ t('c_personal.cpo_undo') }}</Btn>
            </p>
            <p v-for="q in quiet" :key="q.key" class="muted" role="status">{{ t('c_personal.fsr_quiet', { name: q.name || t(`c_personal.fsr_plain_${q.type}`), days: newDays }) }}</p>
            <p v-if="!posts.length && sources.length" class="muted">{{ t('c_personal.fsr_empty') }}</p>
            <p v-else-if="!posts.length" class="muted">{{ t('c_personal.cpo_empty') }}</p>
            <article v-for="p in posts" :key="p.id" class="settings-tile" :aria-label="t('c_personal.cpo_post_by', { name: p.author })">
                <p><strong>{{ p.author }}</strong><span v-if="p.mine" class="muted"> · {{ t('c_personal.hh_you') }}</span>
                    <span class="settings-pill">{{ audienceLabel(p) }}</span> <span class="muted">{{ when(p.at) }}</span></p>
                <p v-if="p.taken_down" class="settings-notice settings-notice--error">{{ t('c_personal.cpo_taken_down') }}</p>
                <p v-if="p.article"><a :href="p.article.url"><strong>{{ p.article.title }}</strong></a>
                    <span v-if="p.article.draft" class="settings-pill">{{ t('c_personal.lpo_state_draft') }}</span>
                    <span v-if="p.article.edited" class="muted"> {{ t('c_personal.lpo_edited') }}</span></p>
                <p style="white-space: pre-wrap">{{ p.body }}</p>
                <PostFiles :files="p.files || []" :post-id="p.id" :mine="p.mine" @changed="place" />
                <p v-if="p.in_square" class="muted">{{ t('c_personal.cpo_in_square') }}</p>
                <div class="cluster">
                    <Btn v-for="k in props.reactions" :key="k" variant="ghost" :pressed="p.my_reaction === k" :disabled="busy" @click="react(p, k)">
                        {{ t(`c_personal.cpo_react_${k}`) }}<span v-if="p.reactions[k]"> {{ p.reactions[k] }}</span>
                    </Btn>
                    <Btn variant="secondary" :disabled="busy" :aria-expanded="!!open[p.id]" @click="toggle(p)">{{ t('c_personal.cpo_replies', { n: p.replies }) }}</Btn>
                    <template v-if="p.mine">
                        <select v-if="narrower(p).length" class="select" :disabled="busy" :aria-label="t('c_personal.cpo_narrow')" @change="narrow(p, $event.target.value); $event.target.value = ''">
                            <option value="">{{ t('c_personal.cpo_narrow') }}</option>
                            <option v-for="o in narrower(p)" :key="o.value" :value="o.value">{{ o.label }}</option>
                        </select>
                        <Btn variant="ghost" :disabled="busy" @click="remove(p)">{{ t('c_personal.cpo_delete') }}</Btn>
                    </template>
                    <template v-else>
                        <Btn variant="ghost" :disabled="busy" @click="hide(p)">{{ t('c_personal.cpo_hide') }}</Btn>
                        <Btn variant="ghost" :disabled="busy" @click="reportText[p.id] = reportText[p.id] ?? ''">{{ t('c_personal.cpo_report') }}</Btn>
                    </template>
                </div>
                <form v-if="reportText[p.id] !== undefined" @submit.prevent="report(p)">
                    <Field :label="t('c_personal.cpo_report_why')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="reportText[p.id]" required maxlength="500"></template>
                    </Field>
                    <p class="muted">{{ t('c_personal.cpo_report_note') }}</p>
                    <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.cpo_report_send') }}</Btn>
                </form>
                <div v-if="open[p.id]">
                    <ul class="settings-list">
                        <li v-for="r in open[p.id].replies" :key="r.id">
                            <p><strong>{{ r.author }}</strong> <span class="muted">{{ when(r.at) }}</span></p>
                            <p style="white-space: pre-wrap">{{ r.body }}</p>
                            <div class="cluster">
                                <Btn v-for="k in props.reactions" :key="k" variant="ghost" :pressed="r.my_reaction === k" :disabled="busy" @click="call(`/${r.id}/react`, 'POST', { kind: r.my_reaction === k ? '' : k }).then(j => { if (j) open[p.id] = j; })">
                                    {{ t(`c_personal.cpo_react_${k}`) }}<span v-if="r.reactions[k]"> {{ r.reactions[k] }}</span>
                                </Btn>
                                <Btn v-if="r.mine || p.mine" variant="ghost" :disabled="busy" @click="remove(r, p)">{{ t('c_personal.cpo_delete') }}</Btn>
                            </div>
                        </li>
                    </ul>
                    <form @submit.prevent="reply(p)">
                        <Field :label="t('c_personal.cpo_reply')">
                            <template #control="{ id }"><textarea :id="id" class="field-input" v-model="replyText[p.id]" required rows="2" maxlength="20000"></textarea></template>
                        </Field>
                        <p class="muted">{{ t('c_personal.cpo_reply_note') }}</p>
                        <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.cpo_reply_send') }}</Btn>
                    </form>
                </div>
            </article>
            <Btn v-if="next" variant="secondary" :disabled="busy" @click="more">{{ t('c_personal.cpo_more') }}</Btn>
        </section>

        <section class="app-setting-card" aria-labelledby="cpo-circles">
            <h3 id="cpo-circles">{{ t('c_personal.cpo_circles') }}</h3>
            <p class="muted">{{ t('c_personal.cpo_circles_hint') }}</p>
            <div v-for="c in circles" :key="c.id" class="settings-tile">
                <h4>{{ c.name }}</h4>
                <ul class="settings-list">
                    <li v-for="m in c.members" :key="m.user_id" class="cluster" style="justify-content: space-between">
                        <span>{{ m.name }}</span>
                        <Btn variant="ghost" :disabled="busy" @click="dropMember(c, m)">{{ t('c_personal.cpo_circle_remove') }}</Btn>
                    </li>
                </ul>
                <form class="cluster" @submit.prevent="addMember(c)">
                    <Field :label="t('c_personal.cpo_circle_email')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="circleEmail[c.id]" type="email" required maxlength="255"></template>
                    </Field>
                    <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.cpo_circle_add') }}</Btn>
                    <Btn variant="ghost" :disabled="busy" @click="dropCircle(c)">{{ t('c_personal.cpo_circle_delete') }}</Btn>
                </form>
            </div>
            <form class="cluster" @submit.prevent="addCircle">
                <Field :label="t('c_personal.cpo_circle_name')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="newCircle" required maxlength="80"></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.cpo_circle_make') }}</Btn>
            </form>
        </section>

        <LinkedPosts :circles="circles" />
    </SettingsShell>
</template>
