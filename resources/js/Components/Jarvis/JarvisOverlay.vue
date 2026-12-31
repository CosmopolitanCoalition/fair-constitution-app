<script setup>
/* The layer over every Jarvis shell page: your words as they are heard, the reply, and the
   approval or question card. Arrows move, OK chooses, Back hides the card (it stays waiting). */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { router, usePage } from '@inertiajs/vue3';
import CallCard from '@/Components/Jarvis/CallCard.vue';
import { holdForPage, sayToPage } from '@/lib/spokenAct';
import { runScreenAct } from '@/lib/screenActs';
import { runRemoteActs } from '@/lib/remoteActs';
import { PAGE_ACT, pageVoiceNow } from '@/lib/pageVoice.js';
import { ROOM_ACT } from '@/lib/roomActs.js';
import { CALL_WINDOW_ACT, liveNow } from '@/lib/callWindowActs.js';
import { followLiveAct } from '@/lib/liveRoomActs.js';
import { playItem, player } from '@/lib/player';
import { mainActList, mixActList } from '@/lib/mainMedia';
import { boxScreen } from '@/lib/boxScreen.js';
import { csrfFetch } from '@/lib/csrf';
import { approveWithPasskey, passkeysSupported } from '@/lib/passkeys';
import { wapi } from '@/lib/workspaceApi';
// Lane voice-loop (W-0551): the true state of the room voice loop and its microphone.
import VoiceLoopChip from '@/Components/Jarvis/VoiceLoopChip.vue';
const voice = ref(null);
// Lane assistant-modes (W-0733): the mode of this display, its layout and the dictated words to type.
import ModeChip from '@/Components/Jarvis/ModeChip.vue';
const displayMode = ref(null);
// Lane wi-voice-state-card: one word and one look for each state, and the card of a record the assistant made.
import AssistantStateBadge from '@/Components/Assistant/AssistantStateBadge.vue';
import ResultCard from '@/Components/Assistant/ResultCard.vue';
import { ASSISTANT_STATES, RESULT_SECONDS, resultCard } from '@/lib/assistantResult';
import { roomLoopState } from '@/composables/roomVoiceState';
const result = ref(null);

const { t } = useI18n();
const page = usePage();
const hasPhone = ref(false);
const presence = ref(null), card = ref(null), pending = ref(0), own = ref(''), error = ref(''), busy = ref(false), ran = ref('');
const cardEl = ref(null), hidden = ref({ key: '', until: 0 }), dismissed = ref(0), now = ref(Date.now());
let timer = null, alive = true;

const key = computed(() => card.value ? card.value.type + card.value.id : '');
const ownScreen = boxScreen() !== null;
const showCard = computed(() => !!card.value && !(hidden.value.key === key.value && now.value < hidden.value.until));
const active = computed(() => ['listening', 'transcribing', 'thinking', 'speaking', 'dictating'].includes(presence.value?.state));
const showTalk = computed(() => {
    const p = presence.value;
    if (!p || !p.at || p.at === dismissed.value) return false;
    if (active.value) return p.age < 90;
    return p.age < 10 && !!(p.heard || p.reply);
});
const stateLabel = computed(() => t(`c_personal.ov_${presence.value?.state ?? 'idle'}`));
const badge = computed(() => (ASSISTANT_STATES.includes(presence.value?.state) ? presence.value.state : null));
/* A card the node holds for this screen shows once, while it is new. */
function takeResult(r) {
    const c = resultCard(r);
    if (!c || !c.n || (r.age ?? 0) >= RESULT_SECONDS || sessionStorage.getItem('jv_result') === c.n) return;
    sessionStorage.setItem('jv_result', c.n);
    result.value = r;
}

