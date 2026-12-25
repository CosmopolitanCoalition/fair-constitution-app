<script setup>
/**
 * W-1113: the Assistants page. The list of the assistants a person can use, the open conversation,
 * and a side panel with how the open assistant is set. The address can name what to open:
 * ?assistant=, &conversation=, ?new=1 for the form of a new one, and ?owner_kind=&owner_id= for the
 * assistants of one household, organization or community.
 *
 * The box decides every right on every request. When a right ends while the page is open, the
 * conversation leaves the screen and the list is read again.
 */
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import FlowLaunchCards from '@/Components/Flows/FlowLaunchCards.vue';
import Btn from '@/Components/Ui/Btn.vue';
import AssistantList from '@/Components/Assistant/Sessions/AssistantList.vue';
import AssistantMaker from '@/Components/Assistant/Sessions/AssistantMaker.vue';
import AssistantPanel from '@/Components/Assistant/Sessions/AssistantPanel.vue';
import AssistantRules from '@/Components/Assistant/Sessions/AssistantRules.vue';
import AssistantTalk from '@/Components/Assistant/Sessions/AssistantTalk.vue';
import { asMessages, asThread, ownerLine, threadPath } from '@/lib/assistants.js';
import { csrfFetch } from '@/lib/csrf';
import { joinNewest, joinOlder } from '@/lib/savedChat';
import { useSpoken } from '@/lib/spokenAct';
import { wapi } from '@/lib/workspaceApi';

const props = defineProps({
    /** What the address asks for: { assistant, conversation, make, ownerKind, ownerId }. */
    open: { type: Object, default: () => ({}) },
});
const { t } = useI18n();
const busy = ref(false), sending = ref(false), error = ref(''), notice = ref('');
const shelf = ref(null), find = ref(''), archive = ref(false);
const thread = ref(null), conversations = ref([]);
/* The assistant with no conversation yet, or null. A new saved chat has neither, only the way it is kept. */
const waiting = ref(null), keepNew = ref('');
const card = ref(null), link = ref(null), draft = ref('');
const view = ref('list'), panel = ref(false), rules = ref(false);
const talk = ref(null);

const shown = computed(() => thread.value || (waiting.value ? { assistant: waiting.value, conversation: null, messages: [], older: false, meter: null, brain: waiting.value.brain || '' } : null));
const current = computed(() => (thread.value?.main ? 'main' : shown.value?.assistant?.id || ''));
const title = computed(() => (shown.value ? shown.value.assistant?.name || shown.value.conversation?.title || t('c_assistants.main')
    : t(keepNew.value ? 'c_assistants.new_throwaway' : 'c_assistants.new_chat')));
const makeOwner = computed(() => (props.open.ownerKind && props.open.ownerId ? `${props.open.ownerKind}:${props.open.ownerId}` : ''));

const ownerHeading = computed(() => (makeOwner.value ? ownerLine(shelf.value?.data[0]?.owner, t) : ''));

/* One request at a time. A 403 or a 404 means that a right or the thing itself is gone. */
async function run(action) {
    busy.value = true; error.value = ''; notice.value = '';
    try { await action(); } catch (e) {
        error.value = e.message;
        if (e.status === 404) { clear(); view.value = 'list'; await loadList().catch(() => {}); }
    } finally { busy.value = false; }
}
function clear() { thread.value = null; waiting.value = null; conversations.value = []; card.value = null; link.value = null; keepNew.value = ''; }
/** The heading of what opened takes the focus, so the keyboard and a screen reader follow. */
const focusOn = (id) => nextTick(() => { if (typeof document !== 'undefined') document.getElementById?.(id)?.focus?.(); });

