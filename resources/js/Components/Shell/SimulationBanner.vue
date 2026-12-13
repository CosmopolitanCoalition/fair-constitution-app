<script setup>
/**
 * Shell/SimulationBanner - the one notice that a civic page shows a simulated world (W-0494).
 *
 * The node sends `communityMode.banner`. It is true when the Community kit runs the simulation
 * and the open page is a civic page. A node that runs a real community sends false, so this
 * component renders nothing there. Both shells mount it once, so no page mounts it itself.
 */
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Banner from '@/Components/Ui/Banner.vue';

const { t } = useI18n({ useScope: 'global' });
const page = usePage();
const show = computed(() => page.props.communityMode?.banner === true);
</script>

<template>
    <Banner v-if="show" tone="demo" :title="t('c_personal.cmo_banner_title')" data-simulation-banner>
        {{ t('c_personal.cmo_banner_body') }}
    </Banner>
</template>
