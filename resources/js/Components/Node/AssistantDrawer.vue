<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Ui/Icon.vue';
import { cardFromAddress, useAssistant } from '@/composables/useAssistant.js';
import { captureDisplay, capturePage, displayCaptureSupported, wantsPicture } from '@/lib/screenPicture.js';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import BallotCards from '@/Components/Assistant/BallotCards.vue';
import ConversationMeter from '@/Components/Assistant/ConversationMeter.vue'; // Lane convo-upkeep (W-0631)
import { useVoiceConfirmSounds } from '@/composables/useVoiceConfirmSounds.js'; // Lane voice-sounds (W-0731)
import { answeredLabel, relayNote } from '@/lib/answeredBy'; // Lane typed-relay; W-0523 the status line
// Lane wi-voice-state-card: the word for what the assistant does now, and the card of a record it made.
import AssistantStateBadge from '@/Components/Assistant/AssistantStateBadge.vue';
import ResultCard from '@/Components/Assistant/ResultCard.vue';
import { assistantState } from '@/lib/assistantResult';
import { roomLoopState } from '@/composables/roomVoiceState';
import { readAloud, stopReading } from '@/lib/readAloud.js'; // W-0524: read a reply aloud on request
import { VOICE_EVENT, voiceKeyStart } from '@/lib/voiceKey.js'; // W-0924: the voice key of a remote

const { t, tm, locale } = useI18n();
const page = usePage();
/* Work row W-0867: a guide the typed chat started opens on this screen (useAssistant sends the event). */
const openGuide = (e) => { const href = e?.detail?.href; if (typeof href === 'string' && /^\/(?!\/)/.test(href)) router.visit(href); };
onMounted(() => window.addEventListener('assistant:open', openGuide));
onBeforeUnmount(() => window.removeEventListener('assistant:open', openGuide));
const { isOpen, thread, listening, speechSupported, open, close, attach, send, decide, startNew, removeConversation, suggestionsFor, startListening, stopListening, cardInFront, openOnCard } = useAssistant();
// Work row W-0916: the phone notice of a new card opens a page with ?assistant_card=<id>. The drawer opens on that card.
watch(() => page.url, url => { const id = cardFromAddress(url); if (id) openOnCard(id); }, { immediate: true });
// One conversation (W-0588). The thread comes from the node. A cached thread of another person is dropped before it shows.
attach(page.props.auth?.user?.id || null);
watch(() => page.props.auth?.user?.id || null, id => attach(id));
// Lane voice-sounds (W-0731): the reply to a spoken turn plays its confirmation sound on this screen.
useVoiceConfirmSounds(thread);
// A turn from another device shows where it came from: spoken, or the kind of device.
const KINDS = ['phone', 'tablet', 'desktop', 'tv', 'car', 'display', 'voice'];
function origin(m) {
    if (!m.stored || m.role !== 'user') return '';
    const kind = KINDS.includes(m.device_kind) ? t('c_personal.ocv_kind_' + m.device_kind) : '';
    if (m.channel === 'spoken') return kind ? t('c_personal.ocv_spoken_on', { device: kind }) : t('c_personal.ocv_spoken');
    return kind ? t('c_personal.ocv_typed_on', { device: kind }) : '';
}
// New conversation and delete. Delete asks once more before it runs.
const working = ref(false);
const confirmDelete = ref(false);
const problem = ref('');
async function fresh() {
    if (working.value) return;
    working.value = true; problem.value = ''; confirmDelete.value = false;
    if (!(await startNew())) problem.value = t('c_personal.ocv_problem');
    working.value = false;
}
async function removeNow() {
    if (working.value) return;
    working.value = true; problem.value = '';
    if (!(await removeConversation())) problem.value = t('c_personal.ocv_problem');
    confirmDelete.value = false;
    working.value = false;
}
const draft = ref('');
// W-0523: the status line names what answered the last reply (the rules, a local model, the node's model and so on).
const lastAnswered = computed(() => {
    for (let i = thread.value.length - 1; i >= 0; i--) {
        const m = thread.value[i];
        if (m.role === 'assistant' && !m.pending) return answeredLabel(m, t);
    }
    return '';
});
const log = ref(null);
const nowState = computed(() => assistantState({ loop: roomLoopState.value, micOn: listening.value, pending: thread.value.some(m => m.pending) }));
const path = computed(() => (page.url || '').split('#')[0]);
const title = computed(() => page.props.surface?.title || document.title || path.value);
const suggestions = computed(() => suggestionsFor(path.value.split('?')[0]));

