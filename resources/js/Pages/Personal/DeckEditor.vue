<script setup>
/**
 * Lane deck-factory (W-0646). The editor of one pitch deck.
 *
 * The slides are listed in their order. Choose a slide to edit its layout, heading, text,
 * picture and speaker notes. Move a slide up or down, add a slide after the chosen one, or
 * remove one. The picture comes from the owner's media folder. A person who only reads the
 * project sees the slides and cannot change them.
 */
import { computed, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import DeckSlide from '@/Components/Media/DeckSlide.vue';
import { csrfFetch } from '@/lib/csrf';
import { DECK_LAYOUTS, deckMoved } from '@/lib/deck.js';

const props = defineProps({ deck: Object });
const { t } = useI18n();
const d = ref({ ...props.deck });
const chosenId = ref(props.deck?.slides?.[0]?.id || null);
const edit = ref(null); // the form of the chosen slide
const newLayout = ref('statement');
const newName = ref(props.deck?.name || '');
const pics = ref(null); // { entries, dir, has_folder } while the picture chooser is open
const busy = ref(false), error = ref(''), notice = ref('');

const base = computed(() => `/workspace/content/${d.value.project.id}/decks/${d.value.id}`);
const canEdit = computed(() => d.value.can_manage && d.value.project.status === 'active');
const chosen = computed(() => (d.value.slides || []).find(s => s.id === chosenId.value) || null);
const preview = computed(() => (edit.value ? { ...chosen.value, ...edit.value, picture_url: edit.value.picture_path === chosen.value?.picture_path ? chosen.value?.picture_url : null } : chosen.value));
const picsUp = computed(() => {
    const dir = pics.value?.dir || '';
    return dir === '' ? null : dir.split('/').slice(0, -1).join('/');
});

watch(chosen, s => {
    edit.value = s ? { layout: s.layout, heading: s.heading, body: s.body, notes: s.notes, picture_path: s.picture_path || '' } : null;
    pics.value = null;
}, { immediate: true });

async function send(path, method, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, {
            method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body === null ? null : JSON.stringify(body),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (j.deck) d.value = j.deck;
        if (done) notice.value = done;
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}

const rename = () => send(base.value, 'PATCH', { name: newName.value }, t('c_personal.dck_saved'));
const save = () => send(`${base.value}/slides/${chosenId.value}`, 'PATCH', { ...edit.value, picture_path: edit.value.picture_path || null }, t('c_personal.dck_saved'));

async function addSlide() {
    const j = await send(`${base.value}/slides`, 'POST', { layout: newLayout.value, after: chosenId.value }, t('c_personal.dck_slide_added'));
    if (j?.slide_id) chosenId.value = j.slide_id;
}

async function removeSlide(s) {
    const ids = (d.value.slides || []).map(x => x.id);
    const at = ids.indexOf(s.id);
    const j = await send(`${base.value}/slides/${s.id}`, 'DELETE', null, t('c_personal.dck_slide_removed'));
    if (j && chosenId.value === s.id) chosenId.value = d.value.slides[Math.max(0, at - 1)]?.id || null;
}

function move(s, dir) {
    const order = deckMoved((d.value.slides || []).map(x => x.id), s.id, dir);
    if (order) send(`${base.value}/order`, 'POST', { order }, t('c_personal.dck_order_saved'));
}

async function browse(dir = '') {
    error.value = '';
    try {
        const r = await fetch(`${base.value}/pictures?dir=${encodeURIComponent(dir)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        pics.value = j;
    } catch (e) { error.value = e.message; }
}

function pick(entry) {
    if (entry.folder) { browse(entry.choice); return; }
    edit.value.picture_path = entry.choice;
    pics.value = null;
    notice.value = t('c_personal.dck_picture_chosen');
}
</script>

<template>
    <PageScaffold :title="d.name">
        <template #intro>{{ t('c_personal.dck_editor_intro') }}</template>
        <p class="cluster">
            <Link :href="`/workspace/content/${d.project.id}`">{{ t('c_personal.dck_back_to_project', { name: d.project.name }) }}</Link>
            <Link :href="`${base}/present`">{{ t('c_personal.dck_present') }}</Link>
            <Link :href="`${base}/print`">{{ t('c_personal.dck_export_pdf') }}</Link>
        </p>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!d.can_manage" class="muted">{{ t('c_personal.dck_read_only') }}</p>
        <p v-if="d.made_by === 'model'" class="muted">{{ t('c_personal.dck_model_draft_note') }}</p>

        <form v-if="canEdit" class="cluster" @submit.prevent="rename">
            <Field :label="t('c_personal.dck_name')">
                <template #control="{ id, describedBy }">
                    <input :id="id" v-model="newName" class="field-input" type="text" maxlength="200" autocomplete="off" required :aria-describedby="describedBy">
                </template>
            </Field>
            <Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.dck_rename') }}</Btn>
        </form>

        <div class="dck-editor">
            <section class="app-setting-card" aria-labelledby="dck-slides">
                <h3 id="dck-slides">{{ t('c_personal.dck_slides_title') }}</h3>
                <ol class="dck-list">
                    <li v-for="(s, i) in d.slides" :key="s.id" :class="{ 'dck-list__on': s.id === chosenId }">
                        <button type="button" class="dck-list__pick" :aria-pressed="s.id === chosenId" @click="chosenId = s.id">
                            <span>{{ t('c_personal.dck_slide_n', { n: i + 1 }) }}</span>
                            <span class="muted"> {{ t(`c_personal.dck_layout_${s.layout}`) }}</span>
                            <span class="dck-list__heading">{{ s.heading }}</span>
                        </button>
                        <div v-if="canEdit" class="cluster">
                            <Btn variant="ghost" size="sm" :disabled="busy || i === 0" @click="move(s, -1)">{{ t('c_personal.dck_move_up') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="busy || i === d.slides.length - 1" @click="move(s, 1)">{{ t('c_personal.dck_move_down') }}</Btn>
                            <Btn variant="ghost" size="sm" :disabled="busy || d.slides.length === 1" @click="removeSlide(s)">{{ t('c_personal.dck_remove_slide') }}</Btn>
                        </div>
                    </li>
                </ol>
                <div v-if="canEdit" class="cluster">
                    <Field :label="t('c_personal.dck_new_layout')">
                        <template #control="{ id, describedBy }">
                            <select :id="id" v-model="newLayout" class="field-input" :aria-describedby="describedBy">
                                <option v-for="l in DECK_LAYOUTS" :key="l" :value="l">{{ t(`c_personal.dck_layout_${l}`) }}</option>
                            </select>
                        </template>
                    </Field>
                    <Btn variant="secondary" :disabled="busy" @click="addSlide">{{ t('c_personal.dck_add_slide') }}</Btn>
                </div>
            </section>

            <section v-if="chosen" class="app-setting-card" aria-labelledby="dck-one">
                <h3 id="dck-one">{{ t('c_personal.dck_slide_n', { n: d.slides.indexOf(chosen) + 1 }) }}</h3>
                <DeckSlide :slide="preview" />
                <form v-if="canEdit && edit" class="stack" @submit.prevent="save">
                    <Field :label="t('c_personal.dck_layout')">
                        <template #control="{ id, describedBy }">
                            <select :id="id" v-model="edit.layout" class="field-input" :aria-describedby="describedBy">
                                <option v-for="l in DECK_LAYOUTS" :key="l" :value="l">{{ t(`c_personal.dck_layout_${l}`) }}</option>
                            </select>
                        </template>
                    </Field>
                    <Field :label="t('c_personal.dck_heading')">
                        <template #control="{ id, describedBy }">
                            <input :id="id" v-model="edit.heading" class="field-input" type="text" maxlength="200" autocomplete="off" :aria-describedby="describedBy">
                        </template>
                    </Field>
                    <Field :label="t('c_personal.dck_body')" :hint="t('c_personal.dck_body_hint')">
                        <template #control="{ id, describedBy }">
                            <textarea :id="id" v-model="edit.body" class="field-input" rows="6" maxlength="4000" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <Field :label="t('c_personal.dck_notes')" :hint="t('c_personal.dck_notes_hint')">
                        <template #control="{ id, describedBy }">
                            <textarea :id="id" v-model="edit.notes" class="field-input" rows="4" maxlength="4000" :aria-describedby="describedBy" />
                        </template>
                    </Field>
                    <div class="stack">
                        <p>{{ edit.picture_path ? t('c_personal.dck_picture_is', { path: edit.picture_path }) : t('c_personal.dck_no_picture') }}</p>
                        <div class="cluster">
                            <Btn variant="secondary" size="sm" :disabled="busy" @click="browse('')">{{ t('c_personal.dck_choose_picture') }}</Btn>
                            <Btn v-if="edit.picture_path" variant="ghost" size="sm" :disabled="busy" @click="edit.picture_path = ''">{{ t('c_personal.dck_clear_picture') }}</Btn>
                        </div>
                        <div v-if="pics" class="stack">
                            <p v-if="!pics.has_folder" class="muted">{{ t('c_personal.dck_no_folder') }}</p>
                            <p v-else class="muted">{{ pics.dir ? t('c_personal.dck_in_folder', { folder: pics.dir }) : t('c_personal.dck_in_media') }}</p>
                            <div class="cluster">
                                <Btn v-if="picsUp !== null" variant="ghost" size="sm" @click="browse(picsUp)">{{ t('c_personal.dck_up') }}</Btn>
                                <Btn variant="ghost" size="sm" @click="pics = null">{{ t('c_personal.dck_close') }}</Btn>
                            </div>
                            <p v-if="pics.has_folder && !pics.entries.length" class="muted">{{ t('c_personal.dck_no_pictures') }}</p>
                            <ul v-else>
                                <li v-for="e in pics.entries" :key="e.choice">
                                    <Btn variant="ghost" size="sm" @click="pick(e)">{{ e.folder ? t('c_personal.dck_open_folder', { name: e.name }) : t('c_personal.dck_use_picture', { name: e.name }) }}</Btn>
                                </li>
                            </ul>
                        </div>
                    </div>
                    <div class="cluster">
                        <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.dck_save_slide') }}</Btn>
                    </div>
                </form>
                <template v-else>
                    <h4>{{ t('c_personal.dck_notes') }}</h4>
                    <p class="dck-notes">{{ chosen.notes || t('c_personal.dck_no_notes') }}</p>
                </template>
            </section>
        </div>
    </PageScaffold>
</template>

<style scoped>
.dck-editor { display: grid; grid-template-columns: minmax(16rem, 1fr) 2fr; gap: var(--space-4, 1rem); align-items: start; }
@media (max-width: 900px) { .dck-editor { grid-template-columns: 1fr; } }
.dck-list { padding-left: 0; list-style: none; display: grid; gap: 0.5rem; }
.dck-list li { border: 1px solid var(--gov-border, #cccccc); border-radius: var(--radius-sm, 4px); padding: 0.5rem; }
.dck-list__on { border-color: var(--gov-primary, #1d4ed8) !important; }
.dck-list__pick { display: block; width: 100%; text-align: left; background: none; border: 0; padding: 0; cursor: pointer; color: inherit; font: inherit; min-height: var(--target-min, 2.75rem); }
.dck-list__pick:focus-visible { outline: 3px solid var(--gov-focus, #ffbf47); }
.dck-list__heading { display: block; font-weight: 600; }
.dck-notes { white-space: pre-line; }
</style>
