<script setup>
/**
 * Ui/SortedRows: the sort of Ui/DataTable for a table a page writes by hand (work row W-1018).
 *
 * A table with cells that Ui/DataTable cannot draw keeps its own markup. It takes the same sort
 * from this part and from Ui/SortTh, which both use lib/tableSort.js:
 *
 *   <SortedRows :rows="copies" v-slot="{ rows, sort }">
 *     <table v-stack-table>
 *       <thead><tr>
 *         <SortTh :sort="sort" col="made_at">Date</SortTh>
 *         <SortTh :sort="sort" col="size" :value="(c) => c.bytes">Size</SortTh>
 *         <th>Actions</th>
 *       </tr></thead>
 *       <tbody><tr v-for="c in rows" :key="c.id"> ... </tr></tbody>
 *     </table>
 *   </SortedRows>
 *
 * `rows` of the slot is the list in the order of the sort. `col` of a head is the row property the
 * column sorts by ('name', 'report.added'); `value` gives another value. This part draws the status
 * line a screen reader hears and, for the stacked form of a table, the "Sort" list.
 *
 * A table the server pages gives `remote` and `sort` (the text form the server sent) and listens
 * to @sort. Its rows stay in the order they came in.
 */
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { ariaSort, decodeSort, encodeSort, nextSort, sortPlace, sortRows, sortWords } from '@/lib/tableSort.js';

const { t } = useI18n();

const props = defineProps({
    /** The rows: a list, or an object whose values are the rows. */
    rows: { type: [Array, Object], default: () => [] },
    remote: { type: Boolean, default: false },
    sort: { type: String, default: null },
    /** False hides the "Sort" list of the stacked form (a table that never stacks). */
    pick: { type: Boolean, default: true },
});
const emit = defineEmits(['sort']);

const state = ref(decodeSort(props.sort));
watch(() => props.sort, (text) => { if (text !== encodeSort(state.value)) state.value = decodeSort(text); });
/** key -> { label }: each Ui/SortTh of the table writes its line here. */
const cols = reactive({});
/** key -> (row) => value. Not reactive: a page gives a new function at each draw, and the last one is read at the sort. */
const values = {};
const said = ref('');
const labels = () => Object.fromEntries(Object.entries(cols).map(([k, c]) => [k, c.label || k]));
function apply(next) {
    state.value = next;
    said.value = sortWords(next, labels(), t);
    emit('sort', encodeSort(next));
}
const controller = {
    register(key, col) {
        values[key] = col.value;
        const label = col.label || cols[key]?.label || '';
        if (!cols[key] || cols[key].label !== label) cols[key] = { label };
    },
    forget(key) { delete cols[key]; delete values[key]; },
    press: (key, event) => apply(nextSort(state.value, key, !!event?.shiftKey)),
    dir: (key) => state.value.find((s) => s.key === key)?.dir ?? 'none',
    // aria-sort belongs on one column head at a time: the first column of the sort.
    aria: (key) => (state.value[0]?.key === key ? ariaSort(state.value, key) : 'none'),
    place: (key) => (state.value.length > 1 ? sortPlace(state.value, key) : 0),
};
const list = computed(() => (Array.isArray(props.rows) ? props.rows : props.rows && typeof props.rows === 'object' ? Object.values(props.rows) : []));
const shown = computed(() => {
    if (props.remote) return list.value;
    return sortRows(list.value, state.value, values);
});
const picked = computed(() => (state.value.length === 1 ? encodeSort(state.value) : ''));
const onPick = (event) => apply(decodeSort(event.target.value));
</script>

<template>
    <label v-if="pick && Object.keys(cols).length && list.length > 1" class="table-sort-pick table-sort-pick--stack">
        <span>{{ t('c_ui_a.data_table.sort_label', 'Sort') }}</span>
        <select :value="picked" @change="onPick">
            <option value="">{{ t('c_ui_a.data_table.sort_none', 'First order') }}</option>
            <template v-for="(c, key) in cols" :key="key">
                <option :value="key">{{ c.label || key }} ▲</option>
                <option :value="'-' + key">{{ c.label || key }} ▼</option>
            </template>
        </select>
    </label>
    <span class="visually-hidden" role="status" aria-live="polite">{{ said }}</span>
    <slot :rows="shown" :sort="controller" />
</template>
