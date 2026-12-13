<script setup>
/**
 * The maintenance page of the node. It lists the fixed set of maintenance actions. The node owner
 * runs one from here. An action that only reads runs at once. An action that changes something
 * shows what will run and waits for the owner's yes. The record below lists every request.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ can_use: Boolean, ready: Boolean, actions: Array, runs: Array });
const { t, locale } = useI18n();
const runs = ref(props.runs || []);
const busy = ref(false), error = ref(''), result = ref(null), waiting = ref(null);
const values = ref({});

async function post(url, data) {
    const r = await csrfFetch(url, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
    return j;
}
async function refresh() {
    try {
        const r = await fetch('/node/commands/data', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) runs.value = (await r.json()).runs;
    } catch { /* The list stays as it is. */ }
}
async function run(action) {
    busy.value = true; error.value = ''; result.value = null; waiting.value = null;
    try {
        const j = await post('/node/commands/run', { action: action.id, args: values.value[action.id] || {} });
        runs.value = j.runs;
        if (j.result.status === 'waiting') waiting.value = { name: action.name, ...j.result.approval };
        else result.value = { name: action.name, text: j.result.text, failed: j.result.status === 'failed' };
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
/* The owner's yes or no. The same call the approval card of the assistant makes. */
async function decide(id, name, approve) {
    busy.value = true; error.value = '';
    try {
        const j = await post('/workspace/overlay/decide', { id, approve });
        waiting.value = null;
        result.value = { name, text: approve ? (j.ran || t('c_personal.acl_no_result')) : t('c_personal.acl_rejected_note'), failed: false };
    } catch (e) { error.value = e.message; } finally { busy.value = false; await refresh(); }
}
const field = (id, key) => values.value[id]?.[key] ?? '';
const setField = (id, key, v) => { (values.value[id] ??= {})[key] = v; };
/* The node sends times as "2026-12-12 10:00:00" (UTC) or with a short offset such as "+00". */
function when(v) {
    if (!v) return '';
    let s = String(v).replace(' ', 'T').replace(/([+-]\d\d)$/, '$1:00');
    if (!/([zZ]|[+-]\d\d:?\d\d)$/.test(s)) s += 'Z';
    const d = new Date(s);
    return Number.isNaN(d.getTime()) ? String(v) : d.toLocaleString(locale.value);
}
</script>

<template>
    <NodeFrame page="node-commands" :title="t('c_personal.acl_title')">
        <template #intro>{{ t('c_personal.acl_intro') }}</template>
        <p v-if="!can_use" role="status" class="settings-notice">{{ t('c_personal.acl_owner_only') }}</p>
        <p v-else-if="!ready" role="status" class="settings-notice">{{ t('c_personal.acl_not_ready') }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>

        <section v-if="waiting" class="app-setting-card acl-approval" aria-labelledby="acl-approval">
            <h3 id="acl-approval">{{ t('c_personal.acl_approve_title') }}</h3>
            <p><strong>{{ waiting.title }}</strong></p>
            <pre class="acl-out">{{ waiting.detail }}</pre>
            <p class="muted">{{ t('c_personal.acl_approve_note') }}</p>
            <div class="cluster">
                <Btn variant="primary" :disabled="busy" @click="decide(waiting.id, waiting.name, true)">{{ t('c_personal.acl_approve') }}</Btn>
                <Btn variant="ghost" :disabled="busy" @click="decide(waiting.id, waiting.name, false)">{{ t('c_personal.acl_reject') }}</Btn>
            </div>
        </section>

        <section v-if="result" class="app-setting-card" aria-labelledby="acl-result" role="status">
            <h3 id="acl-result">{{ t('c_personal.acl_result_fmt', { name: result.name }) }}</h3>
            <pre class="acl-out" :class="{ 'field-error': result.failed }">{{ result.text }}</pre>
        </section>

        <section v-for="a in actions" :key="a.id" class="app-setting-card" :aria-labelledby="`acl-${a.id}`">
            <h3 :id="`acl-${a.id}`">{{ a.name }} <span class="settings-pill">{{ a.changes ? t('c_personal.acl_mark_change') : t('c_personal.acl_mark_read') }}</span></h3>
            <p class="muted">{{ a.description }}</p>
            <template v-if="can_use && ready">
                <Field v-for="(label, key) in a.fields" :key="key" class="acl-field" :label="label">
                    <template #control="{ id }"><input :id="id" class="field-input" type="text" :value="field(a.id, key)" maxlength="100" autocomplete="off" spellcheck="false" @input="setField(a.id, key, $event.target.value)"></template>
                </Field>
                <Btn variant="secondary" :disabled="busy" @click="run(a)">{{ a.changes ? t('c_personal.acl_ask') : t('c_personal.acl_run') }}</Btn>
            </template>
        </section>

        <section v-if="can_use" class="app-setting-card" aria-labelledby="acl-record">
            <h3 id="acl-record">{{ t('c_personal.acl_record_title') }}</h3>
            <p class="muted">{{ t('c_personal.acl_record_note') }}</p>
            <p v-if="!runs.length">{{ t('c_personal.acl_record_empty') }}</p>
            <ul v-else class="acl-list">
                <li v-for="r in runs" :key="r.id">
                    <div><strong>{{ r.name }}</strong> <span class="settings-pill">{{ t(`c_personal.acl_status_${r.status}`) }}</span> <span class="muted">{{ when(r.at) }} · {{ r.via === 'chat' ? t('c_personal.acl_via_chat') : t('c_personal.acl_via_page') }}</span></div>
                    <div class="muted acl-preview">{{ r.preview }}</div>
                    <div v-if="r.status === 'waiting' && r.approval_id" class="cluster">
                        <Btn variant="primary" :disabled="busy" @click="decide(r.approval_id, r.name, true)">{{ t('c_personal.acl_approve') }}</Btn>
                        <Btn variant="ghost" :disabled="busy" @click="decide(r.approval_id, r.name, false)">{{ t('c_personal.acl_reject') }}</Btn>
                    </div>
                    <details v-if="r.output"><summary>{{ t('c_personal.acl_show_result') }}</summary><pre class="acl-out">{{ r.output }}</pre></details>
                </li>
            </ul>
        </section>
    </NodeFrame>
</template>

<style scoped>
.acl-out { white-space: pre-wrap; overflow-wrap: anywhere; margin: 0.5rem 0; font-size: 0.9em; }
.acl-field { display: grid; gap: 0.25rem; margin-block-end: 0.5rem; }
.acl-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 0.75rem; }
.acl-list li { border-block-start: 1px solid var(--border, currentColor); padding-block-start: 0.5rem; }
.acl-preview { overflow-wrap: anywhere; }
</style>
