/* The assistant drawer state, shared by the nav button, the drawer and the node pages.
   The drawer is on every page. It carries the page the person is on, so the assistant
   can offer help that fits. Each message goes to the node (POST /node/assistant/chat).

   One conversation (W-0588). The thread is kept on the node, one conversation a person. A typed
   turn and a spoken turn from any device go to it. The drawer reads it from the node when it
   opens and asks again every few seconds while it is open, slower when nothing changes. The copy
   in this browser is only a cache, so the drawer opens with something to show. The cache is
   dropped when another person uses this browser. */
import { computed, ref, watch } from 'vue';
import { nextPollDelay } from '../lib/pollBackoff.js';
import { say } from '../lib/say.js';

const STORE = 'cga.assistant.thread';
/* Which conversation the cached thread is, whose it is, and the change mark the node gave for it. */
const STORE_CONVERSATION = 'cga.assistant.conversation';
/* A random name this browser gives itself, so a turn shows which device it came from. */
const STORE_DEVICE = 'cga.assistant.device';
const READ_URL = '/assistant-conversation';
/* The normal pace of the poll while the drawer is open. */
const POLL_MS = 4000;
/* A read that takes longer than this is given up, so a slow node is not held. */
const READ_TIMEOUT_MS = 8000;

/* The one item in front (W-0524). A page marks an item with data-assistant-item='{"kind":"task","id":"..."}'.
   The item the person last touched wins. With none touched, a page that shows exactly one marked item
   means that item. The node checks the id again before the assistant hears of it. */
const KINDS = ['task', 'event', 'contact', 'note'];
let touched = null;
function readItem(el) {
    try {
        const v = JSON.parse(el?.getAttribute('data-assistant-item') || 'null');
        return v && KINDS.includes(v.kind) && typeof v.id === 'string' && v.id ? { kind: v.kind, id: v.id } : null;
    } catch {
        return null;
    }
}
function noteTouch(e) {
    const el = e.target instanceof Element ? e.target.closest('[data-assistant-item]') : null;
    if (el) touched = el;
}
function itemNow() {
    if (touched && !touched.isConnected) touched = null;
    if (touched) return readItem(touched);
    const all = document.querySelectorAll('main [data-assistant-item]');
    return all.length === 1 ? readItem(all[0]) : null;
}
/* The item a detail page stated (W-0598, lib/thisItem.js): an election, a race, a bill, a petition, a case,
   an organization or a place. It is used when the person touched no marked item. The node reads it again by its id. */
const PAGE_KINDS = ['election', 'race', 'bill', 'petition', 'case', 'organization', 'place'];
function pageItemNow() {
    const v = typeof window !== 'undefined' ? window.__cgaThisItem : null;
    return v && PAGE_KINDS.includes(v.kind) && typeof v.id === 'string' && /^[0-9a-f-]{36}$/i.test(v.id) ? { kind: v.kind, id: v.id } : null;
}
/* For a page that has no element to mark: the attribute value for one item. */
export function assistantItem(kind, id) { return id ? JSON.stringify({ kind, id: String(id) }) : null; }

/* The pages this tab showed, newest last. Sent with a message so a short request follows the screen. Never stored. */
const trail = [];
function screenNow() {
    const path = window.location.pathname;
    if (trail[trail.length - 1] !== path) { trail.push(path); if (trail.length > 6) trail.shift(); }
    const main = document.querySelector('main')?.cloneNode(true);
    main?.querySelectorAll('nav, button, select, input, textarea, svg, script, style, [data-jarvis-card], [data-assistant-drawer], [data-voice-sealed]').forEach(n => n.remove());
    const voice = pageVoiceReport();
    // Work row W-1119: a call or a stream runs in this browser (kept by Components/Shell/DockHost.vue).
    const live = typeof window.__cgaLive === 'function' ? window.__cgaLive() : [];
    return { path, title: document.title.slice(0, 200), text: voice?.sealed ? '' : (main?.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 1500), trail: trail.slice(0, -1), item: itemNow() || pageItemNow(),
        ...(voice ? { voice } : {}), ...(live.length ? { live } : {}) };
}
/* Work row W-1027: the labelled controls of the page in front, each a name and a kind, as the shell reads them
   (lib/pageVoice.js, kept on window.__cgaPageVoice by Components/Shell/PageVoice.vue). They ride with a turn so a
   page command typed or said in the drawer acts on this page, as on a box display. The node holds them one minute
   and stores them nowhere. A page that shows a ballot is sealed: it sends no text. */
