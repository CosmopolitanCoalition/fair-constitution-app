<script setup>
/**
 * Ui/DataTable — .table inside the .table-wrap scroll container. The wrapper
 * is structural (WCAG 1.4.10 reflow fix), so it always renders.
 *
 * THE WRAPPER ONLY WORKS IF THE TABLE IS ALLOWED TO BE WIDER THAN IT.
 * `.table` carries `inline-size: 100%`, so on a narrow screen the table
 * shrank to fit instead of overflowing — `overflow-x: auto` never engaged and
 * every cell wrapped instead. A seven-column ledger became roughly ten phone
 * screens of crushed text: technically reflowed, practically unreadable.
 * Measured on /economy/treasury at 375px — 8,667 CSS px tall, 2.4x its own
 * desktop height, where every other page in that set sat between 1.5x and
 * 1.9x. The min-width below lets the table exceed its container so the
 * scroller does its job, and the columns keep a legible width.
 *
 * THE NARROW FORM (lane F29-W2). At a phone width a scroller still hides
 * most of a row. So below 40rem the table is a stack of cards: one card for a
 * row, one line for a cell, the column name before the value. The rule is
 * `.table--stack` in cga/civic-devices.css; each cell carries its column name
 * in `data-label`. `:stack="false"` keeps the scrolling form, with the
 * min-width below, for a table that must stay a grid.
 *
 * SORTING (work row W-1018, ruling petition-signer-order: "tables sort by any column, here
 * and everywhere"). Each column head with a name is a button. A press sorts by the column, a
 * second press turns the order, a third press ends the sort. A press with the Shift key adds the
 * column after the ones that sort now. With no keyboard (a finger, the OK key of a remote, a screen
 * reader) the "Then by" list beside the table adds a second column and removes it (work row W-1079). Enter and Space on the button do the same, and so do a
 * finger and the OK key of a remote. The head tells a screen reader its state (aria-sort), and a
 * status line says the new order after each press. In the stacked form the head row is not on
 * the screen, so a "Sort" list above the table does the same work.
 * The sort code is lib/tableSort.js. This part holds none of its own.
 *   - a column sorts by row[key]. `sortValue: (row) => value` gives another value (for a cell a slot draws).
 *   - `sortable: false` on a column takes its button away. `:sortable="false"` does so for the table.
 *   - A TABLE THE SERVER PAGES sorts on the server: give `remote` and `sort` (the text form the server
 *     sent, "name,-signed_on") and listen to @sort. The rows are shown in the order they came in.
 *     The server reads the text through App\Support\TableSort and its list of columns.
 *
 * columns: [{ key, label, mono?, align?, sortable?, sortValue? }]
 * Cell content overridable per column via scoped slots: #cell-{key}="{ row, value }".
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { ariaSort, decodeSort, encodeSort, nextSort, setLevel, sortPlace, sortRows, sortWords } from '@/lib/tableSort.js';

const { t } = useI18n();

const props = defineProps({
    columns: { type: Array, required: true },
    rows: { type: Array, required: true },
    /** Row property used as :key; falls back to the row index. */
    rowKey: { type: String, default: null },
    /** Visually-hidden table caption for screen readers. */
    caption: { type: String, default: null },
    /** The stacked form at a phone width. False keeps the sideways scroll. */
    stack: { type: Boolean, default: true },
    /** False takes the sort buttons away. */
    sortable: { type: Boolean, default: true },
    /** True for a table the server pages: a press asks the server (@sort) and the rows are not sorted here. */
    remote: { type: Boolean, default: false },
    /** The sort in its text form ("name,-signed_on"): the first sort, or the sort the server applied. */
    sort: { type: String, default: null },
});
const emit = defineEmits(['sort']);

const state = ref(decodeSort(props.sort));
watch(() => props.sort, (text) => { if (text !== encodeSort(state.value)) state.value = decodeSort(text); });
const canSort = (col) => props.sortable && col.sortable !== false && !!col.label;
const sortCols = computed(() => props.columns.filter(canSort));
const labels = computed(() => Object.fromEntries(props.columns.map((c) => [c.key, c.label])));
const accessors = computed(() => Object.fromEntries(props.columns.filter((c) => typeof c.sortValue === 'function').map((c) => [c.key, c.sortValue])));
const shown = computed(() => (props.remote ? props.rows : sortRows(props.rows, state.value, accessors.value)));
const said = ref('');
function apply(next) {
    state.value = next;
    said.value = sortWords(next, labels.value, t);
    emit('sort', encodeSort(next));
}
const press = (col, event) => apply(nextSort(state.value, col.key, !!event?.shiftKey));
const dirOf = (col) => state.value.find((s) => s.key === col.key)?.dir ?? 'none';
const placeOf = (col) => (state.value.length > 1 ? sortPlace(state.value, col.key) : 0);
// aria-sort belongs on one column head at a time: the first column of the sort.
const ariaOf = (col) => (state.value[0]?.key === col.key ? ariaSort(state.value, col.key) : 'none');
/** The "Sort" list of the stacked form: the first column in one direction, or no sort. */
const picked = computed(() => encodeSort(state.value.slice(0, 1)));
const pick = (event) => apply(setLevel(state.value, 0, event.target.value));
/** Work row W-1079: the "Then by" list, at every width: the second column, or none. */
const second = computed(() => encodeSort(state.value.slice(1, 2)));
const pickSecond = (event) => apply(setLevel(state.value, 1, event.target.value));

