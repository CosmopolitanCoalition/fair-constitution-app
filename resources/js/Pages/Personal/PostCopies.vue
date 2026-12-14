<script setup>
/**
 * Lane media-copies (W-0754). Copies of post media.
 *
 * The pictures and videos of your posts stay on this node. A linked node that shows your post to
 * its readers keeps a copy for a time. This page lists the nodes that hold a copy of your posts,
 * and asks them to remove it now. It also shows the copy store of this node: the copies it keeps
 * of posts from other nodes. Everyone signed in reads the page. Only the node operator changes
 * the size and the times of the store.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ state: { type: Object, required: true } });
const { t } = useI18n();
const state = ref(props.state);
const form = ref({ ...emptyForm(), ...(props.state.settings || {}) });
const busy = ref(false), error = ref(''), notice = ref('');

function emptyForm() {
    return { max_mb: null, ttl_hours: null, permit_minutes: null, recheck_minutes: null };
}

const mb = bytes => (Number(bytes || 0) / 1048576).toFixed(1);
const when = iso => (iso ? new Date(iso).toLocaleString() : '');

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
    <SettingsShell current="post-copies" :title="t('c_personal.mdc_title')">
        <p>{{ t('c_personal.mdc_intro') }}</p>
        <p v-if="!state.ready" role="status">{{ t('c_personal.mdc_not_ready') }}</p>
        <p v-if="error" role="alert">{{ error }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>

        <section class="stack" style="gap: var(--space-2)">
            <h2>{{ t('c_personal.mdc_held_heading') }}</h2>
            <p class="cc-small">{{ t('c_personal.mdc_held_intro') }}</p>
            <p v-if="!state.held.length">{{ t('c_personal.mdc_held_none') }}</p>
            <article v-for="post in state.held" :key="post.post_id" class="stack" style="gap: var(--space-1)">
                <p><strong>{{ post.excerpt || t('c_personal.mdc_post_no_text') }}</strong> <span v-if="post.deleted" class="cc-small">{{ t('c_personal.mdc_post_deleted') }}</span></p>
                <ul>
                    <li v-for="n in post.nodes" :key="n.id">
                        {{ t('c_personal.mdc_node_line', { node: n.node || t('c_personal.mdc_node_unnamed'), file: n.file, at: when(n.last_at) }) }}
                        <span v-if="n.asked" class="cc-small">{{ t('c_personal.mdc_node_asked') }}</span>
                    </li>
                </ul>
                <div>
                    <Btn variant="secondary" :disabled="busy" @click="removeNow(post)">{{ t('c_personal.mdc_remove_now') }}</Btn>
                </div>
            </article>
            <p class="cc-small">{{ t('c_personal.mdc_remove_note') }}</p>
        </section>

        <section v-if="state.store && state.store.ready" class="stack" style="gap: var(--space-2)">
            <h2>{{ t('c_personal.mdc_store_heading') }}</h2>
            <p>{{ t('c_personal.mdc_store_use', { used: mb(state.store.used_bytes), max: mb(state.store.max_bytes), n: state.store.copies }) }}</p>
            <ul v-if="state.store.nodes.length">
                <li v-for="(n, i) in state.store.nodes" :key="i">{{ t('c_personal.mdc_store_node', { node: n.node || t('c_personal.mdc_node_unnamed'), n: n.copies, mb: mb(n.bytes) }) }}</li>
            </ul>
            <p class="cc-small">{{ t('c_personal.mdc_store_rules', { ttl: state.effective.ttl_hours, permit: state.effective.permit_minutes, recheck: state.effective.recheck_minutes }) }}</p>
        </section>

        <section v-if="state.can_manage" class="stack" style="gap: var(--space-2)">
            <h2>{{ t('c_personal.mdc_manage_heading') }}</h2>
            <p class="cc-small">{{ t('c_personal.mdc_manage_intro') }}</p>
            <label class="stack" style="gap: var(--space-1)">
                <span>{{ t('c_personal.mdc_field_max_mb') }}</span>
                <input v-model="form.max_mb" type="number" min="1" inputmode="numeric" :placeholder="String(state.effective.max_mb)" />
            </label>
            <label class="stack" style="gap: var(--space-1)">
                <span>{{ t('c_personal.mdc_field_ttl_hours') }}</span>
                <input v-model="form.ttl_hours" type="number" min="1" inputmode="numeric" :placeholder="String(state.effective.ttl_hours)" />
            </label>
            <label class="stack" style="gap: var(--space-1)">
                <span>{{ t('c_personal.mdc_field_permit_minutes') }}</span>
                <input v-model="form.permit_minutes" type="number" min="1" inputmode="numeric" :placeholder="String(state.effective.permit_minutes)" />
            </label>
            <label class="stack" style="gap: var(--space-1)">
                <span>{{ t('c_personal.mdc_field_recheck_minutes') }}</span>
                <input v-model="form.recheck_minutes" type="number" min="1" inputmode="numeric" :placeholder="String(state.effective.recheck_minutes)" />
            </label>
            <div>
                <Btn variant="primary" :disabled="busy" @click="save">{{ t('c_personal.mdc_save') }}</Btn>
            </div>
        </section>
        <p v-else class="cc-small">{{ t('c_personal.mdc_operator_only') }}</p>
    </SettingsShell>
</template>