// A picture of the screen (W-0566). Nothing is taken until the person presses a share button on the card,
// each time. A guest display has no signed-in person here, so it never offers the card.
const canPicture = computed(() => !!page.props.auth?.user);
const canDisplay = displayCaptureSupported();
const ask = ref(null); // { text, keep, problem, busy } while the person decides about a picture
function submit() {
    const text = draft.value.trim();
    if (!text) return;
    draft.value = '';
    if (canPicture.value && wantsPicture(text, tm('c_personal.spoken_words_look_at_screen'))) { ask.value = { text, keep: false, problem: '', busy: false }; return; }
    send(text, { path: path.value, title: title.value });
}
function offerPicture() {
    ask.value = { text: draft.value.trim() || t('c_personal.shr_default_ask'), keep: false, problem: '', busy: false };
    draft.value = '';
}
// The person pressed a share button. One picture is taken, sent with their words, and dropped here.
async function share(how) {
    const a = ask.value;
    if (!a || a.busy) return;
    a.busy = true;
    a.problem = '';
    const got = how === 'display' ? await captureDisplay() : await capturePage();
    if (ask.value !== a) return;
    a.busy = false;
    if (!got.ok) { a.problem = t('c_personal.shr_problem_' + (how === 'display' ? got.reason : 'page')); return; }
    ask.value = null;
    send(a.text, { path: path.value, title: title.value }, { ...got.picture, keep: a.keep });
}
// The person chose not to share. Their words go to the assistant with no picture.
function noPicture() {
    const a = ask.value;
    ask.value = null;
    if (a) send(a.text, { path: path.value, title: title.value });
}
function pick(s) { draft.value = s; }
function mic() {
    if (listening.value) { stopListening(); return; }
    startListening(text => { draft.value = text; });
}
/* Work row W-0924: the voice key of a remote (or a long press of OK) opens the drawer, and it listens.
   What was heard is sent when the person stops speaking, so no second key is needed.
   A browser with no speech input opens the drawer with the focus in the message box. */
const voiceTurn = ref(false);
function onVoiceKey(e) {
    e.preventDefault(); // tells the sender that a drawer took the key
    const how = voiceKeyStart({ listening: listening.value, supported: speechSupported.value });
    open();
    if (how === 'listen') { voiceTurn.value = true; startListening(text => { draft.value = text; }); }
    else if (how === 'type') nextTick(() => document.getElementById('assistant-input')?.focus());
}
watch(listening, on => {
    if (on || !voiceTurn.value) return;
    voiceTurn.value = false;
    if (draft.value.trim()) submit();
});
onMounted(() => window.addEventListener(VOICE_EVENT, onVoiceKey));
onBeforeUnmount(() => window.removeEventListener(VOICE_EVENT, onVoiceKey));
watch([() => thread.value.length, isOpen], async () => {
    await nextTick();
    if (log.value) log.value.scrollTop = log.value.scrollHeight;
});
function onKey(e) { if (e.key === 'Escape') close(); }
// W-0524: one reply is read aloud when the person presses its button. A second press stops it.
const reading = ref(null);
function aloud(m) {
    if (reading.value === m.id) { stopReading(); reading.value = null; return; }
    reading.value = m.id;
    readAloud(m.text, { lang: locale.value, onState: s => { if (s === 'idle' && reading.value === m.id) reading.value = null; } });
}
onBeforeUnmount(() => { if (reading.value) stopReading(); });
</script>

