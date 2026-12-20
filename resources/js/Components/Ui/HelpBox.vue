<script setup>
/**
 * Ui/HelpBox — a "?" button with a help box of any content (W-0933).
 *
 * The help boxes of the district pages, the map data panels and the setup steps opened under a mouse
 * pointer only. This component keeps that and adds every other input:
 *   - touch: a tap on "?" opens the box, the next tap or a tap outside closes it;
 *   - keys and a TV remote: the box is open while "?" has the focus;
 *   - Escape (the Back key of a remote) closes it;
 *   - a screen reader reads the box as the description of the button.
 *
 * Put it inside the element that carries `relative group`: the box is placed against that element by
 * `box-class`, and the hover of that element still opens it. Ui/Hint is for a few plain words; this
 * one is for a box with paragraphs.
 *
 *   <div class="relative group">
 *       Title <HelpBox box-class="absolute start-0 top-full w-56 ...">The words.</HelpBox>
 *   </div>
 */
import { onBeforeUnmount, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { createHelpBox, helpBoxClick, helpBoxDown, helpBoxEscape, helpBoxFocus, helpBoxLeave } from '@/lib/helpBox';

defineOptions({ inheritAttrs: false });
defineProps({
    /** The place, size and colours of the box. */
    boxClass: { type: String, default: '' },
    /** The colour and size of the "?" mark. */
    markClass: { type: String, default: 'text-gray-600 text-[9px]' },
    /** True when the "?" stands inside another button (a sortable column head): a button may not hold a button. */
    inside: { type: Boolean, default: false },
});

const { t } = useI18n();
const id = 'help-' + useId();
const state = ref(createHelpBox());
const button = ref(null);

function down() { state.value = helpBoxDown(state.value); }
function focus() { state.value = helpBoxFocus(state.value); }
function leave() { state.value = helpBoxLeave(state.value); }
function click() { state.value = helpBoxClick(state.value); }
function escape(e) {
    const r = helpBoxEscape(state.value);
    state.value = r.state;
    if (r.handled) e?.stopPropagation?.();
}
function key(e) {
    // Only the "?" inside another button needs this: a real button makes its own click from Enter and Space.
    e.preventDefault();
    e.stopPropagation();
    click();
}
function outside(e) {
    if (button.value && !button.value.contains(e.target)) leave();
}
// A phone does not always give a button the focus, so no blur comes: a tap outside closes the box.
watch(() => state.value.open, (open) => {
    if (typeof document === 'undefined') return;
    if (open) document.addEventListener('pointerdown', outside, true);
    else document.removeEventListener('pointerdown', outside, true);
});
onBeforeUnmount(() => {
    if (typeof document !== 'undefined') document.removeEventListener('pointerdown', outside, true);
});
</script>

<template>
    <component :is="inside ? 'span' : 'button'" ref="button"
            :type="inside ? undefined : 'button'" :role="inside ? 'button' : undefined" :tabindex="inside ? 0 : undefined"
            class="help-box-btn relative inline-flex items-center justify-center cursor-help select-none rounded-sm before:absolute before:-inset-2 before:content-[''] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-400"
            :class="markClass"
            :aria-label="t('c_frame.hint_more')" :aria-describedby="id" :aria-expanded="state.open ? 'true' : 'false'"
            @pointerdown="down" @focus="focus" @blur="leave" @click.stop="click" @keydown.esc="escape"
            v-on="inside ? { keydown: (e) => (e.key === 'Enter' || e.key === ' ') && key(e) } : {}">
        <span aria-hidden="true">?</span>
    </component>
    <div :id="id" role="tooltip" class="help-box" :class="[boxClass, state.open ? 'block' : 'hidden group-hover:block']">
        <slot />
    </div>
</template>
