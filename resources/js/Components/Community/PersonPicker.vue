<script setup>
/**
 * Community/PersonPicker — pick a person by name for a nomination form (lane R6).
 *
 * The person types part of a public name (or an @handle, or pastes a profile
 * reference). The list shows matching residents of the place the server was
 * asked about: their public name, their @handle and the place. The value of
 * the picker is the account id the form already sends, so the server checks
 * eligibility exactly as before.
 *
 * Works with every input: type and tap on a phone or tablet, click with a
 * mouse, arrow keys and Enter on a keyboard or a TV remote, Escape to close.
 * One person (v-model a string) or several (`multiple`, v-model an array).
 *
 *   <PersonPicker v-model="form.nominee_user_id" :search-url="urls.nomineeSearch" />
 */
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { tvFocusOn } from '@/lib/tvFocus.js';

const props = defineProps({
    /** The chosen account id ('' when none), or a list of ids with `multiple`. */
    modelValue: { type: [String, Array], default: '' },
    /** GET endpoint: ?nominee_q=… → { people: [{ id, name, handle, place }], more }. */
    searchUrl: { type: String, required: true },
    multiple: { type: Boolean, default: false },
    /** People already chosen, for showing names on first render: [{ id, name }]. */
    initial: { type: Array, default: () => [] },
    /** From a surrounding Field: the input id, the hint/error ids and the error state. */
    id: { type: String, default: null },
    describedBy: { type: String, default: null },
    invalid: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);
const { t } = useI18n();

const ownId = useId();
const inputId = computed(() => props.id || `${ownId}-input`);
const listId = `${ownId}-list`;
const statusId = `${ownId}-status`;

const query = ref('');
const people = ref([]);
const more = ref(false);
const open = ref(false);
const active = ref(-1);
const loading = ref(false);
const searched = ref(false);
const failed = ref(false);
/* Names of the chosen people, by id, so the chips read as names. */
const known = ref(Object.fromEntries(props.initial.map((p) => [p.id, p])));

const chosenIds = computed(() => (props.multiple ? (props.modelValue || []) : (props.modelValue ? [props.modelValue] : [])));
const chosen = computed(() => chosenIds.value.map((id) => known.value[id] ?? { id, name: id }));
const showInput = computed(() => props.multiple || chosenIds.value.length === 0);

const MIN = 2;
let timer = null;
let controller = null;

function search() {
    const q = query.value.trim();
    clearTimeout(timer);
    controller?.abort();
    if (q.length < MIN) {
        people.value = []; searched.value = false; failed.value = false; loading.value = false; active.value = -1;
        return;
    }
    loading.value = true;
    timer = setTimeout(async () => {
        controller = new AbortController();
        try {
            const url = `${props.searchUrl}${props.searchUrl.includes('?') ? '&' : '?'}nominee_q=${encodeURIComponent(q)}`;
            const res = await fetch(url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: controller.signal,
            });
            if (!res.ok) throw new Error(String(res.status));
            const data = await res.json();
            people.value = (data.people ?? []).filter((p) => !chosenIds.value.includes(p.id));
            more.value = Boolean(data.more);
            failed.value = false;
        } catch (e) {
            if (e?.name === 'AbortError') return;
            people.value = []; more.value = false; failed.value = true;
        }
        searched.value = true;
        loading.value = false;
        open.value = true;
        active.value = people.value.length ? 0 : -1;
    }, 250);
}
watch(query, search);
onBeforeUnmount(() => { clearTimeout(timer); controller?.abort(); });

function pick(person) {
    known.value = { ...known.value, [person.id]: person };
    emit('update:modelValue', props.multiple ? [...chosenIds.value, person.id] : person.id);
    query.value = '';
    people.value = [];
    searched.value = false;
    open.value = false;
    active.value = -1;
}
function remove(id) {
    emit('update:modelValue', props.multiple ? chosenIds.value.filter((x) => x !== id) : '');
}

function onKey(e) {
    const n = people.value.length;
    // On a television an arrow past the ends of the list, or with no list, leaves the field (lib/tvInput.js).
    if (tvFocusOn() && ((e.key === 'ArrowDown' && active.value >= n - 1) || (e.key === 'ArrowUp' && active.value <= 0))) return;
    if (e.key === 'ArrowDown') {
        e.preventDefault();
        open.value = true;
        if (n) active.value = (active.value + 1) % n;
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (n) active.value = (active.value - 1 + n) % n;
    } else if (e.key === 'Enter') {
        if (open.value && active.value >= 0 && people.value[active.value]) {
            e.preventDefault();
            pick(people.value[active.value]);
        }
    } else if (e.key === 'Escape') {
        if (open.value) { e.preventDefault(); open.value = false; }
    }
}
function optionId(i) { return `${ownId}-opt-${i}`; }
const describedByAll = computed(() => [props.describedBy, statusId].filter(Boolean).join(' '));
const statusText = computed(() => {
    if (query.value.trim().length < MIN) return '';
    if (loading.value) return t('c_community.person_picker.searching', 'Searching…');
    if (failed.value) return t('c_community.person_picker.failed', 'The search did not load. Try again.');
    if (searched.value && !people.value.length) return t('c_community.person_picker.none', 'No person found');
    if (searched.value) return t('c_community.person_picker.count', '{count} person found | {count} people found', { named: { count: people.value.length } });
    return '';
});
</script>