<template>
    <aside v-if="isOpen" class="assistant-drawer" data-assistant-drawer role="complementary" :aria-label="t('c_node.drawer.label', 'Assistant')" @keydown="onKey">
        <header>
            <h2>{{ t('c_node.drawer.title', 'Assistant') }}</h2>
            <Btn variant="ghost" size="sm" :aria-label="t('c_node.drawer.close', 'Close the assistant')" @click="close"><Icon name="x" size="sm" /></Btn>
        </header>
        <AssistantStateBadge v-if="nowState" :state="nowState" class="drawer-state" />
        <p class="drawer-context muted">{{ t('c_node.drawer.here', 'You are on') }}: <strong>{{ title }}</strong></p>
        <!-- W-0523: what answered the last turn, from the node's reply. Before the first answer, the rule the assistant follows. -->
        <p class="drawer-status" role="status" data-drawer-status>
            {{ lastAnswered || t('c_personal.asd_status_rule') }}
            <Link href="/assistant-keys">{{ t('c_personal.asd_status_choose') }}</Link>
        </p>
        <!-- Work row W-0916: the card a phone notice opened the drawer on. -->
        <section v-if="cardInFront" class="drawer-approval" data-card-in-front :aria-label="t('c_personal.dra_card')">
            <p class="drawer-approval-head">
                {{ t('c_personal.dra_card') }}
                <span v-if="cardInFront.approval.risk === 'high'" class="drawer-approval-risk">{{ t('c_personal.dra_high') }}</span>
            </p>
            <strong v-if="cardInFront.approval.title">{{ cardInFront.approval.title }}</strong>
            <pre v-if="cardInFront.approval.detail">{{ cardInFront.approval.detail }}</pre>
            <div v-if="!cardInFront.decision" class="drawer-approval-row">
                <Btn variant="primary" size="sm" :disabled="cardInFront.deciding" @click="decide(cardInFront, true)">{{ t('c_personal.dra_approve') }}</Btn>
                <Btn variant="secondary" size="sm" :disabled="cardInFront.deciding" @click="decide(cardInFront, false)">{{ t('c_personal.dra_reject') }}</Btn>
            </div>
            <p v-else class="muted" role="status">{{ t('c_personal.dra_' + cardInFront.decision) }}</p>
            <p v-if="cardInFront.failed && !cardInFront.decision" class="field-error" role="alert">{{ t('c_personal.dra_failed') }}</p>
        </section>
        <div ref="log" class="drawer-log" aria-live="polite">
            <p v-if="!thread.length" class="muted">{{ t('c_node.drawer.empty', 'Ask in your own words, or pick a start below.') }}</p>
            <div v-for="m in thread" :key="m.id" class="drawer-msg" :class="'drawer-msg--' + m.role">
                <span class="muted">{{ m.role === 'user' ? t('c_node.drawer.you', 'You') : t('c_node.drawer.assistant', 'Assistant') }}<template v-if="origin(m)"> · {{ origin(m) }}</template></span>
                <p>{{ m.pending ? t('c_node.drawer.working', 'Working on it...') : m.text }}</p>
                <p v-if="!m.pending && relayNote(m, t)" class="muted drawer-pictured" role="status">{{ relayNote(m, t) }}</p>
                <Btn v-if="m.role === 'assistant' && !m.pending && m.text" variant="ghost" size="sm" class="drawer-aloud" :pressed="reading === m.id" @click="aloud(m)">
                    {{ reading === m.id ? t('c_personal.asd_aloud_stop') : t('c_personal.asd_aloud') }}
                </Btn>
                <!-- A tool that needs a yes. The person decides here, and the tool's answer joins the thread. -->
                <section v-if="m.approval" class="drawer-approval" :aria-label="t('c_personal.dra_card')">
                    <p class="drawer-approval-head">
                        {{ t('c_personal.dra_card') }}
                        <span v-if="m.approval.risk === 'high'" class="drawer-approval-risk">{{ t('c_personal.dra_high') }}</span>
                    </p>
                    <strong>{{ m.approval.title }}</strong>
                    <pre v-if="m.approval.detail">{{ m.approval.detail }}</pre>
                    <div v-if="!m.decision" class="drawer-approval-row">
                        <Btn variant="primary" size="sm" :disabled="m.deciding" @click="decide(m, true)">{{ t('c_personal.dra_approve') }}</Btn>
                        <Btn variant="secondary" size="sm" :disabled="m.deciding" @click="decide(m, false)">{{ t('c_personal.dra_reject') }}</Btn>
                    </div>
                    <p v-else class="muted" role="status">{{ t('c_personal.dra_' + m.decision) }}</p>
                    <p v-if="m.failed && !m.decision" class="field-error" role="alert">{{ t('c_personal.dra_failed') }}</p>
                </section>
                <ResultCard v-if="m.result && !m.pending" :result="m.result" class="drawer-result" @close="m.result = null" />
                <p v-if="m.page && !m.pending" class="muted drawer-pictured"><Link :href="m.page.link">{{ m.page.title }}</Link></p>
                <p v-if="m.pictured" class="muted drawer-pictured">{{ t('c_personal.shr_sent') }}</p>
                <p v-if="m.picture?.kept" class="muted drawer-pictured">{{ t('c_personal.shr_kept') }} <Link href="/workspace/screen-pictures">{{ t('c_personal.shr_kept_open') }}</Link></p>
                <p v-else-if="m.picture?.keep_problem" class="field-error">{{ m.picture.keep_problem }}</p>
                <p v-else-if="m.picture" class="muted drawer-pictured">{{ t('c_personal.shr_dropped') }}</p>
            </div>
        </div>
        <!-- W-0602: a ballot tool answered last. Its card shows the race and every choice, and the person approves it there. -->
        <BallotCards v-if="thread.length && !thread[thread.length - 1].pending && /^blt_/.test(thread[thread.length - 1].tool || '')" :turn="String(thread[thread.length - 1].id)" />
        <!-- The person decides about a picture of the screen. Nothing is taken before a share button is pressed. -->
        <section v-if="ask" class="drawer-approval" :aria-label="t('c_personal.shr_card')">
            <p class="drawer-approval-head">{{ t('c_personal.shr_card') }}</p>
            <p>{{ t('c_personal.shr_explain') }}</p>
            <CheckboxField v-model="ask.keep">{{ t('c_personal.shr_keep') }}</CheckboxField>
            <div class="drawer-approval-row drawer-share-row">
                <Btn variant="primary" size="sm" v-if="canDisplay" :disabled="ask.busy" @click="share('display')">{{ t('c_personal.shr_share_screen') }}</Btn>
                <Btn variant="secondary" size="sm" :disabled="ask.busy" @click="share('page')">{{ t('c_personal.shr_share_page') }}</Btn>
                <Btn variant="ghost" size="sm" :disabled="ask.busy" @click="noPicture">{{ t('c_personal.shr_no') }}</Btn>
            </div>
            <p class="muted">{{ canDisplay ? t('c_personal.shr_hint_screen') : t('c_personal.shr_hint_page') }}</p>
            <p v-if="ask.problem" class="field-error" role="alert">{{ ask.problem }}</p>
        </section>
        <div class="drawer-suggest">
            <Btn variant="secondary" size="sm" v-for="s in suggestions" :key="s" @click="pick(s)">{{ s }}</Btn>
        </div>
        <form class="drawer-form" @submit.prevent="submit">
            <label class="visually-hidden" for="assistant-input">{{ t('c_node.drawer.input', 'Message to the assistant') }}</label>
            <textarea id="assistant-input" v-model="draft" class="field-input" rows="2" :placeholder="t('c_node.drawer.placeholder', 'Type or use the microphone')" @keydown.enter.exact.prevent="submit"></textarea>
            <div class="drawer-actions">
                <Btn variant="secondary" size="sm" v-if="speechSupported" :pressed="listening" @click="mic">
                    {{ listening ? t('c_node.drawer.stop', 'Stop listening') : t('c_node.drawer.mic', 'Speak') }}
                </Btn>
                <Btn variant="secondary" size="sm" v-if="canPicture && !ask" @click="offerPicture">{{ t('c_personal.shr_offer') }}</Btn>
                <Btn type="submit" variant="primary" size="sm" :disabled="!draft.trim()">{{ t('c_node.drawer.send', 'Send') }}</Btn>
            </div>
        </form>
        <!-- The conversation is kept on the node for this person. These two acts change it on every device. -->
        <div v-if="canPicture" class="drawer-actions drawer-conversation">
            <template v-if="!confirmDelete">
                <Btn variant="ghost" size="sm" :disabled="working || !thread.length" @click="fresh">{{ t('c_personal.ocv_new') }}</Btn>
                <Btn variant="ghost" size="sm" :disabled="working || !thread.length" @click="confirmDelete = true">{{ t('c_personal.ocv_delete') }}</Btn>
            </template>
            <template v-else>
                <span class="muted" role="status">{{ t('c_personal.ocv_delete_ask') }}</span>
                <Btn variant="danger" size="sm" :disabled="working" @click="removeNow">{{ t('c_personal.ocv_delete_yes') }}</Btn>
                <Btn variant="secondary" size="sm" :disabled="working" @click="confirmDelete = false">{{ t('c_personal.ocv_delete_no') }}</Btn>
            </template>
        </div>
        <p v-if="canPicture" class="muted drawer-pictured">{{ t('c_personal.ocv_kept_note') }}</p>
        <!-- Lane convo-upkeep (W-0631): the size of this conversation against its limit, the tokens used, and the summaries of older turns. -->
        <ConversationMeter v-if="canPicture" />
        <p v-if="problem" class="field-error" role="alert">{{ problem }}</p>
    </aside>