const panel = ref(JSON.parse(localStorage.getItem('jv_panel') || '{}'));
function setPanel(arg) {
    const [k, v] = arg.split(':');
    panel.value = { ...panel.value, [k]: v };
    localStorage.setItem('jv_panel', JSON.stringify(panel.value));
}
let ducked = [];
/* Quiet while you speak: anything playing on this display pauses and comes back when you stop. */
function duck(state) {
    if (state === 'listening' || state === 'dictating') {
        document.querySelectorAll('video, audio').forEach(m => { if (!m.paused) { m.pause(); ducked.push(m); } });
    } else if ((state === 'idle' || state === 'speaking') && ducked.length) {
        ducked.forEach(m => { if (m.isConnected) m.play().catch(() => {}); });
        ducked = [];
    }
}
/* Give a command to a page: now when it is in front, after the visit when it is not. */
function onPage(path, act, arg) {
    if (page.url.split('?')[0] === path) sayToPage(act, arg);
    else { holdForPage(act, arg); router.visit(path); }
}
/* One spoken screen command. Only the local display follows it, and only once. */
function follow(a) {
    // The screen of a box where the person stayed signed in at the first start is a local display too (2026-12-30).
    if (!(page.props.kiosk || ownScreen) || !a || a.age > 45 || sessionStorage.getItem('jv_act') === a.n) return;
    sessionStorage.setItem('jv_act', a.n);
    const here = page.url.split('?')[0];
    if (a.act === 'nav') router.visit(a.arg);
    else if (a.act === 'back') window.history.back();
    else if (a.act === 'scroll') window.scrollBy({ top: (a.arg === 'up' ? -1 : 1) * window.innerHeight * 0.7, behavior: 'smooth' });
    else if (a.act === 'hide') { hide(); dismissed.value = presence.value?.at ?? 0; }
    else if (a.act === 'calendar') onPage('/workspace/calendar', 'calendar', a.arg);
    else if (a.act === 'list') {
        const [path, what] = a.arg.split('|');
        onPage(path || here, 'list', what);
    } else if (a.act === 'media') {
        if (a.arg === 'pause' || a.arg === 'close') ducked = [];
        const list = [...mainActList(a.arg), ...mixActList(a.arg)];
        if (list.length) { playItem(list.find(i => i.at) || list[0], list); return; }
        if (player.item) sayToPage('player', a.arg);
        else onPage('/workspace/media', 'media', a.arg);
    } else if (a.act === 'panel') setPanel(a.arg);
    else if (a.act === 'chat') onPage('/workspace/jarvis', 'chat', a.arg);
    else if (a.act === 'draft') onPage('/workspace/jarvis', 'draft', a.arg);
    // Lane V1 (W-0973): a spoken command for a control of the page in front. The shell runs it (Components/Shell/PageVoice.vue).
    else if (a.act === PAGE_ACT) sayToPage(PAGE_ACT, a.arg);
    // Work row W-0914: a spoken act of the live civic room in front ("raise my hand", "mute me"). The room page does it.
    else if (a.act === ROOM_ACT) sayToPage(ROOM_ACT, a.arg);
    // Work row W-1119: an act of the running call or of a stream, on any page. The shell does it (Components/Shell/DockHost.vue).
    else if (a.act === CALL_WINDOW_ACT) sayToPage(CALL_WINDOW_ACT, a.arg);
    // Work row W-0545: "start my personal room" opens the room page and starts its call; the acts of a private room in front
    // ("go live", "turn on my camera", "invite a guest") go to that page (lib/liveRoomActs.js).
    else followLiveAct(a, { currentPath: page.url, visit: (path) => router.visit(path) });
}
const ranRemote = new Set();
let remoteUntil = 0;
function take(j) {
    presence.value = j.presence; card.value = j.card; pending.value = j.pending; hasPhone.value = j.phone;
    if ('voice' in j) voice.value = j.voice; // Lane voice-loop (W-0551): an answer without it keeps the state shown
    if ('display_mode' in j) displayMode.value = j.display_mode; // Lane assistant-modes (W-0733)
    if (j.result) takeResult(j.result); // Lane wi-voice-state-card
    roomLoopState.value = j.presence?.age < 90 ? j.presence.state : null;
    duck(j.presence?.age < 90 ? j.presence.state : 'idle');
    follow(j.act);
    // W-0591: a page sent to this screen by name, or asked from this screen. It runs once.
    runScreenAct(j.screen_act, { visit: href => router.visit(href), here: () => page.url });
    // Work row W-0923: keys and text a phone sent to this screen as a remote. They run through the TV input layer, in order, once.
    if (j.screen_keys?.length && runRemoteActs(j.screen_keys, { doc: document, win: window, ran: ranRemote }).length) remoteUntil = Date.now() + 15000;
}
// A box with 1 GB of memory (a Raspberry Pi 3) asks less often: each question costs it a part of the work of a film.
const EVERY = navigator.deviceMemory && navigator.deviceMemory <= 1 ? 3000 : 1500;
async function poll() {
    const asked = Date.now();
    try {
        // The screen of the box says that a film plays: a small box then waits with its heavy work (App\\Support\\Clock\\ScreenFilm).
        const film = (page.props.kiosk || ownScreen) && player.playing && player.item?.kind === 'video';
        const r = await fetch('/workspace/overlay' + (film ? '?film=1' : ''), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) take(await r.json());
    } catch { /* keep what is shown */ }
    now.value = Date.now();
    // A box that answers late has much to do: it is asked less often then, at the latest after 8 seconds.
    const calm = Math.min(8000, Math.max(EVERY, (Date.now() - asked) * 5));
    // While a phone is used as a remote the screen asks more often, so a key is not felt as late.
    if (alive) timer = setTimeout(poll, Date.now() < remoteUntil ? 250 : active.value ? 600 : calm);
}
async function run(fn) {
    if (busy.value) return;
    busy.value = true; error.value = '';
    try { await fn(); } catch { error.value = t('c_personal.ov_failed'); } finally { busy.value = false; }
}
const decide = approve => run(async () => {
    const r = await csrfFetch('/workspace/overlay/decide', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: card.value.id, approve }) });
    if (!r.ok) throw new Error();
    const j = await r.json();
    take(j);
    // An approved assistant action ran. Its answer stays on screen for a short time.
    ran.value = j.ran || '';
    if (ran.value) setTimeout(() => { ran.value = ''; }, 20000);
    if (j.ran_result) result.value = j.ran_result; // Lane wi-voice-state-card: the record the approved tool made
});
// Work row W-1080: approve with the person's own passkey; the device checks the person, and the act is recorded as biometric.
const canPasskey = passkeysSupported();
const decidePasskey = () => run(async () => {
    const j = await approveWithPasskey(card.value.id);
    take(j);
    ran.value = j.ran || '';
    if (ran.value) setTimeout(() => { ran.value = ''; }, 20000);
    if (j.ran_result) result.value = j.ran_result;
});
const answer = body => run(async () => {
    await wapi(`/questions/${card.value.id}/answer`, 'POST', body);
    card.value = null; own.value = '';
});
function hide() { hidden.value = { key: key.value, until: Date.now() + 90000 }; }

