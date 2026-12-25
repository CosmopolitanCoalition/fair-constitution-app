<script setup>
/**
 * Lane media-copies (W-0754). Copies of post media.
 *
 * The pictures and videos of your posts stay on this node. A linked node that shows your post to
 * its readers keeps a copy for a time. This page lists the nodes that hold a copy of your posts,
 * and asks them to remove it now. It also shows the copy store of this node: the copies it keeps
 * of posts from other nodes. Everyone signed in reads the page. Only the node operator changes
 * the size and the times of the store.
 *
 * Lane R1 (redesign): cards with headings, each post a row with its nodes and the action at the
 * row end; the store settings in shared fields.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { fixedText } from '@/lib/numberText.js';

const props = defineProps({ state: { type: Object, required: true } });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const state = ref(props.state);
const form = ref({ ...emptyForm(), ...(props.state.settings || {}) });
const busy = ref(false), error = ref(''), notice = ref('');

function emptyForm() {
    return { max_mb: null, ttl_hours: null, permit_minutes: null, recheck_minutes: null };
}

const mb = bytes => fixedText(Number(bytes || 0) / 1048576, 1);
const when = iso => { const d = new Date(iso); return iso && !Number.isNaN(d.getTime()) ? localeFmt.dateTime(d) : ''; };
// The four store settings, each with its label key and the value this node works out by itself.
const FIELDS = ['max_mb', 'ttl_hours', 'permit_minutes', 'recheck_minutes'];

async function send(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        form.value = { ...emptyForm(), ...(j.settings || {}) };
        notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

const removeNow = post => send(`/settings/post-copies/posts/${post.post_id}/remove`, 'POST', null, t('c_personal.mdc_remove_sent'));
function save() {
    const values = {};
    for (const key of Object.keys(emptyForm())) {
        const v = form.value[key];
        values[key] = v === '' || v === null || v === undefined ? null : Number(v);
    }
    send('/settings/post-copies', 'PUT', values, t('c_personal.mdc_saved'));
}
</script>

<template>
    <MePage page="settings-post-copies" :title="t('c_personal.mdc_title')">
        <template #intro>{{ t('c_personal.mdc_intro') }}</template>
        <template #actions>
            <Link href="/settings" class="btn btn--ghost btn--sm"><Icon name="sliders" size="sm" />{{ t('c_me.all_settings') }}</Link>
        </template>

        <p v-if="!state.ready" role="status" class="frame-chip frame-chip--warn mdc-note"><Icon name="alert-triangle" size="sm" />{{ t('c_personal.mdc_not_ready') }}</p>
        <p v-if="notice" role="status" class="frame-chip frame-chip--ok mdc-note"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section class="frame-card" aria-labelledby="mdc-held">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="film" size="sm" /></span><h2 id="mdc-held">{{ t('c_personal.mdc_held_heading') }}</h2></div>
            <p class="muted">{{ t('c_personal.mdc_held_intro') }}</p>
            <EmptyState v-if="!state.held.length" icon="film" :title="t('c_personal.mdc_held_none')" :body="t('c_me_posts.mdc_held_none_body')" />
            <ul v-else class="frame-list">
                <li v-for="post in state.held" :key="post.post_id" class="frame-row mdc-row">
                    <div class="frame-row-main">
                        <span class="frame-row-t">{{ post.excerpt || t('c_personal.mdc_post_no_text') }}</span>
                        <ul class="mdc-nodes">
                            <li v-for="n in post.nodes" :key="n.id" class="frame-row-s">
                                {{ t('c_personal.mdc_node_line', { node: n.node || t('c_personal.mdc_node_unnamed'), file: n.file, at: when(n.last_at) }) }}
                                <span v-if="n.asked" class="frame-chip frame-chip--warn"><Icon name="clock" size="sm" />{{ t('c_personal.mdc_node_asked') }}</span>
                            </li>
                        </ul>
                    </div>
                    <span class="frame-row-end">
                        <span v-if="post.deleted" class="frame-chip frame-chip--muted"><Icon name="x" size="sm" />{{ t('c_personal.mdc_post_deleted') }}</span>
                        <Btn variant="secondary" size="sm" :disabled="busy" @click="removeNow(post)">{{ t('c_personal.mdc_remove_now') }}</Btn>
                    </span>
                </li>
            </ul>
            <p class="muted">{{ t('c_personal.mdc_remove_note') }}</p>
        </section>

        <section v-if="state.store && state.store.ready" class="frame-card" aria-labelledby="mdc-store">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="box" size="sm" /></span><h2 id="mdc-store">{{ t('c_personal.mdc_store_heading') }}</h2></div>
            <p>{{ t('c_personal.mdc_store_use', { used: mb(state.store.used_bytes), max: mb(state.store.max_bytes), n: state.store.copies }) }}</p>
            <ul v-if="state.store.nodes.length" class="frame-list">
                <li v-for="(n, i) in state.store.nodes" :key="i" class="frame-row"><span class="frame-row-main">{{ t('c_personal.mdc_store_node', { node: n.node || t('c_personal.mdc_node_unnamed'), n: n.copies, mb: mb(n.bytes) }) }}</span></li>
            </ul>
            <p class="muted">{{ t('c_personal.mdc_store_rules', { ttl: state.effective.ttl_hours, count: state.effective.ttl_hours, permit: state.effective.permit_minutes, recheck: state.effective.recheck_minutes }) }}</p>
        </section>

        <section class="frame-card" aria-labelledby="mdc-manage">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sliders" size="sm" /></span><h2 id="mdc-manage">{{ t('c_personal.mdc_manage_heading') }}</h2></div>
            <form v-if="state.can_manage" class="me-form" @submit.prevent="save">
                <p class="muted">{{ t('c_personal.mdc_manage_intro') }}</p>
                <div class="me-form-pair">
                    <Field v-for="key in FIELDS" :key="key" :label="t(`c_personal.mdc_field_${key}`)" :hint="t('c_me_posts.mdc_empty_uses', { n: state.effective[key] })">
                        <template #control="{ id, describedBy }"><input :id="id" v-model="form[key]" class="field-input" type="number" min="1" inputmode="numeric" :aria-describedby="describedBy"></template>
                    </Field>
                </div>
                <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.mdc_save') }}</Btn></div>
            </form>
            <p v-else class="muted"><Icon name="lock" size="sm" /> {{ t('c_personal.mdc_operator_only') }}</p>
        </section>
    </MePage>
</template>

<style scoped>
:deep(.muted) { color: var(--gov-fg-muted); }
.mdc-note { justify-self: start; }
.mdc-row { flex-wrap: wrap; align-items: flex-start; }
.mdc-row .frame-row-main { flex: 1 1 16rem; gap: var(--space-1); }
.mdc-nodes { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--space-1); }
</style>
