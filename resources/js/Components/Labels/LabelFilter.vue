<script setup>
/**
 * Labels/LabelFilter: the one label filter of every list (W-0604).
 *
 * The person picks a label, a tag or a project. The page sends the id to the server with its
 * next read, and the server answers with the items under that label only. This control never
 * filters a list in the browser.
 */
import { computed, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import { LABEL_KINDS, labelState, loadLabels } from '@/lib/labels';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({
    /** The id of the chosen label. Empty means every item. */
    modelValue: { type: String, default: '' },
});
const emit = defineEmits(['update:modelValue']);
const { t } = useI18n();

onMounted(() => { loadLabels().catch(() => {}); });
// Labels that are put away stay out of the filter, except the one that is chosen now.
const groups = computed(() => LABEL_KINDS
    .map(kind => ({ kind, rows: labelState.list.filter(l => l.kind === kind && (l.status === 'active' || l.id === props.modelValue)) }))
    .filter(g => g.rows.length));
const chosen = computed(() => labelState.list.find(l => l.id === props.modelValue) || null);
const text = l => (l.owner_label ? `${l.name} (${l.owner_label})` : l.name);
</script>

<template>
    <div class="lbl-filter">
        <Field :label="t('c_personal.lbl_filter')">
            <template #control="{ id }">
                <select :id="id" class="select" :value="modelValue" @change="emit('update:modelValue', $event.target.value)">
                    <option value="">{{ t('c_personal.lbl_filter_all') }}</option>
                    <optgroup v-for="g in groups" :key="g.kind" :label="t(`c_personal.lbl_kind_${g.kind}_many`)">
                        <option v-for="l in g.rows" :key="l.id" :value="l.id">{{ text(l) }}</option>
                    </optgroup>
                </select>
            </template>
        </Field>
        <a v-if="chosen" :href="`/labels/projects/${chosen.id}`">{{ t('c_personal.lbl_open_all_kinds') }}</a>
        <a v-else href="/labels">{{ t('c_personal.lbl_manage') }}</a>
    </div>
</template>

<style scoped>
.lbl-filter { display: flex; flex-wrap: wrap; align-items: end; gap: 0.75rem; }
</style>
