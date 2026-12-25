<script setup>
/**
 * Ui/SortTh: a column head that sorts, for a table inside Ui/SortedRows (work row W-1018).
 *
 * It draws the same button as a column head of Ui/DataTable: a press sorts by the column, a
 * second press turns the order, a third ends the sort, and a press with the Shift key adds the
 * column to the sort. Classes and other attributes go to the <th>.
 *
 * A control that belongs to the head (Ui/Hint) goes in the #beside slot. It stands next to the sort
 * button, never in it: a button inside a button cannot be reached or read (WCAG 4.1.2).
 */
import { onBeforeUnmount, onMounted, onUpdated, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    /** The `sort` of the Ui/SortedRows slot. */
    sort: { type: Object, required: true },
    /** The row property the column sorts by: 'name' or 'report.added'. */
    col: { type: String, required: true },
    /** (row) => value, for a column that sorts by another value than row[col]. */
    value: { type: Function, default: null },
    /** The name of the column, for a head whose text holds more than the name (a hint, a tip). */
    label: { type: String, default: null },
});

const text = ref(null);
// The name of the column is the text of the head. It can change with the language, so it is read after each draw.
const write = () => props.sort.register(props.col, { value: props.value, label: props.label || String(text.value?.textContent || '').replace(/\s+/g, ' ').trim() });
write();
onMounted(write);
onUpdated(write);
onBeforeUnmount(() => props.sort.forget(props.col));
</script>

<template>
    <th scope="col" :aria-sort="sort.aria(col)">
        <button
            type="button"
            class="table-sort"
            :data-dir="sort.dir(col)"
            @click="sort.press(col, $event)"
        >
            <span ref="text"><slot /></span>
            <span v-if="sort.place(col)" class="table-sort__place" data-no-i18n aria-hidden="true">{{ sort.place(col) }}</span>
            <span v-if="sort.place(col) > 1" class="visually-hidden">{{ t('c_ui_a.data_table.sort_place', 'Sort level {n}', { named: { n: sort.place(col) } }) }}, {{ sort.dir(col) === 'desc' ? t('c_ui_a.data_table.descending', 'descending') : t('c_ui_a.data_table.ascending', 'ascending') }}</span>
        </button>
        <slot name="beside" />
    </th>
</template>
