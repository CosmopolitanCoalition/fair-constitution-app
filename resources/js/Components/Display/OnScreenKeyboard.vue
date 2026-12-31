<script setup>
/* The on-screen keyboard of a touch display (W-0555). It shows when a person touches a text field
   on a TV kiosk display, and never anywhere else: a phone or a laptop has its own keyboard.
   The keys write into the field the person touched and tell the page, as typing does.
   On a television with a remote (W-0582) the TV input layer opens it for the focused field. The
   focus stays in the field. A cursor moves over the keys with the arrows, and Enter presses the key.
   A field the remote reached with an arrow does not open the keyboard: a line says it is a text
   field and that OK opens the keyboard, and the next arrow moves on. Back closes the keyboard
   and the focus is still in the field. */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { LOCALES } from '@/i18n/index.js';
import { keyboardFor, keyboardKind, keyboardRows, keyboardWanted, liftAboveKeyboard, pressKey } from '@/lib/displayShell';
import { boxScreen } from '@/lib/boxScreen.js';
import { keyboardMounted } from '@/lib/keyboardHosts.js';
import { TV_KEYBOARD_EVENT, focusByRemote, pickInDirection } from '@/lib/tvInput';

/* `root` marks the one keyboard at the root of the app, for a page with no frame (RootTvKeyboard.vue).
   Every other keyboard is a page keyboard and says so, and the root one stays away while one is mounted. */
const props = defineProps({ root: { type: Boolean, default: false } });
const { t, locale } = useI18n();
const page = usePage();
/* A paired display, or the box's own screen when the last press was a finger. */
const ownScreen = boxScreen() !== null;
let finger = false;
function onPointer(e) { finger = e.pointerType === 'touch'; }
const byTouch = () => !!page.props.kiosk || (ownScreen && finger);
const field = ref(null); // the text field the keys write into
const shift = ref(false), symbols = ref(false);
const root = ref(null);
const remote = ref(false); // true when a remote opened the keyboard
const cursor = ref(null);  // the id of the key the remote's cursor is on
/* A text field the remote has the focus on, with the keyboard closed. Its line has the class
   "osk-ready", not "osk": the TV input layer reads "osk" as an open keyboard and would keep the arrows. */
const ready = ref(null);
const layout = computed(() => keyboardFor(locale.value, LOCALES.map(l => l.code)));
const kind = computed(() => (field.value ? keyboardKind(field.value) : 'text'));
const rows = computed(() => keyboardRows(layout.value, { shift: shift.value, symbols: symbols.value, kind: kind.value }));

/* Open the keyboard for a field a person touched. */
function openByTouch(el) {
    field.value = el; ready.value = null; shift.value = false; symbols.value = false; remote.value = false; cursor.value = null;
}
/* The person sees the field while typing (seen on a box display, 2026-12-22: the keyboard covers
   the lower half of the screen and the field stood under it). When the keyboard opens for a field,
   the page moves so that the field stands in the part of the screen above the keyboard. When the
   page has no room to move, it gets the room for as long as the keyboard is open. */
