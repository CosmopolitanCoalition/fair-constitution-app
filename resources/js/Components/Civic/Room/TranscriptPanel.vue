<script setup>
/**
 * Work row W-0967: the transcript of a live room. Used by Rooms/Institution.vue,
 * Legislature/LiveCivicRoom.vue and Civic/PrivateRoom.vue.
 *
 * Every person in the room sees whether a transcript is kept. The presiding role or the owner of
 * the room turns it on and off and picks the means (built-in, or their own speech to text
 * account). Each person picks a caption language. The captions show the lines while people speak:
 * large type on a TV, every control a plain button or list, so a remote or a keyboard reaches it.
 *
 * While the transcript is on and this person's microphone is on in the call of this room, the
 * device sends its own microphone audio to the box in bounded pieces (lib/meetingTranscript.js).
 *
 * Every rule is on the server (App\Services\Transcripts\MeetingTranscripts). The panel shows only
 * what the server says.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf.js';
import { useCall } from '@/lib/callSession.js';
import { foldLines, startCapture } from '@/lib/meetingTranscript.js';
import Btn from '@/Components/Ui/Btn.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({
    kind: { type: String, required: true },
    id: { type: String, required: true },
    // The call room of this page (voice.roomId). The microphone is read only while this person's call is this room's call.
    callRoom: { type: String, default: null },
    signedIn: { type: Boolean, default: false },
});
const { t } = useI18n();
const w = (key, values) => t('c_transcript.' + key, values);
const call = useCall();
const lf = useLocaleFormat(); // dates in the app language

const state = ref(null);
const error = ref(null);
const busy = ref(false);
const lines = ref([]);
const note = ref(null);
const last = ref(0);
const showCaptions = ref(true);
const large = ref(false);
const settingsOpen = ref(false);
const means = ref('built_in');
const translate = ref(false);
const spoken = ref('auto');
const language = ref('auto');
const sending = ref(null);
let stateTimer = null;
let captionTimer = null;
let capture = null;

const query = computed(() => '?kind=' + encodeURIComponent(props.kind) + '&id=' + encodeURIComponent(props.id));
const on = computed(() => !!state.value?.on);
const micLive = computed(() => !!props.callRoom && call.isFor(props.callRoom) && !!call.voice.micEnabled.value);
const shouldSend = computed(() => !!state.value?.send_audio && micLive.value);
const visible = () => typeof document === 'undefined' || document.visibilityState === 'visible';

async function request(url, body = null, method = 'POST') {
    const response = await csrfFetch(url, {
        method,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: method === 'GET' ? undefined : JSON.stringify(body ?? {}),
    }, t);
    const json = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(json.error || json.message || w('error'));
    return json;
}

function take(next) {
    // Only the panel read carries the list of languages; an act answers the state alone.
    state.value = { ...next, languages: next.languages || state.value?.languages || [] };
    if (!settingsOpen.value) {
        means.value = next.means;
        translate.value = next.translate;
        spoken.value = next.spoken_language;
    }
    language.value = next.caption_language || 'auto';
}

async function loadState() {
    try {
        take(await request('/rooms/transcript/panel' + query.value, null, 'GET'));
        error.value = null;
    } catch (e) {
        error.value = e.message;
    }
}

async function loadCaptions() {
    if (!on.value || !state.value?.can_read || !showCaptions.value) return;
    try {
        const data = await request('/rooms/transcript/captions' + query.value + '&after=' + last.value + '&language=' + encodeURIComponent(language.value), null, 'GET');
        if (data.lines?.length) lines.value = foldLines(lines.value, data.lines);
        last.value = data.last ?? last.value;
        note.value = data.note || null;
    } catch { /* the next read tries again */ }
}

