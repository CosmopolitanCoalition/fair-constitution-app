<script setup>
/** W-1113: how much of the limit a conversation fills, and the summaries of its older messages. */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import { csrfFetch } from '@/lib/csrf';
import { meterShare, threadPath } from '@/lib/assistants.js';
import { wapi } from '@/lib/workspaceApi';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const props = defineProps({ thread: { type: Object, required: true }, mayDelete: { type: Boolean, default: false } });
const emit = defineEmits(['changed']);
const { t } = useI18n();
const fmt = useLocaleFormat();
const busy = ref(false), error = ref(''), opened = ref(null), asking = ref('');
const m = computed(() => props.thread.meter);
const n = (v) => fmt.number(Number(v || 0));
const day = (v) => (v ? fmt.dateTime(new Date(v), { dateStyle: 'medium', timeStyle: 'short' }) : '');
async function run(action) {
    busy.value = true; error.value = '';
    try { await action(); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const fold = () => run(async () => { await wapi(`${threadPath(props.thread.main, props.thread.conversation.id)}/compact`, 'POST', {}); emit('changed'); });
async function summary(id, method) {
    const r = await csrfFetch(`/assistant-conversation/summaries/${id}`, { method, headers: { 'Content-Type': 'application/json' } }, t);
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_assistants.problem'));

    return j;
}
const read = (id) => run(async () => { opened.value = opened.value?.id === id ? null : await summary(id, 'GET'); });
const drop = (id) => run(async () => { await summary(id, 'DELETE'); asking.value = ''; opened.value = null; emit('changed'); });
</script>

<template>
    <div class="ast-size">
        <p>{{ t('c_assistants.size_now', { size: n(m.size_tokens), limit: n(m.limit_tokens) }, m.limit_tokens) }}</p>
        <meter min="0" max="100" :value="meterShare(m)" :aria-label="t('c_assistants.size_bar', { share: meterShare(m) })"></meter>
        <p class="muted">{{ t('c_assistants.size_explain') }}</p>
        <p v-if="m.used" class="muted">{{ t('c_assistants.size_used', { total: n(m.used.in + m.used.out) }) }}</p>
        <p v-if="m.fold && ['queued', 'working'].includes(m.fold.state)" role="status">{{ t('c_assistants.folding') }}</p>
        <p v-else-if="m.fold && m.fold.state === 'failed'" class="field-error" role="status">{{ t('c_assistants.fold_failed') }}</p>
        <div v-if="thread.conversation.can_talk !== false"><Btn variant="secondary" size="sm" :disabled="busy" @click="fold">{{ t('c_assistants.fold_now') }}</Btn></div>
        <template v-if="m.summaries && m.summaries.length">
            <h3>{{ t('c_assistants.summaries') }}</h3>
            <ul class="frame-list">
                <li v-for="s in m.summaries" :key="s.id">
                    <p>{{ t('c_assistants.summary_line', { turns: n(s.turns), from: day(s.from), through: day(s.through) }, s.turns) }}</p>
                    <div class="me-seg">
                        <Btn variant="ghost" size="sm" :disabled="busy" :aria-expanded="String(opened?.id === s.id)" @click="read(s.id)">{{ t(opened?.id === s.id ? 'c_assistants.summary_close' : 'c_assistants.summary_open') }}</Btn>
                        <Btn v-if="mayDelete && asking !== s.id" variant="ghost" size="sm" :disabled="busy" @click="asking = s.id">{{ t('c_assistants.summary_delete') }}</Btn>
                    </div>
                    <div v-if="asking === s.id" role="group" @keydown.esc="asking = ''" :aria-label="t('c_assistants.summary_delete')">
                        <p>{{ t('c_assistants.summary_delete_ask') }}</p>
                        <div class="me-seg"><Btn variant="danger" size="sm" :disabled="busy" @click="drop(s.id)">{{ t('c_assistants.delete_yes') }}</Btn><Btn variant="secondary" size="sm" @click="asking = ''">{{ t('c_assistants.delete_no') }}</Btn></div>
                    </div>
                    <p v-if="opened?.id === s.id" class="me-prose">{{ opened.text }}</p>
                </li>
            </ul>
        </template>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </div>
</template>

<style scoped>
.ast-size { display: grid; gap: var(--space-2); }
.ast-size p { margin: 0; }
.ast-size h3 { margin: 0; font-size: var(--text-base); }
.ast-size meter { inline-size: 100%; block-size: 1rem; }
</style>