let lower = null;
function settleField(el) {
    lower?.(); lower = null;
    if (!el) return;
    nextTick(() => {
        if (field.value !== el || !root.value) return;
        try { lower = liftAboveKeyboard(el, root.value.getBoundingClientRect().height, window); } catch { lower = null; }
    });
}
watch(field, settleField, { flush: 'post' });
function onFocus(e) {
    if (e.target?.closest?.('.osk') || e.target === field.value) return;
    if (focusByRemote(e.target)) {
        /* An arrow of the remote reached this control. The keyboard stays closed, so the next arrow
           moves on. For a text field a line says that OK opens the keyboard. */
        field.value = null;
        ready.value = keyboardWanted(true, e.target) ? e.target : null;
        return;
    }
    ready.value = null;
    if (keyboardWanted(byTouch(), e.target)) openByTouch(e.target); else field.value = null;
}
function onBlur() {
    /* A touch on a key must not take the field out of focus. If it did, the focus goes back to the field.
       When the focus really left, the keyboard goes. */
    setTimeout(() => {
        const now = document.activeElement;
        if (ready.value && now !== ready.value) ready.value = null;
        const el = field.value;
        if (!el || now === el) return;
        if (now?.closest?.('.osk')) el.focus(); else field.value = null;
    }, 0);
}
/* A touch on a field that has the focus already, with the keyboard closed: no focus message comes, so the touch opens it. */
function onTouch(e) {
    if (field.value || e.target?.closest?.('.osk')) return;
    if (keyboardWanted(byTouch(), e.target) && document.activeElement === e.target) openByTouch(e.target);
}
/* Write into the field the way typing does, so the page sees the change. */
function write(el, value, caret) {
    const proto = el.tagName === 'TEXTAREA' ? window.HTMLTextAreaElement.prototype : window.HTMLInputElement.prototype;
    Object.getOwnPropertyDescriptor(proto, 'value').set.call(el, value);
    el.dispatchEvent(new Event('input', { bubbles: true }));
    try { el.setSelectionRange(caret, caret); } catch { /* A number field has no caret to set. */ }
}
function selection(el) {
    try { return [el.selectionStart, el.selectionEnd]; } catch { return [null, null]; }
}
function press(key) {
    const el = field.value;
    if (!el) return;
    const [start, end] = selection(el);
    const out = pressKey({ value: el.value, start, end, multiline: el.tagName === 'TEXTAREA', max: el.maxLength > 0 ? el.maxLength : null }, key);
    if (out.action === 'submit') {
        /* Enter in a one-line field does what the Enter key does: the page hears the key, then the form is sent.
           The TV input layer does not act on a key that a script made, so this key does not come back here. */
        const wasRemote = remote.value;
        const heard = el.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', code: 'Enter', bubbles: true, cancelable: true }));
        if (heard && el.form) el.form.requestSubmit?.();
        if (wasRemote) field.value = null;
        return;
    }
    if (out.value !== el.value) write(el, out.value, out.caret);
    if (shift.value && key.length === 1) shift.value = false;
}
/* With a remote the focus stays in the field, so the arrows carry on from there. */
function hide() {
    const el = field.value;
    if (!remote.value) el?.blur();
    else if (el?.isConnected && document.activeElement === el) ready.value = el;
    field.value = null;
}

const keys = () => [...(root.value?.querySelectorAll('.osk-key') || [])];
function moveCursor(dir) {
    const all = keys();
    const at = all.findIndex(k => k.dataset.oskId === cursor.value);
    if (at < 0) { cursor.value = all[0]?.dataset.oskId ?? null; return; }
    const boxes = all.map(k => k.getBoundingClientRect());
    const next = pickInDirection(boxes[at], boxes, dir);
    if (next >= 0) cursor.value = all[next].dataset.oskId;
}
function pressCursor() {
    const key = keys().find(k => k.dataset.oskId === cursor.value);
    if (key) key.click(); else moveCursor('right');
}
/* The TV input layer speaks here: open for a field, close, move the cursor, press the key under it. */
function onRemote(e) {
    const d = e.detail || {};
    if (d.kind === 'open') {
        if (!keyboardWanted(true, d.field)) return;
        e.preventDefault(); // tells the TV input layer that a keyboard took the field
        if (field.value === d.field) return; // already open for this field
        field.value = d.field; ready.value = null; shift.value = false; symbols.value = false; remote.value = true; cursor.value = 'r0c0';
        if (document.activeElement !== d.field) d.field.focus();
    } else if (!field.value) {
        return;
    } else if (!field.value.isConnected) {
        field.value = null; // the page changed under the keyboard: the field is gone, so the keyboard goes
    } else if (d.kind === 'close') {
        remote.value = true; hide();
    } else if (d.kind === 'move') {
        remote.value = true; moveCursor(d.dir);
    } else if (d.kind === 'press') {
        /* A keyboard a touch opened has no cursor yet: Enter is the Enter key of the field, as before. */
        if (remote.value) pressCursor(); else press('Enter');
    }
}

let unmounted = null;
onMounted(() => { if (!props.root) unmounted = keyboardMounted(); document.addEventListener('pointerdown', onPointer, true); document.addEventListener('focusin', onFocus); document.addEventListener('focusout', onBlur); document.addEventListener('click', onTouch); document.addEventListener(TV_KEYBOARD_EVENT, onRemote); });
onBeforeUnmount(() => { unmounted?.(); lower?.(); lower = null; document.removeEventListener('pointerdown', onPointer, true); document.removeEventListener('focusin', onFocus); document.removeEventListener('focusout', onBlur); document.removeEventListener('click', onTouch); document.removeEventListener(TV_KEYBOARD_EVENT, onRemote); });
</script>

