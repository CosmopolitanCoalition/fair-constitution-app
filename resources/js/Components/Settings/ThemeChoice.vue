<script setup>
/**
 * Settings/ThemeChoice — the signed-in person picks how the app looks: light, dark, or the same
 * as the device. The choice is saved on the server, so it follows the person to every device.
 * The page changes at once; nothing reloads.
 */
import { ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import RadioGroup from '@/Components/Ui/RadioGroup.vue';
import { csrfFetch } from '@/lib/csrf';
import { applyTheme, normalTheme } from '@/lib/theme.js';

const { t } = useI18n();
const page = usePage();
const choice = ref(normalTheme(page.props.theme));
const busy = ref(false), notice = ref(''), error = ref('');

// A page change brings the saved choice again. It wins while no save is running.
watch(() => page.props.theme, (value) => { if (!busy.value) choice.value = normalTheme(value); });

const options = () => [
    { value: 'device', label: t('c_personal.lth_device') },
    { value: 'light', label: t('c_personal.lth_light') },
    { value: 'dark', label: t('c_personal.lth_dark') },
];

async function pick(value) {
    const before = choice.value;
    if (value === before || busy.value) return;
    busy.value = true; notice.value = ''; error.value = '';
    // Show the new look first. If the save fails, the old look comes back.
    choice.value = value;
    applyTheme(value);
    try {
        const r = await csrfFetch('/settings/theme', { method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ theme: value }) }, t);
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || t('c_personal.failed'));
        choice.value = normalTheme(j.theme);
        // The shared prop is what the next page change reads, so it must hold the saved choice.
        page.props.theme = choice.value;
        applyTheme(choice.value);
        notice.value = t('c_personal.lth_saved');
    } catch (e) {
        choice.value = before;
        applyTheme(before);
        error.value = e.message || t('c_personal.failed');
    } finally { busy.value = false; }
}
</script>

<template>
    <section v-if="page.props.auth?.user" class="app-setting-card" aria-labelledby="lth-title">
        <h2 id="lth-title">{{ t('c_personal.lth_title') }}</h2>
        <p>{{ t('c_personal.lth_body') }}</p>
        <RadioGroup :model-value="choice" :options="options()" name="lth-theme" :label="t('c_personal.lth_title')" @update:model-value="pick" />
        <p class="muted">{{ t('c_personal.lth_hint') }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </section>
</template>
