<script setup>
/**
 * A number field for a weight. The value it gives and takes is always in kilograms. The person
 * reads and types the units they chose (lib/units.js). The kilograms change only when the person
 * types, so opening a form and saving it does not change a weight by rounding.
 */
import { ref, watch } from 'vue';
import { maxWeight, unitStyle, weightKept, weightShown } from '@/lib/units.js';

const props = defineProps({ modelValue: { type: [Number, String], default: null }, id: { type: String, default: undefined }, label: { type: String, required: true } });
const emit = defineEmits(['update:modelValue']);
const text = ref(weightShown(props.modelValue) ?? '');
let given = props.modelValue;

watch(() => props.modelValue, (kg) => { if (kg !== given) { given = kg; text.value = weightShown(kg) ?? ''; } });
watch(unitStyle, () => { text.value = weightShown(props.modelValue) ?? ''; });

function typed(e) {
    text.value = e.target.value;
    given = weightKept(e.target.value) ?? '';
    emit('update:modelValue', given);
}
</script>

<template>
    <input :id="id" :aria-label="label" :value="text" type="number" min="0" :max="maxWeight()" step="any" inputmode="decimal" class="field-input" @input="typed">
</template>
