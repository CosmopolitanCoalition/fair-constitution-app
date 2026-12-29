<script setup>
/**
 * Map/BasemapChoiceForm — lane atlas-boot (W-0718).
 *
 * The map background choice: the local file, the web, or both. The node operator changes it.
 * Everyone else reads it. The setup step and the Map settings page both show this form. The
 * choice is saved on the server and every map reads it when it opens, so a change needs no
 * rebuild. A box whose operator chose nothing uses both. With an empty address the web is the
 * public map file, read in parts. The operator can type a link to another .pmtiles file, or
 * the address of a tile service with the credit text that service asks for.
 */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Btn from '@/Components/Ui/Btn.vue';
import Field from '@/Components/Ui/Field.vue';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import { csrfFetch } from '@/lib/csrf';

const props = defineProps({
    background: { type: Object, default: null },
    canEdit: { type: Boolean, default: false },
});
const emit = defineEmits(['saved']);
const { t } = useI18n();

const mode = ref(props.background?.mode || 'both');
const url = ref(props.background?.address || props.background?.web_url || '');
const attribution = ref(props.background?.attribution || '');
const busy = ref(false);
const error = ref('');
const notice = ref('');

const options = [
    { value: 'local', label: t('c_personal.atb_bg_local') },
    { value: 'web', label: t('c_personal.atb_bg_web') },
    { value: 'both', label: t('c_personal.atb_bg_both') },
];

onMounted(async () => {
    // The setup step has no background prop, so the form reads the saved choice itself.
    if (props.background) return;
    try {
        const r = await fetch('/api/maps/background', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!r.ok) return;
        const j = await r.json();
        mode.value = j.mode || 'both';
        url.value = j.address || j.web_url || '';
        attribution.value = j.attribution || '';
    } catch { /* the form keeps the choice it shows */ }
});

async function save() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const body = { mode: mode.value, url: mode.value === 'local' ? null : url.value.trim(), attribution: mode.value === 'local' ? null : attribution.value.trim() };
        const r = await csrfFetch('/settings/map/background', { method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.atb_save_failed'));
        notice.value = t('c_personal.atb_bg_saved');
        emit('saved', j);
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
}
</script>

<template>
    <section class="app-setting-card" aria-labelledby="atb-bg-h">
        <h3 id="atb-bg-h">{{ t('c_personal.atb_bg_title') }}</h3>
        <p class="muted">{{ t('c_personal.atb_bg_intro') }}</p>
        <RadioGroup v-model="mode" :options="options.map(o => ({ ...o, disabled: !canEdit }))" :label="t('c_personal.atb_bg_title')" />
        <p class="muted">
            <template v-if="mode === 'local'">{{ t('c_personal.atb_bg_local_note') }}</template>
            <template v-else-if="mode === 'web'">{{ t('c_personal.atb_bg_web_note') }}</template>
            <template v-else>{{ t('c_personal.atb_bg_both_note') }}</template>
        </p>
        <template v-if="mode !== 'local'">
            <Field :label="t('c_personal.atb_bg_url')" :hint="t('c_personal.atb_bg_url_hint')">
                <template #control="{ id, describedBy }">
                    <input :id="id" v-model="url" class="field-input" type="text" inputmode="url" autocomplete="off" spellcheck="false" :disabled="!canEdit" :aria-describedby="describedBy" />
                </template>
            </Field>
            <Field :label="t('c_personal.atb_bg_credit')" :hint="t('c_personal.atb_bg_credit_hint')">
                <template #control="{ id, describedBy }">
                    <input :id="id" v-model="attribution" class="field-input" type="text" autocomplete="off" :disabled="!canEdit" :aria-describedby="describedBy" />
                </template>
            </Field>
        </template>
        <p v-if="!canEdit" class="muted">{{ t('c_personal.atb_operator_only') }}</p>
        <div v-else class="cluster">
            <Btn variant="primary" :disabled="busy" @click="save">{{ t('c_personal.atb_bg_save') }}</Btn>
        </div>
        <p v-if="notice" role="status" class="settings-notice">{{ notice }}</p>
        <p v-if="error" role="alert" class="settings-notice settings-notice--error">{{ error }}</p>
    </section>
</template>
