<script setup>
/**
 * Lane post-queue (W-0642, W-0644). Outside posts.
 *
 * A post goes to one outside account of its owner: you, or an organization you belong to. It has
 * a text, optional files, a time, and a state. Nothing goes out without an approval of that one
 * post: yours, or for an organization an officer's. A change after the approval removes it.
 * The check names every problem at once, by the rules of the platform. The queue is listed by day.
 * The node operator changes the rules of a platform at the end of the page.
 */
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { csrfFetch } from '@/lib/csrf';
import { opqByDay, opqDataUrl, opqIsoFromLocal, opqLocalInput, opqTextLeft } from '@/lib/outsidePosts.js';
import { listText } from '@/lib/listText.js';

const props = defineProps({ queue: Object, owners: Array, is_operator: Boolean });
const { t, locale } = useI18n();
const queue = ref(props.queue || { posts: [], accounts: [], platforms: [] });
const owner = ref(props.queue?.owner || 'me');
const error = ref(''), notice = ref(''), busy = ref(false);
const problems = ref([]);
const editing = ref(null);
const projectItems = ref([]);
const pathInput = ref('');
const blank = () => ({ account: '', body: '', fields: {}, attachments: [], publish_local: '' });
const form = ref(blank());

const ownerChoices = computed(() => (props.owners || []).map(o => ({ value: o.owner, label: o.owner === 'me' ? t('c_personal.opq_owner_me') : o.name })));
const accounts = computed(() => queue.value.accounts || []);
const platforms = computed(() => queue.value.platforms || []);
const chosenAccount = computed(() => accounts.value.find(a => `${a.kind}:${a.ref}` === form.value.account) || null);
/** Where the post in the editor goes: the saved post names its own community or chat, while its account and its fields are unchanged. */
const savedGoes = computed(() => {
    const p = (queue.value.posts || []).find(x => x.id === editing.value);
    return p && `${p.account_kind}:${p.account_ref}` === form.value.account && JSON.stringify(p.fields || {}) === JSON.stringify(form.value.fields) ? p.goes_to : '';
});
const platform = computed(() => platforms.value.find(p => p.key === chosenAccount.value?.platform) || null);
const rules = computed(() => platform.value?.rules || null);
const textLeft = computed(() => opqTextLeft(form.value.body, rules.value, form.value.attachments.length));
const days = computed(() => opqByDay(queue.value.posts));
const accountLabel = p => accounts.value.find(a => a.kind === p.account_kind && a.ref === p.account_ref)?.label || p.platform_name;
const timeText = iso => (iso ? new Date(iso).toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' }) : t('c_personal.opq_no_time'));
const dayText = day => (day ? new Date(`${day}T12:00:00`).toLocaleDateString(locale.value, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }) : t('c_personal.opq_no_time'));

async function call(url, method = 'GET', body = null) {
    const opts = { method, headers: { Accept: 'application/json' }, credentials: 'same-origin' };
    if (body !== null) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
    const r = method === 'GET' ? await fetch(url, opts) : await csrfFetch(url, opts);
    const j = await r.json().catch(() => ({}));
    if (!r.ok) {
        problems.value = j.problems || [];
        throw new Error(j.message || t('c_personal.opq_load_failed'));
    }
    return j;
}

async function load() {
    try {
        const j = await call(opqDataUrl(owner.value));
        queue.value = j.queue || queue.value;
        error.value = '';
    } catch (e) { error.value = e.message; }
}

function chooseOwner() {
    if (typeof window !== 'undefined' && window.history?.replaceState) {
        const q = owner.value && owner.value !== 'me' ? `?owner=${encodeURIComponent(owner.value)}` : '';
        window.history.replaceState(window.history.state, '', `/workspace/posts${q}`);
    }
    startNew();
    projectItems.value = [];
    load();
}

function payload() {
    const a = chosenAccount.value;
    return {
        owner: owner.value,
        platform: a?.platform || null,
        account_kind: a?.kind || null,
        account_ref: a?.ref || null,
        body: form.value.body,
        fields: form.value.fields,
        attachments: form.value.attachments.map(f => (f.source === 'folder' ? { source: 'folder', path: f.path } : { source: f.source, item_id: f.item_id })),
        publish_at: opqIsoFromLocal(form.value.publish_local),
    };
}

