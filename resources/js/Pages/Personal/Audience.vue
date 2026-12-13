<script setup>
/** Settings: who can see each field of the person's own profile (W-0504). */
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import WhoCanSee from '@/Components/Sharing/WhoCanSee.vue';

defineProps({ fields: { type: Array, default: () => [] } });
const { t } = useI18n();
</script>

<template>
    <SettingsShell current="audience" :title="t('c_personal.aur_page_title')">
        <template #intro>{{ t('c_personal.aur_page_intro') }}</template>
        <section class="app-setting-card" aria-labelledby="aur-fields">
            <h2 id="aur-fields">{{ t('c_personal.aur_fields_title') }}</h2>
            <p>{{ t('c_personal.aur_fields_body') }}</p>
            <ul class="aur-fields">
                <li v-for="f in fields" :key="f.field">
                    <strong>{{ t(`c_personal.aur_field_${f.field}`) }}</strong>
                    <span class="muted"> · {{ f.value || t('c_personal.aur_field_empty') }}</span>
                    <WhoCanSee kind="profile_field" :id="f.id" />
                </li>
            </ul>
        </section>
        <section class="app-setting-card" aria-labelledby="aur-items">
            <h2 id="aur-items">{{ t('c_personal.aur_items_title') }}</h2>
            <p>{{ t('c_personal.aur_items_body') }}</p>
        </section>
    </SettingsShell>
</template>

<style scoped>
.aur-fields { list-style: none; padding: 0; }
.aur-fields li { margin-block: 1rem; overflow-wrap: anywhere; }
</style>
