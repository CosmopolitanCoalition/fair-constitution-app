<script setup>
/**
 * Shown in place of a page that belongs to a kit the node operator switched off.
 * It says what is off and who can switch it on. It holds no data of the page it replaces.
 */
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';

const props = defineProps({ kit: { type: String, required: true } });
const { t } = useI18n();
const page = usePage();
const isOperator = computed(() => Boolean(page.props.auth?.user?.is_operator));
const kitName = computed(() => t('c_personal.kit_name_' + props.kit));
</script>

<template>
    <PageScaffold :title="t('c_personal.kit_off_title')">
        <section class="app-setting-card" role="status">
            <p><strong>{{ t('c_personal.kit_off_body', { kit: kitName }) }}</strong></p>
            <p v-if="isOperator">{{ t('c_personal.kit_off_operator') }}</p>
            <p v-else>{{ t('c_personal.kit_off_person') }}</p>
            <p>
                <Link href="/node">{{ t('c_personal.kit_off_open_node') }}</Link>
                ·
                <Link href="/workspace">{{ t('c_personal.kit_off_home') }}</Link>
            </p>
        </section>
    </PageScaffold>
</template>
