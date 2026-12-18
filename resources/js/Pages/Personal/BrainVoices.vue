<script setup>
/**
 * Personal/BrainVoices - the voice of each brain of the person's assistant (lane brain-voices, W-0732, W-0744).
 *
 * A brain is one source that answers: the local model, the person's own model key, a key shared
 * with them, or the built-in rules. Each one speaks with its own voice, chosen from the voices the
 * person's voice displays reported. The person can give a brain a name to call it by, mark it as a
 * paid connection, and set how often the local model is kept loaded.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import MePage from '@/Components/Me/MePage.vue';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import CheckboxField from '@/Components/Ui/CheckboxField.vue';
import Icon from '@/Components/Ui/Icon.vue';
import EmptyState from '@/Components/Frame/EmptyState.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({
    ready: Boolean, brains: { type: Array, default: () => [] }, voices: { type: Array, default: () => [] },
    boxes: { type: Array, default: () => [] }, current: { type: String, default: '' }, keep_min: { type: Number, default: 30 },
});
const { t } = useI18n();
const state = ref({ ...props });
const forms = ref({});
const busy = ref(''), error = ref(''), notice = ref('');

function fill() {
    const f = {};
    for (const b of state.value.brains) {
        f[b.key] = { voice: b.voice || '', spoken_name: b.spoken_name || '', paid: !!b.paid, keep_seconds: b.keep_seconds ?? '' };
    }
    forms.value = f;
}
fill();

async function save(brain) {
    busy.value = brain.key; error.value = ''; notice.value = '';
    const f = forms.value[brain.key];
    try {
        const r = await csrfFetch('/settings/assistant-voices', {
            method: 'PUT',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ brain: brain.key, voice: f.voice || null, spoken_name: f.spoken_name || null, paid: !!f.paid,
                keep_seconds: brain.key === 'local' && f.keep_seconds !== '' ? Number(f.keep_seconds) : null }),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        state.value = j;
        fill();
        notice.value = t('c_personal.bvc_saved', { name: brain.name });
    } catch (e) { error.value = e.message; } finally { busy.value = ''; }
}
</script>

<template>
    <MePage settings :title="t('c_personal.bvc_title')">
        <template #intro>{{ t('c_me.bv_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice"><Icon name="info" size="sm" /> {{ t('c_personal.bvc_not_ready') }}</p>

        <section class="frame-card" aria-labelledby="bvc-voices">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="speaker" size="sm" /></span><h2 id="bvc-voices">{{ t('c_personal.bvc_voices_title') }}</h2></div>
            <p v-if="state.voices.length">{{ t('c_personal.bvc_voices_count', { n: state.voices.length, boxes: state.boxes.length }) }}</p>
            <EmptyState v-else icon="speaker" :title="t('c_me.bv_voices_none_title')" :body="t('c_personal.bvc_voices_none')" />
        </section>

        <EmptyState v-if="!state.brains.length" icon="sparkles" :title="t('c_me.bv_none')" :body="t('c_me.bv_none_body')">
            <a href="/assistant-keys" class="btn btn--ghost btn--sm">{{ t('c_personal.aks_nav') }}</a>
        </EmptyState>

        <div v-else class="frame-grid">
            <section v-for="b in state.brains" :key="b.key" class="frame-card" :aria-labelledby="'bvc-' + b.key">
                <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="sparkles" size="sm" /></span><h2 :id="'bvc-' + b.key">{{ b.name }}</h2>
                    <span v-if="b.key === state.current" class="frame-chip frame-chip--ok bv-now"><Icon name="check" size="sm" />{{ t('c_me.bv_in_use') }}</span></div>
                <p v-if="b.model" class="frame-row-s">{{ t('c_personal.bvc_model', { model: b.model }) }}</p>
                <p>{{ b.speaks_with ? t('c_personal.bvc_speaks_with', { voice: b.speaks_with }) : t('c_personal.bvc_speaks_default') }}</p>
                <p v-if="!b.switchable" class="frame-row-s">{{ t('c_me.bv_not_switchable') }}</p>
                <form v-if="forms[b.key]" class="me-form" @submit.prevent="save(b)">
                    <Field :label="t('c_personal.bvc_voice_label')"><template #control="{ id }">
                        <select :id="id" v-model="forms[b.key].voice" class="select" :disabled="!state.voices.length">
                            <option value="">{{ t('c_personal.bvc_voice_auto') }}</option>
                            <option v-for="v in state.voices" :key="v" :value="v">{{ v }}</option>
                        </select>
                    </template></Field>
                    <Field :label="t('c_personal.bvc_name_label')"><template #control="{ id }">
                        <input :id="id" v-model="forms[b.key].spoken_name" class="field-input" type="text" maxlength="60" :placeholder="t('c_personal.bvc_name_hint')">
                    </template></Field>
                    <CheckboxField v-if="b.key !== 'rules' && b.key !== 'node'" v-model="forms[b.key].paid">{{ t('c_personal.bvc_paid_label') }}</CheckboxField>
                    <template v-if="b.key === 'local'">
                        <Field :label="t('c_personal.bvc_keep_label')" :hint="b.server_unload_seconds ? t('c_personal.bvc_keep_server', { n: b.server_unload_seconds }) : t('c_personal.bvc_keep_server_unknown')"><template #control="{ id }">
                            <input :id="id" v-model="forms[b.key].keep_seconds" class="field-input" type="number" :min="state.keep_min" max="86400" inputmode="numeric" :placeholder="t('c_personal.bvc_keep_auto')">
                        </template></Field>
                    </template>
                    <div><Btn type="submit" variant="primary" :disabled="!!busy || !state.ready">{{ t('c_personal.bvc_save') }}</Btn></div>
                </form>
            </section>
        </div>

        <section class="frame-card" aria-labelledby="bvc-how">
            <div class="frame-card-head"><span class="frame-mk sp-me" aria-hidden="true"><Icon name="mic" size="sm" /></span><h2 id="bvc-how">{{ t('c_personal.bvc_how_title') }}</h2></div>
            <ul class="bv-how">
                <li>{{ t('c_me.bv_how_switch') }}</li>
                <li>{{ t('c_me.bv_how_carry') }}</li>
                <li>{{ t('c_me.bv_how_back') }}</li>
                <li>{{ t('c_me.bv_how_offer') }}</li>
                <li>{{ t('c_personal.bvc_how_keep') }}</li>
            </ul>
        </section>
    </MePage>
</template>

<style scoped>
.bv-now { margin-inline-start: auto; }
.bv-how { margin: 0; padding-inline-start: 1.25em; display: grid; gap: var(--space-2); }
</style>