function pageVoiceReport() {
    try {
        const read = typeof window !== 'undefined' ? window.__cgaPageVoice : null;
        const v = typeof read === 'function' ? read() : null;
        return v && typeof v === 'object' && Array.isArray(v.controls) ? { sealed: !!v.sealed, controls: v.controls.slice(0, 150) } : null;
    } catch {
        return null;
    }
}
/* Work row W-1027: the node answered a page command. This page runs it (the event "jarvis:act" with act "page",
   which lib/pageVoice.js listens for), so the control is pressed, opened, set or focused here. */
export function givePageAct(arg) {
    if (typeof arg !== 'string' || arg === '' || typeof window === 'undefined' || typeof window.dispatchEvent !== 'function') return false;
    const Ev = window.CustomEvent;
    if (typeof Ev !== 'function') return false;
    window.dispatchEvent(new Ev('jarvis:act', { detail: { act: 'page', arg } }));
    return true;
}
/* Work row W-0962: the node answered the words of a ballot said with the person's own ballot page in front. The page
   shows the order or the mark (the event "jarvis:act" with act "ballot"; lib/ballotVoice.js reads it on the page).
   It is given to the page only: nothing of it is put in the thread or in a store. */
export function giveBallotAct(act) {
    if (!act || typeof act !== 'object' || typeof window === 'undefined' || typeof window.dispatchEvent !== 'function') return false;
    const Ev = window.CustomEvent;
    if (typeof Ev !== 'function') return false;
    window.dispatchEvent(new Ev('jarvis:act', { detail: { act: 'ballot', arg: act } }));
    return true;
}
if (typeof document !== 'undefined') {
    document.addEventListener('pointerdown', noteTouch, true);
    document.addEventListener('focusin', noteTouch, true);
}
if (typeof document !== 'undefined') document.addEventListener('inertia:navigate', () => { touched = null; const p = window.location.pathname; if (trail[trail.length - 1] !== p) { trail.push(p); if (trail.length > 6) trail.shift(); } });
const isOpen = ref(false);
/* Work row W-0916: the card a phone notice opened the drawer on. It shows above the thread until it is decided. */
const cardInFront = ref(null);
const CARD_PARAM = 'assistant_card';
/** Work row W-0916: the id of the card an address names (?assistant_card=<id>), or null. */
export function cardFromAddress(url) {
    try {
        const id = new URL(String(url ?? ''), 'http://x').searchParams.get(CARD_PARAM);
        return id && /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(id) ? id.toLowerCase() : null;
    } catch {
        return null;
    }
}
const listening = ref(false);
const thread = ref(load());
const conversation = ref(loadConversation());
/* True while a read from the node is under way. */
const syncing = ref(false);
/* The last words the microphone heard, so a turn sent from them is marked as spoken. */
let lastHeard = null;
/* Work row W-0867: the closed token of the guide the typed chat runs (App\Services\Flows\Spoken\TypedGuides).
   It lives in this tab's memory only: never in the stored thread, never in the browser's storage. */
let guideToken = null;
/* A web address of this node the answer opens on this screen (the guide a typed turn started). */
const openHere = (href) => {
    if (typeof href !== 'string' || !/^\/(?!\/)/.test(href) || typeof window === 'undefined') return;
    // The drawer (Components/Node/AssistantDrawer.vue) visits it with the Inertia router.
    const Ev = window.CustomEvent;
    if (typeof window.dispatchEvent === 'function' && typeof Ev === 'function') window.dispatchEvent(new Ev('assistant:open', { detail: { href } }));
};