</template>

<style scoped>
.assistant-drawer { position: fixed; inset-block-start: 4rem; inset-block-end: calc(var(--cmdbar-h, 3.5rem) + 3.5rem); inset-inline-end: 0; inline-size: min(26rem, 100vw); z-index: 60; display: flex; flex-direction: column; gap: .6rem;
    padding: var(--space-4); background: var(--gov-surface); color: var(--gov-fg); border-inline-start: 1px solid var(--gov-border); box-shadow: var(--shadow-lg); }
.assistant-drawer header { display: flex; align-items: center; justify-content: space-between; }
.assistant-drawer h2 { margin: 0; font-size: var(--text-lg); }
.drawer-status { margin: 0; padding: .4rem .6rem; border-radius: var(--radius-sm); background: var(--gov-surface-2); font-size: var(--text-sm); }
.drawer-log { flex: 1; overflow-y: auto; display: flex; flex-direction: column; gap: .5rem; }
.drawer-msg { padding: .5rem .7rem; border-radius: var(--radius-sm); background: var(--gov-surface-2); }
.drawer-msg--user { background: var(--gov-surface-3, var(--gov-surface-2)); border-inline-start: 3px solid var(--gov-primary); }
.drawer-msg p { margin: .15rem 0 0; white-space: pre-wrap; }
.drawer-approval { margin-block-start: .5rem; padding: .5rem .6rem; border: 1px solid var(--gov-border); border-radius: var(--radius-sm); background: var(--gov-surface); display: flex; flex-direction: column; gap: .35rem; }
.drawer-approval-head { font-size: var(--text-sm); font-weight: 600; }
.drawer-approval-risk { margin-inline-start: .4rem; padding: 0 .4rem; border: 1px solid currentColor; border-radius: var(--radius-sm); }
.drawer-approval pre { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; font: inherit; font-size: var(--text-sm); }
.drawer-approval-row { display: flex; gap: .4rem; }
.drawer-share-row { flex-wrap: wrap; }
/* Every button and tick box in the drawer is tall enough for a finger or a remote. */
.assistant-drawer :deep(.btn), .assistant-drawer :deep(.checkbox) { min-block-size: var(--target-min); }
.drawer-actions, .drawer-approval-row { flex-wrap: wrap; }
.drawer-pictured { font-size: var(--text-sm); }
.drawer-state { align-self: flex-start; }
.drawer-aloud { align-self: flex-start; }
.drawer-result { margin-block-start: var(--space-2); }
.drawer-suggest { display: flex; flex-wrap: wrap; gap: .35rem; }
.drawer-form textarea { inline-size: 100%; resize: vertical; }
.drawer-actions { display: flex; gap: .4rem; justify-content: flex-end; margin-block-start: .4rem; }
.visually-hidden { position: absolute; inline-size: 1px; block-size: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
</style>
