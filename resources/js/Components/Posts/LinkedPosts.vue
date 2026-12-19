<script setup>
/**
 * Lane posts-reach (W-0541): posts from linked nodes, and the people on other nodes in a circle.
 *
 * A post from a linked node is a copy. It names the node it came from. The text is shown as text.
 * The copy goes away when the other node stops offering the post. The person asks the linked nodes
 * again with one button. The box also asks them every few minutes.
 *
 * A person on another node reads a post when the author named them in a circle, or wrote it for
 * everyone, and the author shared "Posts" with them on the Sharing page.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Field from '@/Components/Ui/Field.vue';
import PostFiles from '@/Components/Posts/PostFiles.vue';

const props = defineProps({ circles: { type: Array, default: () => [] } });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const posts = ref([]), people = ref([]), inCircle = ref({});
const busy = ref(false), error = ref(''), notice = ref('');
const pick = ref({}); // circle id -> link id

const when = iso => { const d = new Date(iso); return iso && !Number.isNaN(d.getTime()) ? localeFmt.date(d) : ''; };
const others = c => people.value.filter(p => !(inCircle.value[c.id] || []).some(x => x.link_id === p.link_id));

function take(j) {
    posts.value = j.posts || [];
    people.value = j.people || [];
    inCircle.value = j.circles || {};
}
async function call(path, method, data) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`/posts${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        take(j);
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
async function pull() {
    const j = await call('/linked/pull', 'POST');
    if (j) notice.value = t('c_personal.prc_checked', { n: (j.results || []).length });
}
const addLink = c => call(`/circles/${c.id}/links`, 'POST', { link_id: pick.value[c.id] || '' }).then(j => { if (j) pick.value[c.id] = ''; });
const dropLink = (c, p) => call(`/circles/${c.id}/links/${p.link_id}`, 'DELETE');

onMounted(() => call('/linked', 'GET'));
</script>

<template>
    <section class="frame-card" aria-labelledby="prc-linked">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="globe" size="sm" /></span><h2 id="prc-linked">{{ t('c_personal.prc_linked_title') }}</h2></div>
        <p class="muted">{{ t('c_personal.prc_linked_intro') }}</p>
        <p v-if="notice" role="status"><span class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ notice }}</span></p>
        <p v-if="error" role="alert"><span class="frame-chip frame-chip--danger"><Icon name="alert-triangle" size="sm" />{{ error }}</span></p>
        <div><Btn variant="secondary" :disabled="busy" @click="pull">{{ t('c_personal.prc_check_now') }}</Btn></div>
        <p v-if="!posts.length" class="muted">{{ t('c_personal.prc_linked_empty') }}</p>
        <ul v-else class="frame-list">
            <li v-for="p in posts" :key="p.id" class="frame-row lp-post">
                <article class="frame-row-main" :aria-label="t('c_personal.cpo_post_by', { name: p.author })">
                    <span class="frame-row-t">{{ p.author }}</span>
                    <span class="frame-row-s">{{ t('c_personal.prc_from_node', { node: p.source_node || t('c_personal.prc_other_node') }) }} · {{ when(p.at) }}</span>
                    <p class="lp-body">{{ p.body }}</p>
                    <PostFiles :files="p.files || []" />
                </article>
            </li>
        </ul>

        <h3>{{ t('c_personal.prc_circle_people_title') }}</h3>
        <p class="muted">{{ t('c_personal.prc_circle_people_intro') }}</p>
        <p v-if="!people.length" class="muted">{{ t('c_personal.prc_no_people') }}</p>
        <div v-for="c in (people.length ? props.circles : [])" :key="c.id" class="lp-circle">
            <h4>{{ c.name }}</h4>
            <ul class="frame-list">
                <li v-for="p in (inCircle[c.id] || [])" :key="p.link_id" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_personal.prc_person_on_node', { name: p.name, node: p.node || t('c_personal.prc_other_node') }) }}</span></span>
                    <span class="frame-row-end"><Btn variant="ghost" :disabled="busy" @click="dropLink(c, p)">{{ t('c_personal.cpo_circle_remove') }}</Btn></span>
                </li>
            </ul>
            <form v-if="others(c).length" class="cluster" @submit.prevent="addLink(c)">
                <Field :label="t('c_personal.prc_add_person')">
                    <template #control="{ id }">
                        <select :id="id" class="select" v-model="pick[c.id]" required>
                            <option value="">{{ t('c_personal.prc_choose_person') }}</option>
                            <option v-for="p in others(c)" :key="p.link_id" :value="p.link_id">{{ t('c_personal.prc_person_on_node', { name: p.name, node: p.node || t('c_personal.prc_other_node') }) }}</option>
                        </select>
                    </template>
                </Field>
                <Btn type="submit" variant="secondary" :disabled="busy || !pick[c.id]">{{ t('c_personal.cpo_circle_add') }}</Btn>
            </form>
        </div>
    </section>
</template>

<style>
/* LinkedPosts: the frame list and rows; every class here starts with lp-. */
.lp-post { align-items: flex-start; }
.lp-body { margin: var(--space-1) 0 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.lp-circle { display: flex; flex-direction: column; gap: var(--space-2); padding-block: var(--space-2); border-block-start: 1px solid var(--gov-border); }
.lp-circle h4 { margin: 0; }
</style>