function loadConversation() {
    try {
        const v = JSON.parse(window.localStorage.getItem(STORE_CONVERSATION) || 'null');
        return v && typeof v === 'object' ? { owner: v.owner ?? null, id: v.id ?? null, rev: v.rev ?? null } : { owner: null, id: null, rev: null };
    } catch {
        return { owner: null, id: null, rev: null };
    }
}
function keepConversation() {
    try { window.localStorage.setItem(STORE_CONVERSATION, JSON.stringify(conversation.value)); } catch { /* storage blocked */ }
}

/* This device, as the node stores it with a turn: a random id made here, and the device mode the shell stamped. */
function deviceNow() {
    let id = null;
    try {
        id = window.localStorage.getItem(STORE_DEVICE);
        if (!id) {
            id = 'b-' + Math.random().toString(36).slice(2, 12) + Date.now().toString(36);
            window.localStorage.setItem(STORE_DEVICE, id);
        }
    } catch { /* storage blocked: the turn carries no device id */ }
    return { id, kind: document.documentElement?.dataset?.device || 'other' };
}

/* One turn from the node as a line of the thread. */
function lineFrom(turn) {
    return {
        id: turn.id, role: turn.role === 'assistant' ? 'assistant' : 'user', text: turn.text || '', at: turn.at, stored: true,
        channel: turn.channel || 'typed', device_id: turn.device_id || null, device_kind: turn.device_kind || 'other',
        mode: turn.mode ?? undefined, tool: turn.tool ?? undefined, denied: turn.denied ?? undefined,
        ...(turn.pictured ? { pictured: true } : {}), ...(turn.ran ? { ran: true } : {}),
        ...(turn.picture ? { picture: turn.picture } : {}), ...(turn.approval ? { approval: turn.approval } : {}),
    };
}

/* Put what the node answered into the thread. A line this browser already shows keeps what only
   this browser knows about it (a decision made here, the page it was asked from). A line that is
   still waiting for its answer, or that failed to send after the newest stored turn, stays at the end. */
function applyThread(data) {
    if (!data || data.changed === false) return false;
    if (data.id === null || data.id === undefined) {
        // The node holds no conversation. A thread that came from the node is gone; one that never left this browser stays.
        const had = conversation.value.id !== null;
        conversation.value = { owner: conversation.value.owner, id: null, rev: null };
        keepConversation();
        if (had) thread.value = thread.value.filter(m => m.pending);
        return had;
    }
    const mine = new Map(thread.value.map(m => [m.id, m]));
    const turns = Array.isArray(data.turns) ? data.turns : [];
    const newest = turns.length ? String(turns[turns.length - 1].at || '') : '';
    const lines = turns.map(turn => {
        const here = mine.get(turn.id);
        const line = lineFrom(turn);
        // An approval the node no longer returns is decided or timed out. A decision made here keeps its line.
        return here ? { ...here, ...line, ...(here.approval && !line.approval && here.decision ? { approval: here.approval } : {}) } : line;
    });
    const known = new Set(turns.map(turn => turn.id));
    const waiting = thread.value.filter(m => !known.has(m.id) && (m.pending || m.sending || (m.unsent && String(m.at || '').replace('T', ' ') > newest.replace('T', ' '))));
    thread.value = [...lines, ...waiting];
    conversation.value = { owner: conversation.value.owner, id: data.id, rev: data.rev ?? null };
    keepConversation();
    return true;
}

/* Read the conversation from the node. The change mark goes with the request, so an unchanged
   conversation costs one small answer. Never throws. */
async function sync() {
    if (syncing.value || !window.axios?.get) return { ok: false, changed: false, tookMs: 0 };
    syncing.value = true;
    const started = Date.now();
    try {
        const params = conversation.value.id && conversation.value.rev ? { rev: conversation.value.rev } : {};
        const { data } = await window.axios.get(READ_URL, { params, timeout: READ_TIMEOUT_MS });
        // While a turn of this browser waits for its answer the thread is left alone. The next read brings both.
        const busy = thread.value.some(m => m.pending);
        const changed = busy ? false : applyThread(data);
        return { ok: true, changed, tookMs: Date.now() - started };
    } catch {
        return { ok: false, changed: false, tookMs: Date.now() - started };
    } finally {
        syncing.value = false;
    }
}

