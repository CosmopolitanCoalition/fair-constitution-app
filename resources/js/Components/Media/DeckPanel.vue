<script setup>
/**
 * Lane deck-factory (W-0646). Pitch decks on the page of one content project.
 *
 * Build from a concept: write a few lines. With your own model connection the model writes a
 * first draft of six slides: the title, the problem, the answer, how it works, who it is for and
 * the ask. Without one, a template deck with the same six slides is made. It places your words
 * on the first slide and invents nothing. A model answer in any other shape is refused.
 */
import { onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ projectId: { type: String, required: true }, active: { type: Boolean, default: true } });
const emit = defineEmits(['changed']);
const { t } = useI18n();
const st = ref(null); // { decks, can_manage, has_model, ready }
const busy = ref(false), error = ref(''), notice = ref('');
const form = ref({ concept: '', title: '', use_model: true });
const base = () => `/workspace/content/${props.projectId}`;

async function load() {
    try {
        const r = await fetch(`${base()}/decks`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        st.value = j;
    } catch (e) { error.value = e.message; }
}

async function build() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`${base()}/decks`, {
            method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ concept: form.value.concept, title: form.value.title || null, use_model: !!(st.value?.has_model && form.value.use_model) }),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        notice.value = j.made_by === 'model' ? t('c_personal.dck_built_model') : t('c_personal.dck_built_template');
        form.value.concept = ''; form.value.title = '';
        await load();
        emit('changed');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

// Lane post-org-join: removing a deck asks first. The deck and its slides go in one act.
const confirming = ref(null); // the id of the deck whose removal waits for a yes
async function remove(d) {
    if (confirming.value !== d.id) { confirming.value = d.id; return; }
    confirming.value = null;
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(`${base()}/decks/${d.id}`, {
            method: 'DELETE', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ confirm: true }),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        notice.value = t('c_personal.dck_removed');
        await load();
        emit('changed');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

onMounted(load);
</script>

<template>
    <section class="frame-card" aria-labelledby="dck-panel">
        <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="image" size="sm" /></span><h2 id="dck-panel">{{ t('c_personal.dck_title') }}</h2></div>
        <p class="muted">{{ t('c_personal.dck_intro') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <template v-if="st">
            <p v-if="!st.ready" role="status" class="settings-notice">{{ t('c_personal.dck_not_ready') }}</p>
            <p v-if="!st.decks.length" class="muted">{{ t('c_personal.dck_none') }}</p>
            <ul v-else>
                <li v-for="d in st.decks" :key="d.id">
                    <strong>{{ d.name }}</strong>
                    <span class="muted"> {{ t('c_personal.dck_slide_count', { n: d.slides }) }}</span>
                    <span class="settings-pill">{{ d.made_by === 'model' ? t('c_personal.dck_made_model') : t('c_personal.dck_made_template') }}</span>
                    <div class="cluster">
                        <Link :href="`${base()}/decks/${d.id}`">{{ st.can_manage ? t('c_personal.dck_edit') : t('c_personal.dck_open') }}</Link>
                        <Link :href="`${base()}/decks/${d.id}/present`">{{ t('c_personal.dck_present') }}</Link>
                        <Link :href="`${base()}/decks/${d.id}/print`">{{ t('c_personal.dck_export_pdf') }}</Link>
                        <Btn v-if="st.can_manage && active && confirming !== d.id" variant="ghost" size="sm" :disabled="busy" @click="remove(d)">{{ t('c_personal.dck_remove') }}</Btn>
                    </div>
                    <!-- Lane post-org-join: the confirmation before a deck and its slides are removed. -->
                    <!-- Lane F29-W3: an inline question, not a layer: a group; Escape (Back on a remote) keeps the deck. -->
                    <div v-if="confirming === d.id" role="group" :aria-label="t('c_personal.poj_deck_remove_title')" class="stack" @keydown.esc.stop="confirming = null">
                        <p>{{ t('c_personal.poj_deck_remove_sure', { name: d.name, n: d.slides }) }}</p>
                        <div class="cluster">
                            <Btn variant="danger" size="sm" :disabled="busy" @click="remove(d)">{{ t('c_personal.poj_deck_remove_yes') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="busy" @click="confirming = null">{{ t('c_personal.poj_deck_remove_no') }}</Btn>
                        </div>
                    </div>
                </li>
            </ul>

            <form v-if="st.can_manage && st.ready && active" class="stack" @submit.prevent="build">
                <h3>{{ t('c_personal.dck_build_title') }}</h3>
                <Field :label="t('c_personal.dck_concept')" :hint="t('c_personal.dck_concept_hint')">
                    <template #control="{ id, describedBy }">
                        <textarea :id="id" v-model="form.concept" class="field-input" rows="5" maxlength="2000" required :aria-describedby="describedBy" />
                    </template>
                </Field>
                <Field :label="t('c_personal.dck_name_optional')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="form.title" class="field-input" type="text" maxlength="160" autocomplete="off" :aria-describedby="describedBy">
                    </template>
                </Field>
                <label v-if="st.has_model" class="cluster">
                    <input v-model="form.use_model" type="checkbox">
                    <span>{{ t('c_personal.dck_use_model') }}</span>
                </label>
                <p v-if="!st.has_model" class="muted">{{ t('c_personal.dck_no_model') }}</p>
                <p v-else class="muted">{{ t('c_personal.dck_model_note') }}</p>
                <div class="cluster">
                    <Btn type="submit" variant="primary" :disabled="busy || !form.concept.trim()">{{ t('c_personal.dck_build_go') }}</Btn>
                </div>
            </form>
        </template>
    </section>
</template>
