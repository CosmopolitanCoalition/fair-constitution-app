<script setup>
/**
 * Settings/DisplayIdleSetting — the operator sets how long a shared display waits with no use
 * before it goes back to the person picker. It shows for the operator only. The server refuses
 * everyone else, and refuses a display that a PIN opened.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { csrfFetch } from '@/lib/csrf';

const { t } = useI18n();
const show = ref(false);
const minutes = ref(0), max = ref(720);
const busy = ref(false), notice = ref(''), error = ref('');

onMounted(async () => {
    try {
        const r = await fetch('/display/idle', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!r.ok) return;
        const j = await r.json();
        minutes.value = j.minutes; max.value = j.max || 720; show.value = !!j.can_set;
    } catch { /* The card stays hidden. */ }
});
async function save() {
    busy.value = true; notice.value = ''; error.value = '';
    try {
        const r = await csrfFetch('/display/idle', { method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ minutes: Number(minutes.value) }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        minutes.value = j.minutes;
        notice.value = j.minutes > 0 ? t('c_personal.dsp_idle_saved', { n: j.minutes }) : t('c_personal.dsp_idle_saved_off');
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <section v-if="show" class="app-setting-card" aria-labelledby="dsp-idle">
        <h2 id="dsp-idle">{{ t('c_personal.dsp_idle_title') }}</h2>
        <p>{{ t('c_personal.dsp_idle_body') }}</p>
        <form @submit.prevent="save">
            <label>{{ t('c_personal.dsp_idle_label') }}
                <input v-model="minutes" type="number" inputmode="numeric" min="0" :max="max" step="1" required>
            </label>
            <button class="btn btn--primary" :disabled="busy">{{ t('c_personal.dsp_idle_save') }}</button>
        </form>
        <p class="muted">{{ t('c_personal.dsp_idle_hint') }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </section>
</template>
