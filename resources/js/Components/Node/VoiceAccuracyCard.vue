<script setup>
/* W-0551 - the newest speech accuracy measurement of the room voice loop, as one number with its date.
   It is read once: a measurement is made by the voice:measure-accuracy command, not by this page. */
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useLocaleFormat } from '@/composables/useLocaleFormat';
import { fixedText } from '@/lib/numberText.js';
const lf = useLocaleFormat(); // dates and numbers in the app language

const { t } = useI18n();
const acc = ref(null), read = ref(false);
onMounted(async () => {
    try {
        const r = await fetch('/node/health/voice-accuracy', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) acc.value = (await r.json()).accuracy;
    } catch { /* The card then says that nothing was measured. */ }
    read.value = true;
});
const when = iso => lf.date(iso);
</script>

<template>
    <section v-if="read" class="app-setting-card" aria-labelledby="vlp-acc">
        <h2 id="vlp-acc">{{ t('c_personal.vlp_acc_title') }}</h2>
        <p v-if="!acc" class="muted">{{ t('c_personal.vlp_acc_none') }}</p>
        <template v-else>
            <p class="vlp-num">{{ t('c_personal.vlp_acc_value', { pct: fixedText(Number(acc.accuracy), 1) }) }}</p>
            <p>{{ t('c_personal.vlp_acc_when', { when: when(acc.measured_at), n: acc.phrases, words: acc.words }) }}</p>
            <p v-if="acc.failed" class="field-error">{{ t('c_personal.vlp_acc_failed', { n: acc.failed }) }}</p>
        </template>
        <p class="muted">{{ t('c_personal.vlp_acc_how') }}</p>
    </section>
</template>

<style scoped>
.vlp-num { font-size: 2rem; font-weight: 700; margin: 0.25rem 0; }
</style>
