<script setup>
/**
 * The assistant for everyone on this node. The node operator gives the node one model: its address,
 * its name and its key. New people then get the assistant from their first login, up to a small
 * number of requests a day. The key goes to the vault. The server never sends it back.
 * Everyone reads whether the node shares a model. Only the operator sees and changes the details.
 */
import { onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import NodeFrame from '@/Components/Node/NodeFrame.vue';
import { csrfFetch } from '@/lib/csrf';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';

const props = defineProps({ ready: Boolean, can_manage: Boolean, enabled: Boolean, model_set: Boolean, daily_requests: Number, saved: Boolean, endpoint: String, model: String, has_key: Boolean, from_file: Boolean });
const { t } = useI18n();
const state = ref({ ...props });
const busy = ref(false), error = ref(''), notice = ref('');
const form = ref({ enabled: true, endpoint: '', model: '', key: '', daily_requests: 20 });

function fill() {
    const s = state.value;
    form.value = { enabled: !!s.enabled, endpoint: s.endpoint || '', model: s.model || '', key: '', daily_requests: s.daily_requests ?? 20 };
}
async function call(method, data, done) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const r = await csrfFetch('/node/assistant/shared', { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: data ? JSON.stringify(data) : undefined });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        notice.value = done;
        fill();
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
const save = () => call('POST', form.value, t('c_personal.afl_saved'));
const remove = () => call('DELETE', null, t('c_personal.afl_removed'));
onMounted(fill);
</script>

<template>
    <NodeFrame page="node-assistant-shared" :title="t('c_personal.afl_shared_title')">
        <template #intro>{{ t('c_personal.afl_shared_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice">{{ t('c_personal.afl_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="afl-now">
            <h3 id="afl-now">{{ t('c_personal.afl_now_title') }}</h3>
            <p v-if="!state.model_set">{{ t('c_personal.afl_now_none') }}</p>
            <p v-else-if="!state.enabled">{{ t('c_personal.afl_now_off') }}</p>
            <p v-else-if="state.daily_requests > 0">{{ t('c_personal.afl_now_on_fmt', { n: state.daily_requests }) }}</p>
            <p v-else>{{ t('c_personal.afl_now_on_no_limit') }}</p>
            <p v-if="state.can_manage && state.from_file" class="muted">{{ t('c_personal.afl_from_file') }}</p>
            <p><Link href="/node/assistant/start">{{ t('c_personal.afl_open_start') }}</Link></p>
        </section>

        <section class="app-setting-card" aria-labelledby="afl-set">
            <h3 id="afl-set">{{ t('c_personal.afl_set_title') }}</h3>
            <form v-if="state.can_manage && state.ready" class="afl-form" @submit.prevent="save">
                <CheckboxField v-model="form.enabled"><span>{{ t('c_personal.afl_enabled') }}</span></CheckboxField>
                <p class="muted">{{ t('c_personal.afl_enabled_note') }}</p>
                <Field :label="t('c_personal.afl_endpoint')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.endpoint" type="text" maxlength="300" autocomplete="off" spellcheck="false" data-no-i18n placeholder="https://"></template>
                </Field>
                <Field :label="t('c_personal.afl_model')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.model" type="text" maxlength="120" autocomplete="off" spellcheck="false"></template>
                </Field>
                <Field :label="t('c_personal.afl_key')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model="form.key" type="text" maxlength="4000" autocomplete="off" spellcheck="false"></template>
                </Field>
                <p class="muted">{{ state.has_key ? t('c_personal.afl_key_stored') : t('c_personal.afl_key_note') }}</p>
                <Field :label="t('c_personal.afl_daily')">
                    <template #control="{ id }"><input :id="id" class="field-input" v-model.number="form.daily_requests" type="number" min="0" max="100000" required></template>
                </Field>
                <p class="muted">{{ t('c_personal.afl_daily_note') }}</p>
                <div class="cluster">
                    <Btn type="submit" variant="primary" :disabled="busy">{{ t('c_personal.afl_save') }}</Btn>
                    <Btn variant="ghost" v-if="state.endpoint" :disabled="busy" @click="remove">{{ t('c_personal.afl_remove') }}</Btn>
                </div>
            </form>
            <p v-else-if="!state.can_manage" class="muted">{{ t('c_personal.afl_operator_only') }}</p>
        </section>
    </NodeFrame>
</template>

<style scoped>
.afl-form { display: grid; gap: var(--space-2, 0.5rem); max-width: 40rem; }
.afl-form label { display: grid; gap: 0.25rem; }
.afl-form .afl-check { display: flex; gap: 0.5rem; align-items: center; }
</style>
