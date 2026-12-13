/* The assistant drawer state, shared by the nav button, the drawer and the node pages.
   The drawer is on every page. It carries the page the person is on, so the assistant
   can offer help that fits. Each message goes to the node (POST /node/assistant/chat). The
   thread is also kept in this browser. */
import { computed, ref, watch } from 'vue';

const STORE = 'cga.assistant.thread';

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
/* For a page that has no element to mark: the attribute value for one item. */
export function assistantItem(kind, id) { return id ? JSON.stringify({ kind, id: String(id) }) : null; }

/* The pages this tab showed, newest last. Sent with a message so a short request follows the screen. Never stored. */
const trail = [];
function screenNow() {
    const path = window.location.pathname;
    if (trail[trail.length - 1] !== path) { trail.push(path); if (trail.length > 6) trail.shift(); }
    const main = document.querySelector('main')?.cloneNode(true);
    main?.querySelectorAll('nav, button, select, input, textarea, svg, script, style, [data-jarvis-card], [data-assistant-drawer]').forEach(n => n.remove());
    return { path, title: document.title.slice(0, 200), text: (main?.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 1500), trail: trail.slice(0, -1), item: itemNow() };
}
if (typeof document !== 'undefined') {
    document.addEventListener('pointerdown', noteTouch, true);
    document.addEventListener('focusin', noteTouch, true);
}
if (typeof document !== 'undefined') document.addEventListener('inertia:navigate', () => { touched = null; const p = window.location.pathname; if (trail[trail.length - 1] !== p) { trail.push(p); if (trail.length > 6) trail.shift(); } });
const isOpen = ref(false);
const listening = ref(false);
const thread = ref(load());

function load() {
    try {
        const raw = window.localStorage.getItem(STORE);
        const parsed = raw ? JSON.parse(raw) : [];
        return Array.isArray(parsed) ? parsed.slice(-60).map(m => ({ ...m, deciding: false })) : [];
    } catch {
        return [];
    }
}
watch(thread, v => {
    try { window.localStorage.setItem(STORE, JSON.stringify(v.slice(-60))); } catch { /* storage blocked */ }
}, { deep: true });

/* Suggested starts by area. The first matching prefix wins. */
const SUGGESTIONS = [
    ['/workspace/tasks', ['Add a task for tomorrow', 'What is overdue?']],
    ['/workspace/calendar', ['What is on today?', 'Find a free hour this week']],
    ['/workspace/contacts', ['Who needs a follow-up?', 'Find a contact']],
    ['/workspace/inbox', ['Summarize my inbox', 'Draft a reply']],
    ['/connections', ['Which keys have I not used lately?']],
    ['/node/data', ['What may the assistant read here?', 'Who can see my calendar?']],
    ['/node/sharing', ['Explain this link grant', 'What am I lending?']],
    ['/node/bundles', ['Which tools fit this box?', 'What does monitoring add?']],
    ['/node', ['What does this node host?']],
    ['/legislature', ['Summarize the bill in front of me']],
    ['/elections', ['Explain my ballot']],
    ['/organizations', ['What are my roles here?']],
];

function speechCtor() {
    return typeof window !== 'undefined' ? (window.SpeechRecognition || window.webkitSpeechRecognition || null) : null;
}

let recognizer = null;

export function useAssistant() {
    const speechSupported = computed(() => !!speechCtor());

    function open() { isOpen.value = true; }
    function close() { isOpen.value = false; stopListening(); }
    function toggle() { isOpen.value ? close() : open(); }

    function suggestionsFor(path) {
        const hit = SUGGESTIONS.find(([prefix]) => path === prefix || path.startsWith(prefix + '/') || path.startsWith(prefix + '?'));
        return hit ? hit[1] : ['What can you do on this page?', 'What may you read for me?'];
    }

    /* One turn: show the person's words, then the node's reply (W-0523). A failed call
       says so in the thread and nothing else is lost. A picture of the screen (W-0566) rides beside
       the screen text, only when the person just agreed to share it. The thread keeps a mark that a
       picture was shared, never the picture. */
    async function send(text, context, picture = null) {
        const body = (text || '').trim();
        if (!body) return;
        const history = thread.value.filter(m => !m.pending).slice(-12).map(m => ({ role: m.role, text: m.text }));
        thread.value.push({ id: Date.now().toString(36) + thread.value.length, role: 'user', text: body, at: new Date().toISOString(), context, ...(picture ? { pictured: true } : {}) });
        thread.value.push({ id: Date.now().toString(36) + 'a' + thread.value.length, role: 'assistant', at: new Date().toISOString(), pending: true, text: '' });
        const slot = thread.value[thread.value.length - 1];
        try {
            const { data } = await window.axios.post('/node/assistant/chat', { message: body, history, screen: screenNow(),
                ...(picture ? { picture: { data: picture.data, type: picture.type, consent: true, keep: !!picture.keep } } : {}) });
            slot.text = data.text;
            slot.mode = data.mode;
            slot.tool = data.tool;
            slot.denied = data.denied;
            // A tool that needs a yes: the request rides with the reply, and the drawer shows its card.
            if (data.denied === 'approval-pending' && data.approval?.id) slot.approval = data.approval;
            // What became of a shared picture: whether the model saw it, and where it is when the person kept it.
            if (data.picture) slot.picture = { seen: !!data.picture.seen, kept: data.picture.kept || null, keep_problem: data.picture.keep_problem || null };
        } catch {
            slot.text = 'The node did not answer. Check your connection and try again.';
        }
        slot.pending = false;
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
            if (approve && data.ran) {
                thread.value.push({ id: Date.now().toString(36) + 'r' + thread.value.length, role: 'assistant', at: new Date().toISOString(), text: data.ran, tool: message.tool, ran: true });
            }
        } catch (e) {
            if (e?.response?.status === 409) message.decision = 'gone';
            else message.failed = true;
        }
        message.deciding = false;
    }

    function clear() { thread.value = []; }

    /* Browser speech to text. Fills the composer through onText. */
    function startListening(onText, lang) {
        const C = speechCtor();
        if (!C || listening.value) return false;
        recognizer = new C();
        recognizer.lang = lang || document.documentElement.lang || 'en-US';
        recognizer.interimResults = true;
        recognizer.continuous = false;
        recognizer.onresult = e => onText(Array.from(e.results).map(r => r[0].transcript).join(' '));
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

    return { isOpen, thread, listening, speechSupported, open, close, toggle, send, decide, clear, suggestionsFor, startListening, stopListening };
}
