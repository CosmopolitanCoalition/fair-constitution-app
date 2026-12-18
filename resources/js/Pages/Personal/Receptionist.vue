<script setup>
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { wapi } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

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
    <MePage page="workspace-receptionist">
        <template #intro>{{ t('c_personal.rcp_intro') }}</template>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <section class="app-setting-card" aria-labelledby="rcp-p">
            <h2 id="rcp-p">{{ t('c_personal.rcp_on') }}</h2>
            <CheckboxField v-model="profile.enabled">{{ t('c_personal.rcp_on') }}</CheckboxField>
            <Field :label="t('c_personal.rcp_greeting')">
                <template #control="{ id }"><input :id="id" class="field-input" v-model="profile.greeting" maxlength="300"></template>
            </Field>
            <CheckboxField v-model="profile.allow_unknown">{{ t('c_personal.rcp_unknown') }}</CheckboxField>
            <CheckboxField v-model="profile.confirm_by_text">{{ t('c_personal.rcp_text') }}</CheckboxField>
            <Field :label="t('c_personal.rcp_notice')">
                <template #control="{ id }"><input :id="id" class="field-input" v-model="profile.notice_hours" type="number" min="0" max="720"></template>
            </Field>
            <p>{{ t('c_personal.rcp_hours') }} <a href="/workspace/calendar">{{ t('c_navigation.workspace-calendar') }}</a></p>
            <p>{{ t('c_personal.rcp_key') }} <a href="/connections">{{ t('c_navigation.workspace-services') }}</a></p>
        </section>
        <section class="app-setting-card" aria-labelledby="rcp-t">
            <h2 id="rcp-t">{{ t('c_personal.rcp_types') }}</h2>
            <div v-for="(x, i) in types" :key="i" class="row">
                <Field :label="t('c_personal.rcp_slug')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="x.slug" maxlength="40" pattern="[a-z0-9\-]+"></template>
                </Field>
                <Field :label="t('c_personal.rcp_name')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="x.name" maxlength="120"></template>
                </Field>
                <Field :label="t('c_personal.rcp_minutes')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="x.minutes" type="number" min="5" max="480"></template>
                </Field>
                <CheckboxField v-model="x.active">{{ t('c_personal.rcp_active') }}</CheckboxField>
                <Btn variant="secondary" @click="types.splice(i, 1)">{{ t('c_personal.rcp_remove') }}</Btn>
            </div>
            <div class="app-setting-actions">
                <Btn variant="secondary" @click="add">{{ t('c_personal.rcp_add') }}</Btn>
                <Btn variant="primary" :disabled="busy" @click="save">{{ t('c_personal.rcp_save') }}</Btn>
                <span v-if="saved" role="status">{{ t('c_personal.rcp_saved') }}</span>
            </div>
        </section>
    </MePage>
</template>

<style scoped>.row { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: end; margin-block: 0.5rem; }</style>