async function act(fn) {
    if (busy.value) return;
    busy.value = true;
    try {
        await fn();
        error.value = null;
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}

const turnOn = () => act(async () => {
    take(await request('/rooms/transcript/on', { kind: props.kind, id: props.id, means: means.value, translate: translate.value, language: spoken.value }));
    settingsOpen.value = false;
});
const turnOff = () => act(async () => { take(await request('/rooms/transcript/off', { kind: props.kind, id: props.id })); });
const pickLanguage = () => act(async () => {
    if (props.signedIn) await request('/rooms/transcript/language', { language: language.value });
    // The lines are read again in the new language.
    lines.value = [];
    last.value = 0;
    await loadCaptions();
});

watch(shouldSend, async (send) => {
    capture?.stop();
    capture = null;
    sending.value = null;
    if (!send) return;
    capture = await startCapture({
        kind: props.kind, id: props.id, seconds: state.value.chunk_seconds,
        deviceId: call.voice.selectedDevices?.value?.mic || null,
        onState: (value) => { sending.value = value; },
    });
    // The microphone or the transcript went off while the microphone opened.
    if (!shouldSend.value) { capture.stop(); capture = null; sending.value = null; }
});

onMounted(() => {
    loadState().then(loadCaptions);
    stateTimer = setInterval(() => { if (visible()) loadState(); }, 10000);
    captionTimer = setInterval(() => { if (visible()) loadCaptions(); }, 2500);
});
onBeforeUnmount(() => {
    clearInterval(stateTimer);
    clearInterval(captionTimer);
    capture?.stop();
});
</script>

<template>
    <section v-if="state" class="transcript-panel" :aria-label="w('panel_title')">
        <div class="transcript-panel__row">
            <!-- Everyone in the room sees whether a transcript is kept. -->
            <strong class="transcript-panel__badge" :class="{ 'transcript-panel__badge--on': on }" role="status">
                <span aria-hidden="true">{{ on ? '●' : '○' }}</span> {{ on ? w('on_badge') : w('off_badge') }}
            </strong>
            <Btn v-if="state.can_turn && on" variant="secondary" size="sm" :disabled="busy" @click="turnOff">{{ w('turn_off') }}</Btn>
            <Btn v-if="state.can_turn" :variant="on ? 'ghost' : 'primary'" size="sm" :pressed="settingsOpen" @click="settingsOpen = !settingsOpen">{{ on ? w('means_label') : w('turn_on') }}</Btn>
            <a v-if="state.transcript" :href="state.transcript.page" class="btn btn--ghost btn--sm">{{ w('open_page') }}</a>
        </div>
        <p v-if="error" role="alert">{{ error }}</p>
        <p v-if="state.by_rule" class="transcript-panel__note">{{ w('by_rule') }}</p>
        <p v-for="line in state.notes" :key="line" class="transcript-panel__note">{{ line }}</p>
        <p v-if="state.waiting > 0 && on" class="transcript-panel__note">{{ w('waiting', { count: state.waiting }) }}</p>
        <p v-if="on && state.send_audio" class="transcript-panel__note" role="status">
            {{ sending === 'refused' ? w('mic_refused') : (micLive ? w('sending') : w('not_sending')) }}
        </p>

        <form v-if="state.can_turn && settingsOpen" class="transcript-panel__settings" @submit.prevent="turnOn">
            <label>
                {{ w('means_label') }}
                <select v-model="means" class="field-input">
                    <option value="built_in">{{ w('means_built_in') }}</option>
                    <option v-if="!state.private && state.accounts?.speech" value="provider">{{ w('means_provider') }}</option>
                </select>
            </label>
            <p v-if="!state.private && !state.accounts?.speech" class="transcript-panel__note">{{ w('no_speech_account') }}</p>
            <label>
                {{ w('spoken_label') }}
                <select v-model="spoken" class="field-input">
                    <option value="auto">{{ w('spoken_auto') }}</option>
                    <option v-for="item in state.languages" :key="item.code" :value="item.code">{{ item.name }}</option>
                </select>
            </label>
            <label class="transcript-panel__switch">
                <input v-model="translate" type="checkbox" />
                <span>{{ w('translate_label') }}</span>
            </label>
            <a v-if="state.accounts?.page" :href="state.accounts.page" class="transcript-panel__note">{{ w('accounts_link') }}</a>
            <Btn type="submit" variant="primary" size="sm" :disabled="busy">{{ on ? w('save_settings') : w('turn_on') }}</Btn>
        </form>

        <template v-if="on && state.can_read">
            <div class="transcript-panel__row">
                <label>
                    {{ w('caption_language') }}
                    <select v-model="language" class="field-input" @change="pickLanguage">
                        <option value="auto">{{ w('caption_spoken') }}</option>
                        <option v-for="item in state.languages" :key="item.code" :value="item.code">{{ item.name }}</option>
                    </select>
                </label>
                <Btn variant="ghost" size="sm" :pressed="showCaptions" @click="showCaptions = !showCaptions">{{ showCaptions ? w('captions_hide') : w('captions_show') }}</Btn>
                <Btn variant="ghost" size="sm" :pressed="large" @click="large = !large">{{ w('captions_large') }}</Btn>
            </div>
            <p v-if="note" class="transcript-panel__note" role="status">{{ note }}</p>
            <div v-if="showCaptions" class="transcript-captions" :class="{ 'transcript-captions--large': large }" role="log" aria-live="polite" :aria-label="w('captions_title')" tabindex="0">
                <p v-if="!lines.length" class="transcript-panel__note">{{ w('captions_empty') }}</p>
                <p v-for="line in lines.slice(-6)" :key="line.id" class="transcript-captions__line">
                    <strong>{{ line.speaker || w('unknown_speaker') }}</strong>
                    <span> {{ line.text }}</span>
                    <small v-if="line.corrected"> ({{ w('corrected') }})</small>
                </p>
            </div>
        </template>

        <details v-if="state.past?.length" class="transcript-panel__past">
            <summary>{{ w('past_title') }}</summary>
            <ul>
                <li v-for="item in state.past" :key="item.id"><a :href="item.page">{{ lf.dateTime(item.started_at) }}</a></li>
            </ul>
        </details>
        <FlowLaunchCards v-if="signedIn" surface="rooms.transcript" />
    </section>
</template>

<style scoped>
.transcript-panel { display: grid; gap: .6rem; border: 1px solid var(--gov-border); border-radius: .5rem; padding: .85rem; }
.transcript-panel__row { display: flex; flex-wrap: wrap; gap: .65rem; align-items: center; }
.transcript-panel__badge { display: inline-flex; gap: .35rem; align-items: center; }
.transcript-panel__badge--on { color: var(--gov-danger); }
.transcript-panel__note { color: var(--gov-text-muted); margin: 0; }
.transcript-panel__settings { display: grid; gap: .6rem; border-top: 1px solid var(--gov-border); padding-top: .6rem; }
.transcript-panel__switch { display: inline-flex; gap: .4rem; align-items: center; }
.transcript-panel__past ul { margin: .4rem 0 0; padding-inline-start: 1.25rem; }
.transcript-captions { display: grid; gap: .35rem; background: var(--cc-black); color: var(--cc-white); border-radius: .5rem; padding: .75rem 1rem; max-height: 14rem; overflow-y: auto; font-size: 1.15rem; line-height: 1.4; }
.transcript-captions .transcript-panel__note { color: var(--cc-white); opacity: .85; }
.transcript-captions__line { margin: 0; overflow-wrap: anywhere; }
.transcript-captions--large { font-size: 1.9rem; max-height: 22rem; }
/* A TV is read from across a room: the captions are large with no act of the person. */
:global([data-screen="tv"]) .transcript-captions { font-size: 2.2rem; max-height: 24rem; }
:global([data-device="car"]) .transcript-captions { font-size: 1.6rem; }
@media (max-width: 600px) { .transcript-captions { font-size: 1.05rem; } .transcript-captions--large { font-size: 1.5rem; } }
</style>
