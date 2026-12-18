<script setup>
/**
 * Shell/DemoDisplayBanner - the one notice that a community page shows made-up data (W-0828).
 *
 * The node sends `demoDisplay.banner`. It is true when the display-only demo is active and the
 * open page is a community page. The demo stops when a real government stands, so the node then
 * sends false and this component renders nothing. A node operator also gets a link to the switch.
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Banner from '@/Components/Ui/Banner.vue';

const { t } = useI18n({ useScope: 'global' });
const page = usePage();
const show = computed(() => page.props.demoDisplay?.banner === true);
const operator = computed(() => page.props.auth?.user?.is_operator === true);
const switchHref = '/node#node-community-demo';
</script>

<template>
    <Banner v-if="show" tone="demo" :title="t('c_personal.demo_display_banner_title')" data-demo-display-banner>
        {{ t('c_personal.demo_display_banner_body') }}
        <Link v-if="operator" :href="switchHref">{{ t('c_personal.demo_display_banner_switch') }}</Link>
    </Banner>
</template>
