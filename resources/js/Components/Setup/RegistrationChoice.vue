<script setup>
/**
 * Setup/RegistrationChoice — setup flow S2.2 (W-0778): the box owner chooses who may make an account
 * on this box. It saves through POST /api/setup/connect/registration (ConnectController::registration).
 * "Use the settings file" lets the settings file decide again. The server refuses anyone but the
 * owner on their own session, so the page shows the card to the owner only.
 *
 * registration: { mode, source, modes } as RegistrationGate gives it. source 'file' means the
 * settings file decides today.
 */
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import { csrfFetch } from '@/lib/csrf';

const REGISTRATION_URL = '/api/setup/connect/registration';

const props = defineProps({ registration: { type: Object, required: true } });
const { t } = useI18n();
const w = (k, args) => t(`c_setupconnect.${k}`, args || {});
const now = ref({ mode: props.registration.mode, source: props.registration.source });
const mode = ref(props.registration.mode);
const busy = ref(false), notice = ref(''), error = ref('');

async function save(value) {
    busy.value = true; notice.value = ''; error.value = '';
    try {
        const r = await csrfFetch(REGISTRATION_URL, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ mode: value }) }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        now.value = { mode: j.mode, source: j.source };
        mode.value = j.mode;
        notice.value = w('reg_saved');
    } catch (e) { error.value = e.message || t('c_personal.failed'); } finally { busy.value = false; }
}
</script>

<template>
    <section class="app-setting-card" aria-labelledby="reg-choice-title">
        <h2 id="reg-choice-title">{{ w('reg_t') }}</h2>
        <form class="stack" @submit.prevent="save(mode)">
            <RadioGroup v-model="mode" name="registration-choice" :label="w('reg_t')" :options="registration.modes.map(m => ({ value: m, label: w(`reg_${m}`) }))" />
            <p v-if="now.source === 'file'" class="muted">{{ w('reg_source_file') }}</p>
            <p class="muted">{{ w('reg_guest_note') }}</p>
            <div class="cluster">
                <Btn type="submit" variant="primary" :disabled="busy || (mode === now.mode && now.source !== 'file')">{{ w('reg_save') }}</Btn>
                <Btn v-if="now.source !== 'file'" variant="secondary" :disabled="busy" @click="save('file')">{{ w('reg_use_file') }}</Btn>
            </div>
            <p v-if="notice" role="status">{{ notice }}</p>
            <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        </form>
    </section>
</template>
