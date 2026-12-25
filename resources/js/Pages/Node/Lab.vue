<script setup>
/**
 * The assistant lab page, for the node owner only. The owner writes down an idea or a fault,
 * can point at one answer of the assistant, sets the status of each note, and downloads the list
 * as a plain text file for a developer. Nothing on this page changes the assistant.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';

const props = defineProps({ ready: Boolean, notes: Array, turns: Array, kinds: Array, statuses: Array });
const { t, locale } = useI18n();
const notes = ref(props.notes || []);
const turns = ref(props.turns || []);
const blank = () => ({ kind: 'idea', body: '', turn_id: '' });
const form = ref(blank());
const busy = ref(false), error = ref(''), notice = ref('');

async function call(method, url, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(data) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        notes.value = j.notes; turns.value = j.turns;
        if (done) notice.value = done;
        return true;
    } catch (e) { error.value = e.message; return false; } finally { busy.value = false; }
}
const save = () => call('POST', '/node/lab', { kind: form.value.kind, body: form.value.body, turn_id: form.value.kind === 'fault' && form.value.turn_id ? form.value.turn_id : null }, t('c_personal.acl_lab_saved'))
    .then(ok => { if (ok) form.value = blank(); });
const setStatus = (n, status) => call('PATCH', `/node/lab/${n.id}`, { status }, t('c_personal.acl_lab_status_saved'));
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
    <NodeFrame page="node-lab" :title="t('c_personal.acl_lab_title')">
        <template #intro>{{ t('c_personal.acl_lab_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!ready" role="status" class="settings-notice">{{ t('c_personal.acl_lab_not_ready') }}</p>

        <section v-if="ready" class="app-setting-card" aria-labelledby="acl-lab-new">
            <h2 id="acl-lab-new">{{ t('c_personal.acl_lab_new_title') }}</h2>
            <form class="acl-lab-form" @submit.prevent="save">
                <Field :label="t('c_personal.acl_lab_kind')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="form.kind">
                        <option v-for="k in kinds" :key="k" :value="k">{{ t(`c_personal.acl_lab_kind_${k}`) }}</option>
                    </select></template>
                </Field>
                <Field :label="form.kind === 'fault' ? t('c_personal.acl_lab_body_fault') : t('c_personal.acl_lab_body_idea')">
                    <template #control="{ id }"><textarea :id="id" class="field-input" v-model="form.body" rows="4" maxlength="4000" required></textarea></template>
                </Field>
                <Field v-if="form.kind === 'fault'" :label="t('c_personal.acl_lab_turn')">
                    <template #control="{ id }"><select :id="id" class="select" v-model="form.turn_id">
                        <option value="">{{ t('c_personal.acl_lab_turn_none') }}</option>
                        <option v-for="x in turns" :key="x.id" :value="x.id">{{ when(x.at) }} · {{ x.text }}</option>
                    </select></template>
                </Field>
                <p v-if="form.kind === 'fault' && !turns.length" class="muted">{{ t('c_personal.acl_lab_turn_empty') }}</p>
                <div class="cluster"><Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.acl_lab_save') }}</Btn></div>
            </form>
        </section>

        <section class="app-setting-card" aria-labelledby="acl-lab-list">
            <h2 id="acl-lab-list">{{ t('c_personal.acl_lab_list_title') }}</h2>
            <p class="muted">{{ t('c_personal.acl_lab_list_note') }}</p>
            <p v-if="!notes.length">{{ t('c_personal.acl_lab_empty') }}</p>
            <ul v-else class="acl-lab-list">
                <li v-for="n in notes" :key="n.id">
                    <div><span class="settings-pill">{{ t(`c_personal.acl_lab_kind_${n.kind}`) }}</span> <span class="muted">{{ when(n.at) }}</span></div>
                    <p class="acl-lab-body">{{ n.body }}</p>
                    <p v-if="n.turn_id" class="muted acl-lab-body">{{ t('c_personal.acl_lab_turn_said') }} {{ n.turn_text }}<br><small>{{ t('c_personal.acl_lab_turn_id_fmt', { id: n.turn_id }) }}</small></p>
                    <Field :label="t('c_personal.acl_lab_status')">
                        <template #control="{ id }"><select :id="id" class="select" :value="n.status" :disabled="busy" @change="setStatus(n, $event.target.value)">
                            <option v-for="s in statuses" :key="s" :value="s">{{ t(`c_personal.acl_lab_status_${s}`) }}</option>
                        </select></template>
                    </Field>
                </li>
            </ul>
            <p><a class="btn btn--secondary" href="/node/lab/export" download>{{ t('c_personal.acl_lab_export') }}</a></p>
            <p class="muted">{{ t('c_personal.acl_lab_export_note') }}</p>
        </section>
    </NodeFrame>
</template>

<style scoped>
.acl-lab-form { display: grid; gap: 0.75rem; }
.acl-lab-form label { display: grid; gap: 0.25rem; }
.acl-lab-list { list-style: none; margin: 0 0 1rem; padding: 0; display: grid; gap: 0.75rem; }
.acl-lab-list li { border-block-start: 1px solid var(--border, currentColor); padding-block-start: 0.5rem; }
.acl-lab-body { white-space: pre-wrap; overflow-wrap: anywhere; }
</style>