<template>
    <div class="person-picker" data-component="PersonPicker">
        <ul v-if="chosen.length" class="person-picker-chosen" :aria-label="t('c_community.person_picker.chosen', 'Chosen')">
            <li v-for="person in chosen" :key="person.id" class="person-picker-chip">
                <span class="person-picker-name">{{ person.name }}</span>
                <span v-if="person.handle" class="person-picker-sub">{{ person.handle }}</span>
                <span v-if="person.place" class="person-picker-sub">{{ person.place }}</span>
                <button
                    type="button"
                    class="btn btn--ghost btn--sm person-picker-remove"
                    :disabled="disabled"
                    :aria-label="t('c_community.person_picker.remove', 'Remove {name}', { named: { name: person.name } })"
                    @click="remove(person.id)"
                >
                    <Icon name="x" size="sm" />
                    <span>{{ multiple ? t('c_community.person_picker.remove_short', 'Remove') : t('c_community.person_picker.change', 'Change') }}</span>
                </button>
            </li>
        </ul>

        <div v-if="showInput" class="person-picker-box">
            <input
                :id="inputId"
                v-model="query"
                class="field-input"
                type="search"
                autocomplete="off"
                enterkeyhint="search"
                role="combobox"
                aria-autocomplete="list"
                :aria-expanded="open && people.length ? 'true' : 'false'"
                :aria-controls="listId"
                :aria-activedescendant="open && active >= 0 ? optionId(active) : undefined"
                :aria-invalid="invalid ? 'true' : undefined"
                :aria-label="id ? undefined : t('c_community.person_picker.label', 'Find a person')"
                :aria-describedby="describedByAll"
                :placeholder="t('c_community.person_picker.placeholder', 'Type a name')"
                :disabled="disabled"
                @keydown="onKey"
                @focus="open = people.length > 0"
            />
            <ul
                v-show="open && people.length"
                :id="listId"
                class="person-picker-list"
                role="listbox"
                :aria-label="t('c_community.person_picker.results', 'People found')"
            >
                <li
                    v-for="(person, i) in people"
                    :id="optionId(i)"
                    :key="person.id"
                    role="option"
                    class="person-picker-option"
                    :class="{ 'is-active': i === active }"
                    :aria-selected="i === active ? 'true' : 'false'"
                    @mousedown.prevent
                    @mouseenter="active = i"
                    @click="pick(person)"
                >
                    <span class="person-picker-name">{{ person.name }}</span>
                    <span v-if="person.handle" class="person-picker-sub">{{ person.handle }}</span>
                    <span v-if="person.place" class="person-picker-sub">{{ person.place }}</span>
                </li>
                <li v-if="more" class="person-picker-more" role="presentation">{{ t('c_community.person_picker.more', 'More people match. Type more of the name.') }}</li>
            </ul>
            <p :id="statusId" class="person-picker-status" role="status" aria-live="polite">{{ statusText }}</p>
        </div>
    </div>
</template>

<style scoped>
.person-picker { display: grid; gap: var(--space-2); }
.person-picker-chosen { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: var(--space-2); }
.person-picker-chip {
    display: inline-flex; align-items: center; flex-wrap: wrap; gap: var(--space-2);
    padding: var(--space-1) var(--space-2); border: 1px solid var(--border); border-radius: var(--radius-md, 8px);
}
.person-picker-box { position: relative; }
.person-picker-list {
    list-style: none; margin: var(--space-1) 0 0; padding: var(--space-1);
    border: 1px solid var(--border); border-radius: var(--radius-md, 8px);
    background: var(--surface-raised); max-height: 18rem; overflow-y: auto;
}
.person-picker-option {
    display: flex; flex-wrap: wrap; align-items: baseline; gap: var(--space-2);
    min-height: 44px; padding: var(--space-2); border-radius: var(--radius-sm, 6px); cursor: pointer;
}
.person-picker-option.is-active { outline: 2px solid var(--accent); background: var(--surface-2); }
.person-picker-name { font-weight: 600; }
.person-picker-sub { opacity: 0.8; font-size: 0.9em; }
.person-picker-more { padding: var(--space-2); font-size: 0.9em; opacity: 0.8; }
.person-picker-status { margin: var(--space-1) 0 0; min-height: 1.2em; font-size: 0.9em; }
.person-picker-remove { min-height: 44px; }
</style>
