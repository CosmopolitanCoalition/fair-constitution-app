<script setup>
/**
 * W-0631 - the conversation meter in the assistant drawer.
 * It shows how much of the limit this conversation fills, the tokens it used, and the summaries
 * of older turns. The person opens a summary to read it and the turns it covers, or deletes it.
 * Numbers the model counted are shown as counted. Numbers worked out here are marked as estimates.
 * It reads only the signed-in person's own conversation, and only while the drawer is open.
 */
import { computed, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import { csrfFetch } from '@/lib/csrf';
import { useAssistant } from '@/composables/useAssistant.js';
import { useLocaleFormat } from '@/composables/useLocaleFormat';

const { t } = useI18n();
const fmt = useLocaleFormat();
const { isOpen, conversation } = useAssistant();
const data = ref(null);
const opened = ref(null);     // the summary being read: { id, text, turns, ... }
const confirming = ref(null); // the id of the summary the person is about to delete
const busy = ref(false);
const problem = ref('');

const meter = computed(() => data.value?.meter || null);
const share = computed(() => {
    const m = meter.value;
    if (!m || !m.limit_tokens) return 0;
    return Math.min(100, Math.round((m.size_tokens / m.limit_tokens) * 100));
});
const n = v => fmt.number(Number(v || 0));
const when = v => (v ? fmt.dateTime(new Date(v), { dateStyle: 'medium', timeStyle: 'short' }) : '');

async function load() {
    if (!window.axios?.get) return;
    try {
        const { data: d } = await window.axios.get('/assistant-conversation/upkeep', { timeout: 15000 });
        data.value = d;
    } catch { /* The meter is extra. The drawer works without it. */ }
}
// The meter reads again when the drawer opens and when the conversation changes.
watch([isOpen, () => conversation.value?.rev, () => conversation.value?.id], ([open]) => { if (open) load(); }, { immediate: true });

async function call(url, method) {
    busy.value = true; problem.value = '';
    try {
        const r = await csrfFetch(url, { method, headers: { 'Content-Type': 'application/json' } }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.cvu_problem'));
        return j;
    } catch (e) { problem.value = e.message; return null; } finally { busy.value = false; }
}
async function openSummary(id) {
    if (opened.value?.id === id) { opened.value = null; return; }
    const j = await call(`/assistant-conversation/summaries/${id}`, 'GET');
    if (j) opened.value = j;
}
async function removeSummary(id) {
    const j = await call(`/assistant-conversation/summaries/${id}`, 'DELETE');
    confirming.value = null;
    if (j) { data.value = j; if (opened.value?.id === id) opened.value = null; }
}
async function foldNow() {
    const j = await call('/assistant-conversation/upkeep/fold', 'POST');
    if (j) { data.value = j; if (!j.started) problem.value = t('c_personal.cvu_fold_nothing'); }
}
</script>

<template>
    <details v-if="meter && meter.ready" class="cvu-meter">
        <summary>
            <span>{{ t('c_personal.cvu_size', { size: n(meter.size_tokens), limit: n(meter.limit_tokens) }) }}</span>
            <meter class="cvu-bar" min="0" :max="meter.limit_tokens" :value="Math.min(meter.size_tokens, meter.limit_tokens)" :aria-label="t('c_personal.cvu_bar_label', { share })"></meter>
        </summary>
        <p class="muted">{{ t('c_personal.cvu_size_explain', { percent: meter.percent, context: n(meter.context_tokens) }) }}</p>
        <p v-if="meter.first_tokens" class="muted">{{ t('c_personal.cvu_first_size', { size: n(meter.first_tokens) }) }}</p>
        <p v-if="meter.last">
            {{ t('c_personal.cvu_last', { in: n(meter.last.in), count: n(meter.last.in), out: n(meter.last.out) }) }}
            <span class="muted">{{ meter.last.estimated ? t('c_personal.cvu_estimate') : t('c_personal.cvu_counted') }}</span>
        </p>
        <p>
            {{ t('c_personal.cvu_used', { total: n(meter.used.in + meter.used.out) }) }}
            <span v-if="meter.used.estimated" class="muted">{{ t('c_personal.cvu_used_estimated', { n: n(meter.used.estimated_tokens) }) }}</span>
            <span v-else-if="meter.used.in + meter.used.out > 0" class="muted">{{ t('c_personal.cvu_counted') }}</span>
        </p>
        <p v-if="meter.fold.state === 'queued' || meter.fold.state === 'working'" role="status">{{ t('c_personal.cvu_folding') }}</p>
        <p v-else-if="meter.fold.state === 'failed'" class="field-error" role="status">{{ t('c_personal.cvu_fold_failed') }}</p>
        <div class="cvu-row">
            <Btn variant="secondary" size="sm" :disabled="busy || !meter.conversation" @click="foldNow">{{ t('c_personal.cvu_fold_now') }}</Btn>
            <Link href="/settings/memory#cvu-settings">{{ t('c_personal.cvu_settings_link') }}</Link>
        </div>
        <section v-if="meter.summaries.length" :aria-label="t('c_personal.cvu_summaries')">
            <p class="cvu-head">{{ t('c_personal.cvu_summaries') }}</p>
            <div v-for="s in meter.summaries" :key="s.id" class="cvu-summary">
                <p>{{ t('c_personal.cvu_summary_line', { turns: s.turns, from: when(s.from), through: when(s.through) }) }}</p>
                <div class="cvu-row">
                    <Btn variant="ghost" size="sm" :disabled="busy" @click="openSummary(s.id)">{{ opened?.id === s.id ? t('c_personal.cvu_close') : t('c_personal.cvu_open') }}</Btn>
                    <template v-if="confirming !== s.id">
                        <Btn variant="ghost" size="sm" :disabled="busy" @click="confirming = s.id">{{ t('c_personal.cvu_delete') }}</Btn>
                    </template>
                    <template v-else>
                        <span class="muted" role="status">{{ t('c_personal.cvu_delete_ask') }}</span>
                        <Btn variant="danger" size="sm" :disabled="busy" @click="removeSummary(s.id)">{{ t('c_personal.cvu_delete_yes') }}</Btn>
                        <Btn variant="secondary" size="sm" :disabled="busy" @click="confirming = null">{{ t('c_personal.cvu_delete_no') }}</Btn>
                    </template>
                </div>
                <div v-if="opened?.id === s.id" class="cvu-open">
                    <p class="cvu-text">{{ opened.text }}</p>
                    <p v-if="opened.carries_earlier" class="muted">{{ t('c_personal.cvu_carries_earlier') }}</p>
                    <p class="muted">{{ t('c_personal.cvu_covers', { turns: opened.turns_covered, count: opened.turns_covered, shown: opened.turns_shown }) }}</p>
                    <ol class="cvu-turns">
                        <li v-for="m in opened.turns" :key="m.id"><strong>{{ m.role === 'user' ? t('c_personal.cvu_you') : t('c_personal.cvu_assistant') }}:</strong> {{ m.text }}</li>
                    </ol>
                </div>
            </div>
        </section>
        <p v-if="problem" class="field-error" role="alert">{{ problem }}</p>
    </details>
</template>

<style scoped>
.cvu-meter { font-size: var(--text-sm); padding: .4rem .6rem; border: 1px solid var(--gov-border); border-radius: var(--radius-sm); max-block-size: 40vh; overflow-y: auto; }
.cvu-meter summary { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; cursor: pointer; min-block-size: var(--target-min); }
.cvu-bar { inline-size: 8rem; }
.cvu-meter p { margin: .25rem 0; }
.cvu-row { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; }
.cvu-head { font-weight: 600; }
.cvu-summary { padding-block: .3rem; border-block-start: 1px solid var(--gov-border); }
.cvu-text { white-space: pre-wrap; }
.cvu-turns { margin: 0; padding-inline-start: 1.2rem; }
.cvu-turns li { white-space: pre-wrap; overflow-wrap: anywhere; }
</style>