function startNew() {
    editing.value = null;
    form.value = blank();
    problems.value = [];
}

function startEdit(p) {
    editing.value = p.id;
    form.value = {
        account: p.account_kind && p.account_ref ? `${p.account_kind}:${p.account_ref}` : '',
        body: p.body || '',
        fields: { ...(p.fields || {}) },
        attachments: (p.attachments || []).map(f => ({ ...f })),
        publish_local: opqLocalInput(p.publish_at),
    };
    problems.value = p.problems || [];
    if (typeof window !== 'undefined') window.scrollTo?.({ top: 0, behavior: 'smooth' });
}

async function save() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const j = editing.value
            ? await call(`/workspace/posts/${editing.value}`, 'PATCH', payload())
            : await call('/workspace/posts', 'POST', payload());
        const post = j.post || null;
        problems.value = post?.problems || [];
        if (post) editing.value = post.id;
        notice.value = t('c_personal.opq_saved');
        await load();
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

async function check() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const j = await call('/workspace/posts/check', 'POST', payload());
        problems.value = j.problems || [];
        if (!problems.value.length) notice.value = t('c_personal.opq_check_ok');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

const refusedAt = ref(null); // the post whose button was refused: its row says why, because the top of the page can be out of sight
async function act(p, what) {
    busy.value = true; refusedAt.value = null; error.value = ''; notice.value = ''; problems.value = [];
    try {
        await call(`/workspace/posts/${p.id}/${what}`, 'POST', what === 'approve' && p.goes_to ? { goes_to: p.goes_to } : {});
        notice.value = t(`c_personal.opq_done_${what}`);
        if (editing.value === p.id) startNew();
        await load();
    } catch (e) {
        // The post, or the place it goes to, can have changed. The person reads it as it is now, beside the reason.
        await load();
        error.value = e.message;
        refusedAt.value = p.id;
    } finally { busy.value = false; }
}

async function loadItems() {
    try {
        const q = owner.value && owner.value !== 'me' ? `?owner=${encodeURIComponent(owner.value)}` : '';
        const j = await call(`/workspace/posts/files${q}`);
        projectItems.value = j.items || [];
    } catch (e) { error.value = e.message; }
}

function addItem(item) {
    if (form.value.attachments.some(f => f.item_id === item.item_id)) return;
    form.value.attachments.push({ source: 'project', item_id: item.item_id, name: item.name, kind: item.kind });
}

function addPath() {
    const path = pathInput.value.trim();
    if (!path) return;
    form.value.attachments.push({ source: 'folder', path, name: path.split('/').pop() });
    pathInput.value = '';
}

function removeFile(i) { form.value.attachments.splice(i, 1); }

// The platform rules. Only the node operator changes them.
const ruleEdit = ref(null);
const ruleForm = ref({});

function editRules(p) {
    ruleEdit.value = p.key;
    const r = p.rules || {};
    ruleForm.value = {
        text_max: r.text_max ?? '', files_max: r.files_max ?? '', video_max_seconds: r.video_max_seconds ?? '',
        formats: (r.formats || []).join(', '), image_mb: r.max_mb?.image ?? '', video_mb: r.max_mb?.video ?? '',
    };
}

async function saveRules() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const f = ruleForm.value;
        const j = await call(`/workspace/posts/rules/${ruleEdit.value}`, 'POST', { rules: {
            text_max: f.text_max, files_max: f.files_max, video_max_seconds: f.video_max_seconds, formats: f.formats,
            max_mb: { image: f.image_mb, video: f.video_mb },
        } });
        queue.value = { ...queue.value, platforms: j.platforms || queue.value.platforms };
        ruleEdit.value = null;
        notice.value = t('c_personal.opq_rules_saved');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

