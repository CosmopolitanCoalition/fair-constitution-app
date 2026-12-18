<script setup>
/**
 * Lane text-translation (W-0637). The glossary of an owner: you, or an organization you belong to.
 *
 * A term has a language, the words a translation into that language must use, and a note.
 * A translation of a project reads the glossary of the owner of the project, and no other.
 * After the translation, a line that holds the term and lacks the required words is flagged for
 * the owner. The line is not changed. Members of an organization read its glossary. Only its
 * officers change it.
 */
import { computed, onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ owners: Array, ready: Boolean });
const { t } = useI18n();
const ownerKey = o => `${o.owner_kind}:${o.owner_id}`;
const chosen = ref(props.owners?.length ? ownerKey(props.owners[0]) : '');
const owner = computed(() => (props.owners || []).find(o => ownerKey(o) === chosen.value) || null);
const terms = ref([]);
const canManage = ref(false);
const busy = ref(false), error = ref(''), notice = ref('');
const form = ref({ term: '', lang: '', required: '', note: '' });
const ownerLabel = o => (o.owner_kind === 'person' ? t('c_personal.ttr_glossary_mine') : o.name);

async function load() {
    if (!owner.value) return;
    error.value = '';
    try {
        const q = new URLSearchParams({ owner_kind: owner.value.owner_kind, owner_id: owner.value.owner_id });
        const r = await fetch(`/workspace/content/glossary/terms?${q}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        terms.value = j.terms || [];
        canManage.value = !!j.can_manage;
    } catch (e) { error.value = e.message; }
}

async function send(path, method, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body === null ? null : JSON.stringify(body) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

async function add() {
    const j = await send('/workspace/content/glossary/terms', 'POST', { owner_kind: owner.value.owner_kind, owner_id: owner.value.owner_id, ...form.value }, t('c_personal.ttr_term_saved'));
    if (j) { terms.value = j.terms || []; form.value = { term: '', lang: form.value.lang, required: '', note: '' }; }
}

async function remove(term) {
    const j = await send(`/workspace/content/glossary/terms/${term.id}`, 'DELETE', null, t('c_personal.ttr_term_removed'));
    if (j) await load();
}

watch(chosen, load);
onMounted(load);
</script>

<template>
    <MePage :title="t('c_personal.ttr_glossary_title')">
        <template #intro>{{ t('c_personal.ttr_glossary_intro') }}</template>
        <template #actions><Link href="/workspace/content" class="btn btn--ghost btn--sm">{{ t('c_personal.mwk_back_to_list') }}</Link></template>
        <p v-if="!ready" role="status" class="settings-notice">{{ t('c_personal.ttr_not_ready') }}</p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="ttr-gowner">
            <h3 id="ttr-gowner">{{ t('c_personal.ttr_glossary_owner') }}</h3>
            <Field :label="t('c_personal.ttr_glossary_of')">
                <template #control="{ id, describedBy }">
                    <select :id="id" v-model="chosen" class="field-input" :aria-describedby="describedBy">
                        <option v-for="o in owners" :key="ownerKey(o)" :value="ownerKey(o)">{{ ownerLabel(o) }}</option>
                    </select>
                </template>
            </Field>
            <p v-if="owner && !canManage" class="muted">{{ t('c_personal.ttr_glossary_read_only') }}</p>
        </section>

        <section v-if="owner && canManage && ready" class="app-setting-card" aria-labelledby="ttr-gadd">
            <h3 id="ttr-gadd">{{ t('c_personal.ttr_term_add') }}</h3>
            <form class="stack" @submit.prevent="add">
                <Field :label="t('c_personal.ttr_term')" :hint="t('c_personal.ttr_term_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="form.term" class="field-input" type="text" maxlength="200" autocomplete="off" required :aria-describedby="describedBy">
                    </template>
                </Field>
                <Field :label="t('c_personal.ttr_term_lang')" :hint="t('c_personal.ttr_lang_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="form.lang" class="field-input" type="text" maxlength="16" autocomplete="off" required :aria-describedby="describedBy">
                    </template>
                </Field>
                <Field :label="t('c_personal.ttr_term_required')" :hint="t('c_personal.ttr_term_required_hint')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="form.required" class="field-input" type="text" maxlength="200" autocomplete="off" required :aria-describedby="describedBy">
                    </template>
                </Field>
                <Field :label="t('c_personal.ttr_term_note')">
                    <template #control="{ id, describedBy }">
                        <input :id="id" v-model="form.note" class="field-input" type="text" maxlength="500" autocomplete="off" :aria-describedby="describedBy">
                    </template>
                </Field>
                <div class="cluster"><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.ttr_term_save') }}</Btn></div>
            </form>
        </section>

        <section v-if="owner" class="app-setting-card" aria-labelledby="ttr-gterms">
            <h3 id="ttr-gterms">{{ t('c_personal.ttr_terms_title') }}</h3>
            <p v-if="!terms.length" class="muted">{{ t('c_personal.ttr_no_terms') }}</p>
            <ul v-else>
                <li v-for="term in terms" :key="term.id">
                    <strong>{{ term.term }}</strong>
                    <span class="settings-pill">{{ term.lang }}</span>
                    <span> {{ t('c_personal.ttr_term_means', { required: term.required }) }}</span>
                    <span v-if="term.note" class="muted"> {{ term.note }}</span>
                    <Btn v-if="canManage" variant="ghost" size="sm" :disabled="busy" @click="remove(term)">{{ t('c_personal.ttr_term_remove') }}</Btn>
                </li>
            </ul>
        </section>
    </MePage>
</template>
