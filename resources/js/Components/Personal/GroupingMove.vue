<script setup>
/**
 * W-0605: move one item to another note folder, contact book or media library.
 * The item is an id, or a path for media. The control shows only when the person has made a grouping.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { moveToGrouping } from '@/lib/groupings';

const props = defineProps({
    kind: { type: String, required: true },
    item: { type: String, required: true },
    current: { type: String, default: null },
    groupings: { type: Array, default: () => [] },
    label: { type: String, default: '' },
});
const emit = defineEmits(['moved']);
const { t } = useI18n();
const busy = ref(false), error = ref('');

async function move(value) {
    busy.value = true; error.value = '';
    try {
        await moveToGrouping(props.kind, props.item, value || null);
        emit('moved', value || null);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <span v-if="groupings.length" class="fld-move">
        <label>
            <span class="muted">{{ t('c_personal.fld_move_to') }} </span>
            <select class="select" :value="current || ''" :disabled="busy" :aria-label="label ? t('c_personal.fld_move_item', { name: label }) : undefined" @change="move($event.target.value)">
                <option value="">{{ t(`c_personal.fld_${kind}_none`) }}</option>
                <option v-for="g in groupings" :key="g.id" :value="g.id">{{ g.name }}</option>
            </select>
        </label>
        <span v-if="error" role="alert" class="field-error"> {{ error }}</span>
    </span>
</template>

<style scoped>
.fld-move .select { width: auto; display: inline-block; }
</style>