function onKey(e) {
    if (!showCard.value || !cardEl.value) return;
    const typing = e.target.tagName === 'TEXTAREA';
    const items = [...cardEl.value.querySelectorAll('button')];
    const i = items.indexOf(document.activeElement);
    if (e.key === 'Escape' || e.key === 'BrowserBack' || (e.key === 'Backspace' && !typing)) hide();
    else if (typing) return;
    else if (e.key === 'ArrowDown' || e.key === 'ArrowRight') items[Math.min(items.length - 1, i + 1)]?.focus();
    else if (e.key === 'ArrowUp' || e.key === 'ArrowLeft') items[Math.max(0, i - 1)]?.focus();
    else if (/^[1-6]$/.test(e.key) && card.value.type === 'question') cardEl.value.querySelector(`[data-n="${e.key}"]`)?.click();
    else return;
    e.preventDefault();
}
// A new card takes the focus once, so the remote can act on it. Nothing is chosen for you.
watch(key, async v => { own.value = ''; error.value = ''; if (v) { await nextTick(); cardEl.value?.focus(); } });
/* Only the local display reports what it shows. */
let report = null;
/* Words of each element, kept apart, so the read-out does not run them together. */
function words(node) {
    if (!node) return '';
    const walk = document.createTreeWalker(node, NodeFilter.SHOW_TEXT), out = [];
    while (walk.nextNode()) { const w = walk.currentNode.nodeValue.trim(); if (w) out.push(w); }
    return out.join(' ');
}
let reported = { body: '', at: 0 };
function reportScreen() {
    if (!page.props.kiosk && !ownScreen) return;
    // Lane V1 (W-0973): the labelled controls of the page, each a name and a kind, so the page takes voice commands.
    const voice = pageVoiceNow();
    const main = document.querySelector('main')?.cloneNode(true);
    // A part that shows a ballot never leaves the page. A page with such a part reports no text at all.
    main?.querySelectorAll('nav, button, select, input, textarea, svg, [data-jarvis-card], [data-voice-sealed]').forEach(n => n.remove());
    const body = JSON.stringify({
        path: page.url.split('?')[0], title: document.title.slice(0, 200), text: voice?.sealed ? '' : words(main).replace(/\s+/g, ' ').slice(0, 3000),
        ...(voice ? { voice } : {}), live: liveNow(),
    });
    // The node keeps a report for one minute. The same page is said again after half a minute, and a changed page at once.
    if (body === reported.body && Date.now() - reported.at < 30000) return;
    reported = { body, at: Date.now() };
    csrfFetch('/workspace/overlay/ui', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body })
        .then(r => { if (!r.ok) reported.at = 0; }).catch(() => { reported.at = 0; });
}
// A new page is reported soon after it shows, so its controls take voice commands at once.
let offVisit = null;
onMounted(() => {
    window.addEventListener('keydown', onKey); poll(); report = setInterval(reportScreen, 8000); setTimeout(reportScreen, 1500);
    offVisit = router.on('finish', () => setTimeout(reportScreen, 700));
});
onBeforeUnmount(() => { clearInterval(report); offVisit?.(); });
onBeforeUnmount(() => { alive = false; clearTimeout(timer); window.removeEventListener('keydown', onKey); roomLoopState.value = null; });
</script>

