<script setup>
/**
 * Lane record-translation (W-0705). The record translation settings of this node.
 *
 * Everyone signed in reads which languages public records are translated into, which engine
 * translates them, and what the last sweep did. Only the operator chooses the languages and
 * whether the node's shared model may translate records.
 */
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Field from '@/Components/Ui/Field.vue';
import { csrfFetch } from '@/lib/csrf';
import { listText } from '@/lib/listText.js';

const props = defineProps({ state: { type: Object, required: true } });
const { t } = useI18n();
const state = ref(props.state);
const chosen = ref([...(props.state.languages || [])]);
const useModel = ref(!!props.state.use_node_model);
const filter = ref('');
const busy = ref(false), error = ref(''), notice = ref('');

const options = computed(() => {
    const q = filter.value.trim().toLowerCase();
    return (state.value.options || []).filter(o => !q || o.code.includes(q) || o.name.toLowerCase().includes(q) || o.endonym.toLowerCase().includes(q));
});
const engineText = computed(() => {
    if (state.value.engine === 'own') return t('c_personal.rtr_engine_own');
    if (state.value.engine === 'node_model') return t('c_personal.rtr_engine_node_model');
    return t('c_personal.rtr_engine_none');
});
const count = n => (n > state.value.count_cap ? t('c_personal.rtr_count_more', { n: state.value.count_cap }) : String(n));

function toggle(code) {
    chosen.value = chosen.value.includes(code) ? chosen.value.filter(c => c !== code) : [...chosen.value, code];
}

async function send(path, method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch(path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        chosen.value = [...(j.languages || [])];
        useModel.value = !!j.use_node_model;
        notice.value = done;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const save = () => send('/settings/record-translation', 'PUT', { languages: chosen.value, use_node_model: useModel.value }, t('c_personal.rtr_settings_saved'));
const retry = () => send('/settings/record-translation/retry', 'POST', null, t('c_personal.rtr_retry_done'));
</script>

<template>
    <SettingsShell current="record-translation" :title="t('c_personal.rtr_settings_title')">
        <p>{{ t('c_personal.rtr_settings_intro') }}</p>
        <p>{{ t('c_personal.rtr_legal_note') }}</p>
        <p v-if="!state.ready" role="status">{{ t('c_personal.rtr_not_ready') }}</p>
        <p v-if="error" role="alert">{{ error }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>

        <section class="stack" style="gap: var(--space-2)">
            <h2>{{ t('c_personal.rtr_now_heading') }}</h2>
            <p>{{ state.promise.active ? t('c_personal.rtr_promise_active') : t('c_personal.rtr_promise_none') }}</p>
            <p>{{ engineText }}</p>
            <p>{{ t('c_personal.rtr_source_language', { code: state.source_language }) }}</p>
            <p>{{ state.languages.length ? t('c_personal.rtr_languages_list', { list: listText(state.languages) }) : t('c_personal.rtr_languages_none') }}</p>
            <ul>
                <li>{{ t('c_personal.rtr_count_pending', { n: count(state.counts.pending) }) }}</li>
                <li>{{ t('c_personal.rtr_count_machine', { n: count(state.counts.machine) }) }}</li>
                <li>{{ t('c_personal.rtr_count_reviewed', { n: count(state.counts.reviewed) }) }}</li>
                <li>{{ t('c_personal.rtr_count_failed', { n: count(state.counts.failed) }) }}</li>
            </ul>
            <p v-if="state.last_sweep">{{ t('c_personal.rtr_last_sweep', { at: state.last_sweep.at, filled: state.last_sweep.filled, count: state.last_sweep.filled, failed: state.last_sweep.failed, left: state.last_sweep.left }) }} {{ state.last_sweep.note }}</p>
            <p v-else>{{ t('c_personal.rtr_no_sweep') }}</p>
            <p v-if="state.older_records_waiting">{{ t('c_personal.rtr_older_waiting') }}</p>
        </section>

        <section v-if="state.can_manage" class="stack" style="gap: var(--space-2)">
            <h2>{{ t('c_personal.rtr_manage_heading') }}</h2>
            <CheckboxField v-model="useModel">{{ t('c_personal.rtr_use_node_model') }}</CheckboxField>
            <p v-if="!state.node_model_set" class="cc-small">{{ t('c_personal.rtr_no_node_model') }}</p>
            <Field :label="t('c_personal.rtr_find_language')">
                <template #control="{ id }"><input :id="id" v-model="filter" class="field-input" type="search" autocomplete="off" /></template>
            </Field>
            <div class="cluster" style="gap: var(--space-1); max-block-size: 18rem; overflow: auto">
                <CheckboxField v-for="o in options" :key="o.code" :model-value="chosen.includes(o.code)" @update:model-value="toggle(o.code)">
                    <span :lang="o.code">{{ o.endonym }}</span> <span class="cc-small">({{ o.name }}, {{ o.code }})</span>
                </CheckboxField>
            </div>
            <div class="cluster" style="gap: var(--space-2)">
                <Btn variant="primary" :disabled="busy" @click="save">{{ t('c_personal.rtr_save') }}</Btn>
                <Btn v-if="state.counts.failed > 0" variant="secondary" :disabled="busy" @click="retry">{{ t('c_personal.rtr_retry') }}</Btn>
            </div>
        </section>
        <p v-else class="cc-small">{{ t('c_personal.rtr_operator_only') }}</p>
    </SettingsShell>
</template>
