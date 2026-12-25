<script setup>
import { useSpoken } from '@/lib/spokenAct';
import { computed, nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import { parseTs, wapi } from '@/lib/workspaceApi';
import { answeredLabel, relayNote } from '@/lib/answeredBy';
import { brainChoices, joinNewest, joinOlder } from '@/lib/savedChat';
import Btn from '@/Components/Ui/Btn.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import Field from '@/Components/Ui/Field.vue';

const { t, locale } = useI18n();
const busy = ref(false), error = ref('');
const conversations = ref([]), messages = ref([]);
const current = ref(null);
const draft = ref('');
const memory = ref({ guide: [], decision: [] });
const showMemory = ref(false);
const threadEl = ref(null);

async function run(action) {
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const scroll = () => nextTick(() => { if (threadEl.value) threadEl.value.scrollTop = threadEl.value.scrollHeight; });
async function loadList() { conversations.value = (await wapi('/conversations')).data; }
async function open(id) {
    const out = await wapi(`/conversations/${id}`);
    pickUp(out.data); messages.value = out.messages; older.value = !!out.older; brains.value = out.brains || []; scroll();
}
// W-1113: a chat opens at its newest messages. The ones before them come one page at a time, on request.
const older = ref(false), readingOlder = ref(false);
const brains = ref([]);
const choices = computed(() => brainChoices(brains.value, chat.value.brain, t));
const showOlder = () => run(async () => {
    const id = current.value.id;
    const out = await wapi(`/conversations/${id}?before=${messages.value[0].id}`);
    if (current.value?.id !== id) return;
    const box = threadEl.value;
    const fromEnd = box ? box.scrollHeight - box.scrollTop : 0;
    // The log is quiet while older messages go in, so a screen reader does not read all of them aloud.
    readingOlder.value = true;
    await nextTick();
    messages.value = joinOlder(messages.value, out.messages); older.value = !!out.older;
    await nextTick();
    if (box) { box.scrollTop = box.scrollHeight - fromEnd; box.focus({ preventScroll: true }); }
    readingOlder.value = false;
});
async function loadMemory() {
    memory.value = {
        guide: (await wapi('/notes?section=guide')).data,
        decision: (await wapi('/notes?section=decision&limit=20')).data,
    };
}
onMounted(() => run(async () => {
    await loadList();
    if (conversations.value.length) await open(conversations.value[0].id);
}));

const fresh = () => run(async () => {
    const out = await wapi('/conversations', 'POST', {});
    await loadList(); await open(out.data.id);
});
const send = () => run(async () => {
    const text = draft.value.trim();
    if (!text) return;
    if (!current.value) {
        const out = await wapi('/conversations', 'POST', {});
        pickUp(out.data); messages.value = []; brains.value = out.brains || [];
    }
    const before = messages.value;
    messages.value = [...messages.value, { id: 'pending', role: 'user', body: text, created_at: new Date().toISOString() }];
    draft.value = ''; scroll();
    const out = await wapi(`/conversations/${current.value.id}/messages`, 'POST', { message: text });
    messages.value = joinNewest(before, out.messages);
    if (messages.value[0]?.id === out.messages[0]?.id) older.value = !!out.older;
    if (out.data) pickUp(out.data); scroll();
    await loadList();
});
const remove = c => run(async () => {
    await wapi(`/conversations/${c.id}`, 'DELETE');
    if (current.value?.id === c.id) { current.value = null; messages.value = []; older.value = false; }
    await loadList();
});
const chat = ref({ role_text: '', brain: '' });
const showChat = ref(false);
const pickUp = c => { current.value = c; chat.value = { role_text: c.role_text || '', brain: c.brain || '' }; };
const saveChat = () => run(async () => {
    // The model is sent only when it changed, so a chat whose connection is gone can still get a new role.
    const body = { role_text: chat.value.role_text || null };
    if (chat.value.brain !== (current.value.brain || '')) body.brain = chat.value.brain || null;
    pickUp((await wapi(`/conversations/${current.value.id}`, 'PATCH', body)).data);
    showChat.value = false;
});
const compact = () => run(async () => { pickUp((await wapi(`/conversations/${current.value.id}/compact`, 'POST', {})).data); });
const count = n => Number(n || 0).toLocaleString(locale.value);
const toggleMemory = () => run(async () => { showMemory.value = !showMemory.value; if (showMemory.value) await loadMemory(); });
const addGuide = ref('');
const saveGuide = () => run(async () => {
    await wapi('/notes', 'POST', { section: 'guide', body: addGuide.value });
    addGuide.value = ''; await loadMemory();
});
useSpoken('chat', () => fresh());
useSpoken('draft', text => { draft.value = `${draft.value} ${text}`.trim(); });
const when = m => parseTs(m.created_at).toLocaleTimeString(locale.value, { timeStyle: 'short' });
// Lane wb-turn-model: the small label under an answer that names what answered it.
const byLabel = m => answeredLabel(m, t);
</script>

<template>
    <MePage page="workspace-jarvis">
        <template #intro>{{ t('c_personal.jarvis_intro') }}</template>
        <template #actions>
            <Btn variant="primary" size="sm" :disabled="busy" @click="fresh"><Icon name="plus" size="sm" />{{ t('c_personal.jarvis_new') }}</Btn>
            <Btn variant="ghost" size="sm" :pressed="showMemory" @click="toggleMemory"><Icon name="book-open" size="sm" />{{ t('c_personal.jarvis_memory') }}</Btn>
        </template>

        <div class="jv">
            <section class="frame-card jv-list" aria-labelledby="jv-list-h">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="message-square" size="sm" /></span><h2 id="jv-list-h">{{ t('c_personal.jarvis_list') }}</h2></div>
                <EmptyState v-if="!conversations.length" icon="sparkles" :title="t('c_me.jv_none')" :body="t('c_me.jv_none_body')" />
                <ul v-else class="frame-list">
                    <li v-for="c in conversations" :key="c.id" class="frame-row" :class="{ on: current?.id === c.id }">
                        <Btn variant="row" class="jv-pick" :aria-current="current?.id === c.id ? 'true' : undefined" @click="run(() => open(c.id))">
                            <span class="frame-row-main">
                                <span class="frame-row-t">{{ c.title }}</span>
                                <span v-if="c.channel === 'voice'" class="frame-row-s">{{ t('c_me.jv_spoken') }}</span>
                            </span>
                        </Btn>
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="remove(c)"><Icon name="x" size="sm" /><span class="visually-hidden">{{ t('c_personal.ws_remove') }} {{ c.title }}</span></Btn>
                    </li>
                </ul>
            </section>

            <section class="frame-card jv-main" aria-labelledby="jv-thread">
                <div class="frame-card-head">
                    <span class="frame-mk sp-me" aria-hidden="true"><Icon name="sparkles" size="sm" /></span>
                    <h2 id="jv-thread">{{ current ? current.title : t('c_frame.assistant') }}</h2>
                    <Btn v-if="current" variant="ghost" size="sm" :pressed="showChat" @click="showChat = !showChat"><Icon name="sliders" size="sm" />{{ t('c_personal.jarvis_chat_settings') }}</Btn>
                </div>
                <template v-if="current">
                    <p class="muted jv-meta">
                        {{ t('c_me.jv_usage', { turns: count(current.turns), tin: count(current.tokens_in), tout: count(current.tokens_out) }) }}
                        <span v-if="current.compacted_count"> · {{ t('c_personal.jarvis_compacted', { n: count(current.compacted_count) }) }}</span>
                        <span v-if="current.fold_state === 'failed'"> · {{ t('c_personal.jarvis_fold_failed') }}</span>
                    </p>
                    <form v-if="showChat" class="me-form jv-settings" @submit.prevent="saveChat">
                        <Field :label="t('c_personal.jarvis_role')"><template #control="{ id }">
                            <textarea :id="id" v-model="chat.role_text" rows="3" maxlength="2000" :placeholder="t('c_personal.jarvis_role_hint')" class="field-input"></textarea>
                        </template></Field>
                        <Field :label="t('c_personal.jarvis_brain')"><template #control="{ id }">
                            <select :id="id" v-model="chat.brain" class="select">
                                <option value="">{{ t('c_personal.jarvis_brain_follow') }}</option>
                                <option v-for="b in choices" :key="b.key" :value="b.key">{{ b.label }}</option>
                            </select>
                        </template></Field>
                        <div class="me-seg">
                            <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.jarvis_save') }}</Btn>
                            <Btn variant="secondary" :disabled="busy" @click="compact">{{ t('c_personal.jarvis_compact') }}</Btn>
                        </div>
                        <details v-if="current.summary"><summary>{{ t('c_personal.jarvis_summary') }}</summary><p class="jv-summary">{{ current.summary }}</p></details>
                    </form>
                </template>
                <div tabindex="0" :aria-label="t('c_frame.scroll_box')" ref="threadEl" class="jv-thread" role="log" :aria-live="readingOlder ? 'off' : 'polite'">
                    <div v-if="older" class="jv-older"><Btn variant="secondary" size="sm" :disabled="busy" @click="showOlder">{{ t('c_personal.jarvis_older') }}</Btn></div>
                    <p v-if="!messages.length" class="muted">{{ t('c_personal.jarvis_empty') }}</p>
                    <div v-for="m in messages" :key="m.id" class="jv-msg" :class="m.role">
                        <span class="jv-who">{{ m.role === 'user' ? t('c_personal.jarvis_you') : t('c_frame.assistant') }} · {{ when(m) }}</span>
                        <p>{{ m.body }}</p>
                        <small v-if="byLabel(m)" class="muted jv-by">{{ byLabel(m) }}</small>
                        <small v-if="relayNote(m, t)" class="muted jv-by">{{ relayNote(m, t) }}</small>
                    </div>
                </div>
                <form class="jv-form" @submit.prevent="send">
                    <input v-model="draft" class="field-input" maxlength="2000" :aria-label="t('c_personal.jarvis_say')" :placeholder="t('c_personal.jarvis_say')" autocomplete="off">
                    <Btn variant="primary" type="submit" :disabled="busy || !draft.trim()">{{ t('c_personal.jarvis_send') }}</Btn>
                </form>
            </section>
        </div>

        <section v-if="showMemory" class="frame-card" aria-labelledby="jv-mem">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="book-open" size="sm" /></span><h2 id="jv-mem">{{ t('c_personal.jarvis_memory') }}</h2></div>
            <p class="muted">{{ t('c_personal.jarvis_memory_body') }}</p>
            <div class="frame-grid">
                <div>
                    <h3 class="jv-h3">{{ t('c_personal.jarvis_guide') }}</h3>
                    <p v-if="!memory.guide.length" class="muted">{{ t('c_personal.notes_none') }}</p>
                    <ul v-else class="frame-list"><li v-for="g in memory.guide" :key="g.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ g.body }}</span></span></li></ul>
                    <form class="me-form" @submit.prevent="saveGuide">
                        <Field :label="t('c_personal.jarvis_guide_add')"><template #control="{ id }"><input :id="id" v-model="addGuide" required maxlength="500" class="field-input"></template></Field>
                        <div><Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.notes_save') }}</Btn></div>
                    </form>
                </div>
                <div>
                    <h3 class="jv-h3">{{ t('c_personal.notes_s_decision') }}</h3>
                    <p v-if="!memory.decision.length" class="muted">{{ t('c_personal.notes_none') }}</p>
                    <ul v-else class="frame-list"><li v-for="d in memory.decision" :key="d.id" class="frame-row"><span class="frame-row-main"><span class="frame-row-t">{{ d.title || d.body }}</span><span v-if="d.title" class="frame-row-s">{{ d.body }}</span></span></li></ul>
                </div>
            </div>
        </section>

        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </MePage>
</template>

<style scoped>
.jv { display: grid; grid-template-columns: minmax(14rem, 20rem) minmax(0, 1fr); gap: var(--space-4); align-items: start; }
/* One column on a phone and on a narrow window. */
@media (max-width: 48rem) { .jv { grid-template-columns: minmax(0, 1fr); } }
.jv-list .frame-row { gap: var(--space-1); }
.jv-list .frame-row.on { box-shadow: inset 3px 0 0 var(--gov-gold); background: color-mix(in oklch, var(--gov-primary) 18%, var(--gov-surface)); border-radius: var(--radius-md); }
.jv-pick { flex: 1; min-inline-size: 0; display: flex; text-align: start; background: none; border: 0; padding: var(--space-1) var(--space-2); color: inherit; font: inherit; cursor: pointer; min-block-size: var(--frame-target, 2.75rem); }
.jv-thread { max-block-size: 50vh; overflow-y: auto; display: grid; gap: var(--space-2); margin-block: var(--space-3); padding: var(--space-1); }
.jv-msg { max-inline-size: 90%; justify-self: start; padding: var(--space-2) var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); background: var(--gov-surface-2, var(--gov-bg)); }
.jv-msg.user { justify-self: end; background: color-mix(in oklch, var(--gov-primary) 18%, var(--gov-surface)); }
.jv-who { font-size: var(--text-sm); color: var(--gov-fg-muted); font-weight: 600; }
.jv-msg p { margin: var(--space-1) 0 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.jv-older { justify-self: center; }
.jv-form { display: flex; gap: var(--space-2); flex-wrap: wrap; }
.jv-form input { flex: 1 1 12rem; min-inline-size: 0; }
.jv-meta { margin: 0 0 var(--space-2); }
.jv-settings { padding: var(--space-3); border: 1px solid var(--gov-border); border-radius: var(--radius-lg); max-inline-size: none; }
.jv-summary { white-space: pre-wrap; }
.jv-by { display: block; font-size: var(--text-xs); }
.jv-h3 { font-size: var(--text-base); margin: 0 0 var(--space-2); }
</style>
