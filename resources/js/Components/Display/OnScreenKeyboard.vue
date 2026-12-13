<script setup>
/* The on-screen keyboard of a touch display (W-0555). It shows when a person touches a text field
   on a TV kiosk display, and never anywhere else: a phone or a laptop has its own keyboard.
   The keys write into the field the person touched and tell the page, as typing does. */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { LOCALES } from '@/i18n/index.js';
import { keyboardFor, keyboardKind, keyboardRows, keyboardWanted, pressKey } from '@/lib/displayShell';

const { t, locale } = useI18n();
const page = usePage();
const field = ref(null); // the text field the keys write into
const shift = ref(false), symbols = ref(false);
const layout = computed(() => keyboardFor(locale.value, LOCALES.map(l => l.code)));
const kind = computed(() => (field.value ? keyboardKind(field.value) : 'text'));
const rows = computed(() => keyboardRows(layout.value, { shift: shift.value, symbols: symbols.value, kind: kind.value }));

function onFocus(e) {
    if (e.target?.closest?.('.osk') || e.target === field.value) return;
    if (keyboardWanted(!!page.props.kiosk, e.target)) {
        field.value = e.target; shift.value = false; symbols.value = false;
        e.target.scrollIntoView?.({ block: 'center', behavior: 'smooth' });
    } else {
        field.value = null;
    }
}
function onBlur() {
    /* A touch on a key must not take the field out of focus. If it did, the focus goes back to the field.
       When the focus really left, the keyboard goes. */
    setTimeout(() => {
        const el = field.value, now = document.activeElement;
        if (!el || now === el) return;
        if (now?.closest?.('.osk')) el.focus(); else field.value = null;
    }, 0);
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
        /* Enter in a one-line field does what the Enter key does: the page hears the key, then the form is sent. */
        const heard = el.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', code: 'Enter', bubbles: true, cancelable: true }));
        if (heard && el.form) el.form.requestSubmit?.();
        return;
    }
    if (out.value !== el.value) write(el, out.value, out.caret);
    if (shift.value && key.length === 1) shift.value = false;
}
function hide() { field.value?.blur(); field.value = null; }

onMounted(() => { document.addEventListener('focusin', onFocus); document.addEventListener('focusout', onBlur); });
onBeforeUnmount(() => { document.removeEventListener('focusin', onFocus); document.removeEventListener('focusout', onBlur); });
</script>

<template>
    <div v-if="field" class="osk" role="group" :aria-label="t('c_personal.scp_kb_label')" @pointerdown.prevent @mousedown.prevent>
        <div v-for="(row, i) in rows" :key="i" class="osk-row">
            <button v-for="k in row" :key="k" type="button" class="osk-key" tabindex="-1" @click="press(k)">{{ k }}</button>
        </div>
        <div class="osk-row">
            <button v-if="kind === 'text'" type="button" class="osk-key osk-wide" tabindex="-1" :aria-pressed="shift" :class="{ on: shift }" @click="shift = !shift">{{ t('c_personal.scp_kb_shift') }}</button>
            <button v-if="kind === 'text'" type="button" class="osk-key osk-wide" tabindex="-1" :aria-pressed="symbols" :class="{ on: symbols }" @click="symbols = !symbols">{{ symbols ? t('c_personal.scp_kb_letters') : t('c_personal.scp_kb_symbols') }}</button>
            <button v-if="kind === 'text'" type="button" class="osk-key osk-space" tabindex="-1" @click="press('Space')">{{ t('c_personal.scp_kb_space') }}</button>
            <button type="button" class="osk-key osk-wide" tabindex="-1" @click="press('Backspace')">{{ t('c_personal.scp_kb_delete') }}</button>
            <button type="button" class="osk-key osk-wide" tabindex="-1" @click="press('Enter')">{{ t('c_personal.scp_kb_enter') }}</button>
            <button type="button" class="osk-key osk-wide" tabindex="-1" @click="hide">{{ t('c_personal.scp_kb_hide') }}</button>
        </div>
    </div>
</template>

<style scoped>
.osk { position: fixed; inset-inline: 0; bottom: 0; z-index: 900; padding: 0.5rem; display: grid; gap: 0.35rem;
    background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText); border-top: 2px solid var(--gov-border-strong, currentColor); touch-action: manipulation; user-select: none; }
.osk-row { display: flex; justify-content: center; gap: 0.35rem; }
.osk-key { flex: 1 1 0; max-width: 5.5rem; min-height: 3.25rem; border-radius: 0.6rem; border: 1px solid var(--gov-border, currentColor);
    background: transparent; color: inherit; font: inherit; font-size: 1.25rem; cursor: pointer; }
.osk-key:active, .osk-key.on { background: var(--gov-primary, Highlight); color: var(--gov-primary-fg, HighlightText); }
.osk-wide { flex: 1.6 1 0; max-width: 9rem; font-size: 1rem; }
.osk-space { flex: 5 1 0; max-width: 28rem; font-size: 1rem; }
</style>
