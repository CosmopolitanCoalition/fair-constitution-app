<script setup>
/**
 * Flows/FlowFinder — "Find a guide" (lane GF13). The person types what they want to do and gets
 * the guides that fit, each with "Do it now" and "Practice".
 *
 * The words go to GET /api/flows/find (App\Services\Flows\Find\FlowFind): the same matcher as the
 * spoken path, so "how do I sign a petition" typed and said find the same guide. The places of the
 * page the person is on go with them (flows/find.js pagePlaces), so a guide of this page ranks higher.
 *
 * Keyboard and TV remote: Down from the field goes to the first result; Up and Down move between
 * results; Up from the first result, or Escape, goes back to the field. Tab and Enter work as on
 * any link. Touch: the links are large.
 *
 * `list` false: no list is drawn; the parent draws the guides (the Learn page) from `found`.
 *
 * Lane P1: the field has a visible label bound to it, a placeholder, and its own fill and edge, so it
 * reads as a field at rest in the light and the dark theme. No result: "No guide matches. Try other words."
 */
import { computed, onBeforeUnmount, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import FlowGuideRow from '@/Components/Flows/FlowGuideRow.vue';
import { findGuides, firstLink, nextIndex, pagePlaces } from '@/flows/find.js';

const props = defineProps({
    list: { type: Boolean, default: true },
    /** The launch places to rank higher; null: the places of the page (FlowLaunchCards). */
    places: { type: Array, default: null },
    /** The id of the field, unique on the page. */
    fieldId: { type: String, default: 'flow-find' },
    /** Milliseconds to wait after a key before asking. */
    delay: { type: Number, default: 250 },
});
const emit = defineEmits(['found']);

const { t } = useI18n({ useScope: 'global' });
const q = ref('');
const results = ref([]);
const asked = ref('');
const field = ref(null);
const rows = [];
let timer = null;
let ticket = 0;

const status = computed(() => {
    if (!asked.value) return '';
    return results.value.length ? t('c_flow_launch.find_count', { n: results.value.length }) : t('c_flow_launch.find_none');
});

async function search() {
    const text = q.value.trim();
    const mine = ++ticket;
    if (!text) {
        results.value = [];
        asked.value = '';
        emit('found', null);
        return;
    }
    const got = await findGuides(text, props.places ?? pagePlaces());
    if (mine !== ticket) return; // A newer search won.
    results.value = got;
    asked.value = text;
    emit('found', got);
}

function onInput(ev) {
    q.value = String(ev?.target?.value ?? '');
    if (timer) clearTimeout(timer);
    timer = setTimeout(search, props.delay);
}

function onFieldKey(ev) {
    if (ev.key === 'Enter') {
        ev.preventDefault?.();
        if (timer) clearTimeout(timer);
        search();
    } else if (ev.key === 'ArrowDown' && props.list && results.value.length) {
        ev.preventDefault?.();
        focusRow(0);
    } else if (ev.key === 'Escape' && q.value) {
        ev.stopPropagation?.();
        q.value = '';
        search();
    }
}

function focusRow(i) {
    const row = rows[i];
    const link = firstLink(row?.$el ?? row);
    link?.focus?.();
}

function onMove(i, key) {
    if (key === 'Escape') { field.value?.focus?.(); return; }
    const to = nextIndex(i, results.value.length, key);
    if (to === null) return;
    if (to < 0) field.value?.focus?.();
    else focusRow(to);
}

onBeforeUnmount(() => { if (timer) clearTimeout(timer); });

defineExpose({ search, q });
</script>

<template>
    <div class="flow-find" role="search">
        <label :for="fieldId" class="flow-find-label">{{ t('c_flow_launch.find_label') }}</label>
        <input :id="fieldId" ref="field" class="field-input flow-find-field" type="search" autocomplete="off" enterkeyhint="search"
               :placeholder="t('c_flow_launch.find_placeholder')" :value="q" :aria-describedby="fieldId + '-hint'" @input="onInput" @keydown="onFieldKey">
        <p :id="fieldId + '-hint'" class="flow-find-hint">{{ t('c_flow_launch.find_hint') }}</p>
        <p class="flow-find-status" role="status" aria-live="polite">{{ status }}</p>
        <ul v-if="list && results.length" class="flow-find-list" :aria-label="t('c_flow_launch.find_results')">
            <FlowGuideRow v-for="(c, i) in results" :key="c.id" :ref="(el) => { rows[i] = el; }" :card="c" @move="(key) => onMove(i, key)" />
        </ul>
    </div>
</template>

<style scoped>
/* One column that may be narrower than its longest word: a long label wraps and the field keeps to the screen. */
.flow-find { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--space-1); min-width: 0; overflow-wrap: anywhere; }
.flow-find-label { font-weight: 600; }
/* Lane P1: the field is clearly a field at rest in both themes: its own fill and a strong edge. */
.flow-find-field { inline-size: 100%; min-inline-size: 0; min-block-size: 2.75rem; font-size: 1rem; padding-inline: var(--space-2);
    background: var(--gov-surface-2, var(--gov-surface)); color: var(--gov-fg); border: 2px solid var(--gov-border-strong, currentColor); border-radius: var(--radius-md, .375rem); }
.flow-find-field::placeholder { color: var(--gov-fg-muted); opacity: 1; }
.flow-find-field:focus-visible { outline: 3px solid var(--gov-focus, var(--gov-primary)); outline-offset: 2px; }
:root[data-screen='tv'] .flow-find-field { min-block-size: 3.5rem; font-size: 1.25rem; }
.flow-find-hint { margin: 0; font-size: var(--text-xs, .75rem); color: var(--gov-fg-muted); }
.flow-find-status { margin: 0; font-size: var(--text-sm, .875rem); }
.flow-find-status:empty { display: none; }
.flow-find-list { list-style: none; margin: 0; padding: 0; }
</style>
