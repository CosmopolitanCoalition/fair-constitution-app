<script setup>
/**
 * Lane deck-factory (W-0646). The editor of one pitch deck.
 *
 * The slides are listed in their order. Choose a slide to edit its layout, heading, text,
 * picture and speaker notes. Move a slide up or down, add a slide after the chosen one, or
 * remove one. The picture comes from the owner's media folder. A person who only reads the
 * project sees the slides and cannot change them.
 *
 * Two zones: the slide list with its order buttons (Move up, Move down, Remove: no drag), and the
 * chosen slide (preview and fields). One column on a narrow screen, the slide list first.
 */
import { computed, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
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
const chosenAt = computed(() => (d.value.slides || []).findIndex(s => s.id === chosenId.value));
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
    <MePage :title="d.name">
        <template #intro>{{ t('c_personal.dck_editor_intro') }}</template>
        <template #actions>
            <Link :href="`${base}/present`" class="btn btn--primary btn--sm"><Icon name="play" size="sm" />{{ t('c_personal.dck_present') }}</Link>
            <Link :href="`${base}/print`" class="btn btn--ghost btn--sm"><Icon name="file-text" size="sm" />{{ t('c_personal.dck_export_pdf') }}</Link>
            <a :href="`${base}/pdf`" class="btn btn--ghost btn--sm"><Icon name="arrow-down" size="sm" />{{ t('c_personal.dck_pdf_file') }}</a>
            <Link :href="`/workspace/content/${d.project.id}`" class="btn btn--ghost btn--sm"><Icon name="arrow-left" size="sm" />{{ t('c_personal.dck_back_to_project', { name: d.project.name }) }}</Link>
        </template>

        <p v-if="notice" role="status" class="settings-notice"><Icon name="check" size="sm" /> {{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
        <p v-if="!d.can_manage" class="dck-note"><span class="frame-chip frame-chip--muted"><Icon name="lock" size="sm" />{{ t('c_me_content.read_only') }}</span> {{ t('c_personal.dck_read_only') }}</p>
        <p v-if="d.made_by === 'model'" class="dck-note"><span class="frame-chip frame-chip--info"><Icon name="sparkles" size="sm" />{{ t('c_personal.dck_made_model') }}</span> {{ t('c_personal.dck_model_draft_note') }}</p>

        <div class="dck-zones">
            <aside class="dck-zone-side" :aria-label="t('c_me_content.dck_controls')">
                <section class="frame-card" aria-labelledby="dck-slides">
                    <div class="frame-card-head">
                        <span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span>
                        <h2 id="dck-slides">{{ t('c_personal.dck_slides_title') }}</h2>
                        <span class="frame-chip frame-chip--muted">{{ t('c_personal.dck_slide_count', { n: (d.slides || []).length }) }}</span>
                    </div>
                    <EmptyState v-if="!(d.slides || []).length" icon="image" :title="t('c_personal.dck_empty')" :body="canEdit ? t('c_me_content.dck_empty_body') : ''" />
                    <ol v-else class="frame-list dck-list">
                        <li v-for="(s, i) in d.slides" :key="s.id" class="frame-row dck-item" :class="{ 'dck-item--on': s.id === chosenId }">
                            <Btn variant="row" class="dck-pick" :pressed="s.id === chosenId" @click="chosenId = s.id">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ t('c_personal.dck_slide_n', { n: i + 1 }) }}<template v-if="s.heading">: {{ s.heading }}</template></span>
                                    <span class="frame-row-s">{{ t(`c_personal.dck_layout_${s.layout}`) }}</span>
                                </span>
                                <span v-if="s.id === chosenId" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me_content.dck_editing') }}</span>
                            </Btn>
                            <span v-if="canEdit" class="frame-row-end">
                                <Btn variant="ghost" size="sm" :disabled="busy || i === 0" :aria-label="t('c_me_content.dck_move_up_n', { n: i + 1 })" @click="move(s, -1)"><Icon name="arrow-up" size="sm" />{{ t('c_personal.dck_move_up') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="busy || i === d.slides.length - 1" :aria-label="t('c_me_content.dck_move_down_n', { n: i + 1 })" @click="move(s, 1)"><Icon name="arrow-down" size="sm" />{{ t('c_personal.dck_move_down') }}</Btn>
                                <Btn variant="ghost" size="sm" :disabled="busy || d.slides.length === 1" :aria-label="t('c_me_content.dck_remove_n', { n: i + 1 })" @click="removeSlide(s)"><Icon name="x" size="sm" />{{ t('c_personal.dck_remove_slide') }}</Btn>
                            </span>
                        </li>
                    </ol>
                    <div v-if="canEdit" class="me-form dck-add">
                        <Field :label="t('c_personal.dck_new_layout')">
                            <template #control="{ id, describedBy }">
                                <select :id="id" v-model="newLayout" class="select" :aria-describedby="describedBy">
                                    <option v-for="l in DECK_LAYOUTS" :key="l" :value="l">{{ t(`c_personal.dck_layout_${l}`) }}</option>
                                </select>
                            </template>
                        </Field>
                        <div><Btn variant="secondary" :disabled="busy" @click="addSlide"><Icon name="plus" size="sm" />{{ t('c_personal.dck_add_slide') }}</Btn></div>
                    </div>
                </section>

                <section v-if="canEdit" class="frame-card" aria-labelledby="dck-name">
                    <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="file-text" size="sm" /></span><h2 id="dck-name">{{ t('c_personal.dck_name') }}</h2></div>
                    <form class="me-form" @submit.prevent="rename">
                        <Field :label="t('c_personal.dck_name')">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="newName" class="field-input" type="text" maxlength="200" autocomplete="off" required :aria-describedby="describedBy">
                            </template>
                        </Field>
                        <div><Btn type="submit" variant="secondary" :disabled="busy">{{ t('c_personal.dck_rename') }}</Btn></div>
                    </form>
                </section>
            </aside>

            <section v-if="chosen" class="frame-card dck-zone-main" aria-labelledby="dck-one">
                <div class="frame-card-head">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon name="image" size="sm" /></span>
                    <h2 id="dck-one">{{ t('c_personal.dck_slide_n', { n: chosenAt + 1 }) }}</h2>
                    <span class="frame-chip frame-chip--muted">{{ t(`c_personal.dck_layout_${preview.layout}`) }}</span>
                </div>
                <div class="dck-preview"><DeckSlide :slide="preview" /></div>
                <form v-if="canEdit && edit" class="me-form dck-form" @submit.prevent="save">
                    <div class="me-form-pair">
                        <Field :label="t('c_personal.dck_layout')">
                            <template #control="{ id, describedBy }">
                                <select :id="id" v-model="edit.layout" class="select" :aria-describedby="describedBy">
                                    <option v-for="l in DECK_LAYOUTS" :key="l" :value="l">{{ t(`c_personal.dck_layout_${l}`) }}</option>
                                </select>
                            </template>
                        </Field>
                        <Field :label="t('c_personal.dck_heading')">
                            <template #control="{ id, describedBy }">
                                <input :id="id" v-model="edit.heading" class="field-input" type="text" maxlength="200" autocomplete="off" :aria-describedby="describedBy">
                            </template>
                        </Field>
                    </div>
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

                    <h3 class="dck-sub">{{ t('c_me_content.dck_picture') }}</h3>
                    <p class="dck-pic-line">{{ edit.picture_path ? t('c_personal.dck_picture_is', { path: edit.picture_path }) : t('c_personal.dck_no_picture') }}</p>
                    <div class="me-seg">
                        <Btn variant="secondary" size="sm" :disabled="busy" @click="browse('')"><Icon name="image" size="sm" />{{ t('c_personal.dck_choose_picture') }}</Btn>
                        <Btn v-if="edit.picture_path" variant="ghost" size="sm" :disabled="busy" @click="edit.picture_path = ''"><Icon name="x" size="sm" />{{ t('c_personal.dck_clear_picture') }}</Btn>
                    </div>
                    <div v-if="pics" class="dck-chooser">
                        <p v-if="!pics.has_folder" class="frame-row-s">{{ t('c_personal.dck_no_folder') }}</p>
                        <p v-else class="frame-row-s">{{ pics.dir ? t('c_personal.dck_in_folder', { folder: pics.dir }) : t('c_personal.dck_in_media') }}</p>
                        <div class="me-seg">
                            <Btn v-if="picsUp !== null" variant="ghost" size="sm" @click="browse(picsUp)"><Icon name="arrow-up" size="sm" />{{ t('c_personal.dck_up') }}</Btn>
                            <Btn variant="ghost" size="sm" @click="pics = null"><Icon name="x" size="sm" />{{ t('c_personal.dck_close') }}</Btn>
                        </div>
                        <p v-if="pics.has_folder && !pics.entries.length" class="frame-row-s">{{ t('c_personal.dck_no_pictures') }}</p>
                        <ul v-else-if="pics.entries.length" class="frame-list">
                            <li v-for="e in pics.entries" :key="e.choice" class="frame-row">
                                <span class="frame-row-main"><span class="frame-row-t"><Icon :name="e.folder ? 'folder' : 'image'" size="sm" /> {{ e.name }}</span></span>
                                <span class="frame-row-end">
                                    <Btn variant="ghost" size="sm" :aria-label="e.folder ? t('c_personal.dck_open_folder', { name: e.name }) : t('c_personal.dck_use_picture', { name: e.name })" @click="pick(e)">{{ e.folder ? t('c_me_content.open') : t('c_me_content.use') }}</Btn>
                                </span>
                            </li>
                        </ul>
                    </div>
                    <div class="dck-save"><Btn type="submit" variant="primary" :disabled="busy"><Icon name="check" size="sm" />{{ t('c_personal.dck_save_slide') }}</Btn></div>
                </form>
                <template v-else>
                    <h3 class="dck-sub">{{ t('c_personal.dck_notes') }}</h3>
                    <p class="dck-notes">{{ chosen.notes || t('c_personal.dck_no_notes') }}</p>
                </template>
            </section>
        </div>
    </MePage>
</template>

<style scoped>
.dck-note { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; margin: 0; }
/* Two zones: the slide list and the chosen slide. One column when the screen is narrow, list first. */
.dck-zones { display: flex; flex-wrap: wrap; gap: var(--space-4); align-items: flex-start; }
.dck-zone-side { flex: 1 1 min(100%, 20rem); min-inline-size: 0; display: grid; gap: var(--space-4); }
.dck-zone-main { flex: 2 1 min(100%, 30rem); min-inline-size: 0; display: grid; gap: var(--space-3); }
.dck-list { margin-block-end: var(--space-3); }
.dck-item { flex-wrap: wrap; }
.dck-item--on { box-shadow: inset var(--space-1) 0 0 var(--gov-gold); padding-inline-start: var(--space-2); }
.dck-pick { flex: 1 1 12rem; min-inline-size: 0; display: flex; align-items: center; gap: var(--space-2); text-align: start; white-space: normal; block-size: auto; min-block-size: var(--frame-target, 2.75rem); }
.dck-add { max-inline-size: none; }
.dck-preview { min-inline-size: 0; }
.dck-form { max-inline-size: none; }
.dck-sub { margin: var(--space-2) 0 0; font-size: var(--text-base); }
.dck-pic-line { margin: 0; overflow-wrap: anywhere; }
.dck-chooser { display: grid; gap: var(--space-2); }
.dck-notes { white-space: pre-line; }
</style>
