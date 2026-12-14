<script setup>
/**
 * The Notifier page of Settings (lane notifier, W-0736). One notifier sends every signal to a person.
 * The person sets quiet hours, digest times, the ways each priority reaches them and how many alike
 * signals go before the rest become one summary. The person says whether they are at home, sends a
 * test signal, and reads the record of every decision about signals to them.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const props = defineProps({
    settings: Object, record: Array, presence: String, channels: Array, digest_channels: Array, max_digests: Number, timezone: String,
    join: Object, // Lane notifier-join
});
const { t } = useI18n();
const localeFmt = useLocaleFormat();
const form = ref(copy(props.settings));
const record = ref(props.record || []);
const presence = ref(props.presence || 'unknown');
const busy = ref(false), error = ref(''), notice = ref('');

const CHANNEL_KEYS = {
    screen: 'c_personal.ntf_channel_screen', speech: 'c_personal.ntf_channel_speech', push: 'c_personal.ntf_channel_push',
    digest: 'c_personal.ntf_channel_digest', summary: 'c_personal.ntf_channel_summary', none: 'c_personal.ntf_channel_none',
};
const DECISION_KEYS = {
    sent: 'c_personal.ntf_decision_sent', held: 'c_personal.ntf_decision_held',
    collapsed: 'c_personal.ntf_decision_collapsed', dropped: 'c_personal.ntf_decision_dropped',
};
const REASON_KEYS = {
    sent: 'c_personal.ntf_reason_sent', takes_screen: 'c_personal.ntf_reason_takes_screen', released: 'c_personal.ntf_reason_released',
    summary: 'c_personal.ntf_reason_summary', digest: 'c_personal.ntf_reason_digest', quiet_hours: 'c_personal.ntf_reason_quiet_hours',
    room_quiet_hours: 'c_personal.ntf_reason_room_quiet_hours', dictation: 'c_personal.ntf_reason_dictation', call: 'c_personal.ntf_reason_call',
    flood: 'c_personal.ntf_reason_flood', flood_summary: 'c_personal.ntf_reason_flood_summary', waits_for_digest: 'c_personal.ntf_reason_waits_for_digest',
    no_channel: 'c_personal.ntf_reason_no_channel', no_screen: 'c_personal.ntf_reason_no_screen', no_phone: 'c_personal.ntf_reason_no_phone',
};
const PRIORITY_KEYS = { 1: 'c_personal.ntf_p1', 2: 'c_personal.ntf_p2', 3: 'c_personal.ntf_p3' };
const PRESENCE_KEYS = { home: 'c_personal.ntf_presence_home', away: 'c_personal.ntf_presence_away', unknown: 'c_personal.ntf_presence_unknown' };

function copy(s) {
    const v = s || {};
    return {
        ...v, digest_times: [...(v.digest_times || [])],
        p1_channels: [...(v.p1_channels || [])], p2_channels: [...(v.p2_channels || [])], p3_channels: [...(v.p3_channels || [])],
    };
}
function take(j) {
    form.value = copy(j.settings);
    record.value = j.record || [];
    presence.value = j.presence || 'unknown';
}
async function request(path, method, data) {
    const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function act(fn, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); if (done) notice.value = done; } catch (e) { error.value = e.message || t('c_personal.failed'); } finally { busy.value = false; }
}
const has = (p, c) => (form.value[`p${p}_channels`] || []).includes(c);
function toggle(p, c, on) {
    const list = form.value[`p${p}_channels`].filter(x => x !== c);
    if (on) list.push(c);
    form.value[`p${p}_channels`] = list;
}
const addTime = () => { if (form.value.digest_times.length < props.max_digests) form.value.digest_times.push('12:00'); };
const removeTime = i => form.value.digest_times.splice(i, 1);
const save = () => act(async () => take(await request('/settings/notifier', 'PUT', form.value)), t('c_personal.ntf_saved'));
const test = p => act(async () => take(await request('/settings/notifier/test', 'POST', { priority: p })), t('c_personal.ntf_test_sent'));
const mark = s => act(async () => take(await request('/settings/notifier/presence', 'POST', { state: s })), t('c_personal.ntf_presence_saved'));
const refresh = () => act(async () => take(await request('/settings/notifier/data', 'GET')));

// Lane notifier-join: timers and alarms in quiet hours, and presence read from Home Assistant.
REASON_KEYS.shown_by_source = 'c_personal.ntj_reason_shown_by_source';
REASON_KEYS.not_named = 'c_personal.ntj_reason_not_named';
const join = ref({ alarms_in_quiet: props.join?.alarms_in_quiet !== false, presence_entity: props.join?.presence_entity || '' });
function takeJoin(j) {
    join.value = { alarms_in_quiet: j.join?.alarms_in_quiet !== false, presence_entity: j.join?.presence_entity || '' };
    if (j.presence) presence.value = j.presence;
}
const saveJoin = () => act(async () => takeJoin(await request('/settings/notifier/join', 'PUT', join.value)), t('c_personal.ntj_saved'));
const automatic = () => act(async () => takeJoin(await request('/settings/notifier/presence/auto', 'POST')), t('c_personal.ntj_auto_done'));
function when(value) {
    if (!value) return '';
    const d = new Date(value);
    return Number.isNaN(d.getTime()) ? String(value) : localeFmt.dateTime(d);
}
</script>

<template>
    <SettingsShell current="notifier" :title="t('c_personal.ntf_title')">
        <template #intro>{{ t('c_personal.ntf_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="ntf-levels">
            <h2 id="ntf-levels">{{ t('c_personal.ntf_levels_title') }}</h2>
            <ul class="settings-list">
                <li><strong>{{ t('c_personal.ntf_p1') }}</strong> · {{ t('c_personal.ntf_p1_does') }}</li>
                <li><strong>{{ t('c_personal.ntf_p2') }}</strong> · {{ t('c_personal.ntf_p2_does') }}</li>
                <li><strong>{{ t('c_personal.ntf_p3') }}</strong> · {{ t('c_personal.ntf_p3_does') }}</li>
            </ul>
            <p class="muted">{{ t('c_personal.ntf_order') }}</p>
        </section>

        <form class="app-setting-card" aria-labelledby="ntf-choices" @submit.prevent="save">
            <h2 id="ntf-choices">{{ t('c_personal.ntf_channels_title') }}</h2>
            <p>{{ t('c_personal.ntf_channels_body') }}</p>
            <fieldset v-for="p in [1, 2]" :key="p" class="cluster">
                <legend>{{ t(PRIORITY_KEYS[p]) }}</legend>
                <CheckboxField v-for="c in channels" :key="c" :model-value="has(p, c)" @update:model-value="v => toggle(p, c, v)">{{ t(CHANNEL_KEYS[c]) }}</CheckboxField>
            </fieldset>
            <fieldset class="cluster">
                <legend>{{ t('c_personal.ntf_p3_channels') }}</legend>
                <CheckboxField v-for="c in digest_channels" :key="c" :model-value="has(3, c)" @update:model-value="v => toggle(3, c, v)">{{ t(CHANNEL_KEYS[c]) }}</CheckboxField>
            </fieldset>

            <h3>{{ t('c_personal.ntf_digest_title') }}</h3>
            <p>{{ t('c_personal.ntf_digest_body') }}</p>
            <div v-for="(time, i) in form.digest_times" :key="i" class="cluster">
                <Field :label="t('c_personal.ntf_digest_time', { n: i + 1 })">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.digest_times[i]" type="time" required></template>
                </Field>
                <Btn variant="secondary" :disabled="busy" @click="removeTime(i)">{{ t('c_personal.ntf_digest_remove') }}</Btn>
            </div>
            <p v-if="!form.digest_times.length" class="muted">{{ t('c_personal.ntf_digest_none') }}</p>
            <div class="cluster"><Btn variant="secondary" :disabled="busy || form.digest_times.length >= max_digests" @click="addTime">{{ t('c_personal.ntf_digest_add') }}</Btn></div>

            <h3>{{ t('c_personal.ntf_quiet_title') }}</h3>
            <p>{{ t('c_personal.ntf_quiet_body') }}</p>
            <CheckboxField v-model="form.quiet_on">{{ t('c_personal.ntf_quiet_on') }}</CheckboxField>
            <div class="cluster">
                <Field :label="t('c_personal.ntf_quiet_from')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.quiet_from" type="time" required :disabled="!form.quiet_on"></template>
                </Field>
                <Field :label="t('c_personal.ntf_quiet_until')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.quiet_until" type="time" required :disabled="!form.quiet_on"></template>
                </Field>
            </div>
            <p class="muted">{{ t('c_personal.ntf_zone', { zone: timezone }) }}</p>

            <h3>{{ t('c_personal.ntf_flood_title') }}</h3>
            <p>{{ t('c_personal.ntf_flood_body') }}</p>
            <div class="cluster">
                <Field :label="t('c_personal.ntf_flood_count')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model.number="form.flood_count" type="number" min="1" max="50" required></template>
                </Field>
                <Field :label="t('c_personal.ntf_flood_window')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model.number="form.flood_window_minutes" type="number" min="1" max="240" required></template>
                </Field>
            </div>
            <div class="cluster"><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.ntf_save') }}</Btn></div>
        </form>

        <section class="app-setting-card" aria-labelledby="ntf-home">
            <h2 id="ntf-home">{{ t('c_personal.ntf_presence_title') }}</h2>
            <p>{{ t('c_personal.ntf_presence_body') }}</p>
            <p role="status"><span class="settings-pill">{{ t(PRESENCE_KEYS[presence] || PRESENCE_KEYS.unknown) }}</span></p>
            <div class="cluster">
                <Btn variant="secondary" :disabled="busy" @click="mark('home')">{{ t('c_personal.ntf_presence_mark_home') }}</Btn>
                <Btn variant="secondary" :disabled="busy" @click="mark('away')">{{ t('c_personal.ntf_presence_mark_away') }}</Btn>
            </div>
        </section>

        <!-- Lane notifier-join -->
        <form class="app-setting-card" aria-labelledby="ntj-title" @submit.prevent="saveJoin">
            <h2 id="ntj-title">{{ t('c_personal.ntj_title') }}</h2>
            <CheckboxField v-model="join.alarms_in_quiet">{{ t('c_personal.ntj_alarms_in_quiet') }}</CheckboxField>
            <p class="muted">{{ t('c_personal.ntj_alarms_in_quiet_help') }}</p>
            <Field :label="t('c_personal.ntj_entity')">
                <template #control="{ id }"><input :id="id" class="field-input" v-model="join.presence_entity" type="text" autocomplete="off" spellcheck="false" :placeholder="t('c_personal.ntj_entity_example')"></template>
            </Field>
            <p class="muted">{{ t('c_personal.ntj_entity_help') }}</p>
            <div class="cluster">
                <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.ntj_save') }}</Btn>
                <Btn variant="secondary" :disabled="busy" @click="automatic">{{ t('c_personal.ntj_auto') }}</Btn>
            </div>
        </form>

        <section class="app-setting-card" aria-labelledby="ntf-test">
            <h2 id="ntf-test">{{ t('c_personal.ntf_test_title') }}</h2>
            <p>{{ t('c_personal.ntf_test_body') }}</p>
            <div class="cluster">
                <Btn v-for="p in [1, 2, 3]" :key="p" variant="secondary" :disabled="busy" @click="test(p)">{{ t('c_personal.ntf_test_send', { level: t(PRIORITY_KEYS[p]) }) }}</Btn>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="ntf-record">
            <h2 id="ntf-record">{{ t('c_personal.ntf_record_title') }}</h2>
            <p>{{ t('c_personal.ntf_record_body') }}</p>
            <div class="cluster"><Btn variant="secondary" :disabled="busy" @click="refresh">{{ t('c_personal.ntf_record_refresh') }}</Btn></div>
            <p v-if="!record.length" class="muted">{{ t('c_personal.ntf_record_none') }}</p>
            <ul class="settings-list">
                <li v-for="r in record" :key="r.id">
                    <strong>{{ r.title }}</strong>
                    <span class="settings-pill">{{ t(PRIORITY_KEYS[r.priority]) }}</span>
                    <span v-if="r.count > 1" class="settings-pill">{{ t('c_personal.ntf_record_count', { n: r.count }) }}</span>
                    <br>
                    <span>{{ t(CHANNEL_KEYS[r.channel] || CHANNEL_KEYS.none) }} · {{ t(DECISION_KEYS[r.decision] || DECISION_KEYS.dropped) }}<template v-if="r.reason && REASON_KEYS[r.reason]"> · {{ t(REASON_KEYS[r.reason]) }}</template></span>
                    <br>
                    <span class="muted">{{ t('c_personal.ntf_record_at', { when: when(r.at), source: r.source }) }}</span>
                    <span v-if="r.decision === 'held' && !r.closed_at && r.release_at" class="muted"> · {{ t('c_personal.ntf_record_until', { when: when(r.release_at) }) }}</span>
                </li>
            </ul>
        </section>
    </SettingsShell>
</template>
