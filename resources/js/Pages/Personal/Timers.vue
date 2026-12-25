<script setup>
/**
 * Lane timers (W-0623). The timers and alarms of the signed-in person.
 * Start a timer or set an alarm, see the time left, pause, add time, cancel, and choose whether
 * the shared screen of the household shows a timer to the room. The ring choices are here too.
 * The time left counts from the node's end time (lib/timerClock.js). The ring itself is made by
 * the strip on every page (Components/Timers/TimerStrip.vue), so it rings here as well.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { clockOffset, formatLeft, isRinging, secondsLeft } from '@/lib/timerClock.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
const lf = useLocaleFormat(); // dates and numbers in the app language

const props = defineProps({
    server_now: String, mine: Array, room: Array, settings: Object, shared_display: Boolean, limits: Object,
});
const { t } = useI18n();
const mine = ref(props.mine || []), room = ref(props.room || []);
const offset = ref(clockOffset(props.server_now, Date.now(), Date.now())), now = ref(Date.now());
const settings = ref({ ...(props.settings || {}) });
const busy = ref(false), error = ref(''), notice = ref('');
const form = ref({ minutes: 10, seconds: 0, name: '', show_room: false });
const alarm = ref({ time: '07:00', name: '', show_room: false });
const QUICK = [1, 5, 10, 15, 30];
let tickTimer = null;

function lengthWords(seconds) {
    const h = Math.floor(seconds / 3600), m = Math.floor((seconds % 3600) / 60), s = seconds % 60;
    const parts = [];
    if (h) parts.push(t('c_personal.tmr_len_h', { n: h }));
    if (m) parts.push(t('c_personal.tmr_len_min', { n: m }));
    if (s || !parts.length) parts.push(t('c_personal.tmr_len_s', { n: s }));
    return parts.join(' ');
}
const label = x => x.name || (x.kind === 'alarm' ? t('c_personal.tmr_alarm') : t('c_personal.tmr_timer_of', { length: lengthWords(x.duration_seconds || 0) }));
const statusWords = x => (isRinging(x, now.value, offset.value) ? t('c_personal.tmr_ringing') : t(`c_personal.tmr_status_${x.status}`));
const endsAtWords = x => (x.ends_at ? lf.time(Date.parse(x.ends_at), { hour: 'numeric', minute: '2-digit' }) : '');
const empty = computed(() => mine.value.length === 0);

function take(j) {
    if (!j) return;
    if (j.server_now) offset.value = clockOffset(j.server_now, Date.now(), Date.now());
    if (j.mine) mine.value = j.mine;
    if (j.room) room.value = j.room;
    if (j.settings) settings.value = { ...j.settings };
}

async function send(url, body, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(url, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        const j = await r.json().catch(() => ({}));
        take(j);
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        if (done) notice.value = done;
        // The strip on this page reads the node again, so every part of the screen agrees.
        window.dispatchEvent(new CustomEvent('cga:timers-changed'));
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}

const startTimer = (minutes = null) => {
    const seconds = minutes !== null ? minutes * 60 : (Number(form.value.minutes) || 0) * 60 + (Number(form.value.seconds) || 0);
    return send('/workspace/timers', { kind: 'timer', seconds, name: form.value.name, show_room: form.value.show_room }, t('c_personal.tmr_started'));
};

/* The next time the clock on this screen shows the chosen hour and minute. The node checks it again. */
function nextAt(hhmm) {
    const [h, m] = String(hhmm || '').split(':').map(Number);
    if (!Number.isFinite(h) || !Number.isFinite(m)) return null;
    const at = new Date(); at.setHours(h, m, 0, 0);
    if (at.getTime() <= Date.now()) at.setDate(at.getDate() + 1);
    return at.toISOString();
}
const setAlarm = () => send('/workspace/timers', { kind: 'alarm', at: nextAt(alarm.value.time), name: alarm.value.name, show_room: alarm.value.show_room }, t('c_personal.tmr_alarm_set'));
const act = (x, body) => send(`/workspace/timers/${x.id}`, body);
const saveSettings = () => send('/workspace/timers/settings', settings.value, t('c_personal.tmr_saved'));

const onTimers = e => take(e.detail);
onMounted(() => {
    tickTimer = setInterval(() => { now.value = Date.now(); }, 1000);
    window.addEventListener('cga:timers', onTimers);
});
onBeforeUnmount(() => { clearInterval(tickTimer); window.removeEventListener('cga:timers', onTimers); });
</script>

