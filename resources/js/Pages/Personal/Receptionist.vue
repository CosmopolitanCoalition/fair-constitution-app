<script setup>
/**
 * Personal/Receptionist: the person's own answering helper. It books, moves and cancels appointments
 * for callers, inside the hours set on the calendar. Lane R1b redrew the page in the frame pattern.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { wapi } from '@/lib/workspaceApi';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';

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
        <template #actions>
            <Btn variant="primary" size="sm" :disabled="busy" @click="save"><Icon name="check" size="sm" />{{ t('c_personal.rcp_save') }}</Btn>
        </template>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="saved" role="status" class="settings-notice">{{ t('c_personal.rcp_saved') }}</p>

        <section class="frame-card" aria-labelledby="rcp-p">
            <div class="frame-card-head">
                <span class="frame-mk sp-me" aria-hidden="true"><Icon name="phone" size="sm" /></span>
                <h2 id="rcp-p">{{ t('c_navigation.workspace-receptionist') }}</h2>
                <span v-if="profile.enabled" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.rcp_state_on') }}</span>
                <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_me.rcp_state_off') }}</span>
            </div>
            <div class="me-form">
                <CheckboxField v-model="profile.enabled">{{ t('c_personal.rcp_on') }}</CheckboxField>
                <Field :label="t('c_personal.rcp_greeting')" :hint="t('c_me.rcp_greeting_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" class="field-input" v-model="profile.greeting" maxlength="300" :aria-describedby="describedBy"></template>
                </Field>
                <CheckboxField v-model="profile.allow_unknown">{{ t('c_personal.rcp_unknown') }}</CheckboxField>
                <CheckboxField v-model="profile.confirm_by_text">{{ t('c_personal.rcp_text') }}</CheckboxField>
                <Field :label="t('c_personal.rcp_notice')">
                    <template #control="{ id }"><input :id="id" class="field-input rcp-num" v-model="profile.notice_hours" type="number" inputmode="numeric" min="0" max="720"></template>
                </Field>
            </div>
            <ul class="frame-list rcp-links">
                <li class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_me.rcp_hours_t') }}</span><span class="frame-row-s">{{ t('c_personal.rcp_hours') }}</span></span>
                    <span class="frame-row-end"><a class="btn btn--ghost btn--sm" href="/workspace/calendar"><Icon name="clock" size="sm" />{{ t('c_navigation.workspace-calendar') }}</a></span>
                </li>
                <li class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_me.rcp_key_t') }}</span><span class="frame-row-s">{{ t('c_me.rcp_key_s') }}</span></span>
                    <span class="frame-row-end"><a class="btn btn--ghost btn--sm" href="/settings/interfaces"><Icon name="key" size="sm" />{{ t('c_personal.ifc_nav') }}</a></span>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="rcp-t">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="list-checks" size="sm" /></span><h2 id="rcp-t">{{ t('c_personal.rcp_types') }}</h2></div>
            <EmptyState v-if="!types.length" icon="clock" :title="t('c_me.rcp_types_none')" :body="t('c_me.rcp_types_none_body')">
                <Btn variant="ghost" size="sm" @click="add"><Icon name="plus" size="sm" />{{ t('c_personal.rcp_add') }}</Btn>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="(x, i) in types" :key="i" class="frame-row rcp-type">
                    <div class="me-form-pair rcp-type-fields">
                        <Field :label="t('c_personal.rcp_name')">
                            <template #control="{ id }"><input :id="id" class="field-input" v-model="x.name" maxlength="120"></template>
                        </Field>
                        <Field :label="t('c_personal.rcp_slug')" :hint="t('c_me.rcp_slug_hint')">
                            <template #control="{ id, describedBy }"><input :id="id" class="field-input" v-model="x.slug" maxlength="40" pattern="[a-z0-9\-]+" autocapitalize="off" spellcheck="false" :aria-describedby="describedBy"></template>
                        </Field>
                        <Field :label="t('c_personal.rcp_minutes')">
                            <template #control="{ id }"><input :id="id" class="field-input rcp-num" v-model="x.minutes" type="number" inputmode="numeric" min="5" max="480"></template>
                        </Field>
                    </div>
                    <span class="frame-row-end">
                        <CheckboxField v-model="x.active">{{ t('c_personal.rcp_active') }}</CheckboxField>
                        <Btn variant="ghost" size="sm" @click="types.splice(i, 1)"><Icon name="x" size="sm" />{{ t('c_personal.rcp_remove') }}</Btn>
                    </span>
                </li>
            </ul>
            <div class="frame-card-foot">
                <Btn v-if="types.length" variant="secondary" @click="add"><Icon name="plus" size="sm" />{{ t('c_personal.rcp_add') }}</Btn>
                <Btn variant="primary" :disabled="busy" @click="save">{{ t('c_personal.rcp_save') }}</Btn>
            </div>
        </section>
    </MePage>
</template>

<style scoped>
.rcp-links { margin-block-start: var(--space-3); }
.rcp-num { max-inline-size: 9rem; }
.rcp-type { align-items: flex-end; flex-wrap: wrap; }
.rcp-type-fields { flex: 1; min-inline-size: min(100%, 20rem); }
</style>
