<script setup>
/**
 * Setup/ChoiceCards (lane R5b) — the choice cards of the first start inside the one frame.
 * One card per choice: a mark, the words and a line under them. One choice (radio) or many
 * (checkbox, `multiple`). The state is a tick mark and aria-checked, never a colour alone.
 * Arrow keys move between the cards (a TV remote); Enter and Space choose.
 *
 * options: [{ value, label, note, icon, disabled }]
 */
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { tvFocusOn } from '@/lib/tvFocus.js';
import '../../../css/cga/box-space.css';

const model = defineModel({ default: null });
const props = defineProps({
    options: { type: Array, required: true },
    label: { type: String, required: true },
    multiple: { type: Boolean, default: false },
    /** One column (long words) or as many as fit. */
    one: { type: Boolean, default: false },
});
useI18n({ useScope: 'global' });

const isOn = (o) => (props.multiple ? (model.value || []).includes(o.value) : model.value === o.value);
function pick(o) {
    if (o.disabled) return;
    if (!props.multiple) { model.value = o.value; return; }
    const list = model.value || [];
    model.value = list.includes(o.value) ? list.filter((v) => v !== o.value) : [...list, o.value];
}
/* On a television the remote engine (lib/tvInput.js) moves the focus, in the cards and out of them. */
function move(e, i) {
    if (tvFocusOn()) return;
    const d = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }[e.key];
    if (!d) return;
    const all = [...e.currentTarget.closest('[data-choices]').querySelectorAll('button')];
    const next = all[Math.min(Math.max(i + d, 0), all.length - 1)];
    if (next) { e.preventDefault(); next.focus(); }
}
</script>

<template>
    <div class="st-opts" :class="{ 'st-opts--one': one }" :role="multiple ? 'group' : 'radiogroup'" :aria-label="label" data-choices>
        <button v-for="(o, i) in options" :key="String(o.value)" type="button" class="st-opt"
                :role="multiple ? 'checkbox' : 'radio'" :aria-checked="isOn(o) ? 'true' : 'false'" :aria-disabled="o.disabled ? 'true' : undefined"
                :tabindex="multiple || isOn(o) || (model == null && i === 0) ? 0 : -1" @click="pick(o)" @keydown="move($event, i)">
            <span v-if="o.icon" class="frame-mk sp-box" aria-hidden="true"><Icon :name="o.icon" size="sm" /></span>
            <span class="st-opt-tx">
                <span class="st-opt-t">{{ o.label }}</span>
                <span v-if="o.note" class="st-opt-d">{{ o.note }}</span>
            </span>
            <span class="st-check" aria-hidden="true">{{ isOn(o) ? '\u2713' : '' }}</span>
        </button>
    </div>
</template>
