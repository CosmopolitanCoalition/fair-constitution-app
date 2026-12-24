<script setup>
/**
 * Work row W-1108. Connections to offer: the place in Settings that shows every outside service this
 * box has a guide for, for the person and for each household and organization the person acts for.
 * It says what is connected, what is put off (with the day of the reminder) and what the person
 * refused, and each answer can be changed here. The list is App\Services\Integrations\ConnectionList;
 * the first start shows the same list. No key is typed or shown on this page.
 */
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import BackToFirstStart from '@/Components/FirstStart/BackToFirstStart.vue';
import ConnectionOffers from '@/Components/Connect/ConnectionOffers.vue';
import Icon from '@/Components/Ui/Icon.vue';

defineProps({ owners: { type: Array, default: () => [] }, list: { type: Object, default: null }, whens: { type: Array, default: () => [] }, ready: { type: Boolean, default: true } });
const { t } = useI18n();
</script>

<template>
    <MePage settings page="settings-connection-offer" :title="t('c_connlist.title')">
        <template #intro>{{ t('c_connlist.intro') }}</template>
        <BackToFirstStart />
        <p v-if="!ready" class="settings-notice"><Icon name="info" size="sm" /> {{ t('c_connlist.not_ready') }}</p>
        <section class="frame-card" aria-labelledby="cnl-list-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="link" size="sm" /></span><h2 id="cnl-list-title">{{ t('c_connlist.list_title') }}</h2></div>
            <p>{{ t('c_connlist.list_body') }}</p>
            <ConnectionOffers :list="list" :owners="owners" :whens="whens.length ? whens : undefined" />
        </section>
    </MePage>
</template>