<template>
    <MePage :title="t('c_personal.tmr_title')">
        <template #intro>{{ t('c_personal.tmr_intro') }}</template>
        <p v-if="notice" role="status" class="frame-chip frame-chip--ok tmr-note"><Icon name="check" size="sm" />{{ notice }}</p>
        <p v-if="error" role="alert" class="frame-chip frame-chip--warn tmr-note"><Icon name="alert-triangle" size="sm" />{{ error }}</p>

        <section class="frame-card" aria-labelledby="tmr-mine">
            <div class="frame-card-head"><h2 id="tmr-mine">{{ t('c_personal.tmr_mine') }}</h2></div>
            <EmptyState v-if="empty" icon="clock" :title="t('c_personal.tmr_none')" :body="t('c_me.tmr_none_body')" />
            <ul v-else class="settings-list tmr-list">
                <li v-for="x in mine" :key="x.id" class="tmr-row">
                    <div>
                        <strong>{{ label(x) }}</strong>
                        <span class="frame-chip" :class="isRinging(x, now, offset) ? 'frame-chip--warn' : x.status === 'paused' ? 'frame-chip--muted' : 'frame-chip--info'"><Icon :name="isRinging(x, now, offset) ? 'bell' : x.status === 'paused' ? 'minus' : 'clock'" size="sm" />{{ statusWords(x) }}</span>
                        <span v-if="x.kind === 'alarm' && x.ends_at" class="muted"> · {{ t('c_personal.tmr_rings_at', { time: endsAtWords(x) }) }}</span>
                    </div>
                    <div class="tmr-left" aria-live="off">{{ formatLeft(secondsLeft(x, now, offset)) }}</div>
                    <div class="cluster">
                        <Btn v-if="x.status === 'running' && x.kind === 'timer'" variant="secondary" :disabled="busy" @click="act(x, { act: 'pause' })">{{ t('c_personal.tmr_pause') }}</Btn>
                        <Btn v-if="x.status === 'paused'" variant="primary" :disabled="busy" @click="act(x, { act: 'resume' })">{{ t('c_personal.tmr_resume') }}</Btn>
                        <Btn v-if="x.kind === 'timer'" variant="ghost" :disabled="busy" @click="act(x, { act: 'add', seconds: 60 })">{{ t('c_personal.tmr_add_minute') }}</Btn>
                        <Btn v-if="x.kind === 'timer'" variant="ghost" :disabled="busy" @click="act(x, { act: 'add', seconds: 300 })">{{ t('c_personal.tmr_add_five') }}</Btn>
                        <Btn :variant="isRinging(x, now, offset) ? 'primary' : 'danger'" :disabled="busy" @click="act(x, { act: 'cancel' })">{{ isRinging(x, now, offset) ? t('c_personal.tmr_stop') : t('c_personal.tmr_cancel') }}</Btn>
                        <CheckboxField :model-value="x.show_room" :disabled="busy" @update:model-value="v => act(x, { act: 'room', show: v })">{{ t('c_personal.tmr_show_room') }}</CheckboxField>
                    </div>
                </li>
            </ul>
        </section>

        <section v-if="shared_display" class="frame-card" aria-labelledby="tmr-room">
            <div class="frame-card-head"><h2 id="tmr-room">{{ t('c_personal.tmr_room') }}</h2></div>
            <p v-if="!room.length" class="muted">{{ t('c_personal.tmr_room_none') }}</p>
            <ul v-else class="settings-list tmr-list">
                <li v-for="x in room" :key="x.id" class="tmr-row">
                    <div><strong>{{ label(x) }}</strong> <span class="muted">· {{ t('c_personal.tmr_of_person', { name: x.owner }) }} · {{ statusWords(x) }}</span></div>
                    <div class="tmr-left">{{ formatLeft(secondsLeft(x, now, offset)) }}</div>
                </li>
            </ul>
        </section>

        <section class="frame-card" aria-labelledby="tmr-new">
            <div class="frame-card-head"><h2 id="tmr-new">{{ t('c_personal.tmr_new') }}</h2></div>
            <div class="cluster">
                <Btn v-for="q in QUICK" :key="q" variant="secondary" :disabled="busy" @click="startTimer(q)">{{ t('c_personal.tmr_quick', { n: q }) }}</Btn>
            </div>
            <div class="cluster tmr-form">
                <Field :label="t('c_personal.tmr_minutes')">
                    <template #control="{ id }"><input :id="id" v-model.number="form.minutes" class="field-input" type="number" min="0" max="1440" inputmode="numeric" /></template>
                </Field>
                <Field :label="t('c_personal.tmr_seconds')">
                    <template #control="{ id }"><input :id="id" v-model.number="form.seconds" class="field-input" type="number" min="0" max="59" inputmode="numeric" /></template>
                </Field>
                <Field :label="t('c_personal.tmr_name')" :hint="t('c_personal.tmr_name_hint')">
                    <template #control="{ id, describedBy }"><input :id="id" v-model="form.name" class="field-input" type="text" maxlength="80" :aria-describedby="describedBy" /></template>
                </Field>
            </div>
            <CheckboxField v-model="form.show_room">{{ t('c_personal.tmr_show_room') }}</CheckboxField>
            <Btn variant="primary" :disabled="busy" @click="startTimer()">{{ t('c_personal.tmr_start') }}</Btn>
        </section>

        <section class="frame-card" aria-labelledby="tmr-alarm">
            <div class="frame-card-head"><h2 id="tmr-alarm">{{ t('c_personal.tmr_new_alarm') }}</h2></div>
            <div class="cluster tmr-form">
                <Field :label="t('c_personal.tmr_time')">
                    <template #control="{ id }"><input :id="id" v-model="alarm.time" class="field-input" type="time" /></template>
                </Field>
                <Field :label="t('c_personal.tmr_name')">
                    <template #control="{ id }"><input :id="id" v-model="alarm.name" class="field-input" type="text" maxlength="80" /></template>
                </Field>
            </div>
            <CheckboxField v-model="alarm.show_room">{{ t('c_personal.tmr_show_room') }}</CheckboxField>
            <Btn variant="primary" :disabled="busy" @click="setAlarm">{{ t('c_personal.tmr_set_alarm') }}</Btn>
        </section>

        <section class="frame-card" aria-labelledby="tmr-say">
            <div class="frame-card-head"><h2 id="tmr-say">{{ t('c_personal.tmr_say_title') }}</h2></div>
            <p>{{ t('c_personal.tmr_say_body') }}</p>
        </section>

        <section class="frame-card" aria-labelledby="tmr-settings">
            <div class="frame-card-head"><h2 id="tmr-settings">{{ t('c_personal.tmr_settings') }}</h2></div>
            <div class="cluster tmr-form">
                <Field :label="t('c_personal.tmr_repeat')" :hint="t('c_personal.tmr_repeat_hint', { min: limits?.repeat_min ?? 10, max: limits?.repeat_max ?? 300, count: limits?.repeat_max ?? 300 })">
                    <template #control="{ id, describedBy }"><input :id="id" v-model.number="settings.repeat_seconds" class="field-input" type="number" :min="limits?.repeat_min ?? 10" :max="limits?.repeat_max ?? 300" :aria-describedby="describedBy" /></template>
                </Field>
                <Field :label="t('c_personal.tmr_limit')" :hint="t('c_personal.tmr_limit_hint', { min: limits?.limit_min ?? 1, max: limits?.limit_max ?? 60 })">
                    <template #control="{ id, describedBy }"><input :id="id" v-model.number="settings.ring_limit" class="field-input" type="number" :min="limits?.limit_min ?? 1" :max="limits?.limit_max ?? 60" :aria-describedby="describedBy" /></template>
                </Field>
            </div>
            <CheckboxField v-model="settings.push">{{ t('c_personal.tmr_push') }}</CheckboxField>
            <p class="muted">{{ t('c_personal.tmr_push_hint') }}</p>
            <Btn variant="primary" :disabled="busy" @click="saveSettings">{{ t('c_personal.tmr_save') }}</Btn>
        </section>
    </MePage>
</template>

<style scoped>
.tmr-row { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: var(--space-2) var(--space-4); align-items: center; padding-block: var(--space-3); }
.tmr-row > .cluster { grid-column: 1 / -1; }
.tmr-left { font-variant-numeric: tabular-nums; font-size: var(--text-3xl); font-weight: 700; }
.tmr-note { justify-self: start; }
.tmr-row { border-block-start: 1px solid var(--gov-border); }
.tmr-row:first-child { border-block-start: 0; }
.tmr-row strong { margin-inline-end: var(--space-2); }
.tmr-row > .cluster { gap: var(--space-2); }
.tmr-form { align-items: flex-end; }
</style>
