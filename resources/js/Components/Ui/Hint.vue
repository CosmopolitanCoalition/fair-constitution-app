<script setup>
/**
 * Ui/Hint — THE one hint of the app (lane F29-W3).
 *
 * A hint is a few words that explain a mark, a chip, a bar or an icon. A `title` attribute shows its
 * words only under a mouse pointer: a finger, a TV remote and the keys never see them. This component
 * shows the same words on every input:
 *   - a mouse: on hover over the thing or the hint button;
 *   - keys and a TV remote: when the hint button has the focus (Tab, the arrows);
 *   - touch: a tap on the hint button opens and closes it;
 *   - Escape or the Back key of a remote closes it;
 *   - a screen reader and the spoken assistant read the words as the description of the button.
 *
 *   <Hint :text="t('...')">the thing the hint explains</Hint>
 *   <Hint :text="..." label="Votes" />   (a hint with no thing beside it)
 *
 * The open words are a small box under the thing, never over the controls beside it. Styles are in
 * cga/civic-devices.css (section 6), so the hint looks the same in every space.
 */
import { computed, ref, useId } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    /** The words of the hint. */
    text: { type: String, required: true },
    /** The name of the hint button for a screen reader. Default: "More about this". */
    label: { type: String, default: '' },
});

const { t } = useI18n();
const id = 'hint-' + useId();
const open = ref(false);
const hover = ref(false);
const shown = computed(() => (open.value || hover.value) && !!props.text);
const name = computed(() => props.label || t('c_frame.hint_more'));

function toggle() { open.value = !open.value; }
function close(e) {
    if (!open.value && !hover.value) return;
    open.value = false;
    hover.value = false;
    e?.stopPropagation?.();
}
</script>

<template>
    <span class="hint" @mouseenter="hover = true" @mouseleave="hover = false" @focusin="open = true" @focusout="open = false" @keydown.esc="close">
        <slot />
        <button type="button" class="hint-btn" :aria-label="name" :aria-describedby="id" :aria-expanded="shown ? 'true' : 'false'" @click="toggle">
            <span aria-hidden="true">i</span>
        </button>
        <span :id="id" role="tooltip" class="hint-tip" :class="{ 'is-open': shown }">{{ text }}</span>
    </span>
</template>
