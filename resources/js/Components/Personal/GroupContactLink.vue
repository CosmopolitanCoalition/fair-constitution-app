<script setup>
// Lane place-links: the link from a household page or an organization page to its contact list.
// The contact list of a group is read by its members only, so the link shows only when the list
// is one of the person's contact sources (the same list the Contacts page offers).
import { onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { wapi } from '@/lib/workspaceApi';

const props = defineProps({
    /** household or organization */
    type: { type: String, required: true },
    id: { type: String, required: true },
});
const { t } = useI18n();
const key = `${props.type}:${props.id}`;
const shown = ref(false);

onMounted(async () => {
    try {
        const sources = (await wapi('/group-contacts/sources')).data || [];
        shown.value = sources.some(s => s.key === key);
    } catch { shown.value = false; }
});
</script>

<template>
    <p v-if="shown"><Link :href="`/workspace/contacts?source=${encodeURIComponent(key)}`">{{ t('c_personal.pll_contact_list') }}</Link></p>
</template>
