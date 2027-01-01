<script setup>
/**
 * Map/MapChoiceFlow — W-1116. How one person, organization or box shows on the map, as a short
 * guided choice: the level, the exact shape on a small map, who sees it, what shows, then what a
 * stranger, a signed-in person and a linked box would see. Nothing changes before the last step.
 *
 * `choice` is App\Services\Atlas\MapChoices::state(). The parent keeps the page state: `saved`
 * carries the fresh state of the page after a save.
 */
import { computed, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Stepper from '@/Components/Ui/Stepper.vue';
import MapEntryCard from '@/Components/Map/MapEntryCard.vue';
import MapShape from '@/Components/Map/MapShape.vue';
import PlaceSearch from '@/Components/Map/PlaceSearch.vue';
import { csrfFetch } from '@/lib/csrf.js';
import { bodyOf, draftOf, isGroup, stepReady, stepsOf } from '@/lib/mapChoice.js';
import { squareBeside } from '@/lib/mapSquare.js';
import { distanceShown, isImperial } from '@/lib/units.js';

const props = defineProps({
    choice: { type: Object, required: true },
    /** The name of the subject for the headings and the labels. */
    name: { type: String, required: true },
    /** The groups of the person: { household: [{id, name}], organization: [...], circle: [...] }. */
    groups: { type: Object, default: () => ({}) },
    floor: { type: Number, default: 3 },
    headingLevel: { type: Number, default: 3 },
});
const emit = defineEmits(['saved']);
const { t, locale } = useI18n();
const NOTE_MAX = 160;
/** The two buttons of a row, written in full: the help text of the page names them. */
const BUTTONS = {
    person: { start: 'c_personal.mpc_person_start', hide: 'c_personal.mpc_person_hide' },
    organization: { start: 'c_personal.mpc_organization_start', hide: 'c_personal.mpc_organization_hide' },
    node: { start: 'c_personal.mpc_node_start', hide: 'c_personal.mpc_node_hide' },
};
const TICK = { person: 'user', organization: 'building', node: 'box' };

const type = computed(() => props.choice.type);
const open = ref(false), at = ref(0), busy = ref(false), error = ref(''), notice = ref('');
const draft = ref(draftOf(props.choice));
const seen = ref(null);
const head = ref(null);
watch(() => props.choice, (c) => { if (!open.value) draft.value = draftOf(c); });

const steps = computed(() => stepsOf(draft.value.level));
const step = computed(() => steps.value[Math.min(at.value, steps.value.length - 1)]);
const last = computed(() => at.value >= steps.value.length - 1);
const ready = computed(() => stepReady(type.value, step.value, draft.value));
const stepper = computed(() => steps.value.map((s, i) => ({ label: t('c_personal.mpc_step_' + s), state: i < at.value ? 'done' : i === at.value ? 'active' : 'pending' })));
const word = (key) => t(BUTTONS[type.value][key]);
const usable = computed(() => (props.choice.places || []).filter((p) => p.uses));

const now = computed(() => {
    const c = props.choice;
    if (c.held) return t('c_personal.mpc_now_held');
    if (c.legacy) return t('c_personal.mpc_now_legacy');
    if (c.level === 'area') return t('c_personal.mpc_now_area', { place: c.place?.name || '' });
    if (c.level === 'square') return isImperial() ? t('c_personal.mpc_now_square_mi', { n: distanceShown(c.square?.km) }) : t('c_personal.mpc_now_square', { km: c.square?.km });
    return t(c.level === 'counted' ? 'c_personal.mpc_now_counted' : 'c_personal.mpc_now_hidden');
});
const shown = computed(() => !props.choice.held && (props.choice.legacy || props.choice.level !== 'hidden'));
const seenBy = computed(() => (shown.value && props.choice.audience ? t('c_personal.mpc_now_seen', { who: audienceLabel(props.choice.audience, props.choice.audience_ref) }) : ''));
const day = (d) => new Date(d + 'T00:00:00').toLocaleDateString(locale.value, { dateStyle: 'medium' });

function audienceLabel(a, ref = null) {
    const group = ref && (props.groups[a] || []).find((g) => g.id === ref);
    return group ? group.name : t(`c_personal.mpc_aud_${a}`);
}

async function send(method, path, body) {
    busy.value = true; error.value = '';
    try {
        const r = await csrfFetch('/settings/map/choice' + path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.atb_save_failed'));
        return j;
    } catch (e) { error.value = e.message; return null; } finally { busy.value = false; }
}
const focusHead = () => nextTick(() => head.value?.focus());

function start() {
    draft.value = draftOf(props.choice);
    if (!(props.choice.levels || []).includes(draft.value.level)) draft.value.level = 'hidden';
    at.value = 0; seen.value = null; notice.value = ''; error.value = ''; open.value = true;
    focusHead();
}
function close() { open.value = false; error.value = ''; }

async function askSquare(square) {
    const j = await send('POST', '/square', { ...bodyOf(type.value, props.choice.id, { ...draft.value, square }), level: 'square' });
    if (j) draft.value.square = j;
}
function move(way) { askSquare(squareBeside(draft.value.square, way)); }
function pickPlace(p) {
    const was = draft.value.place?.id;
    draft.value.place = p;
    if (type.value === 'node' && was !== p.id) { draft.value.square = null; if (draft.value.level === 'square') askSquare(null); }
}
function pickArea(p) { draft.value.place = p.uses; }

async function next() {
    if (!ready.value) return;
    if (last.value) { save(draft.value); return; }
    const to = steps.value[at.value + 1];
    if (to === 'preview') {
        const j = await send('POST', '/preview', bodyOf(type.value, props.choice.id, draft.value));
        if (!j) return;
        seen.value = j;
    }
    at.value += 1; error.value = '';
    focusHead();
    if (to === 'shape' && draft.value.level === 'square' && !draft.value.square && (type.value !== 'node' || draft.value.place)) askSquare(null);
}
function back() { if (at.value > 0) { at.value -= 1; error.value = ''; focusHead(); } }
async function save(what) {
    const j = await send('PUT', '', bodyOf(type.value, props.choice.id, what));
    if (!j) return;
    open.value = false;
    notice.value = t(what.level === 'hidden' ? 'c_personal.mpc_said_hidden' : 'c_personal.mpc_said_saved');
    emit('saved', j);
}
const hide = () => save({ level: 'hidden' });
function tick(field, on) { draft.value.fields = on ? [...draft.value.fields, field] : draft.value.fields.filter((f) => f !== field); }
</script>

<template>
    <div class="map-choice" :data-test="'map-choice-' + type">
        <div class="frame-row map-choice-now">
            <span class="frame-row-main">
                <component :is="'h' + headingLevel" class="frame-row-t"><Icon :name="TICK[type]" size="sm" /> {{ name }}</component>
                <span class="frame-row-s">{{ now }}</span>
                <span v-if="seenBy" class="frame-row-s">{{ seenBy }}</span>
                <span v-if="shown && choice.review_at" class="frame-row-s">{{ choice.review_due ? t('c_personal.mpc_review_due') : t('c_personal.mpc_review', { date: day(choice.review_at) }) }}</span>
                <span v-if="choice.child" class="frame-row-s">{{ t('c_personal.mpc_child') }}</span>
            </span>
            <span class="frame-row-end">
                <span v-if="shown" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.atb_shown') }}</span>
                <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_personal.atb_hidden') }}</span>
                <Btn v-if="shown || choice.held" size="sm" variant="secondary" :disabled="busy" @click="hide">{{ word('hide') }}</Btn>
                <Btn v-if="!open" size="sm" variant="primary" :disabled="busy" @click="start">{{ word('start') }}</Btn>
            </span>
        </div>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>

        <section v-if="open" class="map-choice-flow" :aria-label="t('c_personal.mpc_flow_for', { name })">
            <Stepper v-if="steps.length > 1" :steps="stepper" />
            <component :is="'h' + (headingLevel + 1)" ref="head" tabindex="-1" class="map-choice-h">{{ t('c_personal.mpc_ask_' + step) }}</component>

            <fieldset v-if="step === 'level'" class="map-choice-set">
                <legend class="visually-hidden">{{ t('c_personal.mpc_ask_level') }}</legend>
                <label v-for="l in choice.levels" :key="l" class="radio map-choice-opt">
                    <input v-model="draft.level" type="radio" :name="'mpc-level-' + type + choice.id" :value="l" />
                    <span><strong>{{ t('c_personal.mpc_level_' + l) }}</strong><span class="frame-row-s">{{ l === 'counted' ? t('c_personal.mpc_level_counted_d', { floor }) : t(`c_personal.mpc_level_${l}_d`) }}</span></span>
                </label>
                <p v-if="type === 'node'" class="frame-row-s">{{ t('c_personal.mpc_node_home') }}</p>
            </fieldset>

            <template v-else-if="step === 'shape'">
                <PlaceSearch v-if="type === 'node'" :chosen="draft.place" @choose="pickPlace" />
                <template v-if="draft.level === 'area'">
                    <fieldset v-if="type !== 'node'" class="map-choice-set">
                        <legend class="visually-hidden">{{ t('c_personal.mpc_ask_shape') }}</legend>
                        <label v-for="p in usable" :key="p.id" class="radio map-choice-opt">
                            <input type="radio" :name="'mpc-place-' + type + choice.id" :value="p.id" :checked="draft.place?.id === p.id" :disabled="p.uses.id !== p.id || undefined" @change="pickArea(p)" />
                            <span>{{ p.name }}<span v-if="p.uses.id !== p.id" class="frame-row-s">{{ t('c_personal.mpc_too_small', { place: p.uses.name }) }}</span></span>
                        </label>
                        <p v-if="!usable.length" class="frame-row-s">{{ t(type === 'person' ? 'c_personal.mpc_no_home' : 'c_personal.mpc_no_place') }}</p>
                    </fieldset>
                    <p v-else class="frame-row-s">{{ t('c_personal.mpc_node_area') }}</p>
                    <MapShape v-if="draft.place" :key="'area'" :label="t('c_personal.mpc_map_area', { place: draft.place.name })" :place="draft.place" />
                </template>
                <template v-else-if="type !== 'node' || draft.place">
                    <p class="frame-row-s">{{ t('c_personal.mpc_square_help') }}</p>
                    <MapShape :key="'square'" pick :label="t('c_personal.mpc_map_square')" :square="draft.square" :place="draft.square?.place || null" @square="askSquare" />
                    <p v-if="draft.square" role="status" class="frame-row-s">{{ isImperial() ? t('c_personal.mpc_square_now_mi', { n: distanceShown(draft.square.km) }) : t('c_personal.mpc_square_now', { km: draft.square.km }) }}</p>
                    <div v-if="draft.square" class="map-choice-move" role="group" :aria-label="t('c_personal.mpc_move')">
                        <Btn v-for="w in ['north', 'south', 'west', 'east']" :key="w" size="sm" variant="secondary" :disabled="busy" @click="move(w)">{{ t('c_personal.mpc_move_' + w) }}</Btn>
                    </div>
                    <p class="frame-row-s">{{ t('c_personal.mpc_square_kept') }}</p>
                </template>
            </template>

            <fieldset v-else-if="step === 'audience'" class="map-choice-set">
                <legend class="visually-hidden">{{ t('c_personal.mpc_ask_audience') }}</legend>
                <template v-for="a in choice.audiences" :key="a">
                    <label v-if="!isGroup(type, a) || (groups[a] || []).length" class="radio map-choice-opt">
                        <input v-model="draft.audience" type="radio" :name="'mpc-aud-' + type + choice.id" :value="a" @change="draft.audience_ref = isGroup(type, a) ? (groups[a][0]?.id || null) : null" />
                        <span><strong>{{ t('c_personal.mpc_aud_' + a) }}</strong><span class="frame-row-s">{{ t(`c_personal.mpc_aud_${a}_d`) }}</span></span>
                    </label>
                </template>
                <Field v-if="isGroup(type, draft.audience)" :label="t('c_personal.mpc_which_' + draft.audience)">
                    <template #control="{ id }">
                        <select :id="id" v-model="draft.audience_ref" class="select"><option v-for="g in groups[draft.audience] || []" :key="g.id" :value="g.id">{{ g.name }}</option></select>
                    </template>
                </Field>
                <CheckboxField v-if="type === 'person' && draft.audience === 'public'" v-model="draft.confirm_public">{{ t('c_personal.mpc_public_understood') }}</CheckboxField>
            </fieldset>

            <fieldset v-else-if="step === 'fields'" class="map-choice-set">
                <legend class="visually-hidden">{{ t('c_personal.mpc_ask_fields') }}</legend>
                <p class="frame-row-s">{{ t('c_personal.mpc_fields_help') }}</p>
                <CheckboxField v-for="f in choice.all_fields" :key="f" :model-value="draft.fields.includes(f)" @update:model-value="tick(f, $event)">{{ t(type === 'person' || f !== 'card' ? 'c_personal.mpc_field_' + f : 'c_personal.mpc_field_page') }}</CheckboxField>
                <Field v-if="draft.fields.includes('note')" :label="t('c_personal.mpc_note')" :hint="t('c_personal.mpc_note_hint', { max: NOTE_MAX })">
                    <template #control="{ id, describedBy }">
                        <textarea :id="id" v-model="draft.note" class="field-input" rows="2" dir="auto" :maxlength="NOTE_MAX" :aria-describedby="describedBy"></textarea>
                    </template>
                </Field>
            </fieldset>

            <div v-else class="map-choice-seen">
                <p class="frame-row-s">{{ t('c_personal.mpc_seen_help', { who: audienceLabel(draft.audience, draft.audience_ref) }) }}</p>
                <MapShape :key="'seen'" :label="t('c_personal.mpc_map_seen')" :place="draft.level === 'area' ? seen?.chosen?.place : null" :square="draft.level === 'square' ? draft.square : null" />
                <div class="map-choice-cards">
                    <MapEntryCard v-if="isGroup(type, draft.audience) || draft.audience === 'organization'" :level="headingLevel + 2" :title="t('c_personal.mpc_as_chosen', { who: audienceLabel(draft.audience, draft.audience_ref) })" :entry="seen?.chosen" />
                    <MapEntryCard :level="headingLevel + 2" :title="t('c_personal.mpc_as_stranger')" :entry="seen?.stranger" />
                    <MapEntryCard :level="headingLevel + 2" :title="t('c_personal.mpc_as_signed_in')" :entry="seen?.signed_in" />
                    <MapEntryCard :level="headingLevel + 2" :title="t('c_personal.mpc_as_linked')" :entry="seen?.linked" />
                </div>
            </div>

            <div class="map-choice-go">
                <Btn v-if="at > 0" variant="secondary" :disabled="busy" @click="back">{{ t('c_personal.mpc_back') }}</Btn>
                <Btn variant="primary" :disabled="busy || !ready" @click="next">{{ last ? t('c_personal.mpc_save') : t('c_personal.mpc_next') }}</Btn>
                <Btn variant="ghost" :disabled="busy" @click="close">{{ t('c_personal.mpc_stop') }}</Btn>
            </div>
        </section>
    </div>
</template>

<style scoped>
.map-choice { display: grid; gap: var(--space-3); min-inline-size: 0; }
.map-choice-now h2, .map-choice-now h3, .map-choice-now h4 { margin: 0; }
.map-choice-flow { display: grid; gap: var(--space-3); min-inline-size: 0; border-block-start: 1px solid var(--gov-border); padding-block-start: var(--space-3); }
.map-choice-h { margin: 0; }
.map-choice-set { display: grid; gap: var(--space-2); border: 0; margin: 0; padding: 0; min-inline-size: 0; }
.map-choice-opt { align-items: flex-start; min-block-size: var(--target-min, 2.75rem); }
.map-choice-opt .frame-row-s { display: block; }
.map-choice-move, .map-choice-go { display: flex; flex-wrap: wrap; gap: var(--space-2); }
.map-choice-seen { display: grid; gap: var(--space-3); min-inline-size: 0; }
.map-choice-cards { display: grid; gap: var(--space-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr)); }
</style>
