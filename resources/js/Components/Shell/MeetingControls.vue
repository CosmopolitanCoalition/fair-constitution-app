<script setup>
/**
 * Work row W-1119, lane 2: the one set of meeting controls. The same part stands in the room (LiveRoom.vue), in the
 * floating window (DockWindow.vue), in a conversation (ConversationCall.vue), in the window on top of other programs
 * (TopWindow.vue) and on the page of a call guest.
 *
 *   The signs      what runs now and who turned it on. Every person in the call sees them, also before joining.
 *   The switches   one for each part this person may change. A part this person may not change says why.
 *
 * The box holds the state and every rule (App\Services\Rooms\MeetingState, read by lib/meetingState.js). Three acts ask
 * first: the end of a transcript of a public body asks for a written reason, a broadcast asks where it goes, and a
 * recording says who may watch it and that everyone is told. The streams of other tools have a panel of their own
 * (StreamsInPanel.vue), and the host sees at once that one waits at the door.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import StreamsInPanel from '@/Components/Shell/StreamsInPanel.vue';
import RoomCaptions from '@/Components/Civic/Room/RoomCaptions.vue';
import { personLabel } from '@/Components/Civic/Room/roomPresentation.js';
import { callPeople, inCallOf, startCallBroadcast } from '@/lib/callBroadcast.js';
import { recording, startCallRecording, startRecording } from '@/lib/callRecording.js';
import { useCall } from '@/lib/callSession.js';
import { captionChoice, readChoice, writeChoice } from '@/lib/liveCaptions.js';
import { endMeetingBroadcast, endMeetingRecording, holdBar, meetingAsk, readMeeting, turnMeeting, useMeeting } from '@/lib/meetingState.js';
import { actOnStream } from '@/lib/streamsIn.js';
import { broadcast, listBroadcasts, startBroadcast } from '@/lib/roomBroadcast.js';

const props = defineProps({
    room: { type: String, required: true },
    /** The place of a public room, null for every other room. */
    jurisdictionId: { type: String, default: null },
    /** A call guest sees every sign and gets no switch. */
    guest: { type: Boolean, default: false },
    title: { type: String, default: '' },
    /** Small windows: no reason beside a part the person may not change. */
    compact: { type: Boolean, default: false },
    /** Only the marks of what is on, for the one-line pill. */
    marks: { type: Boolean, default: false },
    /** The bar shows the caption lines too, where the page has no stage for them. */
    lines: { type: Boolean, default: false },
    always: { type: Boolean, default: false },
    /** The bar of a room page. The panels of that page then show no second switch. */
    page: { type: Boolean, default: false },
    /** The broadcast panel of the page holds the choice of the places. */
    panel: { type: Boolean, default: false },
});
const emit = defineEmits(['broadcast']);
const { t } = useI18n();
const call = useCall();
const { items, source } = useMeeting(() => ({ room: props.room, jurisdictionId: props.jurisdictionId, guest: props.guest }));

