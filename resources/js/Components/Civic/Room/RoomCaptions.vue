<script setup>
/**
 * Work row W-0935: live captions under the stage of a call or a civic room. Used by
 * Rooms/Institution.vue, Legislature/LiveCivicRoom.vue and Civic/PrivateRoom.vue, directly under
 * the stage of the room.
 *
 * Any person who may read the room turns captions on with one button. The words of each speaker
 * show under the stage, with the name of the speaker, a few seconds after they are spoken. The
 * captions are not kept unless the room records: then they are the lines of its transcript, and the
 * panel says so. The choice is kept on the device, so a person who needs captions gets them in the
 * next room with no new act.
 *
 * The device of each speaker sends its audio through the transcript panel of the same page
 * (TranscriptPanel.vue, lib/meetingTranscript.js): one sender for a room, for both uses.
 *
 * By voice: "turn on captions" and "turn off captions" press the same button (RoomVoice and
 * PersonalRoomVoice name the act, lib/roomActs.js captionStep decides).
 *
 * Every rule is on the server (App\Services\Transcripts\LiveCaptions). Large type on a TV. The one
 * control is a plain button, so a finger, the keys and a remote reach it.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf.js';
import { READ_EVERY_MS, captionChoice, captionMeans, captionsUrl, emptyView, readChoice, stageLines, takeCaptions, writeChoice } from '@/lib/liveCaptions.js';
import { ROOM_ACT, captionStep } from '@/lib/roomActs.js';
import { LIVE_PART } from '@/lib/liveRoomActs.js';
import { useSpoken } from '@/lib/spokenAct.js';
import Btn from '@/Components/Ui/Btn.vue';

const props = defineProps({
    kind: { type: String, required: true },
    id: { type: String, required: true },
    // Work row W-1119: the lines in the floating window or the window on top. The control bar beside them holds the switch.
    lines: { type: Boolean, default: false },
    // The window on top is read while the app itself is out of sight.
    always: { type: Boolean, default: false },
});
const { t } = useI18n();
const w = (key, values) => t('c_transcript.' + key, values);

const view = ref(emptyView());
const loaded = ref(false);
const on = ref(false);
const busy = ref(false);
const error = ref(null);
const now = ref(Date.now());
let timer = null;

const means = computed(() => captionMeans(view.value));
const shown = computed(() => stageLines(view.value, now.value));
const barred = computed(() => props.lines || captionChoice.bars > 0);
const visible = () => props.always || typeof document === 'undefined' || document.visibilityState === 'visible';

async function request(url, body = null) {
    const response = await csrfFetch(url, {
        method: body ? 'POST' : 'GET',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: body ? JSON.stringify(body) : undefined,
    }, t);
    const json = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(json.error || json.message || w('live_error'));
    return json;
}

async function read() {
    try {
        view.value = takeCaptions(view.value, await request(captionsUrl(props.kind, props.id, view.value)));
        loaded.value = true;
        error.value = null;
        // The wish ended on the box (a long sleep of the device): it is made again.
        if (on.value && means.value === 'wish' && !view.value.on) await request('/rooms/captions/on', { kind: props.kind, id: props.id });
    } catch (e) {
        error.value = e.message;
    }
    now.value = Date.now();
}

function start() {
    clearInterval(timer);
    timer = setInterval(() => { if (visible()) read(); else now.value = Date.now(); }, READ_EVERY_MS);
}

async function turn(next) {
    if (busy.value) return;
    busy.value = true;
    try {
        if (means.value === 'wish') await request('/rooms/captions/' + (next ? 'on' : 'off'), { kind: props.kind, id: props.id });
        on.value = next;
        writeChoice(next);
        error.value = null;
        clearInterval(timer);
        if (next) { await read(); start(); }
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}

// The spoken act of a civic room (ROOM_ACT) and of a private room (LIVE_PART, passed on by the call).
function spoken(act) {
    const next = captionStep(act, { on: on.value, can: loaded.value && means.value !== 'none' });
    if (next !== null) turn(next);
}
useSpoken(ROOM_ACT, spoken);
useSpoken(LIVE_PART, spoken);

// Work row W-1119: the switch of the control bar and this button are one switch.
watch(() => captionChoice.on, (next) => { if (next !== null && next !== on.value && loaded.value && means.value !== 'none') turn(next); });

onMounted(async () => {
    await read();
    // The choice of this person on this device: captions come on with no new act.
    if (readChoice() && means.value !== 'none') await turn(true);
});
onBeforeUnmount(() => {
    clearInterval(timer);
    // The wish ends on the box by itself a short time after the last read.
});
</script>

<template>
    <section v-if="loaded && (on || !barred || error)" class="room-captions" :aria-label="w('live_title')">
        <div v-if="!props.lines" class="room-captions__row">
            <Btn v-if="!barred" :variant="on ? 'secondary' : 'ghost'" size="sm" :pressed="on" :disabled="busy || means === 'none'" @click="turn(!on)">
                {{ on ? w('live_off') : w('live_on') }}
            </Btn>
            <span v-if="means === 'none' && !barred" class="room-captions__note">{{ view.notes[0] || w('live_sign_in') }}</span>
            <span v-else-if="on && means !== 'none'" class="room-captions__note" role="status">{{ view.kept ? w('live_kept') : w('live_not_kept') }}</span>
        </div>
        <p v-if="error" role="alert" class="room-captions__note">{{ error }}</p>
        <div v-if="on" class="room-captions__stage" role="log" aria-live="polite" :aria-label="w('live_title')" tabindex="0">
            <p v-if="!shown.length" class="room-captions__wait">{{ w('live_waiting') }}</p>
            <p v-for="line in shown" :key="line.id" class="room-captions__line">
                <strong>{{ line.speaker || w('unknown_speaker') }}</strong>
                <span dir="auto">{{ line.text }}</span>
            </p>
        </div>
    </section>
</template>

<style scoped>
.room-captions { display: grid; gap: .5rem; margin-block: .6rem; }
.room-captions__row { display: flex; flex-wrap: wrap; gap: .65rem; align-items: center; }
.room-captions__note { color: var(--gov-text-muted); margin: 0; }
.room-captions__stage { display: grid; gap: .3rem; align-content: end; min-height: 4.6rem; background: var(--cc-black); color: var(--cc-white); border-radius: .5rem; padding: .7rem 1rem; font-size: 1.3rem; line-height: 1.4; text-align: center; }
.room-captions__stage:focus-visible { outline: 3px solid var(--gov-focus); outline-offset: 2px; }
.room-captions__line, .room-captions__wait { margin: 0; overflow-wrap: anywhere; }
.room-captions__line strong { margin-inline-end: .5ch; }
.room-captions__wait { opacity: .8; font-size: 1rem; }
/* A TV is read from across a room: the captions are large with no act of the person. */
:global([data-screen="tv"] .room-captions__stage) { font-size: 2.2rem; min-height: 8rem; }
:global([data-device="car"] .room-captions__stage) { font-size: 1.6rem; }
@media (max-width: 600px) { .room-captions__stage { font-size: 1.1rem; } }
</style>
