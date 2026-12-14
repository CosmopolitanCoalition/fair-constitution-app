<script setup>
/**
 * The Notifications page of Settings (W-0548). A person chooses what their phone tells them about:
 * messages, calls and reminders, and the quiet hours in which only a call comes through.
 * The choices belong to the person and hold on every device. Switching notifications on or off
 * is for the device in the person's hand. The list shows every device that gets notifications.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { appInstalled } from '@/lib/installedApp';
import { csrfFetch } from '@/lib/csrf';
import { currentEndpointHash, disablePushHere, enablePushHere, pushSupported } from '@/lib/phoneApp';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const props = defineProps({ settings: Object, timezone: String, devices: Array, push_key: String, badge: Number });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const form = ref({ ...props.settings });
const devices = ref(props.devices || []);
const busy = ref(false), error = ref(''), notice = ref('');
const supported = pushSupported();
const permission = ref(supported ? Notification.permission : 'unsupported');
const hereHash = ref(null);
const here = computed(() => devices.value.find(d => d.endpoint_hash === hereHash.value) || null);
// An iPhone or iPad gets notifications only after the app is on the home screen.
const needsInstall = typeof navigator !== 'undefined' && /iPhone|iPad|iPod/.test(navigator.userAgent) && !appInstalled.value;

onMounted(async () => { hereHash.value = await currentEndpointHash().catch(() => null); });

function take(j) {
    form.value = { ...j.settings };
    devices.value = j.devices || [];
}
async function act(fn, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); if (done) notice.value = done; } catch (e) { error.value = e.message && e.message !== 'failed' && e.message !== 'worker' ? e.message : t('c_personal.failed'); } finally { busy.value = false; }
}
async function request(path, method, data) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
const refresh = async () => { take(await request('/settings/notifications/data', 'GET')); hereHash.value = await currentEndpointHash().catch(() => null); };
const save = () => act(async () => take(await request('/settings/notifications', 'PUT', form.value)), t('c_personal.phn_saved'));
// The browser asks for permission here, so this runs straight from the click.
const turnOn = () => act(async () => {
    const result = await enablePushHere(props.push_key);
    permission.value = supported ? Notification.permission : 'unsupported';
    if (result === 'denied') throw new Error(t('c_personal.phn_here_denied'));
    if (result === 'unsupported') throw new Error(t('c_personal.phn_here_unsupported'));
    await refresh();
    notice.value = t('c_personal.phn_here_on_done');
});
const turnOff = () => act(async () => { await disablePushHere(here.value?.id); await refresh(); }, t('c_personal.phn_here_off_done'));
const remove = d => act(async () => {
    if (d.id === here.value?.id) await disablePushHere(d.id); else take(await request(`/settings/notifications/devices/${d.id}`, 'DELETE'));
    await refresh();
}, t('c_personal.phn_device_removed'));
function day(value) {
    if (!value) return '';
    const d = new Date(String(value).replace(' ', 'T'));
    return Number.isNaN(d.getTime()) ? String(value) : localeFmt.date(d);
}
</script>

<template>
    <SettingsShell current="notifications" :title="t('c_personal.phn_title')">
        <template #intro>{{ t('c_personal.phn_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="phn-here">
            <h2 id="phn-here">{{ t('c_personal.phn_here_title') }}</h2>
            <p v-if="!supported">{{ t('c_personal.phn_here_unsupported') }}</p>
            <template v-else>
                <p v-if="here" role="status"><span class="settings-pill settings-pill--ok">{{ t('c_personal.phn_here_on') }}</span></p>
                <p v-else>{{ t('c_personal.phn_here_off') }}</p>
                <p v-if="needsInstall" class="muted">{{ t('c_personal.phn_here_install_first') }} <a href="/settings/interfaces">{{ t('c_personal.phn_here_install_link') }}</a></p>
                <p v-if="permission === 'denied'" class="muted">{{ t('c_personal.phn_here_blocked') }}</p>
                <div class="cluster">
                    <Btn v-if="!here" variant="primary" :disabled="busy || permission === 'denied'" @click="turnOn">{{ t('c_personal.phn_here_turn_on') }}</Btn>
                    <Btn v-else variant="secondary" :disabled="busy" @click="turnOff">{{ t('c_personal.phn_here_turn_off') }}</Btn>
                </div>
            </template>
        </section>

        <form class="app-setting-card" aria-labelledby="phn-what" @submit.prevent="save">
            <h2 id="phn-what">{{ t('c_personal.phn_what_title') }}</h2>
            <p>{{ t('c_personal.phn_what_body') }}</p>
            <CheckboxField v-model="form.messages"><strong>{{ t('c_personal.phn_messages') }}</strong> · {{ t('c_personal.phn_messages_does') }}</CheckboxField>
            <!-- Lane messages-across: the text of a message shows in its notice only when this is on. -->
            <CheckboxField v-model="form.previews" :disabled="!form.messages"><strong>{{ t('c_personal.mxa_previews') }}</strong> · {{ t('c_personal.mxa_previews_does') }}</CheckboxField>
            <CheckboxField v-model="form.calls"><strong>{{ t('c_personal.phn_calls') }}</strong> · {{ t('c_personal.phn_calls_does') }}</CheckboxField>
            <CheckboxField v-model="form.reminders"><strong>{{ t('c_personal.phn_reminders') }}</strong> · {{ t('c_personal.phn_reminders_does') }}</CheckboxField>

            <h3>{{ t('c_personal.phn_quiet_title') }}</h3>
            <p>{{ t('c_personal.phn_quiet_body') }}</p>
            <CheckboxField v-model="form.quiet_on">{{ t('c_personal.phn_quiet_on') }}</CheckboxField>
            <div class="cluster">
                <Field :label="t('c_personal.phn_quiet_from')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.quiet_from" type="time" required :disabled="!form.quiet_on"></template>
                </Field>
                <Field :label="t('c_personal.phn_quiet_until')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.quiet_until" type="time" required :disabled="!form.quiet_on"></template>
                </Field>
            </div>
            <p class="muted">{{ t('c_personal.phn_quiet_zone', { zone: timezone }) }}</p>
            <div class="cluster"><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.phn_save') }}</Btn></div>
        </form>

        <section class="app-setting-card" aria-labelledby="phn-devices">
            <h2 id="phn-devices">{{ t('c_personal.phn_devices_title') }}</h2>
            <p>{{ t('c_personal.phn_devices_body') }}</p>
            <p v-if="!devices.length" class="muted">{{ t('c_personal.phn_devices_none') }}</p>
            <ul class="settings-list">
                <li v-for="d in devices" :key="d.id" class="cluster" style="justify-content: space-between">
                    <span>
                        <strong>{{ d.name || t('c_personal.phn_device_unnamed') }}</strong>
                        <span v-if="d.id === here?.id" class="settings-pill settings-pill--ok">{{ t('c_personal.phn_device_this') }}</span>
                        <span v-if="d.paired" class="settings-pill">{{ t('c_personal.phn_device_paired') }}</span>
                        <br><span class="muted">{{ t('c_personal.phn_device_added', { when: day(d.added_at) }) }}</span>
                    </span>
                    <Btn variant="secondary" :disabled="busy" @click="remove(d)">{{ t('c_personal.phn_device_remove') }}</Btn>
                </li>
            </ul>
            <p class="muted">{{ t('c_personal.phn_devices_signout') }}</p>
        </section>

        <section class="app-setting-card" aria-labelledby="phn-more">
            <h2 id="phn-more">{{ t('c_personal.phn_more_title') }}</h2>
            <p>{{ t('c_personal.phn_more_body') }} <a href="/system/app">{{ t('c_personal.phn_more_link') }}</a></p>
        </section>
    </SettingsShell>
</template>