const ICONS = { transcript: 'file-text', speakers: 'users', recording: 'record', captions: 'captions', broadcast: 'radio', streams: 'cast' };
const label = (key) => ({ transcript: t('c_dock.mt_transcript'), speakers: t('c_dock.mt_speakers'), recording: t('c_dock.mt_recording'), captions: t('c_dock.mt_captions'), broadcast: t('c_dock.mt_broadcast'), streams: t('c_dock.mt_streams') }[key] ?? key);
function sign(item) {
    if (item.key === 'transcript') return item.by_rule ? t('c_dock.mt_transcript_rule') : item.by ? t('c_dock.mt_transcript_by', { name: item.by }) : t('c_dock.mt_transcript_on');
    if (item.key === 'speakers') return (item.by ? t('c_dock.mt_speakers_by', { name: item.by }) : t('c_dock.mt_speakers_on')) + (item.waits ? ' ' + t('c_dock.mt_speakers_waits') : '');
    if (item.key === 'recording') return (item.by ? t('c_dock.mt_recording_by', { name: item.by }) : t('c_dock.mt_recording_on')) + (item.waits ? ' ' + t('c_dock.mt_recording_waits') : '');
    if (item.key === 'captions') return t('c_dock.mt_captions_on');
    if (item.key === 'streams') return item.by ? t('c_dock.mt_streams_in', { name: item.by }) : t('c_dock.mt_streams_on');
    return item.by ? t('c_dock.mt_broadcast_by', { name: item.by }) : t('c_dock.mt_broadcast_on');
}
// The call server tells every person in the call that it is recorded, also a person of another box, where this box holds no state of the room.
const told = computed(() => (call.isFor(props.room) && call.voice.roomFacts?.value?.recording === true && !items.value.some((x) => x.key === 'recording') ? [{ key: 'recording', on: true, by: null }] : []));
const running = computed(() => [...told.value, ...items.value.filter((x) => x.on)]);
const captions = computed(() => items.value.find((x) => x.key === 'captions') ?? null);
// The choice of captions belongs to the device, so the switch follows it at once.
const isOn = (item) => (item.key === 'captions' ? (captionChoice.on ?? item.mine) && (item.can_on || item.can_off) : item.on);
const may = (item) => !props.guest && (item.can_on || item.can_off);
const locked = computed(() => (props.guest || props.compact ? [] : items.value.filter((x) => !may(x) && x.why)));
// While the names of the speakers are on: what this person can do, so the own name stands beside the own words.
const voice = computed(() => (props.guest || props.compact ? null : items.value.find((x) => x.key === 'speakers' && x.on)?.voice ?? null));
// The streams of other tools: a list with acts for each one, so no switch.
const streams = computed(() => (props.guest ? null : items.value.find((x) => x.key === 'streams') ?? null));
const atDoor = computed(() => (streams.value?.waiting ? streams.value.streams.filter((s) => s.state === 'waiting' && s.can_admit) : []));
const letIn = (s) => run(() => actOnStream(source.value, s.id, 'admit', how()));
const inCall = computed(() => inCallOf(props.room, call));
const joinFirst = (item) => ['broadcast', 'recording'].includes(item.key) && !item.on && !inCall.value;

/* ------------------------------------------------------------- on and off */
const open = ref(null); // null | 'transcript' (the reason) | 'recording' (what happens with it) | 'broadcast' (the places) | 'streams' (the streams of other tools) | 'end' (the broadcast of another person)
const reason = ref('');
const error = ref(null);
const busy = ref(false);
const box = ref(null);
const how = () => ({ fallback: t('c_dock.mt_failed'), t });

async function run(fn) {
    if (busy.value) return;
    busy.value = true;
    error.value = null;
    try { error.value = await fn(); } finally { busy.value = false; }
    if (!error.value && open.value !== 'streams') open.value = null;
}
async function show(form) {
    open.value = form;
    error.value = null;
    await nextTick();
    box.value?.querySelector('form textarea, form input, form button')?.focus();
}
function flip(item) {
    if (busy.value) return;
    if (item.key === 'captions') {
        const next = !isOn(item);
        writeChoice(next); // the lines follow at once; the box is told below
        void run(() => turnMeeting(source.value, 'captions', next, how()));
    } else if (item.key === 'broadcast') {
        if (item.on) item.others > 0 ? void show('end') : void run(() => endMeetingBroadcast(source.value, how()));
        else if (open.value === 'broadcast') open.value = null;
        else choose();
    } else if (item.key === 'recording') {
        if (item.on) void run(() => endMeetingRecording(source.value, how()));
        else open.value === 'recording' ? (open.value = null) : void show('recording');
    } else if (item.on && item.needs === 'reason') open.value === 'transcript' ? (open.value = null) : void show('transcript');
    else void run(() => turnMeeting(source.value, item.key, !item.on, how()));
}
const stopTranscript = () => run(async () => {
    const no = await turnMeeting(source.value, 'transcript', false, { reason: reason.value, ...how() });
    if (!no) reason.value = '';
    return no;
});
const endOthers = () => run(() => endMeetingBroadcast(source.value, how()));

/* ------------------------------------------------------------- a recording */
const tape = computed(() => items.value.find((x) => x.key === 'recording') ?? null);
const publishAtEnd = ref(true);
const recordNow = () => run(async () => {
    startCallRecording();
    const no = await startRecording({
        room: props.room, publish: publishAtEnd.value ? 'auto' : 'manual', screenWord: t('c_zq_connect.br_screen'), participants: callPeople(props.room), nameOf: (id, p) => personLabel(p) || id,
    });
    await readMeeting(props.room);
    return no ? recording.error || t('c_dock.' + recording.errorKey) : null;
});
// Why the own recording ended with no press. The next one clears it.
const tapeNote = computed(() => (recording.phase === 'idle' && recording.room === props.room ? recording.error || (recording.errorKey ? t('c_dock.' + recording.errorKey) : null) : null));

