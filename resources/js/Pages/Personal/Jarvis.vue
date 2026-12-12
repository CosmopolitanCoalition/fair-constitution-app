<script setup>
import { useSpoken } from '@/lib/spokenAct';
import { nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageScaffold from '@/Components/Surface/PageScaffold.vue';
import { parseTs, wapi } from '@/lib/workspaceApi';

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
</script>

<template>
    <PageScaffold>
        <template #intro>{{ t('c_personal.jarvis_intro') }}</template>

        <div class="jv">
            <aside class="app-setting-card jv-list" :aria-label="t('c_personal.jarvis_list')">
                <button class="btn btn--primary" :disabled="busy" @click="fresh">{{ t('c_personal.jarvis_new') }}</button>
                <ul>
                    <li v-for="c in conversations" :key="c.id" :class="{ on: current?.id === c.id }">
                        <button class="jv-pick" @click="run(() => open(c.id))">{{ c.title }}<span class="muted"> · {{ c.channel === 'voice' ? t('c_personal.jarvis_voice') : '' }}</span></button>
                        <button class="btn btn--secondary" :disabled="busy" :aria-label="t('c_personal.ws_remove')" @click="remove(c)">×</button>
                    </li>
                </ul>
                <button class="btn btn--secondary" @click="toggleMemory">{{ t('c_personal.jarvis_memory') }}</button>
            </aside>

            <section class="app-setting-card jv-main" aria-labelledby="jv-thread">
                <h2 id="jv-thread">{{ current ? current.title : t('c_personal.jarvis_title') }}</h2>
                <template v-if="current">
                    <p class="muted jv-meta">
                        {{ t('c_personal.jarvis_usage', { turns: count(current.turns), tin: count(current.tokens_in), tout: count(current.tokens_out) }) }}
                        <span v-if="current.compacted_count"> · {{ t('c_personal.jarvis_compacted', { n: count(current.compacted_count) }) }}</span>
                        <button type="button" class="btn btn--secondary" @click="showChat = !showChat">{{ t('c_personal.jarvis_chat_settings') }}</button>
                    </p>
                    <form v-if="showChat" class="jv-settings" @submit.prevent="saveChat">
                        <label>{{ t('c_personal.jarvis_role') }}
                            <textarea v-model="chat.role_text" rows="3" maxlength="2000" :placeholder="t('c_personal.jarvis_role_hint')"></textarea>
                        </label>
                        <label>{{ t('c_personal.jarvis_brain') }}
                            <select v-model="chat.brain">
                                <option value="">{{ t('c_personal.jarvis_brain_follow') }}</option>
                                <option value="main">{{ t('c_personal.jarvis_brain_main') }}</option>
                                <option value="local">{{ t('c_personal.jarvis_brain_local') }}</option>
                            </select>
                        </label>
                        <div class="jv-form">
                            <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.jarvis_save') }}</button>
                            <button type="button" class="btn btn--secondary" :disabled="busy" @click="compact">{{ t('c_personal.jarvis_compact') }}</button>
                        </div>
                        <details v-if="current.summary"><summary>{{ t('c_personal.jarvis_summary') }}</summary><p class="jv-summary">{{ current.summary }}</p></details>
                    </form>
                </template>
                <div ref="threadEl" class="jv-thread" role="log" aria-live="polite">
                    <p v-if="!messages.length" class="muted">{{ t('c_personal.jarvis_empty') }}</p>
                    <div v-for="m in messages" :key="m.id" class="jv-msg" :class="m.role">
                        <span class="muted">{{ m.role === 'user' ? t('c_personal.jarvis_you') : 'Jarvis' }} · {{ when(m) }}</span>
                        <p>{{ m.body }}</p>
                    </div>
                </div>
                <form class="jv-form" @submit.prevent="send">
                    <input v-model="draft" maxlength="2000" :aria-label="t('c_personal.jarvis_say')" :placeholder="t('c_personal.jarvis_say')" autocomplete="off">
                    <button class="btn btn--primary" :disabled="busy || !draft.trim()">{{ t('c_personal.jarvis_send') }}</button>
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
                <label>{{ t('c_personal.jarvis_guide_add') }} <input v-model="addGuide" required maxlength="500"></label>
                <button class="btn btn--secondary" :disabled="busy">{{ t('c_personal.notes_save') }}</button>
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
@media (max-width: 700px) { .jv { grid-template-columns: 1fr; } }
.jv-list ul { list-style: none; padding: 0; margin: 0.75rem 0; display: grid; gap: 0.25rem; }
.jv-list li { display: flex; gap: 0.25rem; align-items: center; }
.jv-list li.on .jv-pick { font-weight: 700; }
.jv-pick { flex: 1; text-align: start; background: none; border: 0; color: inherit; cursor: pointer; padding: 0.35rem; overflow-wrap: anywhere; }
.jv-thread { max-height: 24rem; overflow-y: auto; display: grid; gap: 0.75rem; margin-block: 0.75rem; }
.jv-msg p { margin: 0.15rem 0 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.jv-msg.user { justify-self: end; text-align: end; }
.jv-form { display: flex; gap: 0.5rem; }
.jv-form input { flex: 1; }
.jv-meta { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; }
.jv-settings { display: grid; gap: 0.75rem; padding: 0.75rem; border: 1px solid var(--gov-border); border-radius: 0.5rem; }
.jv-settings label { display: grid; gap: 0.35rem; }
.jv-settings textarea, .jv-settings select { inline-size: 100%; min-block-size: 2.75rem; padding: 0.5rem; background: var(--gov-bg); color: var(--gov-fg); border: 1px solid var(--gov-border-strong); border-radius: 0.375rem; font: inherit; }
.jv-summary { white-space: pre-wrap; }
</style>
