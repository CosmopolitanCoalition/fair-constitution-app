<script setup>
/**
 * FirstStart/ChoiceTiles - large choice tiles for one screen. Works by touch, mouse, keyboard and a
 * TV remote: the arrow keys move between tiles, Enter or Space chooses.
 *   many=false  one choice (role radiogroup), v-model is the chosen value
 *   many=true   check all that apply (role group of checkboxes), v-model is a list
 * options: [{ value, title, desc?, icon? }]
 */
import { ref } from 'vue';
import Icon from '@/Components/Ui/Icon.vue';
import { arrowFocus } from './firstStartApi.js';

const props = defineProps({
    modelValue: { type: [String, Array, null], default: null },
    options: { type: Array, required: true },
    many: { type: Boolean, default: false },
    label: { type: String, required: true },
});
const emit = defineEmits(['update:modelValue', 'choose']);
const root = ref(null);

const checked = (value) => (props.many ? (props.modelValue || []).includes(value) : props.modelValue === value);

function pick(value) {
    if (props.many) {
        const list = [...(props.modelValue || [])];
        const at = list.indexOf(value);
        if (at >= 0) list.splice(at, 1);
        else list.push(value);
        emit('update:modelValue', list);
    } else {
        emit('update:modelValue', value);
    }
    emit('choose', value);
}

/** The first chosen tile, else the first tile, takes the Tab stop. */
function tabStop(index) {
    const chosen = props.options.findIndex((o) => checked(o.value));
    return (chosen >= 0 ? chosen === index : index === 0) ? 0 : -1;
}
</script>

<template>
    <div ref="root" :role="many ? 'group' : 'radiogroup'" :aria-label="label" class="grid gap-3"
        @keydown="arrowFocus($event, root)">
        <button v-for="(o, i) in options" :key="String(o.value)" type="button" data-tile
            :role="many ? 'checkbox' : 'radio'" :aria-checked="checked(o.value) ? 'true' : 'false'"
            :tabindex="tabStop(i)"
            class="flex items-center gap-4 min-h-16 w-full text-start rounded-xl border-2 px-5 py-4 bg-gov-surface text-gov-fg transition-colors focus:outline-none focus-visible:ring-4 focus-visible:ring-gov-primary"
            :class="checked(o.value) ? 'border-gov-primary' : 'border-gov-border hover:border-gov-border-strong'"
            @click="pick(o.value)">
            <Icon v-if="o.icon" :name="o.icon" class="shrink-0 w-7 h-7" />
            <span class="flex-1 min-w-0">
                <span class="block text-lg font-semibold">{{ o.title }}</span>
                <span v-if="o.desc" class="block text-gov-fg-muted">{{ o.desc }}</span>
            </span>
            <span aria-hidden="true" class="shrink-0 w-6 h-6 border-2 flex items-center justify-center"
                :class="[many ? 'rounded-md' : 'rounded-full', checked(o.value) ? 'border-gov-primary bg-gov-primary text-gov-bg' : 'border-gov-border-strong']">
                <Icon v-if="checked(o.value)" name="check" class="w-4 h-4" />
            </span>
        </button>
    </div>
</template>