/* ------------------------------------------------------------- the places of a broadcast */
const places = reactive({ onNode: true, accounts: [], chosen: [], framing: 'landscape' });
async function choose() {
    if (props.panel) { emit('broadcast'); return; }
    await show('broadcast');
    try { places.accounts = (await listBroadcasts(props.room, props.jurisdictionId)).accounts ?? []; } catch { /* this box stays a choice */ }
}
const goLive = () => run(async () => {
    startCallBroadcast();
    await startBroadcast({
        room: props.room, jurisdictionId: props.jurisdictionId, title: props.title, accounts: places.chosen, onNode: places.onNode, framing: places.framing,
        screenWord: t('c_zq_connect.br_screen'), participants: callPeople(props.room), nameOf: (id, p) => personLabel(p) || id,
    });
    await readMeeting(props.room);
    return broadcast.error || (broadcast.errorKey ? t('c_zq_connect.' + broadcast.errorKey) : null);
});

// The caption lines of a small window. The call holds the record of its room.
const record = computed(() => (props.lines && !props.guest && call.isFor(props.room) ? call.session.value?.transcript ?? null : null));
const showLines = computed(() => !!record.value && !!captions.value && isOn(captions.value));

// A spoken word opened a form of this room. The bar of the room page takes it, else the bar of the window that shows.
watch(() => meetingAsk.at, () => {
    if (props.marks || props.guest || meetingAsk.room !== props.room || !meetingAsk.key) return;
    takeAsk();
});
function takeAsk() {
    const item = items.value.find((x) => x.key === meetingAsk.key);
    meetingAsk.room = null;
    if (!item || !may(item) || joinFirst(item)) return;
    if (item.key === 'streams') open.value = 'streams';
    else if (item.key === 'broadcast') item.on ? void show('end') : void choose();
    else if (item.key === 'recording') { if (!item.on) void show('recording'); } else if (item.on && item.needs === 'reason') void show('transcript');
}

let release = null;
onMounted(() => {
    if (props.marks) return;
    if (captionChoice.on === null) readChoice();
    if (props.page && !props.guest) { release = holdBar(props.room); captionChoice.bars += 1; }
    // The window opened because of the word: the form was asked for before this bar was there.
    if (meetingAsk.room === props.room && meetingAsk.key && !props.guest) takeAsk();
});
onBeforeUnmount(() => { if (release) { release(); captionChoice.bars -= 1; } });
</script>

