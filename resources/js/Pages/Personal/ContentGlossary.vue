<script setup>
/**
 * Lane text-translation (W-0637). The glossary of an owner: you, or an organization you belong to.
 *
 * A term has a language, the words a translation into that language must use, and a note.
 * A translation of a project reads the glossary of the owner of the project, and no other.
 * After the translation, a line that holds the term and lacks the required words is flagged for
 * the owner. The line is not changed. Members of an organization read its glossary. Only its
 * officers change it.
 *
 * Two zones: the terms (the thing) and the form that adds a term. One column on a narrow screen.
 */
import { computed, onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { languageName } from '@/lib/messageLanguage.js';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({ owners: Array, ready: Boolean });
const { t, locale } = useI18n();
const ownerKey = o => `${o.owner_kind}:${o.owner_id}`;
const chosen = ref(props.owners?.length ? ownerKey(props.owners[0]) : '');
const owner = computed(() => (props.owners || []).find(o => ownerKey(o) === chosen.value) || null);
const terms = ref([]);
const canManage = ref(false);
const busy = ref(false), error = ref(''), notice = ref('');
const form = ref({ term: '', lang: '', required: '', note: '' });
// A language is shown by its name in the reader's language. The code is typed only in the form.
const langName = code => (code ? languageName(code, locale.value) : '');
const typedLang = computed(() => {
    const code = form.value.lang.trim();
    const name = code ? langName(code) : '';
    return name && name !== code ? name : '';
});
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
    <MePage page="workspace-content-glossary" :title="t('c_personal.ttr_glossary_title')">
        <template #intro>{{ t('c_personal.ttr_glossary_intro') }}</template>
        <template #actions><Link href="/workspace/content" class="btn btn--ghost btn--sm"><Icon name="arrow-left" size="sm" />{{ t('c_personal.mwk_back_to_list') }}</Link></template>
        <template v-if="(owners || []).length > 1" #tabs>
            <Field :label="t('c_personal.ttr_glossary_of')">
                <template #control="{ id, describedBy }">
                    <select :id="id" v-model="chosen" class="select" :aria-describedby="describedBy">
                        <option v-for="o in owners" :key="ownerKey(o)" :value="ownerKey(o)">{{ ownerLabel(o) }}</option>
                    </select>
                </template>
            </Field>
        </template>

        <p v-if="!ready" role="status" class="frame-notice"><Icon name="info" size="sm" />{{ t('c_personal.ttr_not_ready') }}</p>
        <p v-if="notice" role="status" class="settings-notice"><Icon name="check" size="sm" /> {{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
        <p v-if="owner && !canManage" class="gl-readonly"><span class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_me_content.read_only') }}</span> {{ t('c_personal.ttr_glossary_read_only') }}</p>

        <section v-if="!owner" class="frame-card" aria-labelledby="ttr-gowner">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="languages" size="sm" /></span><h2 id="ttr-gowner">{{ t('c_personal.ttr_glossary_owner') }}</h2></div>
            <EmptyState icon="languages" :title="t('c_me_content.gl_no_owner_title')" :body="t('c_me_content.gl_no_owner_body')" />
        </section>

        <div v-else class="gl-zones">
            <section class="frame-card gl-zone-main" aria-labelledby="ttr-gterms">
                <div class="frame-card-head">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon name="languages" size="sm" /></span>
                    <h2 id="ttr-gterms">{{ t('c_personal.ttr_terms_title') }}</h2>
                    <span class="frame-chip frame-chip--muted">{{ owner.owner_kind === 'person' ? t('c_personal.ttr_glossary_mine') : owner.name }}</span>
                </div>
                <EmptyState v-if="!terms.length" icon="languages" :title="t('c_personal.ttr_no_terms')" :body="canManage ? t('c_me_content.gl_none_body') : t('c_me_content.gl_none_body_read')">
                    <a v-if="canManage && ready" href="#ttr-gadd" class="btn btn--ghost btn--sm"><Icon name="plus" size="sm" />{{ t('c_personal.ttr_term_add') }}</a>
                </EmptyState>
                <ul v-else class="frame-list">
                    <li v-for="term in terms" :key="term.id" class="frame-row">
                        <span class="frame-row-main">
                            <span class="frame-row-t">{{ term.term }}</span>
                            <span class="frame-row-s">{{ t('c_personal.ttr_term_means', { required: term.required }) }}</span>
                            <span v-if="term.note" class="frame-row-s">{{ term.note }}</span>
                        </span>
                        <span class="frame-row-end">
                            <span class="frame-chip"><Icon name="languages" size="sm" />{{ langName(term.lang) }}</span>
                            <Btn v-if="canManage" variant="ghost" size="sm" :disabled="busy" :aria-label="t('c_me_content.gl_remove_named', { term: term.term })" @click="remove(term)">{{ t('c_personal.ttr_term_remove') }}</Btn>
                        </span>
                    </li>
                </ul>
            </section>

            <section v-if="canManage && ready" id="ttr-gadd" class="frame-card gl-zone-side" aria-labelledby="ttr-gadd-h" tabindex="-1">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="plus" size="sm" /></span><h2 id="ttr-gadd-h">{{ t('c_personal.ttr_term_add') }}</h2></div>
                <form class="me-form" @submit.prevent="add">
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
                    <p v-if="typedLang" class="frame-row-s" aria-live="polite">{{ t('c_me_content.lang_is', { name: typedLang }) }}</p>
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
                    <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.ttr_term_save') }}</Btn></div>
                </form>
            </section>
        </div>
    </MePage>
</template>

<style scoped>
.gl-readonly { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; margin: 0; }
/* Two zones: the terms and the form. One column when the screen is narrow. */
.gl-zones { display: flex; flex-wrap: wrap; gap: var(--space-4); align-items: flex-start; }
.gl-zone-main { flex: 2 1 min(100%, 28rem); min-inline-size: 0; }
.gl-zone-side { flex: 1 1 min(100%, 18rem); min-inline-size: 0; }
</style>