<template>
    <div v-if="field" ref="root" class="osk" role="group" :aria-label="t('c_personal.scp_kb_label')" @pointerdown.prevent @mousedown.prevent>
        <p v-if="remote" class="osk-hint">{{ t('c_personal.tvi_kb_hint') }}</p>
        <div v-for="(row, i) in rows" :key="i" class="osk-row">
            <button v-for="(k, j) in row" :key="k" type="button" class="osk-key" :class="{ cursor: remote && cursor === `r${i}c${j}` }" :data-osk-id="`r${i}c${j}`" tabindex="-1" @click="press(k)">{{ k }}</button>
        </div>
        <div class="osk-row">
            <button v-if="kind === 'text'" type="button" class="osk-key osk-wide" data-osk-id="shift" tabindex="-1" :aria-pressed="shift" :class="{ on: shift, cursor: remote && cursor === 'shift' }" @click="shift = !shift">{{ t('c_personal.scp_kb_shift') }}</button>
            <button v-if="kind === 'text'" type="button" class="osk-key osk-wide" data-osk-id="symbols" tabindex="-1" :aria-pressed="symbols" :class="{ on: symbols, cursor: remote && cursor === 'symbols' }" @click="symbols = !symbols">{{ symbols ? t('c_personal.scp_kb_letters') : t('c_personal.scp_kb_symbols') }}</button>
            <button v-if="kind === 'text'" type="button" class="osk-key osk-space" data-osk-id="space" :class="{ cursor: remote && cursor === 'space' }" tabindex="-1" @click="press('Space')">{{ t('c_personal.scp_kb_space') }}</button>
            <button type="button" class="osk-key osk-wide" data-osk-id="delete" :class="{ cursor: remote && cursor === 'delete' }" tabindex="-1" @click="press('Backspace')">{{ t('c_personal.scp_kb_delete') }}</button>
            <button type="button" class="osk-key osk-wide" data-osk-id="enter" :class="{ cursor: remote && cursor === 'enter' }" tabindex="-1" @click="press('Enter')">{{ t('c_personal.scp_kb_enter') }}</button>
            <button type="button" class="osk-key osk-wide" data-osk-id="hide" :class="{ cursor: remote && cursor === 'hide' }" tabindex="-1" @click="hide">{{ t('c_personal.scp_kb_hide') }}</button>
        </div>
    </div>
    <p v-else-if="ready" class="osk-ready" role="status">{{ t('c_personal.tvi_field_ready') }}</p>
</template>

<style scoped>
/* Above the bars at the bottom of a page (1100, 1101): under the Learn bar the lowest row of keys was
   covered, so a person with a remote could not reach the signs, the space or Done (W-0582, 2026-12-23). */
.osk { position: fixed; inset-inline: 0; bottom: 0; z-index: 1200; padding: 0.5rem; display: grid; gap: 0.35rem;
    background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); border-top: 2px solid var(--gov-border-strong, currentColor); touch-action: manipulation; user-select: none; }
.osk-row { display: flex; justify-content: center; gap: 0.35rem; }
.osk-key { flex: 1 1 0; max-width: 5.5rem; min-height: 3.25rem; border-radius: 0.6rem; border: 1px solid var(--gov-border, currentColor);
    background: transparent; color: inherit; font: inherit; font-size: 1.25rem; cursor: pointer; }
.osk-key.cursor { outline: 4px solid var(--gov-focus, Highlight); outline-offset: -2px; }
.osk-hint { margin: 0; text-align: center; font-size: 1rem; }
.osk-ready { position: fixed; inset-inline: 0; bottom: 1rem; z-index: 1200; margin: 0 auto; width: fit-content; max-width: 90vw; padding: 0.6rem 1.1rem; border-radius: 0.6rem;
    background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); border: 2px solid var(--gov-border-strong, currentColor); font-size: 1.25rem; text-align: center; pointer-events: none; }
.osk-key:active, .osk-key.on { background: var(--gov-primary, Highlight); color: var(--gov-primary-fg, HighlightText); }
.osk-wide { flex: 1.6 1 0; max-width: 9rem; font-size: 1rem; }
.osk-space { flex: 5 1 0; max-width: 28rem; font-size: 1rem; }
</style>