<template>
    <CallCard v-if="hasPhone" />
    <VoiceLoopChip :voice="voice" />
    <ModeChip :mode="displayMode" />
    <button v-if="showTalk" class="talk" :class="panel.pos && `at-${panel.pos}`" :style="{ opacity: (panel.opacity || 100) / 100 }" type="button" :aria-label="t('c_personal.ov_hide_talk')" @click="dismissed = presence.at">
        <AssistantStateBadge v-if="badge" :state="badge" size="lg" />
        <span v-else class="th">{{ stateLabel }}</span>
        <span v-if="presence.heard" class="you" :class="{ live: ['listening', 'transcribing', 'dictating'].includes(presence.state) }">{{ presence.heard }}</span>
        <span v-if="presence.reply" class="rep">{{ presence.reply }}</span>
    </button>
    <section v-if="showCard" ref="cardEl" class="ask" data-jarvis-card tabindex="-1" role="dialog" aria-labelledby="ov-title">
        <p class="ah">
            {{ card.type === 'approval' ? t('c_personal.ov_approval') : t('c_personal.ov_question') }}
            <span v-if="card.risk === 'high'" class="risk">{{ t('c_personal.ov_high') }}</span>
            <span v-if="pending > 1" class="more">+{{ pending - 1 }}</span>
        </p>
        <h2 id="ov-title" class="at">{{ card.title }}</h2>
        <pre v-if="card.detail" class="ad">{{ card.detail }}</pre>
        <div v-if="card.type === 'approval'" class="row">
            <button type="button" :disabled="busy" @click="decide(true)">{{ t('c_personal.ov_approve') }}</button>
            <button v-if="canPasskey" type="button" :disabled="busy" data-approve-passkey @click="decidePasskey">{{ t('c_personal.ov_approve_passkey') }}</button>
            <button type="button" :disabled="busy" @click="decide(false)">{{ t('c_personal.ov_reject') }}</button>
        </div>
        <template v-else>
            <div class="col">
                <button v-for="(o, i) in card.options" :key="i" type="button" :data-n="i + 1" :disabled="busy" @click="answer({ answer: o })"><b>{{ i + 1 }}</b> {{ o }}</button>
            </div>
            <textarea v-model="own" rows="2" :aria-label="t('c_personal.ov_own')" :placeholder="t('c_personal.ov_own')"></textarea>
            <div class="row">
                <button type="button" :disabled="busy || !own.trim()" @click="answer({ answer: own.trim() })">{{ t('c_personal.ov_send') }}</button>
                <button type="button" :disabled="busy" @click="answer({ defer: true })">{{ t('c_personal.ov_later') }}</button>
            </div>
        </template>
        <p v-if="error" class="err" role="alert">{{ error }}</p>
        <button type="button" class="hide" @click="hide">{{ t('c_personal.ov_hide') }}</button>
    </section>
    <p v-if="ran && !showCard" class="ask ran" role="status">{{ ran }}</p>
    <ResultCard v-if="result" :result="result" floating @close="result = null" />
</template>

