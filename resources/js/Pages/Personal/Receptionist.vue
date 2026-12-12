<script setup>
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { wapi } from '@/lib/workspaceApi';

const { t } = useI18n();
const busy = ref(false), error = ref(''), saved = ref(false);
const profile = ref({ enabled: false, greeting: '', allow_unknown: true, confirm_by_text: true, notice_hours: 2 });
const types = ref([]);

async function load() {
    const d = await wapi('/receptionist/settings');
    profile.value = { ...d.profile, greeting: d.profile.greeting || '', enabled: !!d.profile.enabled, allow_unknown: !!d.profile.allow_unknown, confirm_by_text: !!d.profile.confirm_by_text };
    types.value = d.types.map(x => ({ slug: x.slug, name: x.name, minutes: x.minutes, description: x.description || '', active: !!x.active }));
}
onMounted(async () => { try { await load(); } catch (e) { error.value = e.message; } });
const add = () => types.value.push({ slug: '', name: '', minutes: 30, description: '', active: true });
async function save() {
    busy.value = true; error.value = ''; saved.value = false;
    try {
        await wapi('/receptionist/settings', 'PUT', { profile: { ...profile.value, notice_hours: Number(profile.value.notice_hours) }, types: types.value.map(x => ({ ...x, minutes: Number(x.minutes) })) });
        await load(); saved.value = true;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.rcp_intro') }}</template>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <section class="app-setting-card" aria-labelledby="rcp-p">
            <h2 id="rcp-p">{{ t('c_personal.rcp_on') }}</h2>
            <label><input v-model="profile.enabled" type="checkbox"> {{ t('c_personal.rcp_on') }}</label>
            <label>{{ t('c_personal.rcp_greeting') }}<input v-model="profile.greeting" maxlength="300"></label>
            <label><input v-model="profile.allow_unknown" type="checkbox"> {{ t('c_personal.rcp_unknown') }}</label>
            <label><input v-model="profile.confirm_by_text" type="checkbox"> {{ t('c_personal.rcp_text') }}</label>
            <label>{{ t('c_personal.rcp_notice') }}<input v-model="profile.notice_hours" type="number" min="0" max="720"></label>
            <p>{{ t('c_personal.rcp_hours') }} <a href="/workspace/calendar">{{ t('c_navigation.workspace-calendar') }}</a></p>
            <p>{{ t('c_personal.rcp_key') }} <a href="/connections">{{ t('c_navigation.workspace-services') }}</a></p>
        </section>
        <section class="app-setting-card" aria-labelledby="rcp-t">
            <h2 id="rcp-t">{{ t('c_personal.rcp_types') }}</h2>
            <div v-for="(x, i) in types" :key="i" class="row">
                <label>{{ t('c_personal.rcp_slug') }}<input v-model="x.slug" maxlength="40" pattern="[a-z0-9\-]+"></label>
                <label>{{ t('c_personal.rcp_name') }}<input v-model="x.name" maxlength="120"></label>
                <label>{{ t('c_personal.rcp_minutes') }}<input v-model="x.minutes" type="number" min="5" max="480"></label>
                <label><input v-model="x.active" type="checkbox"> {{ t('c_personal.rcp_active') }}</label>
                <button type="button" class="btn btn--secondary" @click="types.splice(i, 1)">{{ t('c_personal.rcp_remove') }}</button>
            </div>
            <div class="app-setting-actions">
                <button type="button" class="btn btn--secondary" @click="add">{{ t('c_personal.rcp_add') }}</button>
                <button type="button" class="btn btn--primary" :disabled="busy" @click="save">{{ t('c_personal.rcp_save') }}</button>
                <span v-if="saved" role="status">{{ t('c_personal.rcp_saved') }}</span>
            </div>
        </section>
    </PageScaffold>
</template>

<style scoped>.row { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: end; margin-block: 0.5rem; }</style>