<template>
    <span v-if="props.marks" class="meeting-marks">
        <Icon v-for="x in running" :key="x.key" :name="ICONS[x.key]" size="sm" :label="sign(x)" />
    </span>
    <section v-else-if="items.length || told.length" ref="box" class="meeting-bar" :class="{ 'meeting-bar--compact': props.compact }" :aria-label="t('c_dock.mt_region')">
        <!-- Every person in the call sees what runs. -->
        <ul class="meeting-bar__signs" aria-live="polite" :aria-label="t('c_dock.mt_signs')">
            <li v-for="x in running" :key="x.key" class="meeting-bar__sign"><Icon :name="ICONS[x.key]" size="sm" /><span>{{ sign(x) }}</span></li>
            <li v-if="!running.length" class="meeting-bar__note">{{ t('c_dock.mt_none') }}</li>
        </ul>
        <div v-if="!props.guest" class="meeting-bar__row">
            <template v-for="x in items" :key="x.key">
                <button v-if="x.key === 'streams' && may(x)" type="button" class="btn btn--sm btn--secondary meeting-bar__switch" :aria-expanded="open === 'streams' ? 'true' : 'false'"
                    @click="open = open === 'streams' ? null : 'streams'">
                    <Icon :name="ICONS.streams" size="sm" />{{ x.streams.length ? t('c_dock.mt_streams_count', { count: x.streams.length }) : t('c_dock.mt_streams_add') }}
                </button>
                <button v-else-if="may(x)" type="button" role="switch" class="btn btn--sm meeting-bar__switch" :class="isOn(x) ? 'btn--primary' : 'btn--secondary'"
                    :aria-checked="isOn(x) ? 'true' : 'false'" :disabled="busy || joinFirst(x)" @click="flip(x)">
                    <Icon :name="ICONS[x.key]" size="sm" />{{ label(x.key) }} <span aria-hidden="true">{{ isOn(x) ? t('c_dock.mt_on') : t('c_dock.mt_off') }}</span>
                </button>
            </template>
        </div>
        <p v-if="!props.guest && !props.compact && items.some((x) => may(x) && joinFirst(x))" class="meeting-bar__note">{{ t('c_dock.mt_join_first') }}</p>
        <p v-for="x in locked" :key="'why-' + x.key" class="meeting-bar__note">{{ t('c_dock.mt_why', { item: label(x.key), why: x.why }) }}</p>

        <!-- Nobody sees or hears a stream before the host lets it in. -->
        <div v-if="!props.guest" role="status" class="meeting-bar__door">
            <p v-for="s in atDoor" :key="s.id"><span>{{ t('c_dock.si_waits', { name: s.name }) }}</span>
                <button v-if="open !== 'streams'" type="button" class="btn btn--primary btn--sm" :disabled="busy" :aria-label="t('c_dock.si_admit_label', { name: s.name })" @click="letIn(s)">{{ t('c_dock.si_admit') }}</button></p>
        </div>

        <p v-if="voice" class="meeting-bar__note">{{ voice === 'on' ? t('c_dock.mt_voice_on') : voice === 'off' ? t('c_dock.mt_voice_off') : t('c_dock.mt_voice_none') }}
            <Link href="/settings/voice-print">{{ t('c_dock.mt_voice_page') }}</Link></p>

        <form v-if="open === 'transcript'" class="meeting-bar__form" @submit.prevent="stopTranscript" @keydown.esc.stop="open = null">
            <label>{{ t('c_dock.mt_reason') }}
                <textarea v-model="reason" class="field-input" rows="2" maxlength="2000" required></textarea>
            </label>
            <p class="meeting-bar__note">{{ t('c_dock.mt_reason_note') }}</p>
            <div class="meeting-bar__row">
                <button type="submit" class="btn btn--primary btn--sm" :disabled="busy || !reason.trim()">{{ t('c_dock.mt_reason_go') }}</button>
                <button type="button" class="btn btn--ghost btn--sm" @click="open = null">{{ t('c_dock.mt_cancel') }}</button>
            </div>
        </form>
        <form v-else-if="open === 'recording' && tape" class="meeting-bar__form" @submit.prevent="recordNow" @keydown.esc.stop="open = null">
            <p>{{ t('c_dock.mt_rec_told') }}</p>
            <template v-if="tape.audience === 'public'">
                <label class="meeting-bar__choice"><input v-model="publishAtEnd" type="checkbox" /> {{ t('c_dock.mt_rec_publish') }}</label>
                <p class="meeting-bar__note">{{ publishAtEnd ? t('c_dock.mt_rec_publish_note') : t('c_dock.mt_rec_hand_note') }}</p>
            </template>
            <p v-else class="meeting-bar__note">{{ t('c_dock.mt_rec_members') }}</p>
            <p class="meeting-bar__note">{{ t('c_dock.mt_rec_ends') }}</p>
            <p v-if="tape.hours !== null && tape.hours < 24" class="meeting-bar__note">{{ tape.hours < 1 ? t('c_dock.mt_rec_room_little') : t('c_dock.mt_rec_room', { count: tape.hours }) }}</p>
            <div class="meeting-bar__row">
                <button type="submit" class="btn btn--primary btn--sm" :disabled="busy || !inCall">{{ t('c_dock.mt_rec_go') }}</button>
                <button type="button" class="btn btn--ghost btn--sm" @click="open = null">{{ t('c_dock.mt_cancel') }}</button>
            </div>
        </form>
        <form v-else-if="open === 'end'" class="meeting-bar__form" @submit.prevent="endOthers" @keydown.esc.stop="open = null">
            <p>{{ t('c_dock.mt_end_others') }}</p>
            <div class="meeting-bar__row">
                <button type="submit" class="btn btn--danger btn--sm" :disabled="busy">{{ t('c_dock.mt_end_go') }}</button>
                <button type="button" class="btn btn--ghost btn--sm" @click="open = null">{{ t('c_dock.mt_cancel') }}</button>
            </div>
        </form>
        <form v-else-if="open === 'broadcast'" class="meeting-bar__form" @submit.prevent="goLive" @keydown.esc.stop="open = null">
            <fieldset class="meeting-bar__set">
                <legend>{{ t('c_rooms.broadcast.where') }}</legend>
                <label class="meeting-bar__choice"><input v-model="places.onNode" type="checkbox" /> {{ t('c_rooms.broadcast.on_node') }}</label>
                <label v-for="a in places.accounts" :key="a.key" class="meeting-bar__choice"><input v-model="places.chosen" type="checkbox" :value="a.key" /> {{ a.name }}</label>
                <p class="meeting-bar__note">{{ places.accounts.length ? t('c_rooms.broadcast.more_accounts') : t('c_rooms.broadcast.no_accounts') }}
                    <Link href="/connections/services">{{ t('c_rooms.broadcast.connect') }}</Link></p>
            </fieldset>
            <fieldset class="meeting-bar__set">
                <legend>{{ t('c_rooms.broadcast.shape') }}</legend>
                <label class="meeting-bar__choice"><input v-model="places.framing" type="radio" name="meeting-shape" value="landscape" /> {{ t('c_rooms.broadcast.landscape') }}</label>
                <label class="meeting-bar__choice"><input v-model="places.framing" type="radio" name="meeting-shape" value="portrait" /> {{ t('c_rooms.broadcast.portrait') }}</label>
            </fieldset>
            <div class="meeting-bar__row">
                <button type="submit" class="btn btn--primary btn--sm" :disabled="busy || !inCall || (!places.onNode && !places.chosen.length)">{{ t('c_rooms.broadcast.go') }}</button>
                <button type="button" class="btn btn--ghost btn--sm" @click="open = null">{{ t('c_dock.mt_cancel') }}</button>
            </div>
        </form>
        <StreamsInPanel v-else-if="open === 'streams' && streams" :item="streams" :source="source" @close="open = null" />
        <p v-if="error || tapeNote" class="meeting-bar__note" role="alert">{{ error || tapeNote }}</p>
        <p v-if="tape?.past" class="meeting-bar__note"><Link :href="tape.past">{{ t('c_dock.mt_rec_past') }}</Link></p>
        <RoomCaptions v-if="showLines" :key="record.kind + record.id" :kind="record.kind" :id="record.id" lines :always="props.always" />
    </section>
