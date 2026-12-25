<script setup>
/** W-1113: which tools an assistant may use: every tool of the person who speaks, or only the marked groups. It only narrows. */
import { useI18n } from 'vue-i18n';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';

const props = defineProps({
    toolkits: { type: Array, default: () => [] },
    every: { type: Boolean, default: true },
    tools: { type: Array, default: () => [] },
    shared: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
});
const emit = defineEmits(['update:every', 'update:tools']);
const { t } = useI18n();
const set = (id, on) => emit('update:tools', on ? [...props.tools.filter((x) => x !== id), id] : props.tools.filter((x) => x !== id));
</script>

<template>
    <fieldset class="ast-tools" :disabled="disabled">
        <legend class="field-label">{{ t('c_assistants.tools') }}</legend>
        <RadioGroup :model-value="every" :label="t('c_assistants.tools')" :options="[{ value: true, label: t('c_assistants.tools_all') }, { value: false, label: t('c_assistants.tools_some') }]"
            @update:model-value="emit('update:every', $event)" />
        <div v-if="!every" class="ast-tool-grid">
            <CheckboxField v-for="k in toolkits" :key="k.id" :model-value="tools.includes(k.id)" @update:model-value="set(k.id, $event)">
                <strong>{{ k.name }}</strong> <span class="muted">{{ k.note }}</span>
            </CheckboxField>
        </div>
        <p v-if="!every && !tools.length" class="field-hint">{{ t('c_assistants.tools_none_note') }}</p>
        <p v-if="shared" class="field-hint">{{ t('c_assistants.tools_shared_note') }}</p>
    </fieldset>
</template>

<style scoped>
.ast-tools { border: 0; margin: 0; padding: 0; min-inline-size: 0; display: grid; gap: var(--space-2); }
.ast-tool-grid { display: grid; gap: var(--space-1); max-block-size: 40vh; overflow-y: auto; padding: var(--space-2); border: 1px solid var(--gov-border); border-radius: var(--radius-md); }
</style>
