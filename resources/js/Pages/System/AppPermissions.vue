<script setup>
import { computed, onMounted, onBeforeUnmount, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { appInstalled, installAvailable, installApp } from '@/lib/installedApp';
import { csrfFetch } from '@/lib/csrf';
import { currentLocation, locationEnabled, setLocationEnabled } from '@/lib/locationPermission';

const props = defineProps({ signedIn: Boolean, pushKey: String, places: Array, devices: Array });
const { t } = useI18n();
const busy = ref(false), error = ref(''), notice = ref('');
const checkingDevice = ref(true);
const locationState = ref('unknown'), locationAllowed = ref(locationEnabled());
const notificationState = ref('Notification' in window ? Notification.permission : 'unsupported');
const pushSupported = 'PushManager' in window && 'serviceWorker' in navigator && 'Notification' in window;
const devices = ref([...props.devices]);
const currentId = ref(null);
const device = computed(() => devices.value.find(d => d.id === currentId.value));
const prefs = ref({ invitations: true, messages: true, clocks: false, clock_jurisdiction_id: props.places?.[0]?.id || null, remind_minutes: 60 });
let geoPermission;
async function readPermissions() {
    notificationState.value = 'Notification' in window ? Notification.permission : 'unsupported';
    try {
        geoPermission = await navigator.permissions.query({ name: 'geolocation' });
        locationState.value = geoPermission.state;
        geoPermission.onchange = () => { locationState.value = geoPermission.state; };
    } catch { locationState.value = 'unknown'; }
}
async function registration() {
    return Promise.race([navigator.serviceWorker.ready, new Promise((_, reject) => setTimeout(() => reject(new Error(t('c_app.worker_wait'))), 10000))]);
}
async function findDevice() {
    if (!pushSupported || !props.signedIn) return;
    const sub = await (await registration()).pushManager.getSubscription();
    if (!sub) return;
    const bytes = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(sub.endpoint));
    const hash = [...new Uint8Array(bytes)].map(x => x.toString(16).padStart(2, '0')).join('');
    const found = devices.value.find(d => d.endpoint_hash === hash);
    if (found) { currentId.value = found.id; prefs.value = { ...prefs.value, ...found }; }
    else await sub.unsubscribe(); // A previous account's endpoint must not follow a browser account switch.
}
onMounted(() => {
    readPermissions();
    findDevice().catch(() => {}).finally(() => { checkingDevice.value = false; });
    window.addEventListener('focus', readPermissions);
});
onBeforeUnmount(() => { window.removeEventListener('focus', readPermissions); if (geoPermission) geoPermission.onchange = null; });
async function api(path, method, data) {
    const response = await csrfFetch(`/app-notifications/subscriptions${path}`, {
        method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined,
    });
    if (!response.ok) {
        const detail = await response.json().catch(() => ({}));
        throw new Error(detail.message || t('c_app.save_failed'));
    }
    return response.status === 204 ? null : response.json();
}
async function enablePush() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        // The permission request occurs directly in the click handler, before any other await.
        const permission = await Notification.requestPermission();
        notificationState.value = permission;
        if (permission !== 'granted') { notice.value = t('c_app.notification_denied'); return; }
        const reg = await registration();
        const bytes = Uint8Array.from(atob(props.pushKey.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
        let sub = await reg.pushManager.getSubscription();
        if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: bytes });
        const result = await api('', 'POST', sub.toJSON());
        currentId.value = result.id;
        if (!device.value) devices.value.push({ id: result.id, ...prefs.value });
        await savePreferences();
        notice.value = t('c_app.enabled');
    } catch (e) { error.value = e.message; }
    finally { busy.value = false; }
}
async function savePreferences() {
    if (!currentId.value) return;
    await api(`/${currentId.value}`, 'PUT', {
        invitations: prefs.value.invitations, messages: prefs.value.messages, clocks: prefs.value.clocks,
        clock_jurisdiction_id: prefs.value.clock_jurisdiction_id, remind_minutes: prefs.value.remind_minutes,
    });
}
async function perform(action) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
async function disable(id) {
    await api(`/${id}`, 'DELETE');
    if (id === currentId.value) {
        const sub = await (await registration()).pushManager.getSubscription();
        await sub?.unsubscribe();
        currentId.value = null;
    }
    devices.value = devices.value.filter(d => d.id !== id);
    notice.value = t('c_app.disabled');
}
function requestLocation() {
    setLocationEnabled(true); locationAllowed.value = true; error.value = ''; notice.value = '';
    if (!navigator.geolocation) { error.value = t('c_app.location_unavailable'); return; }
    busy.value = true;
    currentLocation(() => {
        busy.value = false; locationState.value = 'granted'; notice.value = t('c_app.location_ready');
    }, e => {
        busy.value = false;
        if (e.code === 1) locationState.value = 'denied';
        error.value = e.code === 1 ? t('c_app.location_denied') : t('c_app.location_unavailable');
    });
}
/* Lane R1b: a browser permission as a chip, an icon and a word, never a colour alone. */
const PERMISSION_CHIPS = {
    granted: ['frame-chip--ok', 'check'], denied: ['frame-chip--warn', 'x'], prompt: ['frame-chip--info', 'info'],
    default: ['frame-chip--info', 'info'], unknown: ['frame-chip--muted', 'info'], unsupported: ['frame-chip--muted', 'minus'],
};
const chipOf = state => PERMISSION_CHIPS[state] ?? PERMISSION_CHIPS.unknown;
const saveChoices = () => perform(async () => { await savePreferences(); notice.value = t('c_app.saved'); });
const sendTest = () => perform(async () => { await api(`/${currentId.value}/test`, 'POST'); notice.value = t('c_app.test_queued'); });
function stopLocation() { setLocationEnabled(false); locationAllowed.value = false; notice.value = t('c_app.location_stopped'); }
</script>

