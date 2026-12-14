<script setup>
// Lane group-contacts (W-0682): the list the contact page shows. "All", the person's own list,
// and each household and organization the person belongs to now, by name.
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Field from '@/Components/Ui/Field.vue';
import { wapi } from '@/lib/workspaceApi';

const model = defineModel({ type: String, default: 'all' });
const sources = defineModel('sources', { type: Array, default: () => [] });
const { t } = useI18n();
const failed = ref(false);

/** The words for one source. A group name comes from the server and is shown as text only. */
function label(s) {
    if (s.type === 'mine') return t('c_personal.gct_mine');
    return t(s.type === 'household' ? 'c_personal.gct_household_named' : 'c_personal.gct_organization_named', { name: s.name || t('c_personal.gct_unnamed') });
}

onMounted(async () => {
    try { sources.value = (await wapi('/group-contacts/sources')).data || []; } catch { failed.value = true; }
});
defineExpose({ label });
</script>

<template>
    <div v-if="sources.length > 1 || failed">
        <Field :label="t('c_personal.gct_source')"><template #control="{ id }">
            <select :id="id" v-model="model" class="select">
                <option value="all">{{ t('c_personal.gct_all') }}</option>
                <option v-for="s in sources" :key="s.key" :value="s.key">{{ label(s) }}</option>
            </select>
        </template></Field>
        <p v-if="failed" class="muted">{{ t('c_personal.gct_sources_failed') }}</p>
    </div>
</template>