// Lane R1: the look of each queue state, a chip class and an icon beside the word.
const STATE_LOOK = {
    draft: ['muted', 'file-text'], waiting: ['warn', 'clock'], approved: ['info', 'check'], sending: ['info', 'refresh-cw'],
    sent: ['ok', 'check'], failed: ['warn', 'alert-triangle'], cancelled: ['muted', 'x'],
};
const stateChip = s => `frame-chip--${(STATE_LOOK[s] || ['muted'])[0]}`;
const stateIcon = s => (STATE_LOOK[s] || ['muted', 'info'])[1];

async function resetRules(p) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const j = await call(`/workspace/posts/rules/${p.key}`, 'DELETE');
        queue.value = { ...queue.value, platforms: j.platforms || queue.value.platforms };
        notice.value = t('c_personal.opq_rules_saved');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <MePage page="workspace-posts" :title="t('c_personal.opq_title')">
        <template #intro>{{ t('c_personal.opq_intro') }}</template>
        <template #actions>
            <Btn variant="primary" size="sm" :disabled="busy" @click="startNew"><Icon name="plus" size="sm" />{{ t('c_personal.opq_new_title') }}</Btn>
            <Btn variant="ghost" size="sm" :disabled="busy" @click="load"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.opq_refresh') }}</Btn>
            <Link href="/workspace/post-archive" class="btn btn--ghost btn--sm">{{ t('c_outsocial.ar_title') }}</Link>
            <Link href="/workspace/post-figures" class="btn btn--ghost btn--sm">{{ t('c_outsocial.fig_title') }}</Link>
            <Link href="/workspace/ads" class="btn btn--ghost btn--sm">{{ t('c_outsocial.ads_title') }}</Link>
        </template>
        <template v-if="ownerChoices.length > 1" #tabs>
            <Field :label="t('c_personal.opq_owner')">
                <template #control="{ id, describedBy }">
                    <select :id="id" v-model="owner" class="field-input" :aria-describedby="describedBy" @change="chooseOwner">
                        <option v-for="o in ownerChoices" :key="o.value" :value="o.value">{{ o.label }}</option>
                    </select>
                </template>
            </Field>
        </template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok opq-note"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="queue.ready === false" role="status" class="frame-chip frame-chip--warn opq-note"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.opq_not_ready') }}</p>
        <p v-if="!queue.can_approve" class="muted"><Icon name="lock" size="sm" /> {{ t('c_personal.opq_approve_officers') }}</p>

        <section class="frame-card" aria-labelledby="opq-form">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="file-text" size="sm" /></span><h2 id="opq-form">{{ editing ? t('c_personal.opq_edit_title') : t('c_personal.opq_new_title') }}</h2></div>
            <p v-if="!accounts.length" class="muted">
                {{ t('c_personal.opq_no_accounts') }}
                <Link href="/connections">{{ t('c_personal.opq_connections_link') }}</Link>
            </p>
            <form class="opq-editor" @submit.prevent="save">
                <!-- The post itself: its words and the fields the platform asks for. -->
                <div class="opq-zone">
                    <Field v-for="f in (rules?.fields || [])" :key="f.key" :label="f.label">
                        <template #control="{ id, describedBy }">
                            <input :id="id" v-model="form.fields[f.key]" class="field-input" type="text" :maxlength="2000" autocomplete="off" :aria-describedby="describedBy">
                        </template>
                    </Field>
                    <Field :label="t('c_personal.opq_text')">
                        <template #control="{ id, describedBy }">
                            <textarea :id="id" v-model="form.body" class="field-input" rows="8" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <p v-if="textLeft !== null" :class="textLeft < 0 ? 'field-error' : 'muted'" aria-live="polite">
                        {{ textLeft < 0 ? t('c_personal.opq_text_over', { n: -textLeft }) : t('c_personal.opq_text_left', { n: textLeft }) }}
                    </p>
                    <div v-if="problems.length" role="alert" class="field-error opq-problems">
                        <p>{{ t('c_personal.opq_problems_h', { n: problems.length }) }}</p>
                        <ul>
                            <li v-for="(p, i) in problems" :key="i">{{ p }}</li>
                        </ul>
                    </div>
                </div>

                <!-- Its controls: where it goes, when, and its files. -->
                <div class="opq-zone">
                    <Field :label="t('c_personal.opq_account')">
                        <template #control="{ id, describedBy }">
                            <select :id="id" v-model="form.account" class="field-input" :aria-describedby="describedBy">
                                <option value="">{{ t('c_personal.opq_account_none') }}</option>
                                <option v-for="a in accounts" :key="`${a.kind}:${a.ref}`" :value="`${a.kind}:${a.ref}`">{{ a.label }}</option>
                            </select>
                        </template>
                    </Field>
                    <p v-if="chosenAccount?.goes_to">{{ savedGoes || chosenAccount.goes_to }}</p>
                    <p v-if="platform && !platform.has_sender" class="muted">{{ t('c_personal.opq_no_sender', { name: platform.name }) }}</p>
                    <Field :label="t('c_personal.opq_time')" :hint="t('c_personal.opq_time_hint')">
                        <template #control="{ id, describedBy }">
                            <input :id="id" v-model="form.publish_local" class="field-input" type="datetime-local" :aria-describedby="describedBy">
                        </template>
                    </Field>

                    <fieldset class="opq-files">
                        <legend>{{ t('c_personal.opq_files') }}</legend>
                        <p v-if="!form.attachments.length" class="muted">{{ t('c_personal.opq_files_none') }}</p>
                        <ul v-else class="frame-list">
                            <li v-for="(f, i) in form.attachments" :key="`${f.source}:${f.item_id || f.path}`" class="frame-row">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ f.name || f.path }}</span>
                                    <span v-if="f.kind" class="frame-row-s">{{ t(`c_personal.opq_kind_${f.kind}`) }}</span>
                                </span>
                                <span class="frame-row-end"><Btn variant="ghost" size="sm" @click="removeFile(i)">{{ t('c_personal.opq_file_remove') }}</Btn></span>
                            </li>
                        </ul>
                        <div><Btn variant="secondary" size="sm" @click="loadItems"><Icon name="folder" size="sm" />{{ t('c_personal.opq_file_from_project') }}</Btn></div>
                        <ul v-if="projectItems.length" class="frame-list">
                            <li v-for="item in projectItems" :key="item.item_id" class="frame-row">
                                <span class="frame-row-main"><span class="frame-row-t">{{ item.name }}</span><span class="frame-row-s">{{ item.project_name }}</span></span>
                                <span class="frame-row-end"><Btn variant="ghost" size="sm" :aria-label="t('c_personal.opq_file_add', { name: item.name, project: item.project_name })" @click="addItem(item)"><Icon name="plus" size="sm" />{{ t('c_me_posts.opq_add') }}</Btn></span>
                            </li>
                        </ul>
                        <Field :label="t('c_personal.opq_file_path')" :hint="t('c_personal.opq_file_path_hint')">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="pathInput" class="field-input" type="text" maxlength="1000" autocomplete="off" :aria-describedby="describedBy">
                            </template>
                        </Field>
                        <div><Btn variant="ghost" size="sm" @click="addPath">{{ t('c_personal.opq_file_add_path') }}</Btn></div>
                    </fieldset>

                    <div class="frame-card-foot">
                        <Btn type="submit" variant="primary" :disabled="busy || queue.ready === false">{{ editing ? t('c_personal.opq_save') : t('c_personal.opq_save_new') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="check">{{ t('c_personal.opq_check') }}</Btn>
                        <Btn v-if="editing" variant="ghost" :disabled="busy" @click="startNew">{{ t('c_personal.opq_cancel_edit') }}</Btn>
                    </div>
                </div>
            </form>
        </section>

        <section class="frame-card" aria-labelledby="opq-queue">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="clock" size="sm" /></span><h2 id="opq-queue">{{ t('c_personal.opq_queue_title') }}</h2></div>
            <EmptyState v-if="!days.length" icon="clock" :title="t('c_personal.opq_no_posts')" :body="t('c_me_posts.opq_no_posts_body')" />
            <section v-for="g in days" :key="g.day || 'none'" class="opq-day" :aria-labelledby="`opq-d-${g.day || 'none'}`">
                <h3 :id="`opq-d-${g.day || 'none'}`">{{ dayText(g.day) }}</h3>
                <ul class="frame-list">
                    <li v-for="p in g.posts" :key="p.id" class="frame-row opq-post">
                        <div class="frame-row-main">
                            <span class="frame-row-t">{{ accountLabel(p) }}</span>
                            <span class="frame-row-s">{{ timeText(p.publish_at) }}<template v-if="p.attachments.length"> · {{ t('c_personal.opq_file_count', { n: p.attachments.length }) }}</template></span>
                            <span class="me-prose">{{ p.body }}</span>
                            <strong v-if="p.goes_to && !['sent', 'cancelled'].includes(p.state)" :id="`opq-to-${p.id}`" class="opq-goes">{{ p.goes_to }}</strong>
                            <span v-if="p.approved_at" class="frame-row-s">{{ t('c_personal.opq_approved_by', { name: p.approved_by_name || t('c_personal.opq_someone'), time: timeText(p.approved_at) }) }}</span>
                            <a v-if="p.state === 'sent' && p.outside_url" :href="p.outside_url" rel="noopener noreferrer" target="_blank">{{ t('c_personal.opq_sent_view') }}</a>
                            <span v-if="p.failure" class="field-error">{{ p.failure }}</span>
                            <span v-if="error && refusedAt === p.id" class="field-error">{{ error }}</span>
                            <ul v-if="p.problems.length && p.state !== 'approved'" class="field-error opq-problems">
                                <li v-for="(x, i) in p.problems" :key="i">{{ x }}</li>
                            </ul>
                            <span v-if="!p.has_sender && p.state !== 'sent'" class="frame-row-s">{{ t('c_personal.opq_no_sender', { name: p.platform_name }) }}</span>
                        </div>
                        <span class="frame-row-end">
                            <span class="frame-chip" :class="stateChip(p.state)"><Icon :name="stateIcon(p.state)" size="sm" />{{ t(`c_personal.opq_state_${p.state}`) }}</span>
                            <Btn v-if="p.can_edit" variant="ghost" size="sm" :disabled="busy" @click="startEdit(p)">{{ t('c_personal.opq_edit') }}</Btn>
                            <Btn v-if="p.state === 'draft' && !queue.can_approve" variant="secondary" size="sm" :disabled="busy" @click="act(p, 'ask')">{{ t('c_personal.opq_ask') }}</Btn>
                            <Btn v-if="p.can_approve" variant="primary" size="sm" :disabled="busy" :aria-describedby="p.goes_to ? `opq-to-${p.id}` : undefined" @click="act(p, 'approve')">{{ t('c_personal.opq_approve') }}</Btn>
                            <Btn v-if="p.can_edit" variant="ghost" size="sm" :disabled="busy" @click="act(p, 'cancel')">{{ t('c_personal.opq_cancel') }}</Btn>
                        </span>
                    </li>
                </ul>
            </section>
        </section>

        <section class="frame-card" aria-labelledby="opq-rules">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sliders" size="sm" /></span><h2 id="opq-rules">{{ t('c_personal.opq_rules_title') }}</h2></div>
            <p class="muted">{{ t('c_personal.opq_rules_intro') }}</p>
            <ul class="frame-list">
                <li v-for="p in platforms" :key="p.key" class="frame-row opq-post">
                    <div class="frame-row-main">
                        <span class="frame-row-t">{{ p.name }}</span>
                        <span class="frame-row-s">{{ t('c_personal.opq_rules_line', { text: p.rules.text_max ?? '-', count: p.rules.text_max ?? '-', files: p.rules.files_max ?? '-', formats: listText((p.rules.formats || [])) || '-' }) }}</span>
                        <form v-if="is_operator && ruleEdit === p.key" class="me-form opq-rule-form" @submit.prevent="saveRules">
                            <div class="me-form-pair">
                                <Field :label="t('c_personal.opq_rules_text_max')">
                                    <template #control="{ id, describedBy }"><input :id="id" v-model="ruleForm.text_max" class="field-input" type="number" min="0" :aria-describedby="describedBy"></template>
                                </Field>
                                <Field :label="t('c_personal.opq_rules_files_max')">
                                    <template #control="{ id, describedBy }"><input :id="id" v-model="ruleForm.files_max" class="field-input" type="number" min="0" :aria-describedby="describedBy"></template>
                                </Field>
                            </div>
                            <Field :label="t('c_personal.opq_rules_formats')" :hint="t('c_personal.opq_rules_formats_hint')">
                                <template #control="{ id, describedBy }"><input :id="id" v-model="ruleForm.formats" class="field-input" type="text" autocomplete="off" :aria-describedby="describedBy"></template>
                            </Field>
                            <div class="me-form-pair">
                                <Field :label="t('c_personal.opq_rules_image_mb')">
                                    <template #control="{ id, describedBy }"><input :id="id" v-model="ruleForm.image_mb" class="field-input" type="number" min="0" step="any" :aria-describedby="describedBy"></template>
                                </Field>
                                <Field :label="t('c_personal.opq_rules_video_mb')">
                                    <template #control="{ id, describedBy }"><input :id="id" v-model="ruleForm.video_mb" class="field-input" type="number" min="0" step="any" :aria-describedby="describedBy"></template>
                                </Field>
                                <Field :label="t('c_personal.opq_rules_video_seconds')">
                                    <template #control="{ id, describedBy }"><input :id="id" v-model="ruleForm.video_max_seconds" class="field-input" type="number" min="0" :aria-describedby="describedBy"></template>
                                </Field>
                            </div>
                            <div class="frame-card-foot">
                                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.opq_rules_save') }}</Btn>
                                <Btn variant="ghost" :disabled="busy" @click="ruleEdit = null">{{ t('c_personal.opq_cancel_edit') }}</Btn>
                            </div>
                        </form>
                    </div>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="p.has_sender ? 'frame-chip--ok' : 'frame-chip--warn'"><Icon :name="p.has_sender ? 'check' : 'alert-triangle'" size="sm" />{{ p.has_sender ? t('c_personal.opq_rules_sender_yes') : t('c_personal.opq_rules_sender_no') }}</span>
                        <span v-if="p.rules.changed" class="frame-chip frame-chip--info"><Icon name="sliders" size="sm" />{{ t('c_personal.opq_rules_changed') }}</span>
                        <template v-if="is_operator">
                            <Btn variant="ghost" size="sm" :disabled="busy" :aria-expanded="ruleEdit === p.key" @click="editRules(p)">{{ t('c_personal.opq_rules_edit') }}</Btn>
                            <Btn v-if="p.rules.changed" variant="ghost" size="sm" :disabled="busy" @click="resetRules(p)">{{ t('c_personal.opq_rules_reset') }}</Btn>
                        </template>
                    </span>
                </li>
            </ul>
        </section>
    </MePage>
</template>

<style scoped>
:deep(.muted) { color: var(--gov-fg-muted); }
.opq-note { justify-self: start; }
/* The editor: the post on one side, its controls on the other; one column under 56rem. */
.opq-editor { display: grid; gap: var(--space-4); grid-template-columns: minmax(0, 1fr); align-items: start; }
@media (min-width: 56rem) { .opq-editor { grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); } }
.opq-zone { display: grid; gap: var(--space-3); min-inline-size: 0; }
.opq-zone p { margin: 0; }
.opq-files { border: 1px solid var(--gov-border); border-radius: var(--radius-md); padding: var(--space-3); display: grid; gap: var(--space-2); margin: 0; min-inline-size: 0; }
.opq-problems { margin: 0; }
.opq-problems ul, ul.opq-problems { margin: 0; padding-inline-start: var(--space-5); }
.opq-day h3 { margin: var(--space-4) 0 var(--space-2); font-size: var(--text-base); }
.opq-goes { overflow-wrap: anywhere; }
.opq-post { flex-wrap: wrap; align-items: flex-start; }
.opq-post .frame-row-main { flex: 1 1 18rem; gap: var(--space-1); }
.opq-rule-form { margin-block-start: var(--space-3); }
</style>
