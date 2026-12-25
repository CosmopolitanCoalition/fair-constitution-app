<script setup>
/**
 * Work row W-0967: the transcript of a live room. Used by Rooms/Institution.vue,
 * Legislature/LiveCivicRoom.vue and Civic/PrivateRoom.vue.
 *
 * Every person in the room sees whether a transcript is kept. The presiding role or the owner of
 * the room turns it on. The owner of a private room turns it off; the presiding person of a public
 * body stops it only with the power the body gave, and writes the reason (work row W-1019). The
 * means is the choice of the level of the room: the community, a household or a person (work row
 * W-1020). Each person picks a caption language. The captions show the lines while people speak:
 * large type on a TV, every control a plain button or list, so a remote or a keyboard reaches it.
 *
 * While the transcript is on and this person's microphone is on in the call of this room, the
 * device sends its own microphone audio to the box in bounded pieces (lib/meetingTranscript.js).
 * Work row W-1119: the sender belongs to the call, not to this panel (lib/callSpeech.js). The panel
 * tells the call which record the room has, so the words still arrive after a change of page.
 *
 * Every rule is on the server (App\Services\Transcripts\MeetingTranscripts). The panel shows only
 * what the server says.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf.js';
import { useCall } from '@/lib/callSession.js';
import { sending, startCallSpeech, takeSpeechState } from '@/lib/callSpeech.js';
import { barHolds, meetingItem } from '@/lib/meetingState.js';
import { foldLines } from '@/lib/meetingTranscript.js';
import { languageName } from '@/lib/messageLanguage.js';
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
const { t, locale } = useI18n();
const w = (key, values) => t('c_transcript.' + key, values);
// Work row W-1020: a translated line names its first language, and its first text opens by a press.
const opened = ref(new Set());
const toggleOriginal = (id) => { const next = new Set(opened.value); next.has(id) ? next.delete(id) : next.add(id); opened.value = next; };
// The level whose service this room uses: the community, a household or a person.
const levelNote = computed(() => ({ community: w('level_community'), household: w('level_household'), person: w('level_person') }[state.value?.service_level] || null));
const firstLanguage = (line) => (line.language ? languageName(line.language, locale.value) : w('caption_spoken'));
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
let stateTimer = null;
let captionTimer = null;

const query = computed(() => '?kind=' + encodeURIComponent(props.kind) + '&id=' + encodeURIComponent(props.id));
const on = computed(() => !!state.value?.on);
const micLive = computed(() => !!props.callRoom && call.isFor(props.callRoom) && !!call.voice.micEnabled.value);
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
    takeSpeechState(props, next);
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
// Work row W-1019: the presiding person of a public body stops the transcript only with the power
// the body gave, and writes the reason. The server holds both rules; the panel asks for the reason.
const offOpen = ref(false);
const reason = ref('');
const turnOff = () => act(async () => {
    if (state.value?.off_needs_reason && !offOpen.value) { offOpen.value = true; return; }
    take(await request('/rooms/transcript/off', { kind: props.kind, id: props.id, reason: reason.value }));
    offOpen.value = false;
    reason.value = '';
});
const pickLanguage = () => act(async () => {
    if (props.signedIn) await request('/rooms/transcript/language', { language: language.value });
    // The lines are read again in the new language.
    lines.value = [];
    last.value = 0;
    await loadCaptions();
});

// The call of this room learns its record when this page shows, or when the person joins from it.
watch(() => !!props.callRoom && call.isFor(props.callRoom), (mine) => { if (mine) call.setTranscript(props.callRoom, props); }, { immediate: true });

// Work row W-1119: the control bar of this room holds the switch. This panel then keeps the settings, the lines and the
// past transcripts, and reads its state again when the switch moves.
const barred = computed(() => barHolds(props.callRoom, 'transcript'));
watch(() => meetingItem(props.callRoom, 'transcript')?.on, (now, before) => { if (before !== undefined && now !== on.value) void loadState(); });

onMounted(() => {
    startCallSpeech();
    loadState().then(loadCaptions);
    stateTimer = setInterval(() => { if (visible()) loadState(); }, 10000);
    captionTimer = setInterval(() => { if (visible()) loadCaptions(); }, 2500);
});
onBeforeUnmount(() => {
    clearInterval(stateTimer);
    clearInterval(captionTimer);
});
</script>

<template>
    <section v-if="state" class="transcript-panel" :aria-label="w('panel_title')">
        <div class="transcript-panel__row">
            <!-- Everyone in the room sees whether a transcript is kept. -->
            <strong class="transcript-panel__badge" :class="{ 'transcript-panel__badge--on': on }" role="status">
                <span aria-hidden="true">{{ on ? '●' : '○' }}</span> {{ on ? w('on_badge') : w('off_badge') }}
            </strong>
            <Btn v-if="state.can_turn_off && on && !offOpen && !barred" variant="secondary" size="sm" :disabled="busy" @click="turnOff">{{ w('turn_off') }}</Btn>
            <Btn v-if="state.can_turn" :variant="on ? 'ghost' : 'primary'" size="sm" :pressed="settingsOpen" @click="settingsOpen = !settingsOpen">{{ on || barred ? w('means_label') : w('turn_on') }}</Btn>
            <a v-if="state.transcript" :href="state.transcript.page" class="btn btn--ghost btn--sm">{{ w('open_page') }}</a>
        </div>
        <form v-if="state.can_turn_off && on && offOpen" class="transcript-panel__settings" @submit.prevent="turnOff">
            <label>
                {{ w('off_reason_label') }}
                <textarea v-model="reason" class="field-input" rows="2" maxlength="2000" required></textarea>
            </label>
            <p class="transcript-panel__note">{{ w('off_reason_note') }}</p>
            <div class="transcript-panel__row">
                <Btn type="submit" variant="primary" size="sm" :disabled="busy || !reason.trim()">{{ w('turn_off') }}</Btn>
                <Btn variant="ghost" size="sm" @click="offOpen = false">{{ w('off_cancel') }}</Btn>
            </div>
        </form>
        <p v-if="error" role="alert">{{ error }}</p>
        <p v-if="state.by_rule" class="transcript-panel__note">{{ w('by_rule') }}</p>
        <p v-if="levelNote" class="transcript-panel__note">{{ levelNote }}</p>
        <p v-for="line in state.notes" :key="line" class="transcript-panel__note">{{ line }}</p>
        <p v-if="state.waiting > 0 && on" class="transcript-panel__note">{{ w('waiting', { count: state.waiting }) }}</p>
        <p v-if="on && state.send_audio" class="transcript-panel__note" role="status">
            {{ sending === 'refused' ? w('mic_refused') : (micLive ? w('sending') : w('not_sending')) }}
        </p>
        <!-- W-0935: a person in the room reads live captions and the room does not record. Every person in the room sees it. -->
        <p v-else-if="state.captions_wanted" class="transcript-panel__note" role="status">
            {{ !state.send_audio ? w('captions_read') : (sending === 'refused' ? w('mic_refused') : (micLive ? w('captions_sending') : w('captions_not_sending'))) }}
        </p>

        <form v-if="state.can_turn && settingsOpen" class="transcript-panel__settings" @submit.prevent="turnOn">
            <label>
                {{ w('means_label') }}
                <select v-model="means" class="field-input">
                    <option value="built_in">{{ w('means_built_in') }}</option>
                    <option v-if="state.can_use_provider" value="provider">{{ w('means_level') }}</option>
                </select>
            </label>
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
                    <template v-if="line.translated">
                        <small> ({{ w('line_original_language', { language: firstLanguage(line) }) }})</small>
                        <button type="button" class="btn btn--ghost btn--sm" :aria-expanded="opened.has(line.id)" @click="toggleOriginal(line.id)">{{ opened.has(line.id) ? w('line_hide_original') : w('line_show_original') }}</button>
                        <span v-if="opened.has(line.id)" class="transcript-captions__first" :lang="line.language || undefined"> {{ line.original }}</span>
                    </template>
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
:global([data-screen="tv"] .transcript-captions) { font-size: 2.2rem; max-height: 24rem; }
:global([data-device="car"] .transcript-captions) { font-size: 1.6rem; }
@media (max-width: 600px) { .transcript-captions { font-size: 1.05rem; } .transcript-captions--large { font-size: 1.5rem; } }
</style>