</template>

<style scoped>
.meeting-marks { display: inline-flex; gap: 0.25rem; color: var(--status-danger); }
.meeting-bar { display: grid; gap: 0.5rem; border: 1px solid var(--gov-border); border-radius: 0.5rem; padding: 0.65rem 0.75rem; min-inline-size: 0; }
.meeting-bar--compact { border: 0; border-block-start: 1px solid var(--gov-border); border-radius: 0; padding: 0.5rem 0 0; }
.meeting-bar__signs { list-style: none; margin: 0; padding: 0; display: grid; gap: 0.25rem; }
.meeting-bar__sign { display: flex; align-items: flex-start; gap: 0.4rem; font-weight: 600; overflow-wrap: anywhere; }
.meeting-bar__sign :deep(svg) { flex: none; margin-block-start: 0.2em; color: var(--status-danger); }
.meeting-bar__row { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; }
.meeting-bar__switch { min-block-size: 2.75rem; }
.meeting-bar__note { margin: 0; color: var(--gov-text-muted); font-size: 0.9rem; }
.meeting-bar__form { display: grid; gap: 0.5rem; border-block-start: 1px solid var(--gov-border); padding-block-start: 0.5rem; }
.meeting-bar__door { display: grid; gap: 0.5rem; }
.meeting-bar__door:empty { display: none; }
.meeting-bar__door p { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; margin: 0; font-weight: 600; overflow-wrap: anywhere; }
.meeting-bar__door .btn { min-block-size: 2.75rem; }
.meeting-bar__form p { margin: 0; }
.meeting-bar__set { border: 0; margin: 0; padding: 0; display: grid; gap: 0.15rem; }
.meeting-bar__choice { display: flex; align-items: center; gap: 0.5rem; min-block-size: 2.5rem; }
:global([data-screen="tv"] .meeting-bar) { font-size: 1.35rem; }
:global([data-screen="tv"] .meeting-bar .meeting-bar__note) { font-size: 1.15rem; }
</style>