<template>
    <MePage settings :title="t('c_app.settings')">
        <template #intro>{{ t('c_app.intro') }}</template>

        <section class="frame-card" aria-labelledby="install-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="box" size="sm" /></span><h2 id="install-title">{{ t('c_app.install_title') }}</h2></div>
            <p>{{ t('c_app.install_body') }}</p>
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ t('c_me.ap_this_screen') }}</span></span>
                    <span class="frame-row-end">
                        <span v-if="appInstalled" class="frame-chip frame-chip--ok" role="status"><Icon name="check" size="sm" />{{ t('c_app.installed') }}</span>
                        <Btn v-else-if="installAvailable" variant="primary" :disabled="busy" @click="perform(installApp)"><Icon name="plus" size="sm" />{{ t('c_app.install_button') }}</Btn>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="info" size="sm" />{{ t('c_me.ap_install_by_hand') }}</span>
                    </span>
                </li>
            </ul>
            <template v-if="!appInstalled && !installAvailable">
                <p>{{ t('c_app.android_install') }}</p>
                <p>{{ t('c_app.ios_install') }}</p>
            </template>
            <p class="frame-row-s">{{ t('c_app.online') }}</p>
        </section>

        <section class="frame-card" aria-labelledby="location-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="map-pin" size="sm" /></span><h2 id="location-title">{{ t('c_app.location_title') }}</h2></div>
            <p>{{ t('c_app.location_body') }}</p>
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_me.ap_browser_permission') }}</span>
                        <span v-if="!locationAllowed" class="frame-row-s">{{ t('c_app.location_stopped') }}</span>
                        <span v-else-if="locationState === 'denied'" class="frame-row-s">{{ t('c_app.location_denied') }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="chipOf(locationState)[0]"><Icon :name="chipOf(locationState)[1]" size="sm" />{{ t(`c_app.permission_${locationState}`) }}</span>
                    </span>
                </li>
            </ul>
            <div class="frame-card-foot">
                <Btn variant="primary" :disabled="busy" @click="requestLocation"><Icon name="map-pin" size="sm" />{{ t('c_app.location_enable') }}</Btn>
                <Btn v-if="locationAllowed" variant="secondary" @click="stopLocation">{{ t('c_app.location_stop') }}</Btn>
                <a class="btn btn--ghost" href="/civic/residency"><Icon name="home" size="sm" />{{ t('c_app.residency') }}</a>
            </div>
        </section>

        <section class="frame-card" aria-labelledby="notifications-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="bell" size="sm" /></span><h2 id="notifications-title">{{ t('c_app.notifications_title') }}</h2></div>
            <p>{{ t('c_app.notifications_body') }}</p>
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t('c_me.ap_browser_permission') }}</span>
                        <span v-if="signedIn && pushSupported && notificationState === 'denied'" class="frame-row-s">{{ t('c_app.notification_denied') }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip" :class="chipOf(notificationState)[0]"><Icon :name="chipOf(notificationState)[1]" size="sm" />{{ t(`c_app.permission_${notificationState}`) }}</span>
                    </span>
                </li>
            </ul>

            <EmptyState v-if="!signedIn" icon="lock" :title="t('c_me.ap_sign_in_title')" :body="t('c_me.ap_sign_in_body')">
                <a class="btn btn--primary btn--sm" href="/login">{{ t('c_app.sign_in') }}</a>
            </EmptyState>
            <EmptyState v-else-if="!pushSupported" icon="bell" :title="t('c_me.ap_push_none_title')" :body="t('c_app.push_unsupported')" />
            <template v-else>
                <fieldset :disabled="busy" class="me-form ap-prefs">
                    <legend class="field-label">{{ t('c_app.on_this_device') }}</legend>
                    <CheckboxField v-model="prefs.invitations">{{ t('c_app.invitations') }}</CheckboxField>
                    <CheckboxField v-model="prefs.messages">{{ t('c_app.messages') }}</CheckboxField>
                    <CheckboxField v-model="prefs.clocks" :disabled="!places.length">{{ t('c_app.clocks') }}</CheckboxField>
                    <p v-if="!places.length" class="frame-row-s"><a href="/civic/residency">{{ t('c_app.clock_residency') }}</a></p>
                    <template v-if="prefs.clocks">
                        <div class="me-form-pair">
                            <Field :label="t('c_app.clock_place')">
                                <template #control="{ id }"><select :id="id" v-model="prefs.clock_jurisdiction_id" class="select"><option v-for="place in places" :key="place.id" :value="place.id">{{ place.name }}</option></select></template>
                            </Field>
                            <Field :label="t('c_app.clock_lead')">
                                <template #control="{ id }"><select :id="id" v-model="prefs.remind_minutes" class="select"><option :value="60">{{ t('c_app.hour') }}</option><option :value="1440">{{ t('c_app.day') }}</option></select></template>
                            </Field>
                        </div>
                        <p class="frame-row-s">{{ t('c_app.clock_scope') }}</p>
                    </template>
                </fieldset>
                <div class="frame-card-foot">
                    <Btn v-if="!device" variant="primary" :disabled="busy || checkingDevice || notificationState === 'denied'" @click="enablePush"><Icon name="bell" size="sm" />{{ t('c_app.enable_notifications') }}</Btn>
                    <template v-else>
                        <Btn variant="primary" :disabled="busy" @click="saveChoices">{{ t('c_app.save') }}</Btn>
                        <Btn variant="secondary" :disabled="busy" @click="sendTest">{{ t('c_app.test') }}</Btn>
                        <Btn variant="ghost" :disabled="busy" @click="perform(() => disable(currentId))">{{ t('c_app.disable') }}</Btn>
                    </template>
                </div>
            </template>
        </section>

        <section v-if="signedIn && pushSupported && devices.length" class="frame-card" aria-labelledby="devices-title">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="phone" size="sm" /></span><h2 id="devices-title">{{ t('c_app.devices') }}</h2></div>
            <ul class="frame-list">
                <li v-for="(d, index) in devices" :key="d.id" class="frame-row">
                    <span class="frame-row-main"><span class="frame-row-t">{{ d.id === currentId ? t('c_app.this_device') : t('c_app.device_number', { n: index + 1 }) }}</span></span>
                    <span class="frame-row-end">
                        <span v-if="d.id === currentId" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_app.this_device') }}</span>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="perform(() => disable(d.id))">{{ t('c_app.remove') }}</Btn>
                    </span>
                </li>
            </ul>
        </section>

        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p class="frame-row-s">{{ t('c_app.browser_controls') }}</p>
    </MePage>
</template>

<style scoped>
.ap-prefs { border: 0; padding: 0; margin: var(--space-3) 0 0; min-inline-size: 0; }
.ap-prefs legend { padding: 0; margin-block-end: var(--space-2); }
</style>