/* The poll. It runs only while the drawer is open and the page is in front. It keeps its normal
   pace while turns arrive, waits longer when nothing changes, and much longer after a slow answer. */
let pollTimer = null;
let pollWait = POLL_MS;
const later = (fn, ms) => (typeof setTimeout === 'function' ? setTimeout(fn, ms) : null);
function stopPoll() {
    if (pollTimer !== null && typeof clearTimeout === 'function') clearTimeout(pollTimer);
    pollTimer = null;
}
async function pollOnce() {
    pollTimer = null;
    if (!isOpen.value) return;
    const hidden = typeof document !== 'undefined' && document.visibilityState === 'hidden';
    const answer = hidden ? { ok: true, changed: false, tookMs: 0 } : await sync();
    if (!isOpen.value) return;
    pollWait = nextPollDelay(POLL_MS, pollWait, answer);
    pollTimer = later(pollOnce, pollWait);
}
/* Read now and start the pace again. Used when the drawer opens and after this browser sends a turn. */
function pollNow() {
    stopPoll();
    pollWait = POLL_MS;
    if (isOpen.value) pollOnce();
}
watch(isOpen, open => { if (open) pollNow(); else stopPoll(); });

function load() {
    try {
        const raw = window.localStorage.getItem(STORE);
        const parsed = raw ? JSON.parse(raw) : [];
        // Lane wi-voice-state-card: a confirmation card is shown for the live turn only, never again after a reload.
        return Array.isArray(parsed) ? parsed.slice(-60).map(({ result, ...m }) => ({ ...m, deciding: false })) : [];
    } catch {
        return [];
    }
}
watch(thread, v => {
    try { window.localStorage.setItem(STORE, JSON.stringify(v.slice(-60))); } catch { /* storage blocked */ }
}, { deep: true });

/* Suggested starts by area, each a catalogue key and its English text. The first matching prefix wins. */
const SUGGESTIONS = [
    ['/workspace/tasks/', [['c_pagewords.ask_task_blocked', 'What is blocked on my list?'], ['c_pagewords.ask_task_mine', 'Which tasks are given to me?']]],
    ['/workspace/tasks', [['c_pagewords.ask_task_add', 'Add a task for tomorrow'], ['c_pagewords.ask_task_overdue', 'What is overdue?']]],
    ['/workspace/calendar', [['c_pagewords.ask_today', 'What is on today?'], ['c_pagewords.ask_free_hour', 'Find a free hour this week']]],
    ['/workspace/contacts', [['c_pagewords.ask_follow_up', 'Who needs a follow-up?'], ['c_pagewords.ask_find_contact', 'Find a contact']]],
    ['/workspace/inbox', [['c_pagewords.ask_inbox_summary', 'Summarize my inbox'], ['c_pagewords.ask_inbox_reply', 'Draft a reply']]],
    // W-1114: the pages of the social media manager. Each question is one that App\Services\Assistant\Publish\SocialTools answers.
    ['/workspace/post-archive', [['c_pagewords.ask_archive', 'What is in my archive?'], ['c_pagewords.ask_post_figures', 'How are my posts doing?']]],
    ['/workspace/post-figures', [['c_pagewords.ask_post_figures', 'How are my posts doing?'], ['c_pagewords.ask_ads', 'How are my ads doing?']]],
    ['/workspace/ads', [['c_pagewords.ask_ads', 'How are my ads doing?'], ['c_pagewords.ask_ad_stop', 'Stop my ad']]],
    ['/settings/open-profile', [['c_pagewords.ask_open_profile', 'Who follows my open profile?']]],
    ['/connections', [['c_pagewords.ask_keys_unused', 'Which keys have I not used lately?']]],
    ['/node/data', [['c_pagewords.ask_data_read', 'What may the assistant read here?'], ['c_pagewords.ask_data_calendar', 'Who can see my calendar?']]],
    ['/node/sharing', [['c_pagewords.ask_link_grant', 'Explain this link grant'], ['c_pagewords.ask_lending', 'What am I lending?']]],
    ['/node/bundles', [['c_pagewords.ask_tools_fit', 'Which tools fit this box?'], ['c_pagewords.ask_monitoring', 'What does monitoring add?']]],
    ['/node', [['c_pagewords.ask_box_hosts', 'What does this box host?']]],
    ['/legislature', [['c_pagewords.ask_bill_summary', 'Summarize the bill in front of me']]],
    ['/elections', [['c_pagewords.ask_ballot', 'Explain my ballot']]],
    ['/organizations', [['c_pagewords.ask_org_roles', 'What are my roles here?']]],
];
const GENERAL_SUGGESTIONS = [['c_pagewords.ask_page_do', 'What can you do on this page?'], ['c_pagewords.ask_page_read', 'What may you read for me?']];

