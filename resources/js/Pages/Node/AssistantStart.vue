<script setup>
/**
 * The first-login step for the assistant. It says in plain words what the assistant is, lets the
 * person try one request, and shows where to add their own model key later.
 * With no model on the node, the assistant still runs the example requests by phrase.
 */
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ status: Object, finished: Boolean, examples: Array });
const { t } = useI18n();
const message = ref('');
const answer = ref(null); // the last reply: { text, mode }
const busy = ref(false), error = ref('');
const done = ref(props.finished);

async function post(path, data) {
    const r = await csrfFetch(path, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data || {}) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function ask(text) {
    const said = (text ?? message.value).trim();
    if (!said || busy.value) return;
    message.value = said;
    busy.value = true; error.value = '';
    try { answer.value = await post('/node/assistant/chat', { message: said }); } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
async function finish() {
    busy.value = true; error.value = '';
    try { await post('/node/assistant/start/done'); done.value = true; } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <NodeFrame page="node-assistant-start" :title="t('c_personal.afl_start_title')">
        <template #intro>{{ t('c_personal.afl_start_intro') }}</template>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section class="app-setting-card" aria-labelledby="afl-what">
            <h3 id="afl-what">{{ t('c_personal.afl_what_title') }}</h3>
            <p>{{ t('c_personal.afl_what_1') }}</p>
            <p>{{ t('c_personal.afl_what_2') }}</p>
            <p class="settings-notice" role="status">
                <template v-if="status.source === 'node'">
                    {{ t('c_personal.afl_status_node') }}
                    <span v-if="status.daily_requests > 0"> {{ t('c_personal.afl_status_daily_fmt', { n: status.daily_requests, used: status.used }) }}</span>
                </template>
                <template v-else>{{ t(`c_personal.afl_status_${status.source}`) }}</template>
            </p>
        </section>

        <section class="app-setting-card" aria-labelledby="afl-try">
            <h3 id="afl-try">{{ t('c_personal.afl_try_title') }}</h3>
            <p class="muted">{{ t('c_personal.afl_try_note') }}</p>
            <div class="cluster">
                <Btn variant="ghost" v-for="e in examples" :key="e" :disabled="busy" @click="ask(e)">{{ e }}</Btn>
            </div>
            <form class="afl-form" @submit.prevent="ask()">
                <Field :label="t('c_personal.afl_try_label')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="message" type="text" maxlength="4000" autocomplete="off"></template>
                </Field>
                <Btn type="submit" variant="primary" :disabled="busy || !message.trim()">{{ t('c_personal.afl_try_send') }}</Btn>
            </form>
            <div v-if="answer" class="afl-answer" role="status" aria-live="polite">
                <strong>{{ t('c_personal.afl_answer') }}</strong>
                <p>{{ answer.text }}</p>
                <p class="muted">{{ answer.mode === 'model' ? t('c_personal.afl_answer_by_model') : t('c_personal.afl_answer_by_phrase') }}</p>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="afl-own">
            <h3 id="afl-own">{{ t('c_personal.afl_own_title') }}</h3>
            <p>{{ t('c_personal.afl_own_body') }}</p>
            <p><Link href="/connections/services">{{ t('c_personal.afl_own_link') }}</Link></p>
            <p class="muted">{{ t('c_personal.afl_own_anytime') }}</p>
        </section>

        <div class="cluster">
            <Btn variant="primary" v-if="!done" :disabled="busy" @click="finish">{{ t('c_personal.afl_finish') }}</Btn>
            <p v-else role="status" class="settings-notice">{{ t('c_personal.afl_finished') }}</p>
            <Link href="/workspace" class="btn btn--ghost">{{ t('c_personal.afl_go_home') }}</Link>
        </div>
    </NodeFrame>
</template>

<style scoped>
.afl-form { display: grid; gap: var(--space-2, 0.5rem); margin-top: var(--space-3, 0.75rem); max-width: 40rem; }
.afl-form label { display: grid; gap: 0.25rem; }
.afl-answer { margin-top: var(--space-3, 0.75rem); padding: var(--space-3, 0.75rem); border: 1px solid var(--border, currentColor); border-radius: 0.5rem; }
.afl-answer p { white-space: pre-wrap; margin: 0.25rem 0 0; }
</style>
