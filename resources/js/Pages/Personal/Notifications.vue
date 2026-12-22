<script setup>
/**
 * The Notifications page of Settings (W-0548). A person chooses what their phone tells them about:
 * messages, calls and reminders, and the quiet hours in which only a call comes through.
 * The choices belong to the person and hold on every device. Switching notifications on or off
 * is for the device in the person's hand. The list shows every device that gets notifications.
 *
 * Lane R1b: the page in the Me pattern. This device first (state as a chip with a word), then the
 * choices, then the devices as rows with the remove action at the row end.
 */
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Link } from '@inertiajs/vue3';
import MePage from '@/Components/Me/MePage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { appInstalled } from '@/lib/installedApp';
import { csrfFetch } from '@/lib/csrf';
import { currentEndpointHash, disablePushHere, enablePushHere, pushSupported } from '@/lib/phoneApp';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import { useAnswerInView } from '@/composables/useAnswerInView.js';
import Icon from '@/Components/Ui/Icon.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const props = defineProps({ settings: Object, timezone: String, devices: Array, push_key: String, badge: Number });
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const form = ref({ ...props.settings });
const devices = ref(props.devices || []);
const busy = ref(false), error = ref(''), notice = ref('');
const answers = useAnswerInView([error, notice]); // W-0548: seen on a phone, also when the button is far below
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
    if (result === 'refused') throw new Error(t('c_personal.phn_here_refused'));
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
const KINDS = [
    { key: 'messages', icon: 'message-square', label: 'phn_messages', does: 'phn_messages_does' },
    { key: 'previews', icon: 'file-text', label: 'mxa_previews', does: 'mxa_previews_does', needs: 'messages' },
    { key: 'calls', icon: 'phone', label: 'phn_calls', does: 'phn_calls_does' },
    { key: 'reminders', icon: 'clock', label: 'phn_reminders', does: 'phn_reminders_does' },
];
</script>

<template>
    <MePage settings :title="t('c_personal.phn_title')">
        <template #intro>{{ t('c_personal.phn_intro') }}</template>

        <div ref="answers" class="page-answers">
            <p v-if="notice" role="status" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ notice }}</p>
            <p v-if="error" role="alert" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>
        </div>

        <FrameCard :title="t('c_personal.phn_here_title')" mark="phone" space="me">
            <ul class="frame-list">
                <li class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ !supported ? t('c_personal.phn_here_unsupported') : here ? t('c_personal.phn_here_on') : t('c_personal.phn_here_off') }}</span>
                        <span v-if="supported && permission === 'denied'" class="frame-row-s">{{ t('c_personal.phn_here_blocked') }}</span>
                        <span v-if="supported && needsInstall" class="frame-row-s">{{ t('c_personal.phn_here_install_first') }} <Link href="/settings/interfaces">{{ t('c_personal.phn_here_install_link') }}</Link></span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="!supported || permission === 'denied'" class="frame-chip frame-chip--warn"><Icon name="alert-triangle" size="sm" />{{ t('c_me.ntf_blocked') }}</span>
                        <span v-else-if="here" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_me.ntf_on') }}</span>
                        <span v-else class="frame-chip frame-chip--muted"><Icon name="minus" size="sm" />{{ t('c_me.ntf_off') }}</span>
                        <template v-if="supported">
                            <Btn v-if="!here" variant="primary" size="sm" :disabled="busy || permission === 'denied'" @click="turnOn">{{ t('c_personal.phn_here_turn_on') }}</Btn>
                            <Btn v-else variant="secondary" size="sm" :disabled="busy" @click="turnOff">{{ t('c_personal.phn_here_turn_off') }}</Btn>
                        </template>
                    </span>
                </li>
            </ul>
        </FrameCard>

        <FrameCard :title="t('c_personal.phn_what_title')" mark="bell" space="me">
            <p>{{ t('c_personal.phn_what_body') }}</p>
            <form class="me-form" @submit.prevent="save">
                <ul class="frame-list">
                    <li v-for="k in KINDS" :key="k.key" class="frame-row">
                        <div class="me-row-check">
                            <CheckboxField v-model="form[k.key]" :disabled="k.needs ? !form[k.needs] : false">
                                <span class="frame-row-main">
                                    <span class="frame-row-t">{{ t('c_personal.' + k.label) }}</span>
                                    <span class="frame-row-s">{{ t('c_personal.' + k.does) }}</span>
                                </span>
                            </CheckboxField>
                        </div>
                        <span class="frame-row-end"><span class="frame-mk sp-me" aria-hidden="true"><Icon :name="k.icon" size="sm" /></span></span>
                    </li>
                </ul>

                <h3>{{ t('c_personal.phn_quiet_title') }}</h3>
                <p>{{ t('c_personal.phn_quiet_body') }}</p>
                <CheckboxField v-model="form.quiet_on">{{ t('c_personal.phn_quiet_on') }}</CheckboxField>
                <div class="me-form-pair">
                    <Field :label="t('c_personal.phn_quiet_from')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.quiet_from" type="time" required :disabled="!form.quiet_on"></template>
                    </Field>
                    <Field :label="t('c_personal.phn_quiet_until')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.quiet_until" type="time" required :disabled="!form.quiet_on"></template>
                    </Field>
                </div>
                <p class="frame-row-s">{{ t('c_personal.phn_quiet_zone', { zone: timezone }) }}</p>
                <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.phn_save') }}</Btn></div>
            </form>
        </FrameCard>

        <FrameCard :title="t('c_personal.phn_devices_title')" mark="phone" space="me">
            <p>{{ t('c_personal.phn_devices_body') }}</p>
            <EmptyState v-if="!devices.length" icon="phone" :title="t('c_personal.phn_devices_none')" :body="t('c_me.ntf_devices_none_body')">
                <Btn v-if="supported && !here" variant="ghost" size="sm" :disabled="busy || permission === 'denied'" @click="turnOn">{{ t('c_personal.phn_here_turn_on') }}</Btn>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="d in devices" :key="d.id" class="frame-row">
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ d.name || t('c_personal.phn_device_unnamed') }}</span>
                        <span class="frame-row-s">{{ t('c_personal.phn_device_added', { when: day(d.added_at) }) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <span v-if="d.id === here?.id" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ t('c_personal.phn_device_this') }}</span>
                        <span v-if="d.paired" class="frame-chip"><Icon name="key" size="sm" />{{ t('c_personal.phn_device_paired') }}</span>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="remove(d)">{{ t('c_personal.phn_device_remove') }}</Btn>
                    </span>
                </li>
            </ul>
            <p class="frame-row-s">{{ t('c_personal.phn_devices_signout') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_personal.phn_more_title')" mark="sliders" space="me">
            <p>{{ t('c_personal.phn_more_body') }}</p>
            <div class="frame-card-foot"><Link href="/system/app" class="btn btn--secondary btn--sm">{{ t('c_personal.phn_more_link') }}<Icon name="arrow-right" size="sm" /></Link></div>
        </FrameCard>
    </MePage>
</template>
