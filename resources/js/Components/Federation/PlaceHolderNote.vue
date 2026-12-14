<script setup>
/**
 * PlaceHolderNote (authority-handover lane, W-0690): one line on the place page that says which
 * node holds write authority over the place, with a link to the handover page.
 */
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

defineProps({
    holder: { type: Object, required: true },
    slug: { type: String, required: true },
});
const { t } = useI18n({ useScope: 'global' });
</script>

<template>
    <p class="gloss">
        {{ holder.here ? t('c_personal.ahv_holder_here', { node: holder.name }) : t('c_personal.ahv_holder_there', { node: holder.name }) }}
        <Link :href="`/jurisdictions/${slug}/handover`">{{ t('c_personal.ahv_page_link') }}</Link>
    </p>
</template>
