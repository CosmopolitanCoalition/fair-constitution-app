<script setup>
/**
 * The Notifier page of Settings (lane notifier, W-0736). One notifier sends every signal to a person.
 * The person sets quiet hours, digest times, the ways each priority reaches them and how many alike
 * signals go before the rest become one summary. The person says whether they are at home, sends a
 * test signal, and reads the record of every decision about signals to them.
 *
 * Lane R1b: the page in the Me pattern. Cards with a mark and a title, the kinds of alert as rows,
 * the ways as checkboxes, the record as rows with chips (icon and word), never colour alone.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import FrameCard from '@/Components/Frame/FrameCard.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { csrfFetch } from '@/lib/csrf';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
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
/* The decision as a chip: an icon, a word, and the tone. The word carries the meaning, not the colour. */
const DECISION_LOOK = { sent: ['check', 'ok'], held: ['clock', 'info'], collapsed: ['list-checks', 'info'], dropped: ['x', 'muted'] };
const REASON_KEYS = {
    sent: 'c_personal.ntf_reason_sent', takes_screen: 'c_personal.ntf_reason_takes_screen', released: 'c_personal.ntf_reason_released',
    summary: 'c_personal.ntf_reason_summary', digest: 'c_personal.ntf_reason_digest', quiet_hours: 'c_personal.ntf_reason_quiet_hours',
    room_quiet_hours: 'c_personal.ntf_reason_room_quiet_hours', dictation: 'c_personal.ntf_reason_dictation', call: 'c_personal.ntf_reason_call',
    flood: 'c_personal.ntf_reason_flood', flood_summary: 'c_personal.ntf_reason_flood_summary', waits_for_digest: 'c_personal.ntf_reason_waits_for_digest',
    no_channel: 'c_personal.ntf_reason_no_channel', no_screen: 'c_personal.ntf_reason_no_screen', no_phone: 'c_personal.ntf_reason_no_phone',
};
const PRIORITY_KEYS = { 1: 'c_personal.ntf_p1', 2: 'c_personal.ntf_p2', 3: 'c_personal.ntf_p3' };
const PRIORITY_ICONS = { 1: 'alert-triangle', 2: 'bell', 3: 'clock' };
const PRESENCE_KEYS = { home: 'c_personal.ntf_presence_home', away: 'c_personal.ntf_presence_away', unknown: 'c_personal.ntf_presence_unknown' };
const PRESENCE_ICONS = { home: 'home', away: 'log-out', unknown: 'info' };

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
    <MePage settings :title="t('c_personal.ntf_title')">
        <template #intro>{{ t('c_personal.ntf_intro') }}</template>

        <p v-if="notice" role="status" class="frame-chip frame-chip--ok"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error"><Icon name="alert-triangle" size="sm" /> {{ error }}</p>

        <FrameCard :title="t('c_personal.ntf_levels_title')" mark="bell" space="me">
            <ul class="frame-list">
                <li v-for="p in [1, 2, 3]" :key="p" class="frame-row">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon :name="PRIORITY_ICONS[p]" size="sm" /></span>
                    <span class="frame-row-main">
                        <span class="frame-row-t">{{ t(PRIORITY_KEYS[p]) }}</span>
                        <span class="frame-row-s">{{ t(`c_personal.ntf_p${p}_does`) }}</span>
                    </span>
                    <span class="frame-row-end">
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="test(p)">{{ t('c_personal.ntf_test_send', { level: t(PRIORITY_KEYS[p]) }) }}</Btn>
                    </span>
                </li>
            </ul>
            <p class="frame-row-s">{{ t('c_personal.ntf_order') }}</p>
            <p class="frame-row-s">{{ t('c_personal.ntf_test_body') }}</p>
        </FrameCard>

        <FrameCard :title="t('c_personal.ntf_channels_title')" mark="sliders" space="me">
            <p>{{ t('c_personal.ntf_channels_body') }}</p>
            <form class="me-form" @submit.prevent="save">
                <fieldset v-for="p in [1, 2]" :key="p" class="ntr-ways">
                    <legend><Icon :name="PRIORITY_ICONS[p]" size="sm" /> {{ t(PRIORITY_KEYS[p]) }}</legend>
                    <div class="me-seg">
                        <CheckboxField v-for="c in channels" :key="c" :model-value="has(p, c)" @update:model-value="v => toggle(p, c, v)">{{ t(CHANNEL_KEYS[c]) }}</CheckboxField>
                    </div>
                </fieldset>
                <fieldset class="ntr-ways">
                    <legend><Icon :name="PRIORITY_ICONS[3]" size="sm" /> {{ t('c_personal.ntf_p3_channels') }}</legend>
                    <div class="me-seg">
                        <CheckboxField v-for="c in digest_channels" :key="c" :model-value="has(3, c)" @update:model-value="v => toggle(3, c, v)">{{ t(CHANNEL_KEYS[c]) }}</CheckboxField>
                    </div>
                </fieldset>

                <h3>{{ t('c_personal.ntf_digest_title') }}</h3>
                <p>{{ t('c_personal.ntf_digest_body') }}</p>
                <p v-if="!form.digest_times.length" class="frame-row-s">{{ t('c_personal.ntf_digest_none') }}</p>
                <ul v-else class="frame-list">
                    <li v-for="(time, i) in form.digest_times" :key="i" class="frame-row">
                        <span class="frame-row-main">
                            <Field :label="t('c_personal.ntf_digest_time', { n: i + 1 })">
                                <template #control="{ id }"><input :id="id" class="field-input" v-model="form.digest_times[i]" type="time" required></template>
                            </Field>
                        </span>
                        <span class="frame-row-end"><Btn variant="ghost" size="sm" :disabled="busy" @click="removeTime(i)">{{ t('c_personal.ntf_digest_remove') }}</Btn></span>
                    </li>
                </ul>
                <div><Btn variant="secondary" size="sm" :disabled="busy || form.digest_times.length >= max_digests" @click="addTime"><Icon name="plus" size="sm" />{{ t('c_personal.ntf_digest_add') }}</Btn></div>

                <h3>{{ t('c_personal.ntf_quiet_title') }}</h3>
                <p>{{ t('c_personal.ntf_quiet_body') }}</p>
                <CheckboxField v-model="form.quiet_on">{{ t('c_personal.ntf_quiet_on') }}</CheckboxField>
                <div class="me-form-pair">
                    <Field :label="t('c_personal.ntf_quiet_from')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.quiet_from" type="time" required :disabled="!form.quiet_on"></template>
                    </Field>
                    <Field :label="t('c_personal.ntf_quiet_until')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="form.quiet_until" type="time" required :disabled="!form.quiet_on"></template>
                    </Field>
                </div>
                <p class="frame-row-s">{{ t('c_personal.ntf_zone', { zone: timezone }) }}</p>

                <h3>{{ t('c_personal.ntf_flood_title') }}</h3>
                <p>{{ t('c_personal.ntf_flood_body') }}</p>
                <div class="me-form-pair">
                    <Field :label="t('c_personal.ntf_flood_count')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model.number="form.flood_count" type="number" min="1" max="50" required></template>
                    </Field>
                    <Field :label="t('c_personal.ntf_flood_window')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model.number="form.flood_window_minutes" type="number" min="1" max="240" required></template>
                    </Field>
                </div>
                <div><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.ntf_save') }}</Btn></div>
            </form>
        </FrameCard>

        <div class="frame-grid">
            <FrameCard :title="t('c_personal.ntf_presence_title')" mark="home" space="me">
                <p>{{ t('c_personal.ntf_presence_body') }}</p>
                <p role="status"><span class="frame-chip" :class="presence === 'home' ? 'frame-chip--ok' : 'frame-chip--muted'"><Icon :name="PRESENCE_ICONS[presence] || PRESENCE_ICONS.unknown" size="sm" />{{ t(PRESENCE_KEYS[presence] || PRESENCE_KEYS.unknown) }}</span></p>
                <div class="frame-card-foot">
                    <Btn variant="secondary" size="sm" :disabled="busy" :pressed="presence === 'home'" @click="mark('home')">{{ t('c_personal.ntf_presence_mark_home') }}</Btn>
                    <Btn variant="secondary" size="sm" :disabled="busy" :pressed="presence === 'away'" @click="mark('away')">{{ t('c_personal.ntf_presence_mark_away') }}</Btn>
                </div>
            </FrameCard>

            <!-- Lane notifier-join -->
            <FrameCard :title="t('c_personal.ntj_title')" mark="clock" space="me">
                <form class="me-form" @submit.prevent="saveJoin">
                    <CheckboxField v-model="join.alarms_in_quiet">{{ t('c_personal.ntj_alarms_in_quiet') }}</CheckboxField>
                    <p class="frame-row-s">{{ t('c_personal.ntj_alarms_in_quiet_help') }}</p>
                    <Field :label="t('c_personal.ntj_entity')" :hint="t('c_personal.ntj_entity_help')">
                        <template #control="{ id }"><input :id="id" class="field-input" v-model="join.presence_entity" type="text" autocomplete="off" spellcheck="false"></template>
                    </Field>
                    <div class="frame-card-foot">
                        <Btn type="submit" variant="primary" size="sm" :disabled="busy">{{ t('c_personal.ntj_save') }}</Btn>
                        <Btn variant="secondary" size="sm" :disabled="busy" @click="automatic">{{ t('c_personal.ntj_auto') }}</Btn>
                    </div>
                </form>
            </FrameCard>
        </div>

        <FrameCard :title="t('c_personal.ntf_record_title')" mark="list-checks" space="me">
            <p>{{ t('c_personal.ntf_record_body') }}</p>
            <EmptyState v-if="!record.length" icon="bell" :title="t('c_personal.ntf_record_none')" :body="t('c_me.ntr_record_none_body')">
                <Btn variant="ghost" size="sm" :disabled="busy" @click="test(2)">{{ t('c_personal.ntf_test_send', { level: t(PRIORITY_KEYS[2]) }) }}</Btn>
            </EmptyState>
            <ul v-else class="frame-list">
                <li v-for="r in record" :key="r.id" class="frame-row">
                    <span class="frame-row-main">
                        <!-- Work row W-0963: a signal that names a page of this node opens it on a tap (the training of a new office). -->
                        <Link v-if="r.open" :href="r.open" class="frame-row-t" data-notice-open>{{ r.title }}</Link>
                        <span v-else class="frame-row-t">{{ r.title }}</span>
                        <span class="frame-row-s">{{ t(CHANNEL_KEYS[r.channel] || CHANNEL_KEYS.none) }}<template v-if="r.reason && REASON_KEYS[r.reason]"> · {{ t(REASON_KEYS[r.reason]) }}</template></span>
                        <span class="frame-row-s">{{ when(r.at) }}<template v-if="r.decision === 'held' && !r.closed_at && r.release_at"> · {{ t('c_personal.ntf_record_until', { when: when(r.release_at) }) }}</template></span>
                    </span>
                    <span class="frame-row-end">
                        <span class="frame-chip"><Icon :name="PRIORITY_ICONS[r.priority] || 'bell'" size="sm" />{{ t(PRIORITY_KEYS[r.priority] || PRIORITY_KEYS[2]) }}</span>
                        <span class="frame-chip" :class="'frame-chip--' + (DECISION_LOOK[r.decision] || DECISION_LOOK.dropped)[1]"><Icon :name="(DECISION_LOOK[r.decision] || DECISION_LOOK.dropped)[0]" size="sm" />{{ t(DECISION_KEYS[r.decision] || DECISION_KEYS.dropped) }}</span>
                        <span v-if="r.count > 1" class="frame-chip frame-chip--muted"><Icon name="list-checks" size="sm" />{{ t('c_personal.ntf_record_count', { n: r.count }) }}</span>
                    </span>
                </li>
            </ul>
            <div class="frame-card-foot"><Btn variant="secondary" size="sm" :disabled="busy" @click="refresh"><Icon name="refresh-cw" size="sm" />{{ t('c_personal.ntf_record_refresh') }}</Btn></div>
        </FrameCard>
    </MePage>
</template>

<style scoped>
.ntr-ways { border: 0; margin: 0; padding: 0; display: grid; gap: var(--space-2); }
.ntr-ways legend { display: inline-flex; align-items: center; gap: var(--space-2); font-weight: 600; margin-block-end: var(--space-2); }
</style>
