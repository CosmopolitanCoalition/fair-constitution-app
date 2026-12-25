/**
 * Work row W-1119: the one sender of this person's words for the transcript and the live captions.
 *
 * It belongs to the call (lib/callSession.js), not to a page. The transcript panel of a room page
 * tells the call which record its room has (callSession setTranscript). From then on the sender
 * asks the box every few seconds whether the room wants the words, and sends the microphone of
 * this device while the microphone is on in the call. It goes on when the person opens another
 * page, and it starts again after a reload, because the call keeps the record of its room.
 *
 * The rules stay on the server (App\Services\Transcripts\MeetingTranscripts): this module sends
 * only while the box says send_audio. `sending` says what happens, so every place that shows the
 * call can say it to the person.
 */
import { computed, effectScope, ref, watch } from 'vue';
import { useCall } from '@/lib/callSession.js';
import { startCapture } from '@/lib/meetingTranscript.js';

/** The time between two questions to the box. */
export const ASK_EVERY_MS = 10000;

/** null | 'sending' | 'behind' (the box takes no audio now) | 'refused' (no microphone). */
export const sending = ref(null);

const keyOf = (record) => (record?.kind && record?.id ? record.kind + '|' + record.id : null);
const box = ref({ key: null, send: false, seconds: 8, at: 0 }); // the last answer of the box
let started = false;

/**
 * The panel of a room, or the question below, says what the box answered for a record. The answer for another room than
 * the room of the call is left out: a person may read the page of one room while the call is in another.
 */
export function takeSpeechState(record, state) {
    const own = keyOf(useCall().session.value?.transcript);
    if (own && own !== keyOf(record)) return;
    box.value = { key: keyOf(record), send: !!state?.send_audio, seconds: Number(state?.chunk_seconds) || 8, at: Date.now() };
}

/** Starts the sender. The shell calls it once; a second call changes nothing. */
export function startCallSpeech() {
    if (started || typeof window === 'undefined') return;
    started = true;
    effectScope(true).run(() => {
        const call = useCall();
        // A guest with no account sends no words: the box takes them from signed-in people only.
        const record = computed(() => (call.session.value && call.session.value.mode !== 'guest' ? call.session.value.transcript ?? null : null));
        const key = computed(() => keyOf(record.value));
        const micLive = computed(() => !!key.value && !!call.voice.micEnabled.value);
        const shouldSend = computed(() => micLive.value && box.value.key === key.value && box.value.send);
        const device = computed(() => call.voice.selectedDevices?.value?.mic || null);
        let capture = null;
        let turn = 0;

        async function restart() {
            const mine = ++turn;
            capture?.stop();
            capture = null;
            sending.value = null;
            if (!shouldSend.value) return;
            const next = await startCapture({
                kind: record.value.kind, id: record.value.id, seconds: box.value.seconds, deviceId: device.value,
                onState: (value) => { if (mine === turn) sending.value = value; },
            });
            // The microphone, the record or the call changed while the microphone opened.
            if (mine !== turn) { next.stop(); return; }
            capture = next;
        }

        async function ask() {
            const now = record.value;
            if (!now) return;
            try {
                const response = await fetch('/rooms/transcript/panel?kind=' + encodeURIComponent(now.kind) + '&id=' + encodeURIComponent(now.id), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (response.ok) takeSpeechState(now, await response.json());
                // The person may not read this record any more: nothing is sent.
                else if ([401, 403, 404, 419].includes(response.status)) takeSpeechState(now, null);
            } catch { /* the next question tries again */ }
        }

        watch(() => (shouldSend.value ? key.value : null), restart);
        watch(device, (now, before) => { if (now && before && now !== before && shouldSend.value) void restart(); });
        watch(key, (now) => { if (now && box.value.key !== now) void ask(); }, { immediate: true });
        // It runs in a hidden tab too: the person may be in another program. The panel of an open room page
        // asks the same question, so the sender does not ask twice.
        setInterval(() => { if (key.value && Date.now() - box.value.at >= ASK_EVERY_MS - 500) void ask(); }, ASK_EVERY_MS);
    });
}