function speechCtor() {
    return typeof window !== 'undefined' ? (window.SpeechRecognition || window.webkitSpeechRecognition || null) : null;
}

let recognizer = null;

export function useAssistant() {
    const speechSupported = computed(() => !!speechCtor());

    /* The drawer says who is signed in. A cached thread of another person is dropped before it is shown. */
    function attach(owner) {
        const who = owner ? String(owner) : null;
        if (conversation.value.owner === who) return;
        thread.value = [];
        conversation.value = { owner: who, id: null, rev: null };
        keepConversation();
    }

    function open() { isOpen.value = true; }
    /* Work row W-0916: open the drawer on one waiting card. A card that is decided or gone says so. */
    async function openOnCard(id) {
        if (!id) return false;
        isOpen.value = true;
        if (cardInFront.value?.approval?.id === id) return true;
        try {
            const { data } = await window.axios.get('/workspace/overlay/card/' + id, { timeout: READ_TIMEOUT_MS });
            cardInFront.value = { id: 'card-' + id, role: 'assistant', text: '', approval: data };
            return true;
        } catch {
            cardInFront.value = { id: 'card-' + id, role: 'assistant', text: '', approval: { id, title: '' }, decision: 'gone' };
            return false;
        }
    }
    function close() { isOpen.value = false; stopListening(); }
    function toggle() { isOpen.value ? close() : open(); }

    function suggestionsFor(path) {
        const hit = SUGGESTIONS.find(([prefix]) => path === prefix || path.startsWith(prefix + '/') || path.startsWith(prefix + '?'));
        return (hit ? hit[1] : GENERAL_SUGGESTIONS).map(([key, english]) => say(key, english));
    }

    /* One turn: show the person's words, then the node's reply (W-0523). A failed call
       says so in the thread and nothing else is lost. A picture of the screen (W-0566) rides beside
       the screen text, only when the person just agreed to share it. The thread keeps a mark that a
       picture was shared, never the picture. */
    async function send(text, context, picture = null) {
        const body = (text || '').trim();
        if (!body) return;
        // Words the microphone just heard, sent as they were heard, are a spoken turn.
        const spoken = !!lastHeard && lastHeard.text === body && Date.now() - lastHeard.at < 60000;
        lastHeard = null;
        const channel = spoken ? 'spoken' : 'typed';
        const history = thread.value.filter(m => !m.pending).slice(-12).map(m => ({ role: m.role, text: m.text }));
        thread.value.push({ id: Date.now().toString(36) + thread.value.length, role: 'user', text: body, at: new Date().toISOString(), context, sending: true, channel, ...(picture ? { pictured: true } : {}) });
        const mine = thread.value[thread.value.length - 1];
        thread.value.push({ id: Date.now().toString(36) + 'a' + thread.value.length, role: 'assistant', at: new Date().toISOString(), pending: true, text: '' });
        const slot = thread.value[thread.value.length - 1];
        try {
            const { data } = await window.axios.post('/node/assistant/chat', { message: body, history, screen: screenNow(), channel, device: deviceNow(),
                ...(guideToken ? { guide: guideToken } : {}),
                ...(picture ? { picture: { data: picture.data, type: picture.type, consent: true, keep: !!picture.keep } } : {}) });
            // Work row W-0867: a guide answered. Its token goes with the next turn; the guide it started opens on this screen.
            // Work row W-0962: a ballot turn on the person's own ballot page keeps the token of its guide too.
            guideToken = ['flw_guide', 'flw_ballot_page'].includes(data.tool) && typeof data.guide === 'string' && data.guide ? data.guide : null;
            if (data.tool === 'flw_guide' && data.open) openHere(data.open);
            // The node stored both lines. They take the node's ids, so the next read matches them to these lines.
            if (data.conversation?.id) {
                if (data.conversation.said) mine.id = data.conversation.said;
                if (data.conversation.answer) slot.id = data.conversation.answer;
                mine.stored = slot.stored = true;
                if (conversation.value.id !== data.conversation.id) {
                    conversation.value = { owner: conversation.value.owner, id: data.conversation.id, rev: null };
                    keepConversation();
                }
            }
            slot.text = data.text;
            slot.mode = data.mode;
            slot.tool = data.tool;
            // W-0602: a ballot tool answered. The words that named the choices leave this browser's thread and its
            // stored copy now. The node stores the same sentence in their place.
            // Work row W-0962: the same for the words of a ballot said with the ballot page in front (flw_ballot_page).
            if (/^(?:blt_|flw_ballot_page$)/.test(data.tool || '')) mine.text = say('c_pagewords.ballot_words_hidden', 'A ballot choice. It is not kept in the conversation.');
            slot.denied = data.denied;
            // Lane typed-relay: what answered, and the note when the main box did not answer (lib/answeredBy.js).
            if (data.answered_by) slot.answered_by = data.answered_by;
            if (data.answered_model) slot.answered_model = data.answered_model;
            if (data.relay_note) slot.relay_note = data.relay_note;
            // Lane voice-sounds (W-0731): a spoken turn says how to confirm it: a sound, a sentence or both (lib/voiceSounds.js).
            if (data.confirm) slot.confirm = data.confirm;
            // Lane wi-voice-state-card: the record the turn made or changed, for the confirmation card.
            if (data.result) slot.result = data.result;
            // Work row W-0917: in the car a card is answered by voice in a window, or on the phone (lib/carReply.js).
            if (data.car && typeof data.car === 'object') slot.car = { approve: data.car.approve === 'voice' ? 'voice' : 'phone', seconds: Number(data.car.seconds) || 0 };
            // Work row W-0914: a room act ("raise my hand", "mute me") goes to the live civic room page in front, which does it.
            // The event is the spoken act "room" of lib/spokenAct.js; lib/roomActs.js lists the acts the page takes.
            if (typeof data.room_act === 'string' && !data.denied && typeof window.dispatchEvent === 'function') {
                window.dispatchEvent(new CustomEvent('jarvis:act', { detail: { act: 'room', arg: data.room_act } }));
            }
            // Work row W-1119: an act of the running call or of a stream goes to the shell (lib/callWindowActs.js).
            if (typeof data.call_act === 'string' && !data.denied && typeof window.dispatchEvent === 'function') {
                window.dispatchEvent(new CustomEvent('jarvis:act', { detail: { act: 'call_window', arg: data.call_act } }));
            }
            // Work row W-1027: a command of the page in front. A control that files only gets the focus here; it is pressed
            // after its approval card is approved (decide).
            if (typeof data.page_act === 'string') givePageAct(data.page_act);
            // Work row W-0962: the ballot page in front shows the order or the mark the words named (lib/ballotVoice.js).
            // It goes to the page only. The thread and its stored copy never hold it.
            if (data.ballot_page && typeof data.ballot_page === 'object') giveBallotAct(data.ballot_page);
            // Lane wj-typed-acts: an action no brain could do names the page where the person does it. Only a path of this node.
            if (typeof data.page?.link === 'string' && /^\/(?!\/)/.test(data.page.link)) slot.page = { title: String(data.page.title || data.page.link), link: data.page.link };
            // A tool that needs a yes: the request rides with the reply, and the drawer shows its card.
            if (data.denied === 'approval-pending' && data.approval?.id) slot.approval = data.approval;
            // What became of a shared picture: whether the model saw it, and where it is when the person kept it.
            if (data.picture) slot.picture = { seen: !!data.picture.seen, kept: data.picture.kept || null, keep_problem: data.picture.keep_problem || null };
        } catch {
            slot.text = say('c_pagewords.box_no_answer', 'The box did not answer. Check your connection and try again.');
            mine.unsent = slot.unsent = true;
        }
        delete mine.sending;
        slot.pending = false;
        // Turns from other devices may have arrived in between. The open drawer reads the node now.
        pollNow();
    }

    /* Approve or reject the request on one message (W-0524). The same call the screen card makes.
       An approved tool runs once on the node, and its answer joins the thread. A request that was
       already decided elsewhere, or ran out of time, says so. */
    async function decide(message, approve) {
        if (!message?.approval?.id || message.decision || message.deciding) return;
        message.deciding = true;
        message.failed = false;
        try {
            const { data } = await window.axios.post('/workspace/overlay/decide', { id: message.approval.id, approve });
            message.decision = approve ? 'approved' : 'rejected';
            // Work row W-1027: the approved card was the press of a control that files. The page presses it now, once.
            if (approve && typeof data.page_act === 'string') givePageAct(data.page_act);
            if (approve && data.ran) {
                thread.value.push({ id: Date.now().toString(36) + 'r' + thread.value.length, role: 'assistant', at: new Date().toISOString(), text: data.ran, tool: message.tool, ran: true,
                    ...(data.ran_result ? { result: data.ran_result } : {}) });
            }
        } catch (e) {
            if (e?.response?.status === 409) message.decision = 'gone';
            else message.failed = true;
        }
        message.deciding = false;
    }

    /* Empties the copy in this browser only. The conversation on the node is not touched. */
    function clear() { thread.value = []; }

    /* Start a new conversation on the node. The one before it stays in the person's saved conversations. */
    async function startNew() {
        try {
            const { data } = await window.axios.post(READ_URL + '/new', {}, { timeout: READ_TIMEOUT_MS });
            thread.value = [];
            applyThread({ ...data, changed: true });
            return true;
        } catch {
            return false;
        }
    }

    /* Delete this conversation and all of its turns on the node, and the copy in this browser. */
    async function removeConversation() {
        if (!conversation.value.id) { thread.value = []; return true; }
        try {
            const { data } = await window.axios.delete(READ_URL + '/' + conversation.value.id, { timeout: READ_TIMEOUT_MS });
            thread.value = [];
            conversation.value = { owner: conversation.value.owner, id: null, rev: null };
            keepConversation();
            applyThread({ ...data, changed: true });
            return true;
        } catch {
            return false;
        }
    }

    /* Browser speech to text. Fills the composer through onText. */
    function startListening(onText, lang) {
        const C = speechCtor();
        if (!C || listening.value) return false;
        recognizer = new C();
        recognizer.lang = lang || document.documentElement.lang || 'en-US';
        recognizer.interimResults = true;
        recognizer.continuous = false;
        recognizer.onresult = e => {
            const heard = Array.from(e.results).map(r => r[0].transcript).join(' ');
            lastHeard = { text: heard.trim(), at: Date.now() };
            onText(heard);
        };
        recognizer.onend = () => { listening.value = false; recognizer = null; };
        recognizer.onerror = () => { listening.value = false; recognizer = null; };
        listening.value = true;
        recognizer.start();
        return true;
    }
    function stopListening() {
        try { recognizer?.stop(); } catch { /* already stopped */ }
        listening.value = false;
    }

    return { cardInFront, openOnCard, isOpen, thread, conversation, syncing, listening, speechSupported, open, close, toggle, attach, sync, send, decide, clear, startNew, removeConversation, suggestionsFor, startListening, stopListening };
}