async function loadList() {
    const q = new URLSearchParams();
    if (find.value) q.set('q', find.value);
    if (archive.value) q.set('archived', '1');
    const out = await wapi(`/assistants/shelf${q.size ? `?${q}` : ''}`);
    if (makeOwner.value && !find.value && !archive.value) {
        const of = await wapi(`/assistants?owner_kind=${props.open.ownerKind}&owner_id=${props.open.ownerId}`);
        out.data = of.data; out.main = null; out.more = false;
    }
    shelf.value = out;
}
const loadChats = async (a) => { conversations.value = a?.name ? (await wapi(`/assistants/${a.id}/conversations`)).data : []; };
async function openThread(main, id) {
    const out = asThread(main, await wapi(threadPath(main, id)));
    clear(); thread.value = out;
    await loadChats(out.assistant);
    talk.value?.toEnd();
}
/** An assistant opens at its newest conversation that this person may read. */
async function openAssistant(a, conversation = null) {
    const list = (await wapi(`/assistants/${a.id}/conversations`)).data;
    const pick = conversation || list.find((c) => c.can_read !== false)?.id;
    if (pick) return openThread(false, pick);
    const now = (await wapi(`/assistants/${a.id}`)).data;
    clear(); waiting.value = now; conversations.value = list;
}
const pick = (a) => run(async () => {
    if (a) await openAssistant(a); else await openThread(true, shelf.value.main.id);
    view.value = 'talk'; focusOn('ast-talk-h');
});
/** What the address asks for. */
async function follow(o) {
    if (o.make) { view.value = 'make'; return true; }
    if (!o.assistant) return false;
    await openAssistant({ id: o.assistant }, o.conversation);
    view.value = 'talk';

    return true;
}
onMounted(() => run(async () => {
    await loadList();
    if (await follow(props.open)) return;
    // The last used conversation opens beside the list. On a phone the list stays in front.
    const first = shelf.value.data[0];
    const main = shelf.value.main;
    if (first && !(main && main.updated_at > (first.last_used_at || ''))) await openAssistant(first);
    else if (main) await openThread(true, main.id);
}));
watch(() => props.open, (o) => run(async () => { await loadList(); await follow(o); }));

/** A new conversation starts on the box with its first message, so an empty one is never saved. */
function fresh(keep = '') { clear(); keepNew.value = keep; view.value = 'talk'; panel.value = false; focusOn('ast-talk-h'); }
const freshChat = () => run(async () => {
    const a = shown.value.assistant;
    const out = await wapi(`/assistants/${a.id}/conversations`, 'POST', {});
    await openThread(false, out.data.id);
});
async function begin() {
    if (thread.value) return;
    if (waiting.value) { thread.value = asThread(false, await wapi(`/assistants/${waiting.value.id}/conversations`, 'POST', {})); waiting.value = null; return; }
    const out = await wapi('/conversations', 'POST', keepNew.value ? { keep: keepNew.value } : {});
    // A box without the storage of the assistants keeps the plain saved chat.
    const main = !out.data.assistant_id;
    thread.value = asThread(main, main ? out : await wapi(threadPath(false, out.data.id)));
    keepNew.value = '';
}
const send = () => run(async () => {
    const text = draft.value.trim();
    if (!text) return;
    let before = [];
    sending.value = true;
    try {
        await begin();
        before = thread.value.messages;
        card.value = null; link.value = null;
        thread.value.messages = [...before, { id: 'pending', role: 'user', text, created_at: new Date().toISOString() }];
        draft.value = ''; talk.value?.toEnd();
        const { main, conversation } = thread.value;
        const out = await wapi(`${threadPath(main, conversation.id)}/messages`, 'POST', { message: text });
        take(before, asThread(main, out));
        if (out.reply?.approval) card.value = { ...out.reply.approval, decision: '', failed: false };
        link.value = out.reply?.page?.link ? out.reply.page : null;
    } catch (e) {
        // The words that were not sent go back into the box.
        if (thread.value) thread.value.messages = before;
        draft.value = draft.value || text;
        throw e;
    } finally { sending.value = false; }
    await loadList(); await loadChats(thread.value?.assistant);
});
/** The new state of the open conversation, with the older pages that were read still on the screen. */
function take(before, now) {
    const messages = joinNewest(before, now.messages);
    // The start of the conversation was reached before: the box says "older" about its own page only.
    const older = messages[0]?.id === now.messages[0]?.id ? now.older : thread.value.older;
    thread.value = { ...now, messages, older };
    talk.value?.toEnd();
}
async function again() {
    if (!thread.value) {
        if (waiting.value) waiting.value = (await wapi(`/assistants/${waiting.value.id}`)).data;
        return;
    }
    const { main, conversation, messages } = thread.value;
    take(messages, asThread(main, await wapi(threadPath(main, conversation.id))));
    await loadChats(thread.value.assistant);
}
const older = () => run(async () => {
    const { main, conversation, messages } = thread.value;
    const out = await wapi(`${threadPath(main, conversation.id)}?before=${messages[0].id}`);
    if (thread.value?.conversation.id !== conversation.id) return;
    await talk.value.keepPlace(() => { thread.value.messages = joinOlder(thread.value.messages, asMessages(out.messages)); thread.value.older = !!out.older; });
});
const keep = () => run(async () => {
    await wapi(`/assistants/${shown.value.assistant.id}`, 'PATCH', { keep: 'kept' });
    await again(); await loadList();
    notice.value = t('c_assistants.kept_done');
});
const decide = (approve) => run(async () => {
    const { main, conversation } = thread.value;
    const r = await csrfFetch('/workspace/overlay/decide', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: card.value.id, approve, ...(main ? {} : { conversation: conversation.id }) }) }, t);
    if (r.ok) { card.value = { ...card.value, failed: false, decision: approve ? 'approved' : 'rejected' }; await again(); } else if (r.status === 409) card.value = { ...card.value, decision: 'gone' };
    else card.value = { ...card.value, failed: true };
});
const make = (body) => run(async () => {
    const out = await wapi('/assistants', 'POST', body);
    archive.value = false; find.value = '';
    await loadList(); await openAssistant(out.data);
    view.value = 'talk'; focusOn('ast-talk-h');
});
const mark = (a, body) => run(async () => { await wapi(`/assistants/${a.id}/mark`, 'PUT', body); await loadList(); focusOn('ast-list-h'); });
const gone = (what) => run(async () => {
    const a = thread.value?.assistant;
    clear(); view.value = 'list'; panel.value = false;
    await loadList();
    if (what === 'conversation' && a?.name) { await openAssistant(a); view.value = 'talk'; }
    focusOn(view.value === 'talk' ? 'ast-talk-h' : 'ast-list-h');
});
const search = (words) => run(async () => { find.value = words; await loadList(); });
const showArchive = (on) => run(async () => { archive.value = on; await loadList(); });