// A scroll container that overflows is a scrollable region. WCAG 2.1.1 wants
// it reachable by keyboard, so give it tabindex 0 and an accessible name WHEN
// it overflows, and neither when it does not. Measured with a ResizeObserver
// so the state follows the viewport, not just the first paint.
const wrap = ref(null);
const overflowing = ref(false);

function measure() {
    const el = wrap.value;
    if (!el) return;
    overflowing.value = el.scrollWidth > el.clientWidth + 1;
}

let ro = null;
onMounted(() => {
    measure();
    if (typeof ResizeObserver !== 'undefined' && wrap.value) {
        ro = new ResizeObserver(() => measure());
        ro.observe(wrap.value);
    }
    if (typeof window !== 'undefined') window.addEventListener('resize', measure);
});
onBeforeUnmount(() => {
    if (ro) ro.disconnect();
    if (typeof window !== 'undefined') window.removeEventListener('resize', measure);
});
</script>

<template>
    <div
        ref="wrap"
        class="table-wrap"
        :tabindex="overflowing ? 0 : undefined"
        :role="overflowing ? 'region' : undefined"
        :aria-label="overflowing ? (caption ? t('c_ui_a.data_table.caption_scrollable', '{caption} (scrollable)', { named: { caption } }) : t('c_ui_a.data_table.scrollable_table', 'Scrollable table')) : undefined"
    >
        <label v-if="sortCols.length && rows.length > 1" class="table-sort-pick" :class="{ 'table-sort-pick--stack': stack }">
            <span>{{ t('c_ui_a.data_table.sort_label', 'Sort') }}</span>
            <select :value="picked" @change="pick">
                <option value="">{{ t('c_ui_a.data_table.sort_none', 'Original order') }}</option>
                <template v-for="col in sortCols" :key="col.key">
                    <option :value="col.key">{{ col.label }} ▲</option>
                    <option :value="'-' + col.key">{{ col.label }} ▼</option>
                </template>
            </select>
        </label>
        <label v-if="sortCols.length > 1 && rows.length > 1 && state.length" class="table-sort-then" data-sort-then>
            <span>{{ t('c_ui_a.data_table.sort_then', 'Then by') }}</span>
            <select :value="second" @change="pickSecond">
                <option value="">{{ t('c_ui_a.data_table.sort_then_none', 'No second column') }}</option>
                <template v-for="col in sortCols" :key="col.key">
                    <template v-if="col.key !== state[0].key">
                        <option :value="col.key">{{ col.label }} ▲</option>
                        <option :value="'-' + col.key">{{ col.label }} ▼</option>
                    </template>
                </template>
            </select>
        </label>
        <p class="visually-hidden" role="status" aria-live="polite">{{ said }}</p>
        <table class="table" :class="stack ? 'table--stack' : 'table--wide'">
            <caption v-if="caption" class="visually-hidden">{{ caption }}</caption>
            <thead>
                <tr>
                    <th
                        v-for="col in columns"
                        :key="col.key"
                        scope="col"
                        :class="{ mono: col.mono }"
                        :style="col.align ? { textAlign: col.align } : undefined"
                        :aria-sort="canSort(col) ? ariaOf(col) : undefined"
                    >
                        <button
                            v-if="canSort(col)"
                            type="button"
                            class="table-sort"
                            :data-dir="dirOf(col)"
                            @click="press(col, $event)"
                        >
                            <span>{{ col.label }}</span>
                            <span v-if="placeOf(col)" class="table-sort__place" data-no-i18n aria-hidden="true">{{ placeOf(col) }}</span>
                            <span v-if="placeOf(col) > 1" class="visually-hidden">{{ t('c_ui_a.data_table.sort_place', 'Sort level {n}', { named: { n: placeOf(col) } }) }}, {{ dirOf(col) === 'desc' ? t('c_ui_a.data_table.descending', 'descending') : t('c_ui_a.data_table.ascending', 'ascending') }}</span>
                        </button>
                        <template v-else>{{ col.label }}</template>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, ri) in shown" :key="rowKey ? row[rowKey] : ri">
                    <td
                        v-for="col in columns"
                        :key="col.key"
                        :class="{ mono: col.mono }"
                        :style="col.align ? { textAlign: col.align } : undefined"
                        :data-label="col.label || ''"
                    >
                        <slot :name="`cell-${col.key}`" :row="row" :value="row[col.key]">
                            {{ row[col.key] }}
                        </slot>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>

<style scoped>
/* The scrolling form (stack = false). Below this width a multi-column table
   cannot stay legible by shrinking, so let it overflow and let .table-wrap scroll it. Above it, nothing changes:
   the table still fills its container exactly as before. */
@media (max-width: 40rem) {
    .table-wrap :deep(.table--wide) {
        min-inline-size: 34rem;
    }
}
</style>
