<script setup>
/* The layer over every Jarvis shell page: your words as they are heard, the reply, and the
   approval or question card. Arrows move, OK chooses, Back hides the card (it stays waiting). */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { router, usePage } from '@inertiajs/vue3';
import CallCard from '@/Components/Jarvis/CallCard.vue';
import { holdForPage, sayToPage } from '@/lib/spokenAct';
import { runScreenAct } from '@/lib/screenActs';
import { player } from '@/lib/player';
import { csrfFetch } from '@/lib/csrf';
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
    if (!page.props.kiosk || !a || a.age > 15 || sessionStorage.getItem('jv_act') === a.n) return;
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
        if (player.item) sayToPage('player', a.arg);
        else onPage('/workspace/media', 'media', a.arg);
    } else if (a.act === 'panel') setPanel(a.arg);
    else if (a.act === 'chat') onPage('/workspace/jarvis', 'chat', a.arg);
    else if (a.act === 'draft') onPage('/workspace/jarvis', 'draft', a.arg);
}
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
}
async function poll() {
    try {
        const r = await fetch('/workspace/overlay', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) take(await r.json());
    } catch { /* keep what is shown */ }
    now.value = Date.now();
    if (alive) timer = setTimeout(poll, active.value ? 600 : 1500);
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
function reportScreen() {
    if (!page.props.kiosk) return;
    const main = document.querySelector('main')?.cloneNode(true);
    main?.querySelectorAll('nav, button, select, input, textarea, svg, [data-jarvis-card]').forEach(n => n.remove());
    csrfFetch('/workspace/overlay/ui', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({
        path: page.url.split('?')[0], title: document.title.slice(0, 200), text: words(main).replace(/\s+/g, ' ').slice(0, 3000),
    }) }).catch(() => {});
}
onMounted(() => { window.addEventListener('keydown', onKey); poll(); report = setInterval(reportScreen, 8000); setTimeout(reportScreen, 1500); });
onBeforeUnmount(() => clearInterval(report));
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
.talk, .ask { position: fixed; z-index: 90; background: var(--gov-surface, Canvas); color: var(--gov-fg, CanvasText);
    border: 1px solid var(--gov-border-strong, currentColor); border-radius: 1rem; box-shadow: var(--shadow-lg); }
.talk { inset-inline-end: 1.5rem; bottom: 6rem; width: min(38rem, 90vw); max-height: 55vh; overflow-y: auto; display: flex; flex-direction: column; gap: 0.5rem; padding: 0.9rem 1.1rem; text-align: start; font-size: 1.3rem; cursor: pointer; }
.talk.at-left { inset-inline-end: auto; inset-inline-start: 1.5rem; }
.talk.at-right { inset-inline-start: auto; inset-inline-end: 1.5rem; }
.talk.at-top { bottom: auto; top: 6rem; }
.th { font-size: 0.9rem; text-transform: uppercase; letter-spacing: 0.06em; opacity: 0.75; }
.you { align-self: flex-end; max-width: 92%; padding: 0.35rem 0.75rem; border-radius: 0.75rem; background: var(--gov-primary, Highlight); color: var(--gov-primary-fg, HighlightText); white-space: pre-wrap; overflow-wrap: anywhere; }
.you.live { outline: 2px dashed var(--gov-focus, Highlight); outline-offset: 2px; }
.rep { white-space: pre-wrap; overflow-wrap: anywhere; }
.ask { z-index: 95; left: 50%; bottom: 7rem; transform: translateX(-50%); width: min(48rem, 92vw); max-height: 75vh; overflow-y: auto; padding: 1.1rem 1.4rem; }
.ah { display: flex; gap: 0.6rem; align-items: center; font-size: 0.9rem; text-transform: uppercase; letter-spacing: 0.06em; opacity: 0.8; margin: 0; }
.risk { background: var(--gov-danger); color: var(--gov-primary-fg); border-radius: 0.5rem; padding: 0.1rem 0.5rem; }
.more { margin-inline-start: auto; }
.at { font-size: 1.6rem; line-height: 1.3; margin: 0.5rem 0; overflow-wrap: anywhere; }
.ad { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 28vh; overflow-y: auto; opacity: 0.85; font-size: 0.95rem; margin: 0 0 0.75rem; }
.row { display: flex; flex-wrap: wrap; gap: 0.6rem; margin-top: 0.6rem; }
.row button { flex: 1; }
.col { display: flex; flex-direction: column; gap: 0.5rem; }
.col button { text-align: start; }
.ask button { min-height: 3.2rem; padding: 0.5rem 1rem; border-radius: 0.75rem; border: 1px solid var(--gov-border, currentColor); background: transparent; color: inherit; font-size: 1.2rem; cursor: pointer; }
.ask button:focus-visible, .talk:focus-visible { outline: 3px solid var(--gov-focus, Highlight); outline-offset: 2px; }
.ask textarea { width: 100%; box-sizing: border-box; margin-top: 0.6rem; font: inherit; font-size: 1.1rem; padding: 0.6rem; border-radius: 0.75rem; border: 1px solid var(--gov-border, currentColor); background: transparent; color: inherit; }
.ask .hide { margin-top: 0.8rem; font-size: 0.95rem; min-height: 2.4rem; }
.err { color: var(--gov-danger); }
.ran { white-space: pre-line; }
</style>