useSpoken('chat', () => fresh());
useSpoken('draft', (text) => { draft.value = `${draft.value} ${text}`.trim(); });
</script>

<template>
    <MePage page="workspace-jarvis">
        <template #intro>{{ t('c_assistants.intro') }}</template>
        <template #actions>
            <Btn variant="primary" size="sm" icon="sparkles" :disabled="busy || !shelf" @click="view = 'make'">{{ t('c_assistants.new') }}</Btn>
            <Btn variant="secondary" size="sm" icon="plus" :disabled="busy" @click="fresh()">{{ t('c_assistants.new_chat') }}</Btn>
            <Btn v-if="shelf && shelf.ready" variant="ghost" size="sm" icon="clock" :disabled="busy" @click="fresh('throwaway')">{{ t('c_assistants.new_throwaway') }}</Btn>
            <Btn variant="ghost" size="sm" icon="book-open" :pressed="rules" @click="rules = !rules">{{ t('c_assistants.rules') }}</Btn>
        </template>

        <FlowLaunchCards surface="workspace.assistants" :level="2" />
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <p v-if="notice" role="status" class="muted">{{ notice }}</p>

        <AssistantMaker v-if="view === 'make' && shelf" :shelf="shelf" :busy="busy" :owner="shelf.owners.some((o) => `${o.kind}:${o.id}` === makeOwner) ? makeOwner : ''" @make="make" @cancel="view = 'list'" />
        <div v-else class="ast" :data-view="view" :data-panel="panel && shown ? 'open' : 'closed'">
            <AssistantList v-if="shelf" class="ast-side" :shelf="shelf" :current="current" :find="find" :archive="archive" :busy="busy" :heading="ownerHeading" :owned="!!makeOwner" @open="pick" @search="search" @archive="showArchive" @mark="mark" />
            <AssistantTalk ref="talk" v-model:draft="draft" class="ast-main" :thread="shown" :conversations="conversations" :title="title" :busy="busy" :sending="sending" :panel="panel" :card="card" :link="link"
                @send="send" @older="older" @conversation="(id) => id && run(() => openThread(false, id))" @fresh="freshChat" @keep="keep" @decide="decide" @panel="panel = !panel" @back="view = 'list'; focusOn('ast-list-h')" />
            <AssistantPanel v-if="panel && shown && shelf" class="ast-detail" :thread="shown" :shelf="shelf" @changed="run(async () => { await again(); await loadList(); })" @gone="gone" @open="(id) => run(() => openThread(false, id))" />
        </div>

        <AssistantRules v-if="rules" />
    </MePage>
</template>

<style scoped>
.ast { display: grid; grid-template-columns: minmax(14rem, 20rem) minmax(0, 1fr); gap: var(--space-4); align-items: start; }
.ast[data-panel="open"] { grid-template-columns: minmax(0, 4fr) minmax(0, 8fr) minmax(0, 5fr); }
/* No room for three columns: the details go under the conversation. */
@media (max-width: 80rem) {
    .ast[data-panel="open"] { grid-template-columns: minmax(14rem, 20rem) minmax(0, 1fr); }
    .ast[data-panel="open"] .ast-side { grid-row: span 2; }
}
/* A phone shows one part at a time: the list, or the conversation with a way back. */
@media (max-width: 48rem) {
    .ast, .ast[data-panel="open"] { grid-template-columns: minmax(0, 1fr); }
    .ast[data-panel="open"] .ast-side { grid-row: auto; }
    .ast[data-view="list"] .ast-main, .ast[data-view="list"] .ast-detail, .ast[data-view="talk"] .ast-side { display: none; }
}
</style>
