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
import SettingsShell from '@/Components/Settings/SettingsShell.vue';
import Btn from '@/Components/Ui/Btn.vue';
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
    <SettingsShell current="assistant-voices" :title="t('c_personal.bvc_title')">
        <template #intro>{{ t('c_personal.bvc_intro') }}</template>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
        <p v-if="!state.ready" role="status" class="settings-notice">{{ t('c_personal.bvc_not_ready') }}</p>

        <section class="app-setting-card" aria-labelledby="bvc-voices">
            <h3 id="bvc-voices">{{ t('c_personal.bvc_voices_title') }}</h3>
            <p v-if="state.voices.length">{{ t('c_personal.bvc_voices_count', { n: state.voices.length, boxes: state.boxes.length }) }}</p>
            <p v-else>{{ t('c_personal.bvc_voices_none') }}</p>
        </section>

        <section v-for="b in state.brains" :key="b.key" class="app-setting-card" :aria-labelledby="'bvc-' + b.key">
            <h3 :id="'bvc-' + b.key">{{ b.name }}<span v-if="b.key === state.current" class="muted"> ({{ t('c_personal.bvc_in_use') }})</span></h3>
            <p v-if="b.model" class="muted">{{ t('c_personal.bvc_model', { model: b.model }) }}</p>
            <p>{{ b.speaks_with ? t('c_personal.bvc_speaks_with', { voice: b.speaks_with }) : t('c_personal.bvc_speaks_default') }}</p>
            <p v-if="!b.switchable" class="muted">{{ t('c_personal.bvc_not_switchable') }}</p>
            <div v-if="forms[b.key]" class="stack">
                <label>{{ t('c_personal.bvc_voice_label') }}
                    <select v-model="forms[b.key].voice" :disabled="!state.voices.length">
                        <option value="">{{ t('c_personal.bvc_voice_auto') }}</option>
                        <option v-for="v in state.voices" :key="v" :value="v">{{ v }}</option>
                    </select>
                </label>
                <label>{{ t('c_personal.bvc_name_label') }}
                    <input v-model="forms[b.key].spoken_name" type="text" maxlength="60" :placeholder="t('c_personal.bvc_name_hint')" />
                </label>
                <label v-if="b.key !== 'rules' && b.key !== 'node'"><input v-model="forms[b.key].paid" type="checkbox" /> {{ t('c_personal.bvc_paid_label') }}</label>
                <template v-if="b.key === 'local'">
                    <label>{{ t('c_personal.bvc_keep_label') }}
                        <input v-model="forms[b.key].keep_seconds" type="number" :min="state.keep_min" max="86400" inputmode="numeric" :placeholder="t('c_personal.bvc_keep_auto')" />
                    </label>
                    <p class="muted">{{ b.server_unload_seconds ? t('c_personal.bvc_keep_server', { n: b.server_unload_seconds }) : t('c_personal.bvc_keep_server_unknown') }}</p>
                </template>
                <div class="cluster">
                    <Btn variant="primary" :disabled="!!busy || !state.ready" @click="save(b)">{{ t('c_personal.bvc_save') }}</Btn>
                </div>
            </div>
        </section>

        <section class="app-setting-card" aria-labelledby="bvc-how">
            <h3 id="bvc-how">{{ t('c_personal.bvc_how_title') }}</h3>
            <ul class="settings-list">
                <li>{{ t('c_personal.bvc_how_switch') }}</li>
                <li>{{ t('c_personal.bvc_how_carry') }}</li>
                <li>{{ t('c_personal.bvc_how_back') }}</li>
                <li>{{ t('c_personal.bvc_how_offer') }}</li>
                <li>{{ t('c_personal.bvc_how_keep') }}</li>
            </ul>
        </section>
    </SettingsShell>
</template>
