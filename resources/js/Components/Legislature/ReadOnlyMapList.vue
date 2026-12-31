<script setup>
/**
 * The read-only list that sits beside or below a map on a phone, a tablet, a television
 * and a car screen. Each row is one district or one place: name, seats and people where
 * the page has them. A tap on a row asks the page to move the map to it. A row may also
 * carry an "open" action that goes one level down.
 *
 * It changes nothing on the server. It only reads the rows it is given.
 *
 * On a television the list takes the arrow keys of the remote: up and down move one row,
 * and the map follows the row that has the focus.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { nextListIndex } from '@/Components/Legislature/mapTools';

const props = defineProps({
    // [{ id, name, seats?, population?, color?, note?, canOpen? }]
    rows: { type: Array, default: () => [] },
    title: { type: String, default: '' },
    emptyText: { type: String, default: '' },
    selectedId: { type: [String, Number], default: null },
    // True on a television: arrow keys move the focus and the map follows it.
    arrowKeys: { type: Boolean, default: false },
    // The words on the "open" action. Rows with canOpen show it.
    openLabel: { type: String, default: '' },
    showSeats: { type: Boolean, default: true },
    showPopulation: { type: Boolean, default: true },
});
const emit = defineEmits(['focus', 'open']);

const { t } = useI18n();
const localeFmt = useLocaleFormat();
const listEl = ref(null);

const hasNumber = (value) => value !== null && value !== undefined && !Number.isNaN(Number(value));
const whole = (value) => localeFmt.number(Math.round(Number(value)));

function rowButtons() {
    return listEl.value ? Array.from(listEl.value.querySelectorAll('.mro-row')) : [];
}

// Up, down, Home and End move the focus between rows. At the first and the last row the
// key is left alone, so the shell can move the focus out of the list.
function onKeydown(event) {
    const buttons = rowButtons();
    const at = buttons.indexOf(event.target?.closest?.('.mro-row'));
    if (at < 0) return;
    const next = nextListIndex(at, event.key, buttons.length);
    if (next === at || next < 0) return;
    event.preventDefault();
    buttons[next].focus();
    buttons[next].scrollIntoView?.({ block: 'nearest' });
}

// On a television the map marks the row that has the focus. Only a press moves it closer: a map that jumps
// at every arrow is hard to follow.
function onRowFocus(row) {
    if (props.arrowKeys) emit('focus', row, false);
}
</script>

<template>
    <section class="mro-list" :aria-label="title || t('c_personal.mro_list_label')">
        <header class="mro-head">
            <h2 class="mro-title">{{ title || t('c_personal.mro_list_label') }}</h2>
            <span class="mro-count">{{ rows.length }}</span>
        </header>
        <p v-if="rows.length === 0" class="mro-empty">{{ emptyText || t('c_personal.mro_empty') }}</p>
        <template v-else>
            <div class="mro-cols" aria-hidden="true">
                <span class="mro-col-name">{{ t('c_personal.mro_col_name') }}</span>
                <span v-if="showSeats" class="mro-col-num">{{ t('c_personal.mro_col_seats') }}</span>
                <span v-if="showPopulation" class="mro-col-num mro-col-num--wide">{{ t('c_personal.mro_col_people') }}</span>
            </div>
            <ul ref="listEl" class="mro-rows" role="list" @keydown="onKeydown">
                <li v-for="row in rows" :key="row.id" class="mro-item" :class="{ 'mro-item--on': row.id === selectedId }">
                    <button type="button" class="mro-row"
                            :aria-pressed="row.id === selectedId"
                            :title="t('c_personal.mro_show_on_map', { name: row.name })"
                            @click="emit('focus', row, true)"
                            @focus="onRowFocus(row)">
                        <!-- The dot carries the district's own map colour, which is data. -->
                        <span v-if="row.color" class="mro-dot" :style="{ background: row.color }" aria-hidden="true"></span>
                        <span class="mro-name">
                            {{ row.name }}
                            <span v-if="row.note" class="mro-note">{{ row.note }}</span>
                        </span>
                        <span v-if="showSeats" class="mro-num">
                            <span class="mro-sr">{{ t('c_personal.mro_col_seats') }}</span>
                            {{ hasNumber(row.seats) ? whole(row.seats) : '-' }}
                        </span>
                        <span v-if="showPopulation" class="mro-num mro-num--wide">
                            <span class="mro-sr">{{ t('c_personal.mro_col_people') }}</span>
                            {{ hasNumber(row.population) && Number(row.population) > 0 ? whole(row.population) : '-' }}
                        </span>
                    </button>
                    <button v-if="openLabel && row.canOpen" type="button" class="mro-open"
                            :aria-label="`${openLabel}: ${row.name}`"
                            @click="emit('open', row)">
                        {{ openLabel }}
                    </button>
                </li>
            </ul>
        </template>
    </section>
</template>

<style scoped>
.mro-list { display: flex; flex-direction: column; min-block-size: 0; min-inline-size: 0; color: var(--gov-fg-strong); }
.mro-head { display: flex; align-items: baseline; justify-content: space-between; gap: var(--space-2); padding: var(--space-3) var(--space-4) var(--space-2); flex-shrink: 0; }
.mro-title { margin: 0; font-size: var(--text-sm); font-weight: var(--weight-semibold); color: var(--gov-fg); }
.mro-count { font-size: var(--text-xs); color: var(--gov-fg-muted); font-variant-numeric: tabular-nums; }
.mro-empty { margin: 0; padding: var(--space-3) var(--space-4); font-size: var(--text-sm); color: var(--gov-fg-muted); }
.mro-cols { display: flex; gap: var(--space-2); padding: var(--space-1) var(--space-4); font-size: var(--text-xs); color: var(--gov-fg-muted); border-block-end: 1px solid var(--gov-border); flex-shrink: 0; }
.mro-col-name { flex: 1; min-inline-size: 0; }
.mro-col-num, .mro-num { inline-size: 3.5rem; text-align: end; flex-shrink: 0; font-variant-numeric: tabular-nums; }
.mro-col-num--wide, .mro-num--wide { inline-size: 6.5rem; }
.mro-rows { position: relative; list-style: none; margin: 0; padding: 0; overflow-y: auto; min-block-size: 0; flex: 1; overscroll-behavior: contain; -webkit-overflow-scrolling: touch; }
.mro-item { display: flex; align-items: stretch; border-block-end: 1px solid var(--gov-border); }
.mro-item--on { background: var(--gov-surface-subtle); box-shadow: inset 3px 0 0 var(--gov-focus); }
.mro-row { flex: 1; min-inline-size: 0; display: flex; align-items: center; gap: var(--space-2); min-block-size: var(--target-min); padding: var(--space-2) var(--space-4); background: transparent; border: 0; color: inherit; font: inherit; font-size: var(--text-sm); text-align: start; cursor: pointer; }
.mro-row:hover { background: var(--gov-surface-subtle); }
.mro-row:focus-visible, .mro-open:focus-visible { outline: 3px solid var(--gov-focus); outline-offset: -3px; }
.mro-dot { inline-size: .75rem; block-size: .75rem; border-radius: var(--radius-full); flex-shrink: 0; }
.mro-name { flex: 1; min-inline-size: 0; overflow-wrap: anywhere; color: var(--gov-fg); }
.mro-note { display: block; font-size: var(--text-xs); color: var(--gov-fg-muted); }
.mro-num { color: var(--gov-fg-strong); }
.mro-open { flex-shrink: 0; min-block-size: var(--target-min); min-inline-size: var(--target-min); padding: var(--space-2) var(--space-3); background: transparent; border: 0; border-inline-start: 1px solid var(--gov-border); color: var(--gov-link); font: inherit; font-size: var(--text-sm); cursor: pointer; }
.mro-open:hover { background: var(--gov-surface-subtle); }
/* Words for a screen reader only: the column headings are hidden from it. */
.mro-sr { position: absolute; inline-size: 1px; block-size: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
</style>

<style>
/* A television is read from across the room: larger type and taller rows. */
[data-device="tv"] .mro-list .mro-row,
[data-device="tv"] .mro-list .mro-open { font-size: var(--text-lg); min-block-size: calc(var(--target-min) * 1.4); }
[data-device="tv"] .mro-list .mro-title { font-size: var(--text-xl); }
[data-device="tv"] .mro-list .mro-cols { font-size: var(--text-sm); }
/* The map has the screen on a television: a narrow list, no notes, and the spaces of the frame give way.
   The way back and the home of the space are in the header. */
[data-screen="tv"] .app-shell--frame:has(.lm-split--readonly, .jurisdiction-explorer) .frame-spaces { display: none; }
[data-device="tv"] .lm-split.lm-split--readonly .lm-readonly { flex-basis: 21rem; }
[data-device="tv"] .lm-split--readonly :is(.lm-readonly-kicker, .lm-readonly-map, .lm-readonly-note) { display: none; }
[data-device="tv"] .lm-split--readonly .lm-readonly-head { padding-block: var(--space-2); }
[data-device="tv"] .lm-split--readonly .lm-readonly-stats div { padding: var(--space-1); }
[data-device="tv"] .lm-split--readonly .mro-list .mro-row { padding-inline: var(--space-3); }
[data-device="tv"] .jurisdiction-explorer .jurisdiction-details { inline-size: 17rem; }
[data-device="tv"] :is(.lm-map-buttons, .jurisdiction-map-controls) button { font-size: var(--text-sm); min-block-size: 2.5rem; padding-inline: var(--space-3); }
[data-device="tv"] :is(.jurisdiction-name-label, .district-label-name) { font-size: 15px; }
[data-device="tv"] .mro-list .mro-col-num,
[data-device="tv"] .mro-list .mro-num { inline-size: 3.5rem; }
[data-device="tv"] .mro-list .mro-col-num--wide,
[data-device="tv"] .mro-list .mro-num--wide { inline-size: 8rem; }
</style>
