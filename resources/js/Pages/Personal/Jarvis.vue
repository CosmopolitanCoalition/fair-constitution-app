<script setup>
import { useSpoken } from '@/lib/spokenAct';
import { nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { parseTs, wapi } from '@/lib/workspaceApi';
import { answeredLabel, relayNote } from '@/lib/answeredBy';
import Btn from '@/Components/Ui/Btn.vue';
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
    pickUp(out.data); messages.value = out.messages; scroll();
}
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
        pickUp(out.data);
    }
    messages.value = [...messages.value, { id: 'pending', role: 'user', body: text, created_at: new Date().toISOString() }];
    draft.value = ''; scroll();
    const out = await wapi(`/conversations/${current.value.id}/messages`, 'POST', { message: text });
    messages.value = out.messages; if (out.data) pickUp(out.data); scroll();
    await loadList();
});
const remove = c => run(async () => {
    await wapi(`/conversations/${c.id}`, 'DELETE');
    if (current.value?.id === c.id) { current.value = null; messages.value = []; }
    await loadList();
});
const chat = ref({ role_text: '', brain: '' });
const showChat = ref(false);
const pickUp = c => { current.value = c; chat.value = { role_text: c.role_text || '', brain: c.brain || '' }; };
const saveChat = () => run(async () => {
    pickUp((await wapi(`/conversations/${current.value.id}`, 'PATCH', { role_text: chat.value.role_text || null, brain: chat.value.brain || null })).data);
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
    <PageScaffold>
        <template #intro>{{ t('c_personal.jarvis_intro') }}</template>

        <div class="jv">
            <aside class="app-setting-card jv-list" :aria-label="t('c_personal.jarvis_list')">
                <Btn variant="primary" :disabled="busy" @click="fresh">{{ t('c_personal.jarvis_new') }}</Btn>
                <ul>
                    <li v-for="c in conversations" :key="c.id" :class="{ on: current?.id === c.id }">
                        <Btn variant="ghost" class="jv-pick" @click="run(() => open(c.id))">{{ c.title }}<span class="muted"> · {{ c.channel === 'voice' ? t('c_personal.jarvis_voice') : '' }}</span></Btn>
                        <Btn variant="secondary" :disabled="busy" :aria-label="t('c_personal.ws_remove')" @click="remove(c)">×</Btn>
                    </li>
                </ul>
                <Btn variant="secondary" @click="toggleMemory">{{ t('c_personal.jarvis_memory') }}</Btn>
            </aside>

            <section class="app-setting-card jv-main" aria-labelledby="jv-thread">
                <h2 id="jv-thread">{{ current ? current.title : t('c_personal.jarvis_title') }}</h2>
                <template v-if="current">
                    <p class="muted jv-meta">
                        {{ t('c_personal.jarvis_usage', { turns: count(current.turns), tin: count(current.tokens_in), tout: count(current.tokens_out) }) }}
                        <span v-if="current.compacted_count"> · {{ t('c_personal.jarvis_compacted', { n: count(current.compacted_count) }) }}</span>
                        <Btn variant="secondary" @click="showChat = !showChat">{{ t('c_personal.jarvis_chat_settings') }}</Btn>
                    </p>
                    <form v-if="showChat" class="jv-settings" @submit.prevent="saveChat">
                        <Field :label="t('c_personal.jarvis_role')"><template #control="{ id }">
                            <textarea :id="id" v-model="chat.role_text" rows="3" maxlength="2000" :placeholder="t('c_personal.jarvis_role_hint')" class="field-input"></textarea>
                        </template></Field>
                        <Field :label="t('c_personal.jarvis_brain')"><template #control="{ id }">
                            <select :id="id" v-model="chat.brain" class="select">
                                <option value="">{{ t('c_personal.jarvis_brain_follow') }}</option>
                                <option value="main">{{ t('c_personal.jarvis_brain_main') }}</option>
                                <option value="local">{{ t('c_personal.jarvis_brain_local') }}</option>
                            </select>
                        </template></Field>
                        <div class="jv-form">
                            <Btn variant="primary" type="submit" :disabled="busy">{{ t('c_personal.jarvis_save') }}</Btn>
                            <Btn variant="secondary" :disabled="busy" @click="compact">{{ t('c_personal.jarvis_compact') }}</Btn>
                        </div>
                        <details v-if="current.summary"><summary>{{ t('c_personal.jarvis_summary') }}</summary><p class="jv-summary">{{ current.summary }}</p></details>
                    </form>
                </template>
                <div ref="threadEl" class="jv-thread" role="log" aria-live="polite">
                    <p v-if="!messages.length" class="muted">{{ t('c_personal.jarvis_empty') }}</p>
                    <div v-for="m in messages" :key="m.id" class="jv-msg" :class="m.role">
                        <span class="muted">{{ m.role === 'user' ? t('c_personal.jarvis_you') : 'Jarvis' }} · {{ when(m) }}</span>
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

        <section v-if="showMemory" class="app-setting-card" aria-labelledby="jv-mem">
            <h2 id="jv-mem">{{ t('c_personal.jarvis_memory') }}</h2>
            <p class="muted">{{ t('c_personal.jarvis_memory_body') }}</p>
            <h3>{{ t('c_personal.jarvis_guide') }}</h3>
            <p v-if="!memory.guide.length" class="muted">{{ t('c_personal.notes_none') }}</p>
            <ul><li v-for="g in memory.guide" :key="g.id">{{ g.body }}</li></ul>
            <form @submit.prevent="saveGuide">
                <Field :label="t('c_personal.jarvis_guide_add')"><template #control="{ id }"><input :id="id" v-model="addGuide" required maxlength="500" class="field-input"></template></Field>
                <Btn variant="secondary" type="submit" :disabled="busy">{{ t('c_personal.notes_save') }}</Btn>
            </form>
            <h3>{{ t('c_personal.notes_s_decision') }}</h3>
            <p v-if="!memory.decision.length" class="muted">{{ t('c_personal.notes_none') }}</p>
            <ul><li v-for="d in memory.decision" :key="d.id"><strong v-if="d.title">{{ d.title }}: </strong>{{ d.body }}</li></ul>
        </section>

        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </PageScaffold>
</template>

<style scoped>
.jv { display: grid; grid-template-columns: minmax(12rem, 18rem) 1fr; gap: 1rem; }
[data-device='phone'] .jv { grid-template-columns: 1fr; }
/* The same one column by width. It holds on a box where the shell does not stamp data-device yet. */
@media (max-width: 700px) { .jv { grid-template-columns: 1fr; } }
.jv-list ul { list-style: none; padding: 0; margin: 0.75rem 0; display: grid; gap: 0.25rem; }
.jv-list li { display: flex; gap: 0.25rem; align-items: center; }
.jv-list li.on .jv-pick { font-weight: 700; }
.jv-pick { flex: 1; justify-content: flex-start; text-align: start; color: inherit; overflow-wrap: anywhere; }
.jv-thread { max-height: 24rem; overflow-y: auto; display: grid; gap: 0.75rem; margin-block: 0.75rem; }
.jv-msg p { margin: 0.15rem 0 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.jv-msg.user { justify-self: end; text-align: end; }
.jv-form { display: flex; gap: 0.5rem; }
.jv-form input { flex: 1; }
.jv-meta { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; }
.jv-settings { display: grid; gap: 0.75rem; padding: 0.75rem; border: 1px solid var(--gov-border); border-radius: 0.5rem; }
.jv-summary { white-space: pre-wrap; }
.jv-by { display: block; font-size: 0.8em; }
</style>
