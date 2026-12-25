<script setup>
/** W-1114: whose posts a page shows: the person, or an organization they belong to. The address keeps the choice. */
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ owners: { type: Array, default: () => [] }, modelValue: { type: String, default: 'me' }, disabled: { type: Boolean, default: false } });
const emit = defineEmits(['update:modelValue', 'change']);
const { t } = useI18n();
const choices = computed(() => props.owners.map((o) => ({ value: o.owner, label: o.owner === 'me' ? t('c_outsocial.owner_me') : o.name })));

function choose(value) {
    if (typeof window !== 'undefined' && window.history?.replaceState) {
        window.history.replaceState(window.history.state, '', window.location.pathname + (value === 'me' ? '' : `?owner=${encodeURIComponent(value)}`));
    }
    emit('update:modelValue', value);
    emit('change', value);
}
</script>

<template>
    <Field v-if="choices.length > 1" :label="t('c_outsocial.owner')">
        <template #control="{ id }"><select :id="id" class="select" :value="modelValue" :disabled="disabled" @change="choose($event.target.value)">
            <option v-for="o in choices" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select></template>
    </Field>
</template>