<style scoped>
/* Lane R2: the room screen's voice layer stands clear of the rail and the touch bar, reads its sizes from
   the text tokens (so the text size and the TV scale apply), and marks each state with a word and a look. */
.talk, .ask { position: fixed; z-index: 90; background: var(--gov-surface); color: var(--gov-fg);
    border: 1px solid var(--gov-border-strong); border-radius: var(--radius-xl); box-shadow: var(--shadow-lg); }
.talk { inset-inline-end: var(--space-4); bottom: calc(var(--frame-foot-h, 0rem) + 6rem); inline-size: min(38rem, calc(100vw - var(--shell-rail-w, 0rem) - 2 * var(--space-4)));
    max-block-size: 55vh; overflow-y: auto; display: flex; flex-direction: column; gap: var(--space-2); padding: var(--space-3) var(--space-4); text-align: start; font: inherit; font-size: var(--text-xl); cursor: pointer; }
.talk.at-left { inset-inline-end: auto; inset-inline-start: calc(var(--shell-rail-w, 0rem) + var(--space-4)); }
.talk.at-right { inset-inline-start: auto; inset-inline-end: var(--space-4); }
.talk.at-top { bottom: auto; top: calc(var(--frame-head-h, 4rem) + var(--space-4)); }
.th { font-size: var(--text-sm); font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: var(--gov-fg-muted); }
.you { align-self: flex-end; max-inline-size: 92%; padding: var(--space-1) var(--space-3); border-radius: var(--radius-lg); background: var(--gov-primary); color: var(--gov-primary-fg); white-space: pre-wrap; overflow-wrap: anywhere; }
.you.live { outline: 2px dashed var(--gov-focus); outline-offset: 2px; }
.rep { white-space: pre-wrap; overflow-wrap: anywhere; }
.ask { z-index: 95; inset-inline-start: 50%; bottom: calc(var(--frame-foot-h, 0rem) + var(--space-5)); transform: translateX(-50%); inline-size: min(48rem, calc(100vw - 2 * var(--space-4)));
    max-block-size: calc(100dvh - var(--frame-head-h, 4rem) - var(--frame-foot-h, 0rem) - 2 * var(--space-5)); overflow-y: auto; padding: var(--space-4) var(--space-5); }
[dir="rtl"] .ask { transform: translateX(50%); }
.ah { display: flex; flex-wrap: wrap; gap: var(--space-2); align-items: center; font-size: var(--text-sm); font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: var(--gov-fg-muted); margin: 0; }
.risk { border: 2px solid var(--status-danger); color: var(--status-danger-fg); background: color-mix(in oklch, var(--status-danger) 14%, var(--gov-surface)); border-radius: var(--radius-sm); padding: 0 var(--space-2); }
.more { margin-inline-start: auto; }
.at { font-size: var(--text-2xl); line-height: 1.3; margin: var(--space-2) 0; overflow-wrap: anywhere; }
.ad { white-space: pre-wrap; overflow-wrap: anywhere; max-block-size: 28vh; overflow-y: auto; color: var(--gov-fg-muted); font: inherit; font-size: var(--text-base); margin: 0 0 var(--space-3); }
.row { display: flex; flex-wrap: wrap; gap: var(--space-2); margin-block-start: var(--space-2); }
.row button { flex: 1 1 10rem; }
.col { display: flex; flex-direction: column; gap: var(--space-2); }
.col button { text-align: start; }
.ask button { min-block-size: max(var(--frame-target, 3rem), 3rem); padding: var(--space-2) var(--space-4); border-radius: var(--radius-lg); border: 1px solid var(--gov-border); background: transparent; color: inherit; font: inherit; font-size: var(--text-lg); cursor: pointer; overflow-wrap: anywhere; }
.ask button:hover { border-color: var(--gov-fg-muted); }
.ask button:focus-visible, .talk:focus-visible { outline: 3px solid var(--gov-focus); outline-offset: 2px; }
.ask textarea { inline-size: 100%; box-sizing: border-box; margin-block-start: var(--space-2); font: inherit; font-size: var(--text-lg); padding: var(--space-2); border-radius: var(--radius-lg); border: 1px solid var(--gov-border); background: transparent; color: inherit; }
.ask .hide { margin-block-start: var(--space-3); font-size: var(--text-base); }
.err { color: var(--status-danger-fg); }
.ran { white-space: pre-line; }
</style>
